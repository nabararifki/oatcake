<?php

namespace App\Services;

use App\Models\Company;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

class UserQrPayloadResolver
{
    public const TYPE_STATIC_STRING = 'static_string';
    public const TYPE_NAME = 'name';
    public const TYPE_DEPARTMENT_CODE = 'department_code';
    public const TYPE_EMAIL = 'email';
    public const TYPE_USERNAME = 'username';
    public const TYPE_PHONE_NUMBER = 'phone_number';
    public const TYPE_JOIN_DATE = 'join_date';
    public const TYPE_TAG = 'tag';

    public const LENGTH_MODE_FIT = 'fit';
    public const LENGTH_MODE_PAD_RIGHT = 'pad_right';

    /**
     * Supported dynamic field length modes.
     *
     * @var list<string>
     */
    public const LENGTH_MODES = [
        self::LENGTH_MODE_FIT,
        self::LENGTH_MODE_PAD_RIGHT,
    ];

    /**
     * Supported dynamic QR template field types.
     *
     * @var list<string>
     */
    public const FIELD_TYPES = [
        self::TYPE_STATIC_STRING,
        self::TYPE_NAME,
        self::TYPE_DEPARTMENT_CODE,
        self::TYPE_EMAIL,
        self::TYPE_USERNAME,
        self::TYPE_PHONE_NUMBER,
        self::TYPE_JOIN_DATE,
        self::TYPE_TAG,
    ];

    /**
     * Assemble the company default QR payload string for the given user by concatenating
     * all configured template fields directly with zero automatic separator.
     *
     * @param  list<array<string, mixed>>|null  $overrideFields
     */
    public function resolveDefaultPayload(User $user, Company $company, ?array $overrideFields = null): string
    {
        $fields = $overrideFields ?? (is_array($company->qr_template_fields) ? $company->qr_template_fields : []);
        if ($fields === []) {
            return '';
        }

        $profile = $this->buildSampleProfileForPreview($user, $company);

        $buffer = '';
        foreach ($fields as $field) {
            if (! is_array($field)) {
                continue;
            }

            $type = (string) ($field['type'] ?? '');
            $default = isset($field['default_value']) && is_string($field['default_value'])
                ? $field['default_value']
                : '';

            $rawSegment = match ($type) {
                self::TYPE_STATIC_STRING => isset($field['value']) && is_string($field['value']) ? $field['value'] : '',
                self::TYPE_NAME => $profile['name'] !== '' ? $profile['name'] : $default,
                self::TYPE_DEPARTMENT_CODE => $profile['department_code'] !== '' ? $profile['department_code'] : $default,
                self::TYPE_EMAIL => $profile['email'] !== '' ? $profile['email'] : $default,
                self::TYPE_USERNAME => $profile['username'] !== '' ? $profile['username'] : $default,
                self::TYPE_PHONE_NUMBER => $profile['phone_number'] !== '' ? $profile['phone_number'] : $default,
                self::TYPE_JOIN_DATE => $profile['join_date'] !== '' ? $profile['join_date'] : $default,
                self::TYPE_TAG => $this->resolveTagSegment($field, $profile['tag_codes_by_id'], $default),
                default => '',
            };

            $segment = $type === self::TYPE_STATIC_STRING
                ? $rawSegment
                : $this->applyLengthConstraint(
                    $rawSegment,
                    $field['max_length'] ?? null,
                    $field['length_mode'] ?? self::LENGTH_MODE_FIT
                );

            $buffer .= $segment;
        }

        return $buffer;
    }

    /**
     * Resolve the complete QR modal payload state for an authenticated user.
     *
     * @return array{
     *     default_payload: string,
     *     custom_qr_value: ?string,
     *     resolved_payload: string,
     *     is_custom: bool,
     *     is_configured: bool,
     *     allow_user_custom: bool,
     *     download_filename: string
     * }
     */
    public function resolveForUser(User $user, Company $company): array
    {
        $defaultPayload = $this->resolveDefaultPayload($user, $company);
        $allowCustom = (bool) $company->qr_allow_user_custom;
        $rawCustom = is_string($user->custom_qr_value) ? trim($user->custom_qr_value) : '';
        $isCustom = $allowCustom && $rawCustom !== '';

        $resolvedPayload = $isCustom ? (string) $user->custom_qr_value : $defaultPayload;
        $isConfigured = trim($resolvedPayload) !== '';

        $safeSlug = Str::slug((string) ($user->username ?: $user->name ?: 'user'));
        if ($safeSlug === '') {
            $safeSlug = 'user';
        }

        return [
            'default_payload' => $defaultPayload,
            'custom_qr_value' => $rawCustom !== '' ? (string) $user->custom_qr_value : null,
            'resolved_payload' => $resolvedPayload,
            'is_custom' => $isCustom,
            'is_configured' => $isConfigured,
            'allow_user_custom' => $allowCustom,
            'download_filename' => "qr-{$safeSlug}.png",
        ];
    }

    /**
     * Build a normalized user profile snapshot (single eager-load step, zero N+1)
     * shared by server-side QR resolution and client-side live preview in Company Settings.
     *
     * @return array{
     *     name: string,
     *     department_code: string,
     *     email: string,
     *     username: string,
     *     phone_number: string,
     *     join_date: string,
     *     tag_codes_by_id: array<string, string>
     * }
     */
    public function buildSampleProfileForPreview(User $user, Company $company): array
    {
        $user->loadMissing([
            'employee' => fn ($q) => $q->withoutGlobalScopes()->with([
                'department' => fn ($dq) => $dq->withoutGlobalScopes(),
                'tags' => fn ($tq) => $tq->withoutGlobalScopes(),
            ]),
        ]);

        $employee = $user->employee;

        $joinDateFormatted = '';
        if ($employee !== null && $employee->join_date !== null) {
            $joinDateFormatted = $employee->join_date instanceof CarbonInterface
                ? $employee->join_date->format('d/m/Y')
                : Carbon::parse($employee->join_date, 'Asia/Jakarta')->format('d/m/Y');
        }

        $tagCodesById = [];
        if ($employee !== null && $employee->relationLoaded('tags')) {
            foreach ($employee->tags as $tag) {
                if ((int) $tag->company_id === (int) $company->id && is_string($tag->code) && $tag->code !== '') {
                    $tagCodesById[(string) $tag->id] = $tag->code;
                }
            }
        }

        return [
            'name' => trim((string) ($user->name ?? '')),
            'department_code' => trim((string) ($employee?->department?->code ?? '')),
            'email' => trim((string) ($user->email ?? '')),
            'username' => trim((string) ($user->username ?? '')),
            'phone_number' => trim((string) ($employee?->phone ?? '')),
            'join_date' => $joinDateFormatted,
            'tag_codes_by_id' => $tagCodesById,
        ];
    }

    /**
     * Extract ordered, deduplicated positive integer tag IDs from a tag QR field,
     * supporting both canonical `tag_ids` array and legacy single `tag_id`.
     *
     * @param  array<string, mixed>  $field
     * @return list<int>
     */
    public static function extractOrderedTagIds(array $field): array
    {
        $rawCandidates = [];
        if (array_key_exists('tag_ids', $field) && is_array($field['tag_ids'])) {
            $rawCandidates = $field['tag_ids'];
        } elseif (array_key_exists('tag_id', $field) && $field['tag_id'] !== null && $field['tag_id'] !== '') {
            $rawCandidates = [$field['tag_id']];
        }

        $ordered = [];
        $seen = [];
        foreach ($rawCandidates as $candidate) {
            if (! is_numeric($candidate)) {
                continue;
            }
            $id = (int) $candidate;
            if ($id < 1 || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $ordered[] = $id;
        }

        return $ordered;
    }

    /**
     * Resolve a tag field using ordered priority fallback (first matching tag wins),
     * otherwise returning the optional default value.
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, string>  $tagCodesById
     */
    private function resolveTagSegment(array $field, array $tagCodesById, string $default): string
    {
        foreach (self::extractOrderedTagIds($field) as $tagId) {
            $key = (string) $tagId;
            if (array_key_exists($key, $tagCodesById)) {
                return $tagCodesById[$key];
            }
        }

        return $default;
    }

    /**
     * Apply multibyte-safe truncation and optional trailing-space padding to dynamic field values.
     * Strictly empty values ("") are skipped (0 characters) even in pad_right mode.
     */
    private function applyLengthConstraint(string $value, mixed $rawMaxLength, mixed $rawLengthMode): string
    {
        if ($value === '') {
            return '';
        }

        $maxLength = (is_numeric($rawMaxLength) && (int) $rawMaxLength >= 1)
            ? (int) $rawMaxLength
            : null;

        if ($maxLength === null) {
            return $value;
        }

        $lengthMode = (is_string($rawLengthMode) && in_array($rawLengthMode, self::LENGTH_MODES, true))
            ? $rawLengthMode
            : self::LENGTH_MODE_FIT;

        $len = mb_strlen($value, 'UTF-8');
        if ($len > $maxLength) {
            return mb_substr($value, 0, $maxLength, 'UTF-8');
        }

        if ($lengthMode === self::LENGTH_MODE_PAD_RIGHT && $len < $maxLength) {
            return mb_str_pad($value, $maxLength, ' ', STR_PAD_RIGHT, 'UTF-8');
        }

        return $value;
    }
}
