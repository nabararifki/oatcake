<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class V13Phase1Test extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{
     *     company: Company,
     *     department: Department,
     *     adminUser: User,
     *     adminEmp: Employee,
     *     staffUser: User,
     *     staffEmp: Employee
     * }
     */
    protected function createFixture(): array
    {
        $company = Company::create([
            'code' => 'PRIV-HTL',
            'name' => 'Privacy Test Hotel',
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
            'name' => 'Rina HR Admin',
            'username' => 'rina_hr_v13',
            'email' => 'rina.hr@priv-htl.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_hr',
            'is_active' => true,
        ]);

        $adminEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $adminUser->id,
            'department_id' => $department->id,
            'position' => 'HR Manager',
            'join_date' => '2024-01-01',
            'status' => 'active',
        ]);

        $staffUser = User::create([
            'company_id' => $company->id,
            'name' => 'Budi Frontdesk',
            'username' => 'budi_fd_v13',
            'email' => 'budi.fd@priv-htl.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);

        $staffEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $staffUser->id,
            'department_id' => $department->id,
            'position' => 'Receptionist',
            'join_date' => '2024-03-01',
            'status' => 'active',
        ]);

        return compact('company', 'department', 'adminUser', 'adminEmp', 'staffUser', 'staffEmp');
    }

    protected function makeTransparentPngBinary(int $width, int $height): string
    {
        $gd = imagecreatetruecolor($width, $height);
        imagesavealpha($gd, true);
        imagealphablending($gd, false);

        $transparent = imagecolorallocatealpha($gd, 0, 0, 0, 127);
        imagefilledrectangle($gd, 0, 0, $width, $height, $transparent);

        $opaqueStroke = imagecolorallocatealpha($gd, 22, 163, 74, 0);
        imagefilledrectangle($gd, (int) ($width * 0.15), (int) ($height * 0.25), (int) ($width * 0.85), (int) ($height * 0.75), $opaqueStroke);

        ob_start();
        imagepng($gd);
        $binary = (string) ob_get_clean();
        imagedestroy($gd);

        return $binary;
    }

    public function test_module_1_guest_auth_routes_never_leak_company_logo_or_theme(): void
    {
        $fixture = $this->createFixture();
        $fixture['company']->update([
            'logo_path' => 'branding/companies/1/secret-hotel-logo.webp',
            'theme_color' => '#2563eb',
        ]);

        // Unauthenticated login, login?company=CODE, and forgot-password only use default OATCAKE branding
        foreach ([route('login'), route('login', ['company' => $fixture['company']->code]), route('password.request')] as $guestUrl) {
            $html = $this->get($guestUrl)->assertOk()->getContent();
            $this->assertStringNotContainsString($fixture['company']->logo_path, $html);
            $this->assertStringNotContainsString($fixture['company']->name, $html);
            $this->assertStringNotContainsString('37 99 235', $html);
            $this->assertStringContainsString('oatcake_logo_full.jpg', $html);
            $this->assertStringContainsString('--color-brand: 22 163 74;', $html);
        }

        // Authenticated dashboard DOES render the company's custom logo
        $this->actingAs($fixture['adminUser'])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee($fixture['company']->logo_path, escape: false);
    }

    public function test_module_2_dynamic_theme_hierarchy_and_tailwind_brand_tokens(): void
    {
        $fixture = $this->createFixture();

        // 1. Default (#16a34a -> 22 163 74) when both user and company theme_color are null
        $this->actingAs($fixture['staffUser'])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('--color-brand: 22 163 74;', escape: false);

        // 2. Company theme_color via CompanySettingsController (#2563eb -> 37 99 235)
        $this->actingAs($fixture['adminUser'])
            ->put(route('settings.company.update'), [
                'name' => $fixture['company']->name,
                'code' => $fixture['company']->code,
                'latitude' => $fixture['company']->latitude,
                'longitude' => $fixture['company']->longitude,
                'geofence_radius' => $fixture['company']->geofence_radius,
                'timezone' => $fixture['company']->timezone,
                'theme_color' => '#2563EB',
            ])
            ->assertRedirect(route('settings.company'));

        $fixture['company']->refresh();
        $this->assertSame('#2563eb', $fixture['company']->theme_color);

        $this->actingAs($fixture['staffUser']->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('--color-brand: 37 99 235;', escape: false);

        // 3. User personal theme_color overrides Company (#e11d48 -> 225 29 72)
        $this->actingAs($fixture['staffUser'])
            ->patch(route('profile.update'), [
                'name' => $fixture['staffUser']->name,
                'email' => $fixture['staffUser']->email,
                'theme_color' => '#E11D48',
            ])
            ->assertRedirect(route('profile.edit'));

        $fixture['staffUser']->refresh();
        $this->assertSame('#e11d48', $fixture['staffUser']->theme_color);

        $userDashHtml = $this->actingAs($fixture['staffUser'])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('--color-brand: 225 29 72;', escape: false)
            ->assertSee('style="--color-brand: 225 29 72;', escape: false)
            ->getContent();

        $viteCssPos = strpos($userDashHtml, 'app-');
        $styleInjectPos = strpos($userDashHtml, 'html:root {');
        $this->assertNotFalse($viteCssPos);
        $this->assertNotFalse($styleInjectPos);
        $this->assertGreaterThan($viteCssPos, $styleInjectPos, 'Dynamic html:root theme <style> must load after Vite CSS.');

        // 4. Resetting user theme_color falls back to Company theme_color (#2563eb -> 37 99 235)
        $this->actingAs($fixture['staffUser'])
            ->patch(route('profile.update'), [
                'name' => $fixture['staffUser']->name,
                'email' => $fixture['staffUser']->email,
                'reset_theme_color' => '1',
            ])
            ->assertRedirect(route('profile.edit'));

        $fixture['staffUser']->refresh();
        $this->assertNull($fixture['staffUser']->theme_color);

        $this->actingAs($fixture['staffUser'])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('--color-brand: 37 99 235;', escape: false);

        // 5. Verify native color pickers & Tailwind brand integration
        $companyHtml = $this->actingAs($fixture['adminUser'])
            ->get(route('settings.company'))
            ->assertOk()
            ->getContent();
        $this->assertMatchesRegularExpression('/<input[^>]*type="color"[^>]*name="theme_color"/s', $companyHtml);
        $this->assertStringContainsString('bg-brand/15 border-2 border-brand', $companyHtml);
        $this->assertStringNotContainsString('border-2 border-emerald-500', $companyHtml);
        $this->assertStringNotContainsString('ring-emerald-500/30', $companyHtml);

        $appCss = File::get(resource_path('css/app.css'));
        $this->assertStringNotContainsString('--color-brand:', $appCss);

        $profileHtml = $this->actingAs($fixture['staffUser'])
            ->get(route('profile.edit'))
            ->assertOk()
            ->getContent();
        $this->assertMatchesRegularExpression('/<input[^>]*name="theme_color"[^>]*type="color"/s', $profileHtml);

        $tailwindConfig = File::get(base_path('tailwind.config.js'));
        $this->assertStringContainsString("brand: 'rgb(var(--color-brand) / <alpha-value>)'", $tailwindConfig);

        $sidebarBlade = File::get(resource_path('views/layouts/partials/sidebar.blade.php'));
        $this->assertStringContainsString('bg-brand', $sidebarBlade);

        $primaryButtonBlade = File::get(resource_path('views/components/primary-button.blade.php'));
        $this->assertStringContainsString('bg-brand', $primaryButtonBlade);
    }

    public function test_module_3_digital_signature_preserves_transparent_png_and_max_height_200(): void
    {
        Storage::fake('public');
        $fixture = $this->createFixture();

        // 1. Upload transparent 800x400 PNG via cropped Base64 payload
        $pngBinary = $this->makeTransparentPngBinary(800, 400);
        $base64Signature = 'data:image/png;base64,'.base64_encode($pngBinary);

        $this->actingAs($fixture['staffUser'])
            ->patch(route('profile.update'), [
                'name' => $fixture['staffUser']->name,
                'email' => $fixture['staffUser']->email,
                'signature_cropped' => $base64Signature,
            ])
            ->assertRedirect(route('profile.edit'));

        $fixture['staffUser']->refresh();
        $firstSignaturePath = $fixture['staffUser']->signature_path;

        $this->assertNotNull($firstSignaturePath);
        $this->assertStringEndsWith('.png', $firstSignaturePath);
        $this->assertStringEndsWith('/storage/'.$firstSignaturePath, (string) $fixture['staffUser']->signature_src);
        Storage::disk('public')->assertExists($firstSignaturePath);

        $storedBinary = Storage::disk('public')->get($firstSignaturePath);
        $info = getimagesizefromstring($storedBinary);
        $this->assertNotFalse($info);
        $this->assertSame('image/png', $info['mime']);
        $this->assertSame(400, $info[0]);
        $this->assertSame(200, $info[1]);

        // Verify alpha channel transparency is preserved (GD alpha 127 = transparent, 0 = opaque)
        $gd = imagecreatefromstring($storedBinary);
        $this->assertNotFalse($gd);
        $cornerAlpha = (imagecolorat($gd, 5, 5) >> 24) & 0x7F;
        $centerAlpha = (imagecolorat($gd, 200, 100) >> 24) & 0x7F;
        imagedestroy($gd);

        $this->assertSame(127, $cornerAlpha, 'Signature PNG corner must remain fully transparent.');
        $this->assertSame(0, $centerAlpha, 'Signature PNG ink stroke must remain opaque.');

        // 2. Replace signature via UploadedFile and verify old file is cleaned up
        $newSignatureFile = UploadedFile::fake()->createWithContent('sig-new.png', $this->makeTransparentPngBinary(600, 300));
        $this->actingAs($fixture['staffUser'])
            ->patch(route('profile.update'), [
                'name' => $fixture['staffUser']->name,
                'email' => $fixture['staffUser']->email,
                'signature' => $newSignatureFile,
            ])
            ->assertRedirect(route('profile.edit'));

        $fixture['staffUser']->refresh();
        $this->assertNotNull($fixture['staffUser']->signature_path);
        $this->assertNotSame($firstSignaturePath, $fixture['staffUser']->signature_path);
        Storage::disk('public')->assertMissing($firstSignaturePath);
        Storage::disk('public')->assertExists($fixture['staffUser']->signature_path);

        // 3. Verify Profile UI & Cropper JS configuration for free-ratio PNG export
        $profileHtml = $this->actingAs($fixture['staffUser'])
            ->get(route('profile.edit'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('id="signature-cropper-modal"', $profileHtml);
        $this->assertStringContainsString('id="signature-cropped-base64"', $profileHtml);
        $this->assertStringContainsString('\u0022aspectRatio\u0022:\u0022free\u0022', $profileHtml);
        $this->assertStringContainsString('\u0022forcePng\u0022:true', $profileHtml);

        $cropperJs = File::get(resource_path('js/image-cropper.js'));
        $this->assertStringContainsString("canvas.toDataURL('image/png')", $cropperJs);
        $this->assertStringContainsString('config.forcePng', $cropperJs);
    }

    public function test_module_4_leave_ledger_uses_searchable_select_instead_of_native_select(): void
    {
        $fixture = $this->createFixture();

        $leaveHtml = $this->actingAs($fixture['adminUser'])
            ->get(route('leave.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('<select id="ledger_employee_select"', $leaveHtml);
        $this->assertStringContainsString('type="hidden" id="ledger_employee_select" name="employee_id"', $leaveHtml);
        $this->assertStringContainsString('searchable-select-change', $leaveHtml);
        $this->assertStringContainsString('Budi Frontdesk', $leaveHtml);
    }
}
