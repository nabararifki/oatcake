<?php

namespace App\Services;

use App\Models\Company;
use App\Models\PublicHoliday;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class NationalHolidaySyncService
{
    public const DEFAULT_ICS_URL = 'https://calendar.google.com/calendar/ical/en.indonesian%23holiday%40group.v.calendar.google.com/public/basic.ics';

    public const HTTP_TIMEOUT_SECONDS = 15;

    public const MAX_ICS_BYTES = 2 * 1024 * 1024;

    public const MAX_NAME_LENGTH = 150;

    /**
     * Resolve the configured Google Calendar ICS feed URL.
     */
    public function resolveFeedUrl(): string
    {
        $configured = config('services.national_holidays.ics_url');

        return is_string($configured) && trim($configured) !== ''
            ? trim($configured)
            : self::DEFAULT_ICS_URL;
    }

    /**
     * Fetch, parse, and atomically synchronize national holidays for [today, today + 1 year].
     *
     * @return array{
     *     window_start: string,
     *     window_end: string,
     *     include_joint_leave: bool,
     *     deleted_count: int,
     *     inserted_count: int,
     *     skipped_collisions: int,
     *     inserted_dates: list<string>
     * }
     */
    public function sync(
        Company $company,
        bool $includeJointLeave = false,
        ?Carbon $referenceTime = null
    ): array {
        $timezone = $company->timezone ?: 'Asia/Jakarta';
        $now = ($referenceTime ?? Carbon::now($timezone))->copy()->timezone($timezone)->startOfDay();
        $windowStart = $now->toDateString();
        $windowEnd = $now->copy()->addYearNoOverflow()->toDateString();

        // 1. Fetch-first BEFORE opening any DB transaction
        try {
            $response = Http::timeout(self::HTTP_TIMEOUT_SECONDS)
                ->accept('text/calendar')
                ->get($this->resolveFeedUrl());
        } catch (Throwable) {
            throw new RuntimeException(__('company.holiday_sync_err_network'));
        }

        if (! $response->successful()) {
            throw new RuntimeException(__('company.holiday_sync_err_http', [
                'status' => $response->status(),
            ]));
        }

        $contentLength = $response->header('Content-Length');
        if ($contentLength !== '' && is_numeric($contentLength) && (int) $contentLength > self::MAX_ICS_BYTES) {
            throw new RuntimeException(__('company.holiday_sync_err_too_large'));
        }

        $body = (string) $response->body();
        if (strlen($body) > self::MAX_ICS_BYTES) {
            throw new RuntimeException(__('company.holiday_sync_err_too_large'));
        }
        if (trim($body) === '' || stripos($body, 'BEGIN:VCALENDAR') === false) {
            throw new RuntimeException(__('company.holiday_sync_err_invalid_ics'));
        }

        // 2. Parse RFC 5545 BEFORE opening any DB transaction
        $parsedHolidays = $this->parseIcs($body, $windowStart, $windowEnd, $includeJointLeave, $timezone);

        if ($parsedHolidays === []) {
            throw new RuntimeException(__('company.holiday_sync_err_empty_window'));
        }

        // 3. Atomic replacement strictly scoped to active company & national holidays in [windowStart, windowEnd]
        return DB::transaction(function () use ($company, $windowStart, $windowEnd, $includeJointLeave, $parsedHolidays): array {
            $deletedCount = PublicHoliday::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('is_national', true)
                ->whereDate('holiday_date', '>=', $windowStart)
                ->whereDate('holiday_date', '<=', $windowEnd)
                ->delete();

            // Protect Company Special Events (and any remaining rows) from unique constraint collisions
            $occupiedDates = PublicHoliday::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereDate('holiday_date', '>=', $windowStart)
                ->whereDate('holiday_date', '<=', $windowEnd)
                ->pluck('holiday_date')
                ->map(static fn ($d): string => $d instanceof Carbon ? $d->toDateString() : Carbon::parse($d)->toDateString())
                ->flip()
                ->all();

            $insertedCount = 0;
            $skippedCollisions = 0;
            $insertedDates = [];

            AuditTrailService::withoutRecording(function () use (
                $company,
                $parsedHolidays,
                $occupiedDates,
                &$insertedCount,
                &$skippedCollisions,
                &$insertedDates
            ): void {
                foreach ($parsedHolidays as $dateStr => $name) {
                    if (array_key_exists($dateStr, $occupiedDates)) {
                        $skippedCollisions++;
                        continue;
                    }

                    PublicHoliday::withoutGlobalScopes()->create([
                        'company_id' => $company->id,
                        'holiday_date' => $dateStr,
                        'name' => $name,
                        'is_national' => true,
                        'is_recurring' => false,
                    ]);

                    $insertedCount++;
                    $insertedDates[] = $dateStr;
                }
            });

            return [
                'window_start' => $windowStart,
                'window_end' => $windowEnd,
                'include_joint_leave' => $includeJointLeave,
                'deleted_count' => $deletedCount,
                'inserted_count' => $insertedCount,
                'skipped_collisions' => $skippedCollisions,
                'inserted_dates' => $insertedDates,
            ];
        });
    }

    /**
     * Parse RFC 5545 ICS content, filter strictly by classification and [windowStart, windowEnd],
     * expand exclusive DTEND multi-day events, and deduplicate same-date names.
     *
     * @return array<string, string> Map of Y-m-d => holiday name
     */
    public function parseIcs(
        string $icsBody,
        string $windowStart,
        string $windowEnd,
        bool $includeJointLeave = false,
        string $targetTimezone = 'Asia/Jakarta'
    ): array {
        // Normalize line endings and unfold RFC 5545 continuation lines
        $normalized = str_replace(["\r\n", "\r"], "\n", $icsBody);
        $unfolded = (string) preg_replace('/\n[ \t]/', '', $normalized);

        if (! preg_match_all('/BEGIN:VEVENT\n(.*?)\nEND:VEVENT/s', $unfolded, $eventMatches)) {
            return [];
        }

        /** @var array<string, list<string>> $namesByDate */
        $namesByDate = [];

        foreach ($eventMatches[1] as $block) {
            $props = $this->extractEventProperties($block);

            $status = strtoupper(trim($props['STATUS'] ?? ''));
            if ($status === 'CANCELLED') {
                continue;
            }

            $summary = $this->normalizeSummary($this->unescapeText($props['SUMMARY'] ?? ''));
            $description = $this->unescapeText($props['DESCRIPTION'] ?? '');

            if ($summary === '') {
                continue;
            }

            $category = $this->classifyEvent($summary, $description);
            if ($category === 'joint_leave' && ! $includeJointLeave) {
                continue;
            }
            if ($category !== 'public_holiday' && $category !== 'joint_leave') {
                continue;
            }

            $startDate = $this->parseIcsDate($props['DTSTART'] ?? '', $props['DTSTART_TZID'] ?? null, $targetTimezone);
            if ($startDate === null) {
                continue;
            }

            $endDate = $this->parseIcsDate($props['DTEND'] ?? '', $props['DTEND_TZID'] ?? null, $targetTimezone);
            if ($endDate === null || $endDate->lessThanOrEqualTo($startDate)) {
                $endDate = $startDate->copy()->addDay();
            }

            // Expand half-open [DTSTART, DTEND) strictly within [windowStart, windowEnd]
            $cursor = $startDate->copy();
            while ($cursor->lessThan($endDate)) {
                $dateStr = $cursor->toDateString();

                if ($dateStr >= $windowStart && $dateStr <= $windowEnd) {
                    $existingNames = $namesByDate[$dateStr] ?? [];
                    $alreadyExists = false;

                    foreach ($existingNames as $existing) {
                        if (mb_strtolower($existing) === mb_strtolower($summary)) {
                            $alreadyExists = true;
                            break;
                        }
                    }

                    if (! $alreadyExists) {
                        $existingNames[] = $summary;
                        $namesByDate[$dateStr] = $existingNames;
                    }
                }

                $cursor->addDay();
            }
        }

        ksort($namesByDate);

        $result = [];
        foreach ($namesByDate as $dateStr => $names) {
            $joined = implode(' / ', $names);
            $result[$dateStr] = Str::limit($joined, self::MAX_NAME_LENGTH, '');
        }

        return $result;
    }

    /**
     * Extract uppercase property names (stripping ;PARAMETERS) to raw values from a VEVENT block.
     *
     * @return array<string, string>
     */
    private function extractEventProperties(string $block): array
    {
        $props = [];

        foreach (explode("\n", $block) as $line) {
            if ($line === '' || ! str_contains($line, ':')) {
                continue;
            }

            [$rawKey, $value] = explode(':', $line, 2);
            $parts = explode(';', $rawKey);
            $key = strtoupper(trim($parts[0]));

            if ($key !== '' && ! array_key_exists($key, $props)) {
                $props[$key] = $value;

                if (in_array($key, ['DTSTART', 'DTEND'], true) && count($parts) > 1) {
                    foreach (array_slice($parts, 1) as $param) {
                        if (stripos(trim($param), 'TZID=') === 0) {
                            $tzValue = trim(substr(trim($param), 5), " \t\"'");
                            if ($tzValue !== '') {
                                $props[$key . '_TZID'] = $tzValue;
                            }
                            break;
                        }
                    }
                }
            }
        }

        return $props;
    }

    /**
     * Unescape RFC 5545 escaped text sequences in a single pass.
     */
    private function unescapeText(string $value): string
    {
        return (string) preg_replace_callback('/\\\\([\\\\,;nN])/', static function (array $matches): string {
            return match ($matches[1]) {
                '\\' => '\\',
                ',' => ',',
                ';' => ';',
                'n', 'N' => ' ',
                default => $matches[0],
            };
        }, $value);
    }

    /**
     * Trim and collapse consecutive whitespace in an event summary.
     */
    private function normalizeSummary(string $summary): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $summary));
    }

    /**
     * Strictly classify an ICS event to prevent non-holiday observances from entering the calendar.
     */
    private function classifyEvent(string $summary, string $description): string
    {
        $combinedLower = mb_strtolower($summary . ' ' . $description);
        $descriptionLower = mb_strtolower($description);
        $summaryLower = mb_strtolower($summary);

        if (preg_match('/\b(joint\s+holiday|collective\s+leave|joint\s+leave|cuti\s+bersama)\b/i', $combinedLower)) {
            return 'joint_leave';
        }

        if (str_contains($descriptionLower, 'observance')) {
            return 'observance';
        }

        if (
            preg_match('/\b(public\s+holiday|national\s+holiday|hari\s+libur\s+nasional|libur\s+nasional)\b/i', $descriptionLower)
            || preg_match('/\b(public\s+holiday|national\s+holiday)\b/i', $summaryLower)
        ) {
            return 'public_holiday';
        }

        return 'other';
    }

    /**
     * Parse an RFC 5545 DATE or DATE-TIME (TZID or UTC Z) value into a company-local start-of-day Carbon date.
     */
    private function parseIcsDate(
        string $rawValue,
        ?string $tzid = null,
        string $targetTimezone = 'Asia/Jakarta'
    ): ?Carbon {
        $trimmed = trim($rawValue);

        // Full DATE-TIME format: YYYYMMDDTHHMMSS or YYYYMMDDTHHMMSSZ
        if (preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z?)$/i', $trimmed, $m)) {
            $year = (int) $m[1];
            $month = (int) $m[2];
            $day = (int) $m[3];
            $hour = (int) $m[4];
            $minute = (int) $m[5];
            $second = (int) $m[6];
            $isUtc = strtoupper($m[7]) === 'Z';

            if (! checkdate($month, $day, $year)) {
                return null;
            }

            $sourceTz = $isUtc ? 'UTC' : $targetTimezone;
            if (! $isUtc && $tzid !== null && $tzid !== '') {
                try {
                    new \DateTimeZone($tzid);
                    $sourceTz = $tzid;
                } catch (Throwable) {
                    $sourceTz = $targetTimezone;
                }
            }

            $dt = Carbon::create($year, $month, $day, $hour, $minute, $second, $sourceTz);
            $local = $dt->copy()->timezone($targetTimezone);

            return Carbon::createFromDate($local->year, $local->month, $local->day, 'UTC')->startOfDay();
        }

        // Pure floating DATE format: YYYYMMDD
        if (! preg_match('/^(\d{4})(\d{2})(\d{2})/', $trimmed, $m)) {
            return null;
        }

        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];

        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return Carbon::createFromDate($year, $month, $day, 'UTC')->startOfDay();
    }
}
