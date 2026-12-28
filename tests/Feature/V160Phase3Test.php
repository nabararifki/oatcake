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

class V160Phase3Test extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Department $foDept;
    protected Tag $tagA;
    protected Tag $tagB;
    protected User $adminUser;
    protected User $managerUser;
    protected User $staffUser;
    protected Employee $staffEmp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'code' => 'QR-HTL',
            'name' => 'QR Test Hotel',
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

        $this->tagA = Tag::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'code' => 'VIP_HOST',
            'name' => 'VIP Host',
            'badge_color' => '#3B82F6',
        ]);

        $this->tagB = Tag::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'code' => 'FIRST_AIDER',
            'name' => 'First Aider',
            'badge_color' => '#10B981',
        ]);

        $this->adminUser = User::create([
            'company_id' => $this->company->id,
            'name' => 'Admin QR',
            'username' => 'admin.qr',
            'email' => 'admin.qr@oatcake.test',
            'password' => Hash::make('password123'),
            'role' => 'admin_hr',
            'is_active' => true,
        ]);

        $this->managerUser = User::create([
            'company_id' => $this->company->id,
            'name' => 'Manager QR',
            'username' => 'mgr.qr',
            'email' => 'mgr.qr@oatcake.test',
            'password' => Hash::make('password123'),
            'role' => 'manager',
            'is_active' => true,
        ]);

        $this->staffUser = User::create([
            'company_id' => $this->company->id,
            'name' => 'Sari Putri',
            'username' => 'sari.putri',
            'email' => 'sari.putri@oatcake.test',
            'password' => Hash::make('password123'),
            'role' => 'user',
            'is_active' => true,
        ]);

        $this->staffEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->staffUser->id,
            'department_id' => $this->foDept->id,
            'position' => 'Guest Service Agent',
            'phone' => '081234567890',
            'join_date' => '2024-03-07',
            'status' => 'active',
        ]);

        $this->staffEmp->tags()->sync([$this->tagA->id, $this->tagB->id]);
    }

    public function test_migration_defaults_disable_qr_and_hide_dashboard_button_and_block_endpoints(): void
    {
        $freshCompany = $this->company->fresh();
        $this->assertFalse($freshCompany->qr_enabled);
        $this->assertFalse($freshCompany->qr_allow_user_custom);

        foreach ([$this->staffUser, $this->managerUser, $this->adminUser] as $actor) {
            $html = $this->actingAs($actor)
                ->get(route('dashboard'))
                ->assertOk()
                ->getContent();

            $this->assertStringNotContainsString('id="btn-open-dashboard-qr"', $html);
            $this->assertStringNotContainsString('dashboard-qr-modal', $html);
            $this->assertStringNotContainsString(__('common.onboard_new_staff'), $html);

            $this->actingAs($actor)
                ->getJson(route('dashboard.qr.show'))
                ->assertForbidden();

            $this->actingAs($actor)
                ->putJson(route('dashboard.qr.custom.update'), ['custom_qr_value' => 'CUSTOM-123'])
                ->assertForbidden();
        }
    }

    public function test_company_settings_qr_rbac_validation_and_static_space_preservation(): void
    {
        // RBAC: user & manager forbidden
        foreach ([$this->staffUser, $this->managerUser] as $forbiddenActor) {
            $this->actingAs($forbiddenActor)
                ->putJson(route('settings.company.qr.update'), [
                    'qr_enabled' => true,
                    'qr_template_fields' => [['type' => 'name']],
                ])
                ->assertForbidden();
        }

        // Validation: qr_enabled=true with empty fields -> 422
        $this->actingAs($this->adminUser)
            ->putJson(route('settings.company.qr.update'), [
                'qr_enabled' => true,
                'qr_allow_user_custom' => false,
                'qr_template_fields' => [],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['qr_template_fields']);

        // Validation: cross-tenant tag_id -> 422
        $otherCompany = Company::create([
            'code' => 'OTHER-QR',
            'name' => 'Other QR Hotel',
            'latitude' => -7.8,
            'longitude' => 110.3,
            'geofence_radius' => 150,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);
        $foreignTag = Tag::withoutGlobalScopes()->create([
            'company_id' => $otherCompany->id,
            'code' => 'FOREIGN_TAG',
            'name' => 'Foreign Tag',
            'badge_color' => '#EF4444',
        ]);

        $this->actingAs($this->adminUser)
            ->putJson(route('settings.company.qr.update'), [
                'qr_enabled' => true,
                'qr_allow_user_custom' => false,
                'qr_template_fields' => [
                    ['type' => 'tag', 'tag_id' => $foreignTag->id, 'default_value' => 'NONE'],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['qr_template_fields.0.tag_id']);

        // Valid save preserving intentional spaces inside static_string (" " and " - ")
        $this->actingAs($this->adminUser)
            ->putJson(route('settings.company.qr.update'), [
                'qr_enabled' => true,
                'qr_allow_user_custom' => true,
                'qr_template_fields' => [
                    ['type' => 'department_code', 'default_value' => ''],
                    ['type' => 'static_string', 'value' => ' - '],
                    ['type' => 'name', 'default_value' => ''],
                    ['type' => 'static_string', 'value' => ' '],
                    ['type' => 'join_date', 'default_value' => ''],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('qr_enabled', true)
            ->assertJsonPath('qr_allow_user_custom', true);

        $savedFields = $this->company->fresh()->qr_template_fields;
        $this->assertSame(' - ', $savedFields[1]['value']);
        $this->assertSame(' ', $savedFields[3]['value']);

        $resolved = app(UserQrPayloadResolver::class)->resolveForUser($this->staffUser->fresh(), $this->company->fresh());
        $this->assertSame('FO - Sari Putri 07/03/2024', $resolved['default_payload']);
    }

    public function test_resolver_handles_all_8_field_types_direct_concat_multi_tag_and_defaults(): void
    {
        $resolver = app(UserQrPayloadResolver::class);

        $fields = [
            ['type' => 'static_string', 'value' => 'ID:'],
            ['type' => 'name', 'default_value' => 'NONAME'],
            ['type' => 'static_string', 'value' => '|'],
            ['type' => 'department_code', 'default_value' => 'NODEPT'],
            ['type' => 'static_string', 'value' => '|'],
            ['type' => 'email', 'default_value' => 'no@mail'],
            ['type' => 'static_string', 'value' => '|'],
            ['type' => 'username', 'default_value' => 'nouser'],
            ['type' => 'static_string', 'value' => '|'],
            ['type' => 'phone_number', 'default_value' => 'NOPHONE'],
            ['type' => 'static_string', 'value' => '|'],
            ['type' => 'join_date', 'default_value' => 'NODATE'],
            ['type' => 'static_string', 'value' => '|'],
            ['type' => 'tag', 'tag_id' => $this->tagA->id, 'default_value' => 'NO_VIP'],
            ['type' => 'static_string', 'value' => ','],
            ['type' => 'tag', 'tag_id' => $this->tagB->id, 'default_value' => 'NO_FA'],
        ];

        $this->company->update(['qr_enabled' => true, 'qr_template_fields' => $fields]);

        $payload = $resolver->resolveDefaultPayload($this->staffUser->fresh(), $this->company->fresh());
        $this->assertSame(
            'ID:Sari Putri|FO|sari.putri@oatcake.test|sari.putri|081234567890|07/03/2024|VIP_HOST,FIRST_AIDER',
            $payload
        );

        // Employee missing phone & tags -> uses default_value or skips cleanly when blank
        $emptyUser = User::create([
            'company_id' => $this->company->id,
            'name' => 'No Phone Staff',
            'username' => 'nophone',
            'email' => 'nophone@oatcake.test',
            'password' => Hash::make('password123'),
            'role' => 'user',
            'is_active' => true,
        ]);
        Employee::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'user_id' => $emptyUser->id,
            'department_id' => $this->foDept->id,
            'position' => 'Trainee',
            'phone' => null,
            'join_date' => '2025-11-29',
            'status' => 'active',
        ]);

        $fallbackFields = [
            ['type' => 'phone_number', 'default_value' => 'N/A'],
            ['type' => 'tag', 'tag_id' => $this->tagA->id, 'default_value' => ''],
            ['type' => 'join_date', 'default_value' => ''],
        ];

        $this->assertSame(
            'N/A29/11/2025',
            $resolver->resolveDefaultPayload($emptyUser->fresh(), $this->company->fresh(), $fallbackFields)
        );
    }

    public function test_unconfigured_empty_payload_reports_not_configured(): void
    {
        $untaggedUser = User::create([
            'company_id' => $this->company->id,
            'name' => 'Untagged Staff',
            'username' => 'untagged',
            'email' => 'untagged@oatcake.test',
            'password' => Hash::make('password123'),
            'role' => 'user',
            'is_active' => true,
        ]);
        Employee::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'user_id' => $untaggedUser->id,
            'department_id' => $this->foDept->id,
            'position' => 'Staff',
            'join_date' => '2025-01-10',
            'status' => 'active',
        ]);

        $this->company->update([
            'qr_enabled' => true,
            'qr_allow_user_custom' => false,
            'qr_template_fields' => [
                ['type' => 'tag', 'tag_id' => $this->tagA->id, 'default_value' => ''],
            ],
        ]);

        $this->actingAs($untaggedUser)
            ->getJson(route('dashboard.qr.show'))
            ->assertOk()
            ->assertJsonPath('is_configured', false)
            ->assertJsonPath('resolved_payload', '')
            ->assertJsonPath('default_payload', '');
    }

    public function test_dashboard_renders_qr_button_and_modal_for_all_roles_without_bg_white_or_emojis(): void
    {
        $this->company->update([
            'qr_enabled' => true,
            'qr_allow_user_custom' => true,
            'qr_template_fields' => [['type' => 'name', 'default_value' => '']],
        ]);

        foreach ([$this->staffUser, $this->adminUser] as $actor) {
            $html = $this->actingAs($actor)
                ->get(route('dashboard'))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString('id="btn-open-dashboard-qr"', $html);
            $this->assertStringContainsString('dashboard-qr-modal', $html);
            $this->assertStringContainsString('dashboard-qr-payload-text', $html);
            $this->assertStringContainsString('btn-download-dashboard-qr', $html);
            $this->assertStringContainsString(__('dashboard.qr_not_configured'), $html);
            $this->assertStringNotContainsString(__('common.onboard_new_staff'), $html);
            $this->assertStringNotContainsString('bg-white', $html);
            $this->assertDoesNotMatchRegularExpression('/[\x{1F300}-\x{1FAFF}]/u', $html);
        }

        // Staff Directory create page remains accessible for Admin
        $this->actingAs($this->adminUser)->get(route('staff.create'))->assertOk();
    }

    public function test_custom_qr_lifecycle_respects_policy_toggle_and_placeholder_default(): void
    {
        $this->company->update([
            'qr_enabled' => true,
            'qr_allow_user_custom' => false,
            'qr_template_fields' => [
                ['type' => 'department_code', 'default_value' => ''],
                ['type' => 'static_string', 'value' => '-'],
                ['type' => 'username', 'default_value' => ''],
            ],
        ]);

        // Pre-existing custom_qr_value MUST be ignored when allow_user_custom=false
        $this->staffUser->forceFill(['custom_qr_value' => 'OLD-CUSTOM'])->save();

        $this->actingAs($this->staffUser)
            ->putJson(route('dashboard.qr.custom.update'), ['custom_qr_value' => 'NEW-CUSTOM'])
            ->assertForbidden();

        $this->actingAs($this->staffUser)
            ->getJson(route('dashboard.qr.show'))
            ->assertOk()
            ->assertJsonPath('is_custom', false)
            ->assertJsonPath('default_payload', 'FO-sari.putri')
            ->assertJsonPath('resolved_payload', 'FO-sari.putri');

        // Enable custom QR
        $this->company->update(['qr_allow_user_custom' => true]);

        $this->actingAs($this->staffUser->fresh())
            ->putJson(route('dashboard.qr.custom.update'), ['custom_qr_value' => 'BADGE-999'])
            ->assertOk()
            ->assertJsonPath('is_custom', true)
            ->assertJsonPath('default_payload', 'FO-sari.putri')
            ->assertJsonPath('resolved_payload', 'BADGE-999');

        // Clearing custom value resets to company default
        $this->actingAs($this->staffUser->fresh())
            ->putJson(route('dashboard.qr.custom.update'), ['custom_qr_value' => ''])
            ->assertOk()
            ->assertJsonPath('is_custom', false)
            ->assertJsonPath('custom_qr_value', null)
            ->assertJsonPath('resolved_payload', 'FO-sari.putri');
    }

    public function test_backup_and_restore_preserve_qr_settings_custom_qr_and_remap_tag_id(): void
    {
        Storage::fake('local');

        $oldTagAId = $this->tagA->id;
        $this->company->update([
            'qr_enabled' => true,
            'qr_allow_user_custom' => true,
            'qr_template_fields' => [
                ['type' => 'tag', 'tag_id' => $oldTagAId, 'default_value' => 'NONE'],
                ['type' => 'static_string', 'value' => '-'],
                ['type' => 'username', 'default_value' => ''],
            ],
        ]);
        $this->staffUser->forceFill(['custom_qr_value' => 'CUSTOM-BK-42'])->save();

        $backupService = app(CompanyBackupService::class);
        $backupResult = $backupService->createBackup($this->company->fresh());
        $archivePath = $backupService->resolveBackupFilePath($this->company->fresh(), $backupResult['filename']);
        $this->assertNotNull($archivePath);

        // In-place overwrite purges existing tags & inserts new IDs, exercising tag_id remapping
        $restoreService = app(CompanyRestoreService::class);
        $restoreService->restore($archivePath, $this->adminUser, $this->company->fresh());

        $restoredCompany = Company::findOrFail($this->company->id);
        $this->assertTrue($restoredCompany->qr_enabled);
        $this->assertTrue($restoredCompany->qr_allow_user_custom);

        $restoredTagA = Tag::withoutGlobalScopes()
            ->where('company_id', $restoredCompany->id)
            ->where('code', 'VIP_HOST')
            ->firstOrFail();

        $this->assertNotSame($oldTagAId, $restoredTagA->id);
        $this->assertSame($restoredTagA->id, (int) ($restoredCompany->qr_template_fields[0]['tag_id'] ?? 0));
        $this->assertSame('CUSTOM-BK-42', $this->staffUser->fresh()->custom_qr_value);
    }

    public function test_qr_length_controls_validation_and_static_string_normalization(): void
    {
        // pad_right without max_length -> 422
        $this->actingAs($this->adminUser)
            ->putJson(route('settings.company.qr.update'), [
                'qr_enabled' => true,
                'qr_allow_user_custom' => false,
                'qr_template_fields' => [
                    ['type' => 'department_code', 'default_value' => '', 'length_mode' => 'pad_right', 'max_length' => null],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['qr_template_fields.0.max_length']);

        // max_length < 1 or > 255 -> 422
        foreach ([0, 256] as $invalidMax) {
            $this->actingAs($this->adminUser)
                ->putJson(route('settings.company.qr.update'), [
                    'qr_enabled' => true,
                    'qr_allow_user_custom' => false,
                    'qr_template_fields' => [
                        ['type' => 'name', 'default_value' => '', 'length_mode' => 'fit', 'max_length' => $invalidMax],
                    ],
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['qr_template_fields.0.max_length']);
        }

        // static_string ignores max_length & length_mode during normalization
        $this->actingAs($this->adminUser)
            ->putJson(route('settings.company.qr.update'), [
                'qr_enabled' => true,
                'qr_allow_user_custom' => false,
                'qr_template_fields' => [
                    ['type' => 'static_string', 'value' => 'HDR-', 'max_length' => 2, 'length_mode' => 'pad_right'],
                    ['type' => 'department_code', 'default_value' => '', 'max_length' => 5, 'length_mode' => 'pad_right'],
                ],
            ])
            ->assertOk();

        $saved = $this->company->fresh()->qr_template_fields;
        $this->assertSame(['type' => 'static_string', 'value' => 'HDR-'], $saved[0]);
        $this->assertSame(5, $saved[1]['max_length']);
        $this->assertSame('pad_right', $saved[1]['length_mode']);
    }

    public function test_qr_length_modes_multibyte_empty_vs_space_default_and_backup_restore(): void
    {
        Storage::fake('local');

        $noTag = Tag::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'code' => 'UNASSIGNED',
            'name' => 'Unassigned Tag',
            'badge_color' => '#64748B',
        ]);

        // Give staff a multibyte name to verify UTF-8 safe truncation
        $this->staffUser->update(['name' => 'Sárí Pútrî']);

        // Save via HTTP endpoint to exercise TrimStrings exemption on default_value = " "
        $this->actingAs($this->adminUser)
            ->putJson(route('settings.company.qr.update'), [
                'qr_enabled' => true,
                'qr_allow_user_custom' => false,
                'qr_template_fields' => [
                    ['type' => 'static_string', 'value' => 'PREFIX'],
                    ['type' => 'name', 'default_value' => '', 'max_length' => 4, 'length_mode' => 'fit'],
                    ['type' => 'static_string', 'value' => '|'],
                    ['type' => 'department_code', 'default_value' => '', 'max_length' => 5, 'length_mode' => 'pad_right'],
                    ['type' => 'static_string', 'value' => '|'],
                    // Missing tag with empty default -> MUST be skipped (0 chars) even in pad_right
                    ['type' => 'tag', 'tag_id' => $noTag->id, 'default_value' => '', 'max_length' => 6, 'length_mode' => 'pad_right'],
                    ['type' => 'static_string', 'value' => '|'],
                    // Missing tag with single-space default -> MUST pad to exactly 6 spaces
                    ['type' => 'tag', 'tag_id' => $noTag->id, 'default_value' => ' ', 'max_length' => 6, 'length_mode' => 'pad_right'],
                    ['type' => 'static_string', 'value' => '|'],
                    ['type' => 'username', 'default_value' => '', 'max_length' => 4, 'length_mode' => 'pad_right'],
                ],
            ])
            ->assertOk();

        $savedFields = $this->company->fresh()->qr_template_fields;
        $this->assertSame(' ', $savedFields[7]['default_value'], 'Single-space default_value must not be trimmed.');

        $resolver = app(UserQrPayloadResolver::class);
        $state = $resolver->resolveForUser($this->staffUser->fresh(), $this->company->fresh());
        $this->assertTrue($state['is_configured']);
        $this->assertSame('PREFIXSárí|FO   ||      |sari', $state['resolved_payload']);

        // When every field yields whitespace only, is_configured MUST be false
        $this->company->update([
            'qr_template_fields' => [
                ['type' => 'tag', 'tag_id' => $noTag->id, 'default_value' => ' ', 'max_length' => 6, 'length_mode' => 'pad_right'],
            ],
        ]);
        $blankState = $resolver->resolveForUser($this->staffUser->fresh(), $this->company->fresh());
        $this->assertFalse($blankState['is_configured']);
        $this->assertSame('      ', $blankState['resolved_payload']);

        // Restore full fields and verify Backup & Restore preserve max_length & length_mode
        $this->company->update(['qr_template_fields' => $savedFields]);
        $backupService = app(CompanyBackupService::class);
        $backupResult = $backupService->createBackup($this->company->fresh());
        $archivePath = $backupService->resolveBackupFilePath($this->company->fresh(), $backupResult['filename']);
        $this->assertNotNull($archivePath);

        app(CompanyRestoreService::class)->restore($archivePath, $this->adminUser, $this->company->fresh());

        $restoredFields = Company::findOrFail($this->company->id)->qr_template_fields;
        $this->assertSame(4, $restoredFields[1]['max_length']);
        $this->assertSame('fit', $restoredFields[1]['length_mode']);
        $this->assertSame(5, $restoredFields[3]['max_length']);
        $this->assertSame('pad_right', $restoredFields[3]['length_mode']);
        $this->assertSame(' ', $restoredFields[7]['default_value']);
        $this->assertSame(6, $restoredFields[7]['max_length']);
        $this->assertSame('pad_right', $restoredFields[7]['length_mode']);

        // Verify UI renders length controls, whitespace-pre-wrap, and character counter
        $settingsHtml = $this->actingAs($this->adminUser->fresh())
            ->get(route('settings.company'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString("field.type !== 'static_string'", $settingsHtml);
        $this->assertStringContainsString('previewCharCount', $settingsHtml);
        $this->assertStringContainsString('whitespace-pre-wrap', $settingsHtml);

        $dashHtml = $this->actingAs($this->staffUser->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('id="dashboard-qr-payload-text"', $dashHtml);
        $this->assertStringContainsString('whitespace-pre-wrap', $dashHtml);
    }
}
