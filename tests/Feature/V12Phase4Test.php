<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Services\BrandingMediaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class V12Phase4Test extends TestCase
{
    use RefreshDatabase;

    protected function createFixture(): array
    {
        $company = Company::create([
            'code' => 'OAT-P4',
            'name' => 'Oatcake Phase 4 Hotel',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 150,
            'geofence_radius_meters' => 150,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $department = Department::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'FO',
            'name' => 'Front Office',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
            'is_executive_oversight' => false,
        ]);

        $adminUser = User::create([
            'company_id' => $company->id,
            'name' => 'Admin Phase 4',
            'username' => 'admin_p4',
            'email' => 'admin.p4@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_hr',
            'is_active' => true,
        ]);

        $staffUser = User::create([
            'company_id' => $company->id,
            'name' => 'Staff Phase 4',
            'username' => 'staff_p4',
            'email' => 'staff.p4@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);

        $staffEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $staffUser->id,
            'department_id' => $department->id,
            'position' => 'Guest Service Agent',
            'join_date' => '2025-01-10',
            'status' => 'active',
        ]);

        return compact('company', 'department', 'adminUser', 'staffUser', 'staffEmp');
    }

    protected function makeBase64Image(int $width, int $height, string $format = 'jpeg'): string
    {
        $img = imagecreatetruecolor($width, $height);
        $bg = imagecolorallocate($img, 0, 79, 159);
        imagefill($img, 0, 0, $bg);

        ob_start();
        if ($format === 'png') {
            imagepng($img);
            $mime = 'image/png';
        } else {
            imagejpeg($img, null, 92);
            $mime = 'image/jpeg';
        }
        $binary = (string) ob_get_clean();
        imagedestroy($img);

        return "data:{$mime};base64,".base64_encode($binary);
    }

    public function test_module_1_dashboard_uses_permission_unlock_device_enumeration_exact_device_id_and_error_logs(): void
    {
        $fixture = $this->createFixture();

        $html = $this->actingAs($fixture['staffUser'])
            ->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('video: { facingMode: "user" }, audio: false', $html);
        $this->assertStringContainsString('video: true, audio: false', $html);
        $this->assertStringNotContainsString('enumerateDevices', $html);
        $this->assertStringNotContainsString('deviceId', $html);
        $this->assertStringContainsString('console.warn', $html);
        $this->assertStringContainsString('console.error', $html);
        $this->assertStringContainsString('capture="user"', $html);
    }

    public function test_module_2_profile_and_company_settings_render_cropper_modal_with_semantic_tokens(): void
    {
        app()->setLocale('id');
        $fixture = $this->createFixture();

        $profileHtml = $this->actingAs($fixture['staffUser'])
            ->get(route('profile.edit'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('id="profile-update-form"', $profileHtml);
        $this->assertStringContainsString('id="avatar-cropped-base64"', $profileHtml);
        $this->assertStringContainsString('name="avatar_cropped"', $profileHtml);
        $this->assertStringContainsString('id="avatar-cropper-modal"', $profileHtml);
        $this->assertStringContainsString('imageCropperModal(', $profileHtml);
        $this->assertStringContainsString('Potong &amp; Simpan', $profileHtml);
        $this->assertStringContainsString('confirmCrop()', $profileHtml);
        $this->assertStringContainsString('\u0022aspectRatio\u0022:\u00221\u0022', $profileHtml);
        $this->assertStringNotContainsString('bg-white', $profileHtml);
        $this->assertStringNotContainsString('text-gray-900', $profileHtml);

        $settingsHtml = $this->actingAs($fixture['adminUser'])
            ->get(route('settings.company'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('id="company-settings-form"', $settingsHtml);
        $this->assertStringContainsString('id="logo-cropped-base64"', $settingsHtml);
        $this->assertStringContainsString('name="logo_cropped"', $settingsHtml);
        $this->assertStringContainsString('id="logo-cropper-modal"', $settingsHtml);
        $this->assertStringContainsString('Potong &amp; Simpan', $settingsHtml);
        $this->assertStringContainsString('setAspectRatio(\'16:9\')', $settingsHtml);
        $this->assertStringContainsString('bg-surface-raised text-ink', $settingsHtml);
        $this->assertStringNotContainsString('text-zinc-900', $settingsHtml);

        preg_match('/<dialog[^>]*id="logo-cropper-modal".*?<\/dialog>/s', $settingsHtml, $modalMatch);
        $this->assertNotEmpty($modalMatch[0] ?? '');
        $this->assertStringNotContainsString('bg-white', $modalMatch[0]);
    }

    public function test_module_2_branding_media_service_and_endpoints_decode_base64_and_compress_to_webp(): void
    {
        Storage::fake('public');
        $fixture = $this->createFixture();

        // 1. Profile avatar via cropped Base64 JPEG (800x600 -> cropped 1:1 WebP 512x512)
        $avatarBase64 = $this->makeBase64Image(800, 600, 'jpeg');

        $this->actingAs($fixture['staffUser'])
            ->patch(route('profile.update'), [
                'name' => $fixture['staffUser']->name,
                'email' => $fixture['staffUser']->email,
                'avatar_cropped' => $avatarBase64,
            ])
            ->assertRedirect(route('profile.edit'));

        $fixture['staffUser']->refresh();
        $this->assertNotNull($fixture['staffUser']->avatar_path);
        $this->assertStringEndsWith('.webp', $fixture['staffUser']->avatar_path);
        Storage::disk('public')->assertExists($fixture['staffUser']->avatar_path);

        $storedAvatar = Storage::disk('public')->get($fixture['staffUser']->avatar_path);
        $avatarInfo = getimagesizefromstring($storedAvatar);
        $this->assertSame('image/webp', $avatarInfo['mime'] ?? null);
        $this->assertSame(512, $avatarInfo[0] ?? null);
        $this->assertSame(512, $avatarInfo[1] ?? null);

        // 2. Company logo via cropped Base64 PNG (1000x400 -> scaled down WebP <= 512px)
        $logoBase64 = $this->makeBase64Image(1000, 400, 'png');

        $this->actingAs($fixture['adminUser'])
            ->put(route('settings.company.update'), [
                'name' => $fixture['company']->name,
                'code' => $fixture['company']->code,
                'address' => $fixture['company']->address,
                'latitude' => $fixture['company']->latitude,
                'longitude' => $fixture['company']->longitude,
                'geofence_radius' => $fixture['company']->geofence_radius,
                'timezone' => $fixture['company']->timezone,
                'logo_cropped' => $logoBase64,
            ])
            ->assertRedirect(route('settings.company'));

        $fixture['company']->refresh();
        $this->assertNotNull($fixture['company']->logo_path);
        $this->assertStringEndsWith('.webp', $fixture['company']->logo_path);
        Storage::disk('public')->assertExists($fixture['company']->logo_path);

        $storedLogo = Storage::disk('public')->get($fixture['company']->logo_path);
        $logoInfo = getimagesizefromstring($storedLogo);
        $this->assertSame('image/webp', $logoInfo['mime'] ?? null);
        $this->assertLessThanOrEqual(512, $logoInfo[0] ?? 999);
        $this->assertLessThanOrEqual(512, $logoInfo[1] ?? 999);

        // 3. Direct BrandingMediaService guard rejects non-image / malformed Base64 cleanly
        $service = app(BrandingMediaService::class);
        $this->expectException(ValidationException::class);
        $service->storeUserAvatar('data:text/plain;base64,'.base64_encode('not-an-image'), $fixture['staffUser']);
    }
}
