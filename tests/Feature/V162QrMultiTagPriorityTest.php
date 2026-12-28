<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Tag;
use App\Models\User;
use App\Services\CompanyBackupService;
use App\Services\CompanyRestoreService;
use App\Services\UserQrPayloadResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class V162QrMultiTagPriorityTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Department $foDept;
    protected User $adminUser;
    protected User $staffUser;
    protected Employee $staffEmp;
    protected Tag $t1;
    protected Tag $t2;
    protected Tag $t3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'code' => 'QR-PRIO',
            'name' => 'Priority QR Hotel',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 150,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $this->foDept = Department::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'code' => 'FO',
            'name' => 'Front Office',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
        ]);

        $this->adminUser = User::create([
            'company_id' => $this->company->id,
            'name' => 'Admin Prio',
            'username' => 'admin.prio',
            'email' => 'admin.prio@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_hr',
            'is_active' => true,
        ]);

        $this->staffUser = User::create([
            'company_id' => $this->company->id,
            'name' => 'Budi Prio',
            'username' => 'budi.prio',
            'email' => 'budi.prio@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);

        $this->staffEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->staffUser->id,
            'department_id' => $this->foDept->id,
            'position' => 'GSA',
            'join_date' => '2025-01-01',
            'status' => 'active',
        ]);

        $this->t1 = Tag::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'code' => 'ALPHA',
            'name' => 'Alpha Tag',
            'badge_color' => '#2563EB',
        ]);
        $this->t2 = Tag::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'code' => 'BETA',
            'name' => 'Beta Tag',
            'badge_color' => '#059669',
        ]);
        $this->t3 = Tag::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'code' => 'GAMMA',
            'name' => 'Gamma Tag',
            'badge_color' => '#D97706',
        ]);
    }

    public function test_three_tag_priority_fallback_chain_and_default_length_rules(): void
    {
        $resolver = app(UserQrPayloadResolver::class);

        $this->company->update([
            'qr_enabled' => true,
            'qr_template_fields' => [
                [
                    'type' => 'tag',
                    'tag_ids' => [$this->t1->id, $this->t2->id, $this->t3->id],
                    'default_value' => 'REG',
                ],
            ],
        ]);

        // Has T1 & T2 -> first match T1 wins (not T2, not concatenated)
        $this->staffEmp->tags()->sync([$this->t1->id, $this->t2->id]);
        $this->assertSame('ALPHA', $resolver->resolveForUser($this->staffUser->fresh(), $this->company->fresh())['resolved_payload']);

        // Has T2 & T3 (no T1) -> T2 wins
        $this->staffEmp->tags()->sync([$this->t2->id, $this->t3->id]);
        $this->assertSame('BETA', $resolver->resolveForUser($this->staffUser->fresh(), $this->company->fresh())['resolved_payload']);

        // Has only T3 -> T3 wins
        $this->staffEmp->tags()->sync([$this->t3->id]);
        $this->assertSame('GAMMA', $resolver->resolveForUser($this->staffUser->fresh(), $this->company->fresh())['resolved_payload']);

        // Has none -> fallback default_value 'REG'
        $this->staffEmp->tags()->sync([]);
        $this->assertSame('REG', $resolver->resolveForUser($this->staffUser->fresh(), $this->company->fresh())['resolved_payload']);

        // Empty default with pad_right -> skipped (0 chars)
        $this->company->update([
            'qr_template_fields' => [
                ['type' => 'static_string', 'value' => '['],
                [
                    'type' => 'tag',
                    'tag_ids' => [$this->t1->id, $this->t2->id, $this->t3->id],
                    'default_value' => '',
                    'max_length' => 4,
                    'length_mode' => 'pad_right',
                ],
                ['type' => 'static_string', 'value' => ']'],
            ],
        ]);
        $this->assertSame('[]', $resolver->resolveForUser($this->staffUser->fresh(), $this->company->fresh())['resolved_payload']);

        // Single-space default with pad_right & max_length=4 -> exactly 4 spaces
        $this->company->update([
            'qr_template_fields' => [
                ['type' => 'static_string', 'value' => '['],
                [
                    'type' => 'tag',
                    'tag_ids' => [$this->t1->id, $this->t2->id, $this->t3->id],
                    'default_value' => ' ',
                    'max_length' => 4,
                    'length_mode' => 'pad_right',
                ],
                ['type' => 'static_string', 'value' => ']'],
            ],
        ]);
        $this->assertSame('[    ]', $resolver->resolveForUser($this->staffUser->fresh(), $this->company->fresh())['resolved_payload']);
    }

    public function test_two_separate_tag_fields_emit_both_codes_simultaneously(): void
    {
        $hodTag = Tag::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'HOD')->firstOrFail();
        $modTag = Tag::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'MOD_ELIGIBLE')->firstOrFail();
        $casTag = Tag::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'CAS')->firstOrFail();
        $dwTag = Tag::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'DW')->firstOrFail();

        $this->staffEmp->tags()->sync([$hodTag->id, $dwTag->id]);

        $this->company->update([
            'qr_enabled' => true,
            'qr_template_fields' => [
                ['type' => 'tag', 'tag_ids' => [$hodTag->id, $modTag->id], 'default_value' => ''],
                ['type' => 'static_string', 'value' => '-'],
                ['type' => 'tag', 'tag_ids' => [$casTag->id, $dwTag->id], 'default_value' => ''],
            ],
        ]);

        $result = app(UserQrPayloadResolver::class)->resolveForUser($this->staffUser->fresh(), $this->company->fresh());
        $this->assertTrue($result['is_configured']);
        $this->assertSame('HOD-DW', $result['resolved_payload']);
    }

    public function test_validation_deduplication_tenant_isolation_and_length_controls(): void
    {
        $otherCompany = Company::create([
            'code' => 'OTHER-QR',
            'name' => 'Other Hotel',
            'latitude' => -6.2,
            'longitude' => 106.8,
            'is_active' => true,
        ]);
        $foreignTag = Tag::withoutGlobalScopes()->create([
            'company_id' => $otherCompany->id,
            'code' => 'FOREIGN',
            'name' => 'Foreign Tag',
            'badge_color' => '#EF4444',
        ]);

        // Empty tag_ids -> 422
        $this->actingAs($this->adminUser)
            ->putJson(route('settings.company.qr.update'), [
                'qr_enabled' => true,
                'qr_allow_user_custom' => false,
                'qr_template_fields' => [
                    ['type' => 'tag', 'tag_ids' => [], 'default_value' => ''],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['qr_template_fields.0.tag_ids']);

        // Foreign tenant tag inside tag_ids -> 422
        $this->actingAs($this->adminUser)
            ->putJson(route('settings.company.qr.update'), [
                'qr_enabled' => true,
                'qr_allow_user_custom' => false,
                'qr_template_fields' => [
                    ['type' => 'tag', 'tag_ids' => [$this->t1->id, $foreignTag->id], 'default_value' => ''],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['qr_template_fields.0.tag_ids']);

        // Deduplication preserves first-selected order & stores canonical tag_ids + length settings
        $this->actingAs($this->adminUser)
            ->putJson(route('settings.company.qr.update'), [
                'qr_enabled' => true,
                'qr_allow_user_custom' => false,
                'qr_template_fields' => [
                    [
                        'type' => 'tag',
                        'tag_ids' => [$this->t2->id, $this->t1->id, $this->t2->id],
                        'default_value' => 'NONE',
                        'max_length' => 6,
                        'length_mode' => 'pad_right',
                    ],
                ],
            ])
            ->assertOk();

        $savedField = $this->company->fresh()->qr_template_fields[0];
        $this->assertSame([$this->t2->id, $this->t1->id], $savedField['tag_ids']);
        $this->assertArrayNotHasKey('tag_id', $savedField);
        $this->assertSame(6, $savedField['max_length']);
        $this->assertSame('pad_right', $savedField['length_mode']);

        $this->staffEmp->tags()->sync([$this->t2->id]);
        $this->assertSame(
            'BETA  ',
            app(UserQrPayloadResolver::class)->resolveForUser($this->staffUser->fresh(), $this->company->fresh())['resolved_payload']
        );
    }

    public function test_destroy_tag_performs_partial_removal_and_total_cleanup_safely(): void
    {
        $this->company->update([
            'qr_enabled' => true,
            'qr_template_fields' => [
                ['type' => 'tag', 'tag_ids' => [$this->t1->id, $this->t2->id, $this->t3->id], 'default_value' => 'NONE'],
            ],
        ]);

        // Delete middle tag T2 -> field stays intact with [T1, T3] in exact order
        $this->actingAs($this->adminUser)
            ->deleteJson(route('settings.tags.destroy', $this->t2))
            ->assertOk();

        $fieldsAfterT2 = $this->company->fresh()->qr_template_fields;
        $this->assertCount(1, $fieldsAfterT2);
        $this->assertSame([$this->t1->id, $this->t3->id], $fieldsAfterT2[0]['tag_ids']);

        // Re-saving QR settings succeeds with 200
        $this->actingAs($this->adminUser)
            ->putJson(route('settings.company.qr.update'), [
                'qr_enabled' => true,
                'qr_allow_user_custom' => false,
                'qr_template_fields' => $fieldsAfterT2,
            ])
            ->assertOk();

        // Delete remaining T1 and T3 -> entire field is removed cleanly and Dashboard reports not configured
        $this->actingAs($this->adminUser)
            ->deleteJson(route('settings.tags.destroy', $this->t1))
            ->assertOk();
        $this->assertSame([$this->t3->id], $this->company->fresh()->qr_template_fields[0]['tag_ids']);

        $this->actingAs($this->adminUser)
            ->deleteJson(route('settings.tags.destroy', $this->t3))
            ->assertOk();
        $this->assertSame([], $this->company->fresh()->qr_template_fields);

        $this->actingAs($this->staffUser->fresh())
            ->getJson(route('dashboard.qr.show'))
            ->assertOk()
            ->assertJsonPath('is_configured', false)
            ->assertJsonPath('resolved_payload', '');
    }

    public function test_legacy_single_tag_id_and_backup_restore_remapping_preserve_priority_order(): void
    {
        Storage::fake('local');

        $resolver = app(UserQrPayloadResolver::class);
        $this->staffEmp->tags()->sync([$this->t2->id]);

        // Legacy single tag_id stored directly in DB resolves cleanly
        $this->company->update([
            'qr_enabled' => true,
            'qr_template_fields' => [
                ['type' => 'tag', 'tag_id' => $this->t2->id, 'default_value' => 'NONE'],
            ],
        ]);
        $this->assertSame('BETA', $resolver->resolveForUser($this->staffUser->fresh(), $this->company->fresh())['resolved_payload']);

        // Backup & restore ordered multi-tag array [T3, T1, T2] + legacy single tag_id field
        $oldT1 = $this->t1->id;
        $oldT2 = $this->t2->id;
        $oldT3 = $this->t3->id;

        $this->company->update([
            'qr_template_fields' => [
                ['type' => 'tag', 'tag_ids' => [$oldT3, $oldT1, $oldT2], 'default_value' => 'NONE', 'max_length' => 6, 'length_mode' => 'fit'],
                ['type' => 'static_string', 'value' => '-'],
                ['type' => 'tag', 'tag_id' => $oldT2, 'default_value' => ''],
            ],
        ]);

        $backupService = app(CompanyBackupService::class);
        $backup = $backupService->createBackup($this->company->fresh());
        $archivePath = $backupService->resolveBackupFilePath($this->company->fresh(), $backup['filename']);
        $this->assertNotNull($archivePath);

        app(CompanyRestoreService::class)->restore($archivePath, $this->adminUser, $this->company->fresh());

        $restoredCompany = Company::findOrFail($this->company->id);
        $newT1 = Tag::withoutGlobalScopes()->where('company_id', $restoredCompany->id)->where('code', 'ALPHA')->firstOrFail();
        $newT2 = Tag::withoutGlobalScopes()->where('company_id', $restoredCompany->id)->where('code', 'BETA')->firstOrFail();
        $newT3 = Tag::withoutGlobalScopes()->where('company_id', $restoredCompany->id)->where('code', 'GAMMA')->firstOrFail();

        $this->assertNotSame($oldT1, $newT1->id);
        $this->assertSame([$newT3->id, $newT1->id, $newT2->id], $restoredCompany->qr_template_fields[0]['tag_ids']);
        $this->assertArrayNotHasKey('tag_id', $restoredCompany->qr_template_fields[0]);
        $this->assertSame([$newT2->id], $restoredCompany->qr_template_fields[2]['tag_ids']);
        $this->assertArrayNotHasKey('tag_id', $restoredCompany->qr_template_fields[2]);

        // Verify Company Settings UI renders multi-tag priority controls cleanly
        $settingsHtml = $this->actingAs($this->adminUser->fresh())
            ->get(route('settings.company'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('availableTagsForField(field)', $settingsHtml);
        $this->assertStringContainsString('addTagToField(field,', $settingsHtml);
        $this->assertStringContainsString(__('company.qr_field_tag_priority_hint'), $settingsHtml);
        $qrStart = strpos($settingsHtml, 'id="company-qr-settings"');
        $this->assertNotFalse($qrStart);
        $qrEnd = strpos($settingsHtml, 'id="company-backup-console"', $qrStart);
        $qrSectionHtml = $qrEnd !== false
            ? substr($settingsHtml, $qrStart, $qrEnd - $qrStart)
            : substr($settingsHtml, $qrStart);
        $this->assertStringNotContainsString('bg-white', $qrSectionHtml);
    }
}
