<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\BroadcastMessage;
use App\Models\BroadcastMessageRecipient;
use App\Models\Company;
use App\Models\User;
use App\Models\UserNotification;
use App\Support\WebPushNotificationRegistry;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BroadcastMessageService
{
    public function __construct(
        private readonly WebPushService $webPushService
    ) {}

    /**
     * Resolve the active tenant company for the given sender (respecting Super Admin context switcher).
     */
    public function resolveActiveCompanyForSender(User $sender): ?Company
    {
        if ($sender->isSuperAdmin() && session('active_company_id')) {
            return Company::find(session('active_company_id'));
        }

        if ($sender->relationLoaded('company') && $sender->company !== null) {
            return $sender->company;
        }

        if ($sender->company_id !== null) {
            return Company::find($sender->company_id);
        }

        return $sender->employee?->company;
    }

    /**
     * Resolve active target recipients strictly scoped to the company and excluding the sender.
     *
     * @param  list<int>  $recipientUserIds
     * @return Collection<int, User>
     */
    public function resolveRecipients(
        User $sender,
        Company $company,
        string $targetScope,
        array $recipientUserIds = []
    ): Collection {
        $baseQuery = User::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->where('id', '!=', $sender->id)
            ->whereHas('employee', function ($eq) use ($company): void {
                $eq->withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('status', 'active');
            })
            ->with(['employee' => fn ($eq) => $eq->withoutGlobalScopes()]);

        if ($targetScope === BroadcastMessage::SCOPE_DEPARTMENT) {
            $senderDeptId = $sender->employee?->department_id;
            if ($senderDeptId === null) {
                throw ValidationException::withMessages([
                    'target_scope' => [__('pwa.broadcast_err_no_department')],
                ]);
            }

            $recipients = $baseQuery
                ->whereHas('employee', function ($eq) use ($company, $senderDeptId): void {
                    $eq->withoutGlobalScopes()
                        ->where('company_id', $company->id)
                        ->where('department_id', $senderDeptId)
                        ->where('status', 'active');
                })
                ->orderBy('id')
                ->get();

            if ($recipients->isEmpty()) {
                throw ValidationException::withMessages([
                    'target_scope' => [__('pwa.broadcast_err_no_recipients')],
                ]);
            }

            return $recipients;
        }

        if ($targetScope === BroadcastMessage::SCOPE_SPECIFIC) {
            $ids = array_values(array_unique(array_filter(
                array_map('intval', $recipientUserIds),
                static fn (int $id): bool => $id > 0 && $id !== (int) $sender->id
            )));

            if ($ids === []) {
                throw ValidationException::withMessages([
                    'recipient_user_ids' => [__('pwa.broadcast_err_no_recipients')],
                ]);
            }

            $recipients = $baseQuery
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->get();

            if ($recipients->isEmpty()) {
                throw ValidationException::withMessages([
                    'recipient_user_ids' => [__('pwa.broadcast_err_no_recipients')],
                ]);
            }

            return $recipients;
        }

        // SCOPE_COMPANY (allowed for manager+ within the same tenant, excluding sender)
        $recipients = $baseQuery->orderBy('id')->get();

        if ($recipients->isEmpty()) {
            throw ValidationException::withMessages([
                'target_scope' => [__('pwa.broadcast_err_no_recipients')],
            ]);
        }

        return $recipients;
    }

    /**
     * Create a broadcast message and dispatch immediately, fall back immediately for already-attended users,
     * or queue as pending for same-day Clock-In / Clock-Out triggers.
     *
     * @param  array{
     *     title?: ?string,
     *     body: string,
     *     target_scope: string,
     *     trigger_mode: string,
     *     recipient_user_ids?: list<int>
     * }  $validated
     * @return array{
     *     broadcast: BroadcastMessage,
     *     total_recipients: int,
     *     delivered_count: int,
     *     pending_count: int
     * }
     */
    public function createAndDispatch(User $sender, array $validated): array
    {
        $company = $this->resolveActiveCompanyForSender($sender);
        if ($company === null) {
            throw ValidationException::withMessages([
                'target_scope' => [__('pwa.broadcast_err_no_recipients')],
            ]);
        }

        $targetScope = (string) $validated['target_scope'];
        $triggerMode = (string) $validated['trigger_mode'];
        $recipients = $this->resolveRecipients(
            $sender,
            $company,
            $targetScope,
            (array) ($validated['recipient_user_ids'] ?? [])
        );

        $tz = $this->resolveCompanyTimezone($company);
        $now = Carbon::now($tz);
        $validDate = $now->toDateString();
        $nowDb = $this->formatTimestampForDb($now);
        $cleanTitle = isset($validated['title']) && trim((string) $validated['title']) !== ''
            ? mb_substr(trim((string) $validated['title']), 0, 150)
            : null;
        $cleanBody = trim((string) $validated['body']);
        $departmentId = $targetScope === BroadcastMessage::SCOPE_DEPARTMENT
            ? $sender->employee?->department_id
            : null;

        $broadcast = BroadcastMessage::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'sender_user_id' => $sender->id,
            'title' => $cleanTitle,
            'body' => $cleanBody,
            'target_scope' => $targetScope,
            'department_id' => $departmentId,
            'trigger_mode' => $triggerMode,
            'valid_date' => $validDate,
        ]);

        $senderRoleOrDept = $this->resolveSenderSubtitle($sender);
        $displayTitle = $broadcast->resolvedTitle();
        $bodyPreview = Str::limit($cleanBody, 220);
        $actionUrl = route('dashboard', ['open_broadcast' => $broadcast->id], false);
        $meta = [
            'broadcast_message_id' => $broadcast->id,
            'sender_name' => $sender->name,
            'sender_role_or_dept' => $senderRoleOrDept,
            'trigger_mode' => $triggerMode,
        ];

        $deliveredImmediately = collect();
        $pendingRecipients = collect();
        $deliveryModeForImmediate = BroadcastMessageRecipient::DELIVERY_IMMEDIATE;

        if ($triggerMode === BroadcastMessage::TRIGGER_IMMEDIATE) {
            $deliveredImmediately = $recipients;
        } else {
            $deliveryModeForImmediate = BroadcastMessageRecipient::DELIVERY_FALLBACK_IMMEDIATE;
            $completedUserIds = $this->resolveCompletedAttendanceUserIds($company, $recipients, $triggerMode, $validDate, $tz);

            foreach ($recipients as $recipient) {
                if (isset($completedUserIds[(int) $recipient->id])) {
                    $deliveredImmediately->push($recipient);
                } else {
                    $pendingRecipients->push($recipient);
                }
            }
        }

        $rowsToInsert = [];

        if ($deliveredImmediately->isNotEmpty()) {
            $notifications = $this->webPushService->notifyUsers(
                $deliveredImmediately,
                'broadcast_message',
                $displayTitle,
                $bodyPreview,
                $actionUrl,
                $meta,
                WebPushNotificationRegistry::MODULE_BROADCAST_MESSAGE
            );

            $notificationIdByUserId = [];
            foreach ($notifications as $notification) {
                $notificationIdByUserId[(int) $notification->user_id] = $notification->id;
            }

            foreach ($deliveredImmediately as $recipient) {
                $rowsToInsert[] = [
                    'broadcast_message_id' => $broadcast->id,
                    'company_id' => $company->id,
                    'user_id' => $recipient->id,
                    'status' => BroadcastMessageRecipient::STATUS_DELIVERED,
                    'delivery_mode' => $deliveryModeForImmediate,
                    'user_notification_id' => $notificationIdByUserId[(int) $recipient->id] ?? null,
                    'delivered_at' => $nowDb,
                    'read_at' => null,
                    'created_at' => $nowDb,
                    'updated_at' => $nowDb,
                ];
            }
        }

        foreach ($pendingRecipients as $recipient) {
            $rowsToInsert[] = [
                'broadcast_message_id' => $broadcast->id,
                'company_id' => $company->id,
                'user_id' => $recipient->id,
                'status' => BroadcastMessageRecipient::STATUS_PENDING,
                'delivery_mode' => null,
                'user_notification_id' => null,
                'delivered_at' => null,
                'read_at' => null,
                'created_at' => $nowDb,
                'updated_at' => $nowDb,
            ];
        }

        if ($rowsToInsert !== []) {
            DB::table('broadcast_message_recipients')->insert($rowsToInsert);
        }

        return [
            'broadcast' => $broadcast,
            'total_recipients' => $recipients->count(),
            'delivered_count' => $deliveredImmediately->count(),
            'pending_count' => $pendingRecipients->count(),
        ];
    }

    /**
     * Atomically claim and deliver all pending same-day broadcasts matching the user's attendance trigger.
     * Expired broadcasts (valid_date < today in company timezone) are never delivered.
     *
     * @return list<array<string, mixed>>
     */
    public function deliverTriggeredForUser(User $user, string $triggerMode): array
    {
        if (! in_array($triggerMode, [BroadcastMessage::TRIGGER_AFTER_CLOCK_IN, BroadcastMessage::TRIGGER_AFTER_CLOCK_OUT], true)) {
            return [];
        }

        $company = $user->relationLoaded('company') && $user->company !== null
            ? $user->company
            : ($user->company_id !== null ? Company::find($user->company_id) : null);

        if ($company === null) {
            return [];
        }

        $tz = $this->resolveCompanyTimezone($company);
        $now = Carbon::now($tz);
        $todayStr = $now->toDateString();
        $deliveryMode = $triggerMode === BroadcastMessage::TRIGGER_AFTER_CLOCK_IN
            ? BroadcastMessageRecipient::DELIVERY_TRIGGERED_CLOCK_IN
            : BroadcastMessageRecipient::DELIVERY_TRIGGERED_CLOCK_OUT;

        return DB::transaction(function () use ($user, $company, $triggerMode, $todayStr, $deliveryMode, $now, $tz): array {
            $pendingRows = BroadcastMessageRecipient::withoutGlobalScopes()
                ->select('broadcast_message_recipients.*')
                ->join('broadcast_messages', 'broadcast_messages.id', '=', 'broadcast_message_recipients.broadcast_message_id')
                ->where('broadcast_message_recipients.company_id', $company->id)
                ->where('broadcast_message_recipients.user_id', $user->id)
                ->where('broadcast_message_recipients.status', BroadcastMessageRecipient::STATUS_PENDING)
                ->where('broadcast_messages.company_id', $company->id)
                ->where('broadcast_messages.trigger_mode', $triggerMode)
                ->whereDate('broadcast_messages.valid_date', $todayStr)
                ->orderBy('broadcast_messages.created_at')
                ->orderBy('broadcast_messages.id')
                ->lockForUpdate()
                ->get();

            if ($pendingRows->isEmpty()) {
                return [];
            }

            $pendingRows->load([
                'broadcastMessage' => fn ($q) => $q->withoutGlobalScopes()->with([
                    'sender' => fn ($sq) => $sq->with(['employee' => fn ($eq) => $eq->withoutGlobalScopes()->with('department')]),
                ]),
            ]);

            $payloads = [];
            $claimedNotifications = [];
            $nowForEloquent = DB::connection()->getDriverName() === 'pgsql'
                ? $now->copy()->utc()
                : $now->copy()->timezone((string) config('app.timezone', 'Asia/Jakarta'));

            foreach ($pendingRows as $recipientRow) {
                /** @var BroadcastMessage|null $broadcast */
                $broadcast = $recipientRow->broadcastMessage;
                if ($broadcast === null) {
                    continue;
                }

                $sender = $broadcast->sender;
                $senderName = $sender?->name ?? '-';
                $senderRoleOrDept = $sender ? $this->resolveSenderSubtitle($sender) : '-';
                $displayTitle = $broadcast->resolvedTitle($user->locale ?: app()->getLocale());
                $actionUrl = route('dashboard', ['open_broadcast' => $broadcast->id], false);
                $meta = array_filter([
                    'broadcast_message_id' => $broadcast->id,
                    'sender_name' => $senderName,
                    'sender_role_or_dept' => $senderRoleOrDept,
                    'trigger_mode' => $broadcast->trigger_mode,
                ], static fn ($value, $key): bool => strtolower((string) $key) !== 'nik', ARRAY_FILTER_USE_BOTH);

                $notification = UserNotification::withoutGlobalScopes()->create([
                    'company_id' => $user->company_id,
                    'user_id' => $user->id,
                    'category' => 'broadcast_message',
                    'title' => mb_substr($displayTitle, 0, 200),
                    'body' => Str::limit($broadcast->body, 220),
                    'action_url' => $actionUrl,
                    'meta' => $meta === [] ? null : $meta,
                ]);

                $recipientRow->forceFill([
                    'status' => BroadcastMessageRecipient::STATUS_DELIVERED,
                    'delivery_mode' => $deliveryMode,
                    'delivered_at' => $nowForEloquent,
                    'user_notification_id' => $notification->id,
                ])->save();

                $claimedNotifications[] = $notification;
                $payloads[] = $this->formatBroadcastPayload(
                    $broadcast,
                    $recipientRow,
                    $notification,
                    $tz
                );
            }

            if ($claimedNotifications !== []) {
                DB::afterCommit(function () use ($user, $claimedNotifications): void {
                    foreach ($claimedNotifications as $notification) {
                        $this->webPushService->deliverWebPushForNotification(
                            $notification,
                            $user,
                            WebPushNotificationRegistry::MODULE_BROADCAST_MESSAGE
                        );
                    }
                });
            }

            return $payloads;
        });
    }

    /**
     * Authorize and retrieve a broadcast message for the viewer.
     * Pending recipients receive HTTP 403 to prevent leaking post-attendance messages early.
     * Reading as a delivered recipient marks both recipient row and linked UserNotification as read.
     *
     * @return array<string, mixed>
     */
    public function showForUser(User $actor, BroadcastMessage $broadcast): array
    {
        $actorCompanyId = $actor->isSuperAdmin() && session('active_company_id')
            ? (int) session('active_company_id')
            : (int) $actor->company_id;

        if ((int) $broadcast->company_id !== $actorCompanyId) {
            abort(403);
        }

        $recipientRow = BroadcastMessageRecipient::withoutGlobalScopes()
            ->where('broadcast_message_id', $broadcast->id)
            ->where('company_id', $broadcast->company_id)
            ->where('user_id', $actor->id)
            ->first();

        $isSender = (int) $broadcast->sender_user_id === (int) $actor->id;

        if ($recipientRow !== null) {
            if ($recipientRow->status !== BroadcastMessageRecipient::STATUS_DELIVERED) {
                abort(403);
            }
        } elseif (! $isSender) {
            abort(403);
        }

        $broadcast->loadMissing([
            'company',
            'sender' => fn ($sq) => $sq->with(['employee' => fn ($eq) => $eq->withoutGlobalScopes()->with('department')]),
        ]);

        $now = Carbon::now('Asia/Jakarta');
        $notification = null;

        if ($recipientRow !== null) {
            if ($recipientRow->read_at === null) {
                $recipientRow->update(['read_at' => $now]);
            }

            if ($recipientRow->user_notification_id !== null) {
                $notification = UserNotification::withoutGlobalScopes()
                    ->where('id', $recipientRow->user_notification_id)
                    ->where('user_id', $actor->id)
                    ->first();

                if ($notification !== null && $notification->read_at === null) {
                    $notification->update(['read_at' => $now]);
                }
            }
        }

        $unreadCount = UserNotification::withoutGlobalScopes()
            ->where('company_id', $actor->company_id)
            ->where('user_id', $actor->id)
            ->unread()
            ->count();

        $tz = $this->resolveCompanyTimezone($broadcast->company);

        return [
            'broadcast' => $this->formatBroadcastPayload($broadcast, $recipientRow, $notification, $tz),
            'unread_count' => $unreadCount,
        ];
    }

    /**
     * Find user IDs who already completed the relevant attendance activity on $validDate in 1 batch query.
     *
     * @param  Collection<int, User>  $recipients
     * @return array<int, true>
     */
    private function resolveCompletedAttendanceUserIds(
        Company $company,
        Collection $recipients,
        string $triggerMode,
        string $validDate,
        string $timezone
    ): array {
        $employeeIdToUserId = [];
        foreach ($recipients as $recipient) {
            $empId = $recipient->employee?->id;
            if ($empId !== null) {
                $employeeIdToUserId[(int) $empId] = (int) $recipient->id;
            }
        }

        if ($employeeIdToUserId === []) {
            return [];
        }

        $localStart = Carbon::createFromFormat('Y-m-d H:i:s', "{$validDate} 00:00:00", $timezone);
        $localEnd = Carbon::createFromFormat('Y-m-d H:i:s', "{$validDate} 23:59:59", $timezone);
        [$dayStart, $dayEnd] = $this->resolveDatabaseTimestampBounds($localStart, $localEnd);

        $query = Attendance::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('employee_id', array_keys($employeeIdToUserId))
            ->where('status', '!=', 'rejected');

        if ($triggerMode === BroadcastMessage::TRIGGER_AFTER_CLOCK_IN) {
            $query->whereNotNull('clock_in_at')
                ->whereBetween('clock_in_at', [$dayStart, $dayEnd]);
        } else {
            $query->where(function ($q) use ($dayStart, $dayEnd): void {
                $q->where(function ($clockedOut) use ($dayStart, $dayEnd): void {
                    $clockedOut->whereNotNull('clock_out_at')
                        ->whereBetween('clock_out_at', [$dayStart, $dayEnd]);
                })->orWhere(function ($autoClosed) use ($dayStart, $dayEnd): void {
                    $autoClosed->whereNull('clock_out_at')
                        ->whereBetween('updated_at', [$dayStart, $dayEnd])
                        ->where(function ($nq): void {
                            $nq->where('notes', 'like', '%'.Attendance::AUTO_CLOSED_NOTE_MARKER_ID.'%')
                                ->orWhere('notes', 'like', '%'.Attendance::AUTO_CLOSED_NOTE_MARKER_EN.'%');
                        });
                });
            });
        }

        $completedEmployeeIds = $query
            ->pluck('employee_id')
            ->unique()
            ->all();

        $completedUserIds = [];
        foreach ($completedEmployeeIds as $empId) {
            if (isset($employeeIdToUserId[(int) $empId])) {
                $completedUserIds[$employeeIdToUserId[(int) $empId]] = true;
            }
        }

        return $completedUserIds;
    }

    /**
     * Format a broadcast message payload for JSON API and auto-open modal rendering.
     *
     * @return array<string, mixed>
     */
    private function formatBroadcastPayload(
        BroadcastMessage $broadcast,
        ?BroadcastMessageRecipient $recipientRow,
        ?UserNotification $notification,
        string $timezone
    ): array {
        $sender = $broadcast->sender;
        $deliveredAt = $recipientRow?->delivered_at ?? $broadcast->created_at;
        $deliveredLocal = $deliveredAt?->copy()->timezone($timezone);

        return [
            'id' => $broadcast->id,
            'broadcast_message_id' => $broadcast->id,
            'notification_id' => $notification?->id ?? $recipientRow?->user_notification_id,
            'notification_uuid' => $notification?->uuid,
            'title' => $broadcast->resolvedTitle(),
            'body' => $broadcast->body,
            'sender_name' => $sender?->name ?? '-',
            'sender_role_or_dept' => $sender ? $this->resolveSenderSubtitle($sender) : '-',
            'trigger_mode' => $broadcast->trigger_mode,
            'delivery_mode' => $recipientRow?->delivery_mode,
            'delivered_at' => $deliveredLocal?->toIso8601String(),
            'delivered_at_formatted' => $deliveredLocal
                ? $deliveredLocal->locale(app()->getLocale())->translatedFormat('d M Y, H:i').' WIB'
                : '',
            'read_at' => $recipientRow?->read_at?->copy()->timezone($timezone)->toIso8601String(),
        ];
    }

    private function resolveSenderSubtitle(User $sender): string
    {
        $roleLabel = match ($sender->role) {
            'super_admin' => __('staff.role_super_admin'),
            'super_user' => __('staff.role_super_user'),
            'admin_hr' => __('staff.role_admin_hr'),
            'manager' => __('staff.role_manager'),
            'admin_staff' => __('staff.role_admin_staff'),
            default => __('staff.role_user'),
        };

        $deptName = $sender->employee?->department?->name;

        return $deptName ? "{$roleLabel} • {$deptName}" : $roleLabel;
    }

    private function resolveCompanyTimezone(?Company $company): string
    {
        $tz = trim((string) ($company?->timezone ?? ''));

        return $tz !== '' ? $tz : (string) config('app.timezone', 'Asia/Jakarta');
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
