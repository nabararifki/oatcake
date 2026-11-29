<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use Tests\TestCase;

class V12Phase6Test extends TestCase
{
    use RefreshDatabase;

    protected function createCompany(): Company
    {
        return Company::create([
            'code' => 'OAT-P6',
            'name' => 'Oatcake Phase 6 Hotel',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 150,
            'geofence_radius_meters' => 150,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);
    }

    protected function mockGoogleUser(string $id, string $email, string $avatarUrl): void
    {
        $abstractUser = Mockery::mock('Laravel\Socialite\Two\User');
        $abstractUser->shouldReceive('getId')->andReturn($id);
        $abstractUser->shouldReceive('getEmail')->andReturn($email);
        $abstractUser->shouldReceive('getName')->andReturn('Google User');
        $abstractUser->shouldReceive('getAvatar')->andReturn($avatarUrl);

        $provider = Mockery::mock('Laravel\Socialite\Contracts\Provider');
        $provider->shouldReceive('user')->andReturn($abstractUser);

        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }

    public function test_module_1_cropper_uses_strict_block_container_and_forced_dom_reflow(): void
    {
        $blade = file_get_contents(resource_path('views/components/ui/image-cropper-modal.blade.php'));
        $js = file_get_contents(resource_path('js/image-cropper.js'));

        $this->assertNotFalse($blade);
        $this->assertNotFalse($js);

        // Strict block container with fixed responsive viewport cap and zero flex/grid around <img>
        preg_match('/<div\s+class="([^"]*)"[^>]*>\s*<img\s+x-ref="cropperImage"/s', $blade, $wrapperMatch);
        $wrapperClasses = $wrapperMatch[1] ?? '';
        $this->assertStringContainsString('block w-full h-[60vh] max-h-[500px] overflow-hidden', $wrapperClasses);
        $this->assertStringNotContainsString('flex', $wrapperClasses);
        $this->assertStringNotContainsString('grid', $wrapperClasses);
        $this->assertStringContainsString('style="display: block; max-width: 100%;"', $blade);

        // Forced reflow + resize dispatch + timer cleanup in image-cropper.js
        $this->assertStringContainsString('void imgEl.offsetHeight;', $js);
        $this->assertStringContainsString('void imgEl.parentElement.offsetHeight;', $js);
        $this->assertStringContainsString('ready:', $js);
        $this->assertStringContainsString("window.dispatchEvent(new Event('resize'))", $js);
        $this->assertStringContainsString('clearTimeout(this._resizeTimer)', $js);
    }

    public function test_module_2_google_sso_preserves_custom_avatar_path(): void
    {
        $company = $this->createCompany();

        $userWithCustomAvatar = User::create([
            'company_id' => $company->id,
            'name' => 'Custom Avatar Staff',
            'username' => 'custom_p6',
            'email' => 'custom.p6@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'avatar_path' => 'branding/avatars/10/custom.webp',
            'avatar_url' => null,
            'is_active' => true,
        ]);

        $this->mockGoogleUser('google-id-custom', 'custom.p6@oatcake.test', 'https://lh3.googleusercontent.com/default-google-avatar.jpg');

        $this->get(route('auth.google.callback'))
            ->assertRedirect(route('dashboard', absolute: false));

        $userWithCustomAvatar->refresh();
        $this->assertSame('google-id-custom', $userWithCustomAvatar->google_id);
        $this->assertSame('branding/avatars/10/custom.webp', $userWithCustomAvatar->avatar_path);
        $this->assertNull($userWithCustomAvatar->avatar_url);
        $this->assertStringEndsWith('/storage/branding/avatars/10/custom.webp', (string) $userWithCustomAvatar->avatar_src);
    }

    public function test_module_2_google_sso_preserves_existing_avatar_url(): void
    {
        $company = $this->createCompany();

        $userWithExistingUrl = User::create([
            'company_id' => $company->id,
            'name' => 'Existing URL Staff',
            'username' => 'url_p6',
            'email' => 'url.p6@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'avatar_path' => null,
            'avatar_url' => 'https://example.com/saved-avatar.jpg',
            'is_active' => true,
        ]);

        $this->mockGoogleUser('google-id-existing-url', 'url.p6@oatcake.test', 'https://lh3.googleusercontent.com/new-override.jpg');

        $this->get(route('auth.google.callback'))
            ->assertRedirect(route('dashboard', absolute: false));

        $userWithExistingUrl->refresh();
        $this->assertSame('google-id-existing-url', $userWithExistingUrl->google_id);
        $this->assertSame('https://example.com/saved-avatar.jpg', $userWithExistingUrl->avatar_url);
    }

    public function test_module_2_google_sso_populates_avatar_when_blank(): void
    {
        $company = $this->createCompany();

        $userWithoutAvatar = User::create([
            'company_id' => $company->id,
            'name' => 'Blank Avatar Staff',
            'username' => 'blank_p6',
            'email' => 'blank.p6@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'avatar_path' => null,
            'avatar_url' => null,
            'is_active' => true,
        ]);

        $this->mockGoogleUser('google-id-blank', 'blank.p6@oatcake.test', 'https://lh3.googleusercontent.com/fresh-google.jpg');

        $this->get(route('auth.google.callback'))
            ->assertRedirect(route('dashboard', absolute: false));

        $userWithoutAvatar->refresh();
        $this->assertSame('google-id-blank', $userWithoutAvatar->google_id);
        $this->assertSame('https://lh3.googleusercontent.com/fresh-google.jpg', $userWithoutAvatar->avatar_url);
        $this->assertSame('https://lh3.googleusercontent.com/fresh-google.jpg', $userWithoutAvatar->avatar_src);
    }
}
