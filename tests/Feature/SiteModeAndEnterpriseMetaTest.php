<?php

use App\Enums\SiteMode;
use App\Models\Setting;
use App\Models\SiteModePolicy;
use App\Models\User;
use App\Services\SiteModeService;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SiteModeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RbacSeeder::class);
    $this->seed(SiteModeSeeder::class);
});

it('displays demo mode warning banner and blocks non-admin write requests when demo read-only is active', function () {
    app(SiteModeService::class)->switchMode(SiteMode::Demo);

    $this->get('/')
        ->assertOk()
        ->assertSee('Demo Mode Active')
        ->assertHeader('X-Site-Mode', 'demo');

    $this->post('/api/v1/communications/public/subscribe', ['email' => 'test@example.com'])
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'DEMO_WRITE_BLOCKED');
});

it('restricts anonymous access in testing mode and allows unlock with valid bypass token', function () {
    app(SiteModeService::class)->switchMode(SiteMode::Testing);

    $policy = SiteModePolicy::where('mode', SiteMode::Testing->value)->firstOrFail();
    $token = app(SiteModeService::class)->generateBypassToken($policy);

    $this->get('/')
        ->assertStatus(403)
        ->assertSee('QA & Testing Mode');

    $this->post('/site-mode/unlock', ['access_code' => $token])
        ->assertRedirect('/');

    $this->get('/')
        ->assertOk()
        ->assertSee('QA & Testing Mode');

    $this->post('/site-mode/lock')
        ->assertRedirect('/');

    $this->get('/')->assertStatus(403);
});

it('allows administrators to bypass site mode restrictions', function () {
    $admin = User::factory()->create();
    $admin->assignRole('Super Administrator');

    app(SiteModeService::class)->switchMode(SiteMode::Testing);

    $this->actingAs($admin)
        ->get('/')
        ->assertOk()
        ->assertHeader('X-Site-Mode', 'testing');
});

it('enforces registration enabled/disabled setting on register view and login link', function () {
    Setting::set('auth.registration_enabled', false);

    $this->get('/register')->assertRedirect(route('login'));

    $this->get('/login')
        ->assertOk()
        ->assertDontSee('data-test="register-link"', false);

    Setting::set('auth.registration_enabled', true);

    $this->get('/login')
        ->assertOk()
        ->assertSee('data-test="register-link"', false);
});

it('enforces passkey login enabled/disabled setting on login page', function () {
    Setting::set('auth.passkey_login_enabled', false);

    $this->get('/login')
        ->assertOk()
        ->assertDontSee('Sign in with a passkey');

    Setting::set('auth.passkey_login_enabled', true);

    $this->get('/login')
        ->assertOk()
        ->assertSee('Sign in with a passkey');
});

it('renders dynamic SEO meta image and developer github metadata on pages', function () {
    Setting::set('seo.og_image', 'settings/seo/test-og-banner.jpg');
    Setting::set('system.developed_by', 'Subhankar Basak');
    Setting::set('system.developer_github', 'https://github.com/subhankar-basak');

    $this->get('/login')
        ->assertOk()
        ->assertSee('<meta property="og:image"', false)
        ->assertSee('test-og-banner.jpg', false)
        ->assertSee('<meta name="twitter:image"', false)
        ->assertSee('<meta name="developer" content="Subhankar Basak"', false)
        ->assertSee('<meta name="developer:github" content="https://github.com/subhankar-basak"', false)
        ->assertSee('<link rel="author" href="https://github.com/subhankar-basak"', false);
});

it('exposes site mode status and token verification API v1 endpoints', function () {
    app(SiteModeService::class)->switchMode(SiteMode::Beta);

    $this->getJson('/api/v1/site-mode/status')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.mode', 'beta');

    $this->postJson('/api/v1/site-mode/verify-token', ['access_code' => 'INVALID-CODE'])
        ->assertStatus(403)
        ->assertJsonPath('success', false);
});

it('renders admin site modes management page without errors', function () {
    $admin = User::factory()->create();
    $admin->assignRole('Super Administrator');
    $team = $admin->ensureCurrentTeam();

    $this->actingAs($admin)
        ->get(route('admin.settings.site-modes', ['current_team' => $team->slug]))
        ->assertOk()
        ->assertSee('Site Modes & Access Control');
});

it('exposes public app meta and authenticated site-mode CRUD & settings APIs', function () {
    Setting::set('system.developed_by', 'Subhankar Basak');
    Setting::set('system.developer_github', 'https://github.com/subhankar-basak');

    $this->getJson('/api/v1/app/meta')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.developer.developed_by', 'Subhankar Basak')
        ->assertJsonPath('data.developer.developer_github', 'https://github.com/subhankar-basak');

    $admin = User::factory()->create();
    $admin->assignRole('Super Administrator');
    Sanctum::actingAs($admin);

    $created = $this->postJson('/api/v1/site-mode/policies', [
        'mode' => 'beta',
        'name' => 'API Beta Policy',
        'access_level' => 'public_with_warning',
        'warning_message' => 'Beta API test warning.',
        'is_active' => true,
    ])->assertStatus(201)->json('data');

    $this->deleteJson("/api/v1/site-mode/policies/{$created['id']}")->assertOk();
    $this->postJson("/api/v1/site-mode/policies/{$created['id']}/restore")->assertOk();

    $this->putJson('/api/v1/settings/auth-toggles', [
        'registration_enabled' => false,
        'passkey_login_enabled' => false,
    ])->assertOk()->assertJsonPath('data.registration_enabled', false);

    $this->putJson('/api/v1/settings/seo-developer', [
        'meta_title' => 'MIS API Title',
        'developed_by' => 'SNT Dev',
    ])->assertOk();
});
