<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class V170Phase2GeofenceMapTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{company: Company, adminUser: User, managerUser: User, staffUser: User}
     */
    protected function createFixture(): array
    {
        $company = Company::create([
            'code' => 'OAT-V170-P2',
            'name' => 'Oatcake Interactive Map Hotel',
            'address' => 'Jl. Wates - Purworejo KM 10, Temon',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 150,
            'geofence_radius_meters' => 150,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $adminUser = User::create([
            'company_id' => $company->id,
            'name' => 'Admin Map',
            'username' => 'admin_v170_p2',
            'email' => 'admin.map@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_hr',
            'is_active' => true,
        ]);

        $managerUser = User::create([
            'company_id' => $company->id,
            'name' => 'Manager Map',
            'username' => 'mgr_v170_p2',
            'email' => 'mgr.map@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'manager',
            'is_active' => true,
        ]);

        $staffUser = User::create([
            'company_id' => $company->id,
            'name' => 'Staff Map',
            'username' => 'staff_v170_p2',
            'email' => 'staff.map@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);

        return compact('company', 'adminUser', 'managerUser', 'staffUser');
    }

    public function test_company_settings_renders_interactive_geofence_map_in_id_and_en_without_raw_bg_white_or_emojis(): void
    {
        $fixture = $this->createFixture();
        $emojiRegex = '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{2300}-\x{23FF}\x{2B00}-\x{2BFF}]/u';

        foreach (['id' => ['Pusatkan ke Radius', 'Gunakan Lokasi Saya'], 'en' => ['Center to Radius', 'Use My Location']] as $locale => [$centerLabel, $locateLabel]) {
            app()->setLocale($locale);
            $fixture['adminUser']->update(['locale' => $locale]);

            $response = $this->actingAs($fixture['adminUser'])
                ->withSession(['locale' => $locale])
                ->get(route('settings.company'));

            $response->assertOk();
            $html = $response->getContent();

            $this->assertStringContainsString('data-geofence-map', $html);
            $this->assertStringContainsString('geofence-map-canvas', $html);
            $this->assertStringContainsString('companyGeofenceMap', $html);
            $this->assertStringContainsString('isolate relative z-0', $html);
            $this->assertStringContainsString('data-geofence-radius-slider', $html);
            $this->assertStringContainsString($centerLabel, $html);
            $this->assertStringContainsString($locateLabel, $html);
            $this->assertStringContainsString('-7.9048250, 110.0572110', $html);
            $this->assertStringContainsString('150 m', $html);

            // Ensure map card itself contains zero raw bg-white classes and zero raw Unicode emojis
            $startPos = strpos($html, 'id="company-geofence-map-card"');
            $this->assertNotFalse($startPos);
            $endPos = strpos($html, '</form>', $startPos);
            $this->assertNotFalse($endPos);
            $mapCardHtml = substr($html, $startPos, $endPos - $startPos);

            $this->assertSame(
                0,
                preg_match('/\bbg-white(?![\/\w-])/', $mapCardHtml),
                "Geofence map card ({$locale}) must not contain raw bg-white classes."
            );
            $this->assertSame(
                0,
                preg_match($emojiRegex, $mapCardHtml),
                "Geofence map card ({$locale}) must not contain raw Unicode emojis."
            );
        }
    }

    public function test_geofence_map_module_uses_lazy_leaflet_import_svg_div_icon_and_two_way_controls(): void
    {
        $mapJsPath = resource_path('js/geofence-map.js');
        $appJsPath = resource_path('js/app.js');

        $this->assertFileExists($mapJsPath);
        $this->assertFileExists($appJsPath);

        $mapJs = File::get($mapJsPath);
        $appJs = File::get($appJsPath);

        // Lazy dynamic import in geofence-map.js
        $this->assertStringContainsString("import('leaflet')", $mapJs);
        $this->assertStringContainsString("import('leaflet/dist/leaflet.css')", $mapJs);
        $this->assertStringContainsString('L.divIcon(', $mapJs);
        $this->assertStringContainsString('<svg ', $mapJs);
        $this->assertStringContainsString('invalidateSize', $mapJs);
        $this->assertStringContainsString('ResizeObserver', $mapJs);
        $this->assertStringContainsString('fitBounds', $mapJs);
        $this->assertStringContainsString('toFixed(7)', $mapJs);
        $this->assertStringContainsString('tileerror', $mapJs);
        $this->assertStringContainsString('enableHighAccuracy: true', $mapJs);
        $this->assertStringContainsString('maximumAge: 0', $mapJs);
        $this->assertStringContainsString('timeout: 10000', $mapJs);
        $this->assertStringContainsString('https://tile.openstreetmap.org/{z}/{x}/{y}.png', $mapJs);
        $this->assertStringNotContainsString('bg-white', $mapJs);

        // app.js must NOT eagerly import Leaflet or its PNG marker assets
        $this->assertStringNotContainsString("import L from 'leaflet'", $appJs);
        $this->assertStringNotContainsString("import 'leaflet/dist/leaflet.css'", $appJs);
        $this->assertStringNotContainsString('leaflet/dist/images/', $appJs);
        $this->assertStringContainsString("registerGeofenceMap", $appJs);
    }

    public function test_dark_mode_uses_gentle_dim_filter_without_invert_and_csp_allows_osm_if_present(): void
    {
        $fixture = $this->createFixture();
        $css = File::get(resource_path('css/app.css'));

        $this->assertStringContainsString('.dark .geofence-map-canvas .leaflet-tile-pane', $css);
        $this->assertStringContainsString('brightness(', $css);
        $this->assertStringNotContainsString('invert(', $css);
        $this->assertStringNotContainsString('bg-white', $css);

        $response = $this->actingAs($fixture['adminUser'])->get(route('settings.company'));
        $response->assertOk();

        $cspHeader = $response->headers->get('Content-Security-Policy');
        if ($cspHeader !== null && str_contains($cspHeader, 'img-src')) {
            $this->assertMatchesRegularExpression('/img-src[^;]*tile\.openstreetmap\.org/', $cspHeader);
        } else {
            $this->assertTrue($cspHeader === null || ! str_contains($cspHeader, 'img-src'));
        }
    }

    public function test_company_settings_persists_seven_decimal_coordinates_and_enforces_rbac(): void
    {
        $fixture = $this->createFixture();

        $this->actingAs($fixture['staffUser'])
            ->get(route('settings.company'))
            ->assertForbidden();

        $this->actingAs($fixture['managerUser'])
            ->get(route('settings.company'))
            ->assertForbidden();

        $updateResponse = $this->actingAs($fixture['adminUser'])->putJson(route('settings.company.update'), [
            'name' => $fixture['company']->name,
            'code' => $fixture['company']->code,
            'address' => $fixture['company']->address,
            'latitude' => '-7.9048251',
            'longitude' => '110.0572119',
            'geofence_radius' => 180,
            'timezone' => 'Asia/Jakarta',
        ]);

        $updateResponse->assertOk()
            ->assertJsonPath('company.geofence_radius', 180);

        $company = $fixture['company']->fresh();
        $this->assertSame('-7.9048251', number_format((float) $company->latitude, 7, '.', ''));
        $this->assertSame('110.0572119', number_format((float) $company->longitude, 7, '.', ''));
        $this->assertSame(180, (int) $company->geofence_radius);
        $this->assertSame(180, (int) $company->geofence_radius_meters);
    }

    public function test_vite_manifest_splits_leaflet_out_of_main_app_bundle_under_500kb(): void
    {
        $manifestPath = public_path('build/manifest.json');
        $this->assertFileExists($manifestPath);

        $manifest = json_decode(File::get($manifestPath), true);
        $this->assertIsArray($manifest);
        $this->assertArrayHasKey('resources/js/app.js', $manifest);

        $appEntry = $manifest['resources/js/app.js'];
        $appFile = public_path('build/'.$appEntry['file']);
        $this->assertFileExists($appFile);
        $this->assertLessThan(
            500 * 1024,
            filesize($appFile),
            'Main app bundle must remain strictly under 500 kB.'
        );

        // Ensure leaflet is emitted as a separate dynamic chunk, not bundled into app-*.js
        $leafletChunk = null;
        foreach ($manifest as $key => $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $file = (string) ($entry['file'] ?? '');
            $name = (string) ($entry['name'] ?? '');
            if (
                str_contains(strtolower($key), 'leaflet')
                || str_contains(strtolower($name), 'leaflet')
                || str_contains(strtolower($file), 'leaflet')
            ) {
                $leafletChunk = $entry;
                break;
            }
        }

        $this->assertNotNull($leafletChunk, 'Leaflet must be emitted as a separate lazy-loaded chunk in manifest.json.');
        $this->assertNotSame($appEntry['file'], $leafletChunk['file']);
        $this->assertTrue((bool) ($leafletChunk['isDynamicEntry'] ?? false));
    }
}
