<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class V12Phase5Test extends TestCase
{
    use RefreshDatabase;

    protected function createFixture(?string $avatarPath = null): array
    {
        $company = Company::create([
            'code' => 'OAT-P5',
            'name' => 'Oatcake Phase 5 Resort',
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
            'name' => 'Admin Phase 5',
            'username' => 'admin_p5',
            'email' => 'admin.p5@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_hr',
            'avatar_path' => $avatarPath,
            'is_active' => true,
        ]);

        $staffUser = User::create([
            'company_id' => $company->id,
            'name' => 'Budi Santoso',
            'username' => 'budi_p5',
            'email' => 'budi.p5@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'avatar_path' => $avatarPath,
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

    public function test_module_1_dashboard_webrtc_camera_is_simplified_without_device_enumeration(): void
    {
        $fixture = $this->createFixture();

        $html = $this->actingAs($fixture['staffUser'])
            ->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('navigator.mediaDevices.getUserMedia({ video: { facingMode: "user" }, audio: false })', $html);
        $this->assertStringContainsString('return navigator.mediaDevices.getUserMedia({ video: true, audio: false });', $html);
        $this->assertStringContainsString('Kamera depan gagal, mencoba kamera default...', $html);
        $this->assertStringContainsString('Kamera gagal total, fallback ke file picker.', $html);
        $this->assertStringContainsString('capture="user"', $html);
        $this->assertStringNotContainsString('enumerateDevices', $html);
        $this->assertStringNotContainsString('deviceId', $html);
    }

    public function test_module_2_cropper_defers_init_until_visible_resets_inputs_and_caps_canvas_512(): void
    {
        $js = file_get_contents(resource_path('js/image-cropper.js'));
        $blade = file_get_contents(resource_path('views/components/ui/image-cropper-modal.blade.php'));

        $this->assertNotFalse($js);
        $this->assertNotFalse($blade);

        // DOM Lifecycle sync ($nextTick + 150ms + display check) & state reset
        $this->assertStringContainsString('$nextTick', $js);
        $this->assertStringContainsString('setTimeout(', $js);
        $this->assertStringContainsString('150', $js);
        $this->assertStringContainsString('offsetParent', $js);
        $this->assertStringContainsString('getComputedStyle(imgEl).display', $js);
        $this->assertStringContainsString('resetFileInputs()', $js);
        $this->assertStringContainsString('this.cropper.destroy()', $js);

        // Mobile memory cap (512x512)
        $this->assertStringContainsString('width: 512', $js);
        $this->assertStringContainsString('height: 512', $js);
        $this->assertStringContainsString('maxWidth: 512', $js);
        $this->assertStringContainsString('maxHeight: 512', $js);

        // Native <dialog> without display:none Alpine wrapper or scale transform around Cropper image
        $this->assertStringNotContainsString('x-show="open"', $blade);
        $this->assertStringNotContainsString('sm:scale-95', $blade);
    }

    public function test_module_3_profile_and_company_settings_support_camera_inputs_into_cropper(): void
    {
        app()->setLocale('id');
        $fixture = $this->createFixture();

        $profileHtml = $this->actingAs($fixture['staffUser'])
            ->get(route('profile.edit'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('id="avatar"', $profileHtml);
        $this->assertStringContainsString('accept="image/*"', $profileHtml);
        $this->assertStringContainsString('id="avatar-camera"', $profileHtml);
        $this->assertStringContainsString('capture="user"', $profileHtml);
        $this->assertStringContainsString('Ambil Foto', $profileHtml);
        $this->assertStringContainsString('\u0022cameraInputId\u0022:\u0022avatar-camera\u0022', $profileHtml);
        $this->assertStringContainsString('\u0022aspectRatio\u0022:\u00221\u0022', $profileHtml);

        $settingsHtml = $this->actingAs($fixture['adminUser'])
            ->get(route('settings.company'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('id="company-logo"', $settingsHtml);
        $this->assertStringContainsString('id="company-logo-camera"', $settingsHtml);
        $this->assertStringContainsString('capture="environment"', $settingsHtml);
        $this->assertStringContainsString('Ambil Foto', $settingsHtml);
        $this->assertStringContainsString('\u0022cameraInputId\u0022:\u0022company-logo-camera\u0022', $settingsHtml);
    }

    public function test_module_4_topbar_navigation_renders_user_avatar_or_circular_initial_fallback(): void
    {
        Storage::fake('public');

        // 1. staffUser WITH avatar_path renders rounded circular image in top-right dropdown trigger
        $avatarPath = 'branding/avatars/test/avatar.webp';
        Storage::disk('public')->put($avatarPath, 'fake-webp-content');
        $fixture = $this->createFixture($avatarPath);

        $htmlWithAvatar = $this->actingAs($fixture['staffUser'])
            ->get(route('profile.edit'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('branding/avatars/test/avatar.webp', $htmlWithAvatar);
        $this->assertStringContainsString('h-7 w-7 sm:h-8 sm:w-8 rounded-full object-cover', $htmlWithAvatar);

        // 2. User WITHOUT avatar_path renders circular initial fallback visible on both mobile and desktop
        $noAvatarUser = User::create([
            'company_id' => $fixture['company']->id,
            'name' => 'No Avatar User',
            'username' => 'noavatar_p5',
            'email' => 'noavatar.p5@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'avatar_path' => null,
            'is_active' => true,
        ]);

        $htmlWithoutAvatar = $this->actingAs($noAvatarUser)
            ->get(route('profile.edit'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('h-7 w-7 sm:h-8 sm:w-8 rounded-full flex items-center justify-center', $htmlWithoutAvatar);
        $this->assertStringNotContainsString('branding/avatars/test/avatar.webp', $htmlWithoutAvatar);
    }
}
