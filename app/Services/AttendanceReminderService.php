<?php

namespace App\Services;

use App\Jobs\SendWebPushNotificationJob;
use App\Models\Attendance;
use App\Models\AttendanceReminderLog;
use App\Models\Company;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\UserNotificationPreference;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AttendanceReminderService
{
    public const TOLERANCE_WINDOW_MINUTES = 5;

    public function __construct(
        private readonly WebPushService $webPushService
    ) {}

    /**
     * Evaluate all active companies and dispatch due Clock-In / Clock-Out WebPush-only reminders.
     *
     * @return array{clock_in_sent: int, clock_out_sent: int, skipped: int}
     */
    public function dispatchDueReminders(?Carbon $referenceNow = null): array
    {
        $stats = [
            'clock_in_sent' => 0,
            'clock_out_sent' => 0,
            'skipped' => 0,
        ];

        $companies = Company::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        foreach ($companies as $company) {
            $companyStats = $this->dispatchForCompany($company, $referenceNow);
            $stats['clock_in_sent'] += $companyStats['clock_in_sent'];
            $stats['clock_out_sent'] += $companyStats['clock_out_sent'];
            $stats['skipped'] += $companyStats['skipped'];
        }

        return $stats;
    }

    /**
     * Evaluate a single company's 3-day schedule window with batch-loaded relations (zero N+1).
     *
     * @return array{clock_in_sent: int, clock_out_sent: int, skipped: int}
     */
    public function dispatchForCompany(Company $company, ?Carbon $referenceNow = null): array
    {
        $stats = [
            'clock_in_sent' => 0,
            'clock_out_sent' => 0,
            'skipped' => 0,
        ];

        $tz = is_string($company->timezone) && trim($company->timezone) !== ''
            ? trim($company->timezone)
            : (string) config('app.timezone', 'Asia/Jakarta');

        $now = ($referenceNow ? $referenceNow->copy() : Carbon::now($tz))->timezone($tz);
        $windowStart = $now->copy()->subMinutes(self::TOLERANCE_WINDOW_MINUTES);

        $yesterdayStr = $now->copy()->subDay()->toDateString();
        $todayStr = $now->toDateString();
        $tomorrowStr = $now->copy()->addDay()->toDateString();

        // NO INNER JOIN on user_notification_preferences so users without a row inherit defaults.
        $schedules = WorkSchedule::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('schedule_date', [$yesterdayStr, $todayStr, $tomorrowStr])
            ->where('status', 'published')
            ->where(function ($query): void {
                $query->where(function ($q): void {
                    $q->whereNotNull('shift_id')
                        ->whereHas('shift', fn ($sq) => $sq->withoutGlobalScopes()->withTrashed()->whereRaw('UPPER(code) != ?', ['OFF']));
                })->orWhere(function ($q): void {
                    $q->whereNull('shift_id')
                        ->whereNotNull('custom_start_time')
                        ->whereNotNull('custom_end_time');
                });
            })
            ->where(fn ($q) => $q->whereNull('notes')->orWhere('notes', 'not like', 'LEAVE:%'))
            ->whereHas('employee', function ($eq) use ($company): void {
                $eq->withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('status', 'active')
                    ->whereHas('user', function ($uq) use ($company): void {
                        $uq->where('company_id', $company->id)
                            ->where('is_active', true);
                    });
            })
            ->with([
                'employee' => fn ($eq) => $eq->withoutGlobalScopes()->with(['user']),
                'shift' => fn ($sq) => $sq->withoutGlobalScopes()->withTrashed(),
            ])
            ->orderBy('id')
            ->get()
            ->reject(fn (WorkSchedule $ws): bool => $ws->isOff())
            ->values();

        if ($schedules->isEmpty()) {
            return $stats;
        }

        $scheduleIds = $schedules->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $userIds = $schedules
            ->map(fn (WorkSchedule $ws): ?int => $ws->employee?->user?->id)
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
        $employeeIds = $schedules->pluck('employee_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();

        if ($userIds === []) {
            return $stats;
        }

        // Batch 1: User notification preferences (missing users inherit default settings).
        $preferencesByUserId = UserNotificationPreference::query()
            ->whereIn('user_id', $userIds)
            ->get()
            ->keyBy('user_id');

        // Batch 2: Active PushSubscriptions scoped to company.
        $subscriptionsByUserId = PushSubscription::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('user_id', $userIds)
            ->get()
            ->groupBy('user_id');

        // Batch 3: Non-rejected Attendances with clock_in_at (linked to schedule or unlinked fallback).
        [$fallbackStart, $fallbackEnd] = $this->resolveDatabaseTimestampBounds(
            $now->copy()->subDays(2),
            $now->copy()->addDays(2)
        );

        $attendances = Attendance::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('employee_id', $employeeIds)
            ->where('status', '!=', 'rejected')
            ->whereNotNull('clock_in_at')
            ->where(function ($q) use ($scheduleIds, $fallbackStart, $fallbackEnd): void {
                $q->whereIn('work_schedule_id', $scheduleIds)
                    ->orWhere(function ($unlinked) use ($fallbackStart, $fallbackEnd): void {
                        $unlinked->whereNull('work_schedule_id')
                            ->whereBetween('clock_in_at', [$fallbackStart, $fallbackEnd]);
                    });
            })
            ->get();

        $attendancesByScheduleId = $attendances
            ->whereNotNull('work_schedule_id')
            ->groupBy('work_schedule_id');
        $unlinkedAttendancesByEmployeeId = $attendances
            ->whereNull('work_schedule_id')
            ->groupBy('employee_id');

        // Batch 4: Existing reminder logs for anti-duplication.
        $existingLogKeys = AttendanceReminderLog::query()
            ->where('company_id', $company->id)
            ->whereIn('work_schedule_id', $scheduleIds)
            ->get(['work_schedule_id', 'reminder_type'])
            ->mapWithKeys(fn (AttendanceReminderLog $log): array => [
                "{$log->work_schedule_id}:{$log->reminder_type}" => true,
            ])
            ->all();

        $nowDb = $this->formatTimestampForDb($now);

        foreach ($schedules as $schedule) {
            $user = $schedule->employee?->user;
            if (! $user instanceof User || ! $user->is_active) {
                $stats['skipped']++;
                continue;
            }

            $window = $this->resolveShiftDateTimeWindow($schedule, $tz);
            if ($window === null) {
                $stats['skipped']++;
                continue;
            }

            [$shiftStartDt, $shiftEndDt] = $window;

            /** @var UserNotificationPreference|null $pref */
            $pref = $preferencesByUserId->get($user->id);
            $settings = UserNotificationPreference::resolveReminderSettings($pref);

            /** @var Collection<int, PushSubscription> $userSubscriptions */
            $userSubscriptions = $subscriptionsByUserId->get($user->id, collect());

            $matchedAttendances = $this->resolveMatchedAttendances(
                $schedule,
                $shiftStartDt,
                $shiftEndDt,
                $tz,
                $attendancesByScheduleId,
                $unlinkedAttendancesByEmployeeId
            );

            // Evaluate Clock-In reminder
            if ($settings['clock_in_reminder_enabled']) {
                $offset = (int) $settings['clock_in_reminder_offset_minutes'];
                $triggerAt = $shiftStartDt->copy()->addMinutes($offset);
                $logKey = "{$schedule->id}:".AttendanceReminderLog::TYPE_CLOCK_IN;

                if (
                    $triggerAt->greaterThanOrEqualTo($windowStart)
                    && $triggerAt->lessThanOrEqualTo($now)
                    && ! isset($existingLogKeys[$logKey])
                ) {
                    $alreadyClockedIn = $matchedAttendances->isNotEmpty();

                    if ($alreadyClockedIn || $userSubscriptions->isEmpty()) {
                        $stats['skipped']++;
                    } elseif ($this->claimLog($company->id, $schedule->id, $user->id, AttendanceReminderLog::TYPE_CLOCK_IN, $triggerAt, $nowDb)) {
                        $existingLogKeys[$logKey] = true;
                        $this->sendReminderPush(
                            $user,
                            AttendanceReminderLog::TYPE_CLOCK_IN,
                            $schedule,
                            $shiftStartDt,
                            $shiftEndDt,
                            $offset
                        );
                        $stats['clock_in_sent']++;
                    } else {
                        $stats['skipped']++;
                    }
                }
            }

            // Evaluate Clock-Out reminder
            if ($settings['clock_out_reminder_enabled']) {
                $offset = (int) $settings['clock_out_reminder_offset_minutes'];
                $triggerAt = $shiftEndDt->copy()->addMinutes($offset);
                $logKey = "{$schedule->id}:".AttendanceReminderLog::TYPE_CLOCK_OUT;

                if (
                    $triggerAt->greaterThanOrEqualTo($windowStart)
                    && $triggerAt->lessThanOrEqualTo($now)
                    && ! isset($existingLogKeys[$logKey])
                ) {
                    $hasOpenClockIn = $matchedAttendances->contains(
                        fn (Attendance $att): bool => $att->clock_out_at === null && ! $att->isAutoClosedMissingClockOut()
                    );

                    if (! $hasOpenClockIn || $userSubscriptions->isEmpty()) {
                        $stats['skipped']++;
                    } elseif ($this->claimLog($company->id, $schedule->id, $user->id, AttendanceReminderLog::TYPE_CLOCK_OUT, $triggerAt, $nowDb)) {
                        $existingLogKeys[$logKey] = true;
                        $this->sendReminderPush(
                            $user,
                            AttendanceReminderLog::TYPE_CLOCK_OUT,
                            $schedule,
                            $shiftStartDt,
                            $shiftEndDt,
                            $offset
                        );
                        $stats['clock_out_sent']++;
                    } else {
                        $stats['skipped']++;
                    }
                }
            }
        }

        return $stats;
    }

    /**
     * Resolve effective [startDateTime, endDateTime] in the company timezone (handles overnight shifts).
     *
     * @return array{0: Carbon, 1: Carbon}|null
     */
    private function resolveShiftDateTimeWindow(WorkSchedule $schedule, string $timezone): ?array
    {
        $dateStr = $schedule->schedule_date instanceof CarbonInterface
            ? $schedule->schedule_date->toDateString()
            : (string) $schedule->schedule_date;
        $startStr = $schedule->getEffectiveStartTime();
        $endStr = $schedule->getEffectiveEndTime();

        if ($dateStr === '' || $startStr === '' || $endStr === '') {
            return null;
        }

        $startDt = Carbon::createFromFormat('Y-m-d H:i:s', "{$dateStr} {$startStr}", $timezone);
        $endDt = Carbon::createFromFormat('Y-m-d H:i:s', "{$dateStr} {$endStr}", $timezone);

        if ($endDt->lessThanOrEqualTo($startDt)) {
            $endDt->addDay();
        }

        return [$startDt, $endDt];
    }

    /**
     * Match non-rejected attendance records for a schedule (direct link first, then unlinked time-window fallback).
     *
     * @param  Collection<int, Collection<int, Attendance>>  $attendancesByScheduleId
     * @param  Collection<int, Collection<int, Attendance>>  $unlinkedAttendancesByEmployeeId
     * @return Collection<int, Attendance>
     */
    private function resolveMatchedAttendances(
        WorkSchedule $schedule,
        Carbon $shiftStartDt,
        Carbon $shiftEndDt,
        string $timezone,
        Collection $attendancesByScheduleId,
        Collection $unlinkedAttendancesByEmployeeId
    ): Collection {
        $direct = $attendancesByScheduleId->get($schedule->id, collect());
        if ($direct->isNotEmpty()) {
            return $direct;
        }

        $unlinked = $unlinkedAttendancesByEmployeeId->get($schedule->employee_id, collect());
        if ($unlinked->isEmpty()) {
            return collect();
        }

        $matchStart = $shiftStartDt->copy()->subHours(4);
        $matchEnd = $shiftEndDt->copy()->addHours(4);

        return $unlinked->filter(function (Attendance $att) use ($matchStart, $matchEnd, $timezone): bool {
            if ($att->clock_in_at === null) {
                return false;
            }

            $clockIn = $att->clock_in_at->copy()->timezone($timezone);

            return $clockIn->greaterThanOrEqualTo($matchStart) && $clockIn->lessThanOrEqualTo($matchEnd);
        })->values();
    }

    /**
     * Atomically claim a reminder log entry so concurrent scheduler workers never send duplicates.
     */
    private function claimLog(
        int $companyId,
        int $workScheduleId,
        int $userId,
        string $reminderType,
        Carbon $scheduledForAt,
        string $nowDb
    ): bool {
        $inserted = DB::table('attendance_reminder_logs')->insertOrIgnore([
            'company_id' => $companyId,
            'work_schedule_id' => $workScheduleId,
            'user_id' => $userId,
            'reminder_type' => $reminderType,
            'scheduled_for_at' => $this->formatTimestampForDb($scheduledForAt),
            'sent_at' => $nowDb,
            'created_at' => $nowDb,
            'updated_at' => $nowDb,
        ]);

        return $inserted > 0;
    }

    /**
     * Dispatch a localized WebPush-only attendance reminder asynchronously via queue
     * without creating any in-app UserNotification row.
     */
    private function sendReminderPush(
        User $recipient,
        string $reminderType,
        WorkSchedule $schedule,
        Carbon $shiftStartDt,
        Carbon $shiftEndDt,
        int $offsetMinutes
    ): void {
        $supportedLocales = array_keys((array) config('locales.supported', ['id' => [], 'en' => []]));
        $locale = in_array($recipient->locale, $supportedLocales, true)
            ? (string) $recipient->locale
            : (string) app()->getLocale();

        $shiftLabel = $schedule->shift !== null
            ? trim("{$schedule->shift->code} ({$shiftStartDt->format('H:i')}–{$shiftEndDt->format('H:i')})")
            : trim(__('dashboard.custom_shift_name', [], $locale)." ({$shiftStartDt->format('H:i')}–{$shiftEndDt->format('H:i')})");

        if ($offsetMinutes === 0) {
            $timing = __('pwa.reminder_timing_on_time', [], $locale);
        } elseif ($offsetMinutes < 0) {
            $timing = __('pwa.reminder_timing_before', ['minutes' => abs($offsetMinutes)], $locale);
        } else {
            $timing = __('pwa.reminder_timing_after', ['minutes' => $offsetMinutes], $locale);
        }

        if ($reminderType === AttendanceReminderLog::TYPE_CLOCK_IN) {
            $title = __('pwa.reminder_clock_in_title', [], $locale);
            $body = __('pwa.reminder_clock_in_body', [
                'shift' => $shiftLabel,
                'time' => $shiftStartDt->format('H:i'),
                'timing' => $timing,
            ], $locale);
            $tag = 'attendance_reminder_clock_in';
        } else {
            $title = __('pwa.reminder_clock_out_title', [], $locale);
            $body = __('pwa.reminder_clock_out_body', [
                'shift' => $shiftLabel,
                'time' => $shiftEndDt->format('H:i'),
                'timing' => $timing,
            ], $locale);
            $tag = 'attendance_reminder_clock_out';
        }

        SendWebPushNotificationJob::dispatch(
            [$recipient->id],
            $tag,
            $title,
            $body,
            '/dashboard',
            [
                'work_schedule_id' => $schedule->id,
                'reminder_type' => $reminderType,
                'offset_minutes' => $offsetMinutes,
            ],
            null,
            false
        );
    }

    /**
     * Resolve driver-safe timestamp boundaries for PostgreSQL timestampTz (explicit UTC ISO-8601)
     * and SQLite test parity (app timezone Carbon instances).
     *
     * @return array{0: string|Carbon, 1: string|Carbon}
     */
    private function resolveDatabaseTimestampBounds(Carbon $localStart, Carbon $localEnd): array
    {
        $startUtc = $localStart->copy()->utc();
        $endUtc = $localEnd->copy()->utc();

        if (DB::connection()->getDriverName() === 'pgsql') {
            return [$startUtc->toIso8601String(), $endUtc->toIso8601String()];
        }

        $appTz = (string) config('app.timezone', 'Asia/Jakarta');

        return [
            $startUtc->copy()->timezone($appTz),
            $endUtc->copy()->timezone($appTz),
        ];
    }

    /**
     * Format a timestamp consistently for raw DB inserts on PostgreSQL (explicit UTC ISO-8601)
     * and SQLite (app timezone naive datetime string).
     */
    private function formatTimestampForDb(Carbon $dt): string
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            return $dt->copy()->utc()->toIso8601String();
        }

        $appTz = (string) config('app.timezone', 'Asia/Jakarta');

        return $dt->copy()->timezone($appTz)->format('Y-m-d H:i:s');
    }
}
