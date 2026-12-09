<?php

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Teams\CreateTeam;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Setting;
use App\Models\Team;
use App\Models\User;
use App\Services\GlobalSearchService;
use App\Services\RbacService;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    RbacService::seedDefaults();
    Setting::flushCache();
});

test('teams rbac permissions are seeded for administrators only', function () {
    foreach (['teams.view', 'teams.create', 'teams.edit', 'teams.delete', 'teams.manage_settings'] as $permission) {
        expect(Permission::where('name', $permission)->exists())->toBeTrue();
    }

    $admin = User::factory()->create();
    $admin->assignRole('Administrator');

    $student = User::factory()->create();
    $student->assignRole('Student');

    expect($admin->can('teams.view'))->toBeTrue();
    expect($admin->can('teams.create'))->toBeTrue();
    expect($admin->can('teams.edit'))->toBeTrue();
    expect($admin->can('teams.delete'))->toBeTrue();

    expect($student->can('teams.view'))->toBeFalse();
    expect($student->can('teams.create'))->toBeFalse();
});

test('admin can disable and re-enable teams from system settings with audit logging', function () {
    $admin = User::factory()->create();
    $admin->assignRole('Super Administrator');

    $this->actingAs($admin);

    Livewire::test('pages::admin.settings.system')
        ->set('form.teams_enabled', false)
        ->call('save')
        ->assertHasNoErrors();

    expect(Setting::teamsEnabled())->toBeFalse();

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'teams_feature_toggled',
        'user_id' => $admin->id,
    ]);

    Livewire::test('pages::admin.settings.system')
        ->set('form.teams_enabled', true)
        ->call('save')
        ->assertHasNoErrors();

    expect(Setting::teamsEnabled())->toBeTrue();
});

test('when teams are disabled no one including super admin can access team routes or create teams', function () {
    Setting::set('system.teams_enabled', false);
    Setting::flushCache();

    $superAdmin = User::factory()->create();
    $superAdmin->assignRole('Super Administrator');

    $admin = User::factory()->create();
    $admin->assignRole('Administrator');

    $team = Team::factory()->create();
    $superAdmin->assignToTeam($team);

    foreach ([$superAdmin, $admin] as $actor) {
        $this->actingAs($actor)
            ->get(route('teams.index'))
            ->assertForbidden();

        $this->actingAs($actor)
            ->get(route('teams.edit', $team))
            ->assertForbidden();

        expect($actor->can('viewAny', Team::class))->toBeFalse();
        expect($actor->can('view', $team))->toBeFalse();
        expect($actor->can('create', Team::class))->toBeFalse();
        expect($actor->can('update', $team))->toBeFalse();
        expect($actor->can('delete', $team))->toBeFalse();
    }

    $this->actingAs($superAdmin);

    Livewire::test('pages::teams.index')
        ->assertForbidden();

    Livewire::test('pages::teams.edit', ['team' => $team])
        ->assertForbidden();

    Livewire::test('create-team-modal')
        ->set('teamName', 'Blocked Team')
        ->call('createTeam')
        ->assertForbidden();

    Livewire::test('team-switcher')
        ->call('switchTeam', $team->slug)
        ->assertForbidden();

    expect(fn () => app(CreateTeam::class)->handle($superAdmin, 'Direct Action Team'))
        ->toThrow(HttpException::class);

    $this->assertDatabaseMissing('teams', [
        'name' => 'Blocked Team',
    ]);
    $this->assertDatabaseMissing('teams', [
        'name' => 'Direct Action Team',
    ]);
});

test('when teams are disabled all team ui elements and global search entries are hidden across pages', function () {
    Setting::set('system.teams_enabled', false);
    Setting::flushCache();

    $superAdmin = User::factory()->create();
    $superAdmin->assignRole('Super Administrator');
    $team = Team::factory()->create(['name' => 'Main Org', 'slug' => 'sntcssc']);
    $superAdmin->assignToTeam($team);

    $this->actingAs($superAdmin);

    // Team switcher and create-team modal render empty when disabled
    Livewire::test('team-switcher')
        ->assertDontSee('data-test="team-switcher-trigger"', false);

    Livewire::test('create-team-modal')
        ->assertDontSee('data-test="switcher-create-team-submit"', false);

    // Settings profile page hides the Teams tab
    $this->get(route('profile.edit'))
        ->assertOk()
        ->assertDontSee(route('teams.index'), false);

    // Dashboard hides team switcher trigger and create-team modal
    $this->get(route('dashboard', ['current_team' => $team->slug]))
        ->assertOk()
        ->assertDontSee('data-test="team-switcher-trigger"', false)
        ->assertDontSee(route('teams.index'), false);

    // Global search excludes nav_teams
    $searchResults = GlobalSearchService::search('Teams', $superAdmin);
    $allIds = collect($searchResults['groups'] ?? [])->flatten(1)->pluck('id')->all();
    expect($allIds)->not->toContain('nav_teams');
});

test('when teams are disabled user registration assigns existing default team without creating personal team', function () {
    $defaultTeam = Team::factory()->create([
        'name' => 'SNT CSSC',
        'slug' => 'sntcssc',
        'is_personal' => false,
    ]);

    Setting::set('system.teams_enabled', false);
    Setting::flushCache();

    $initialTeamCount = Team::count();

    $user = app(CreateNewUser::class)->create([
        'name' => 'New Candidate',
        'email' => 'candidate@example.com',
        'password' => 'Password@123!',
        'password_confirmation' => 'Password@123!',
    ]);

    expect(Team::count())->toBe($initialTeamCount);
    expect($user->fresh()->current_team_id)->toBe($defaultTeam->id);
});

test('when teams are enabled admin can create and soft-delete teams with audit logs', function () {
    Setting::set('system.teams_enabled', true);
    Setting::flushCache();

    $admin = User::factory()->create();
    $admin->assignRole('Super Administrator');

    $defaultTeam = Team::factory()->create(['name' => 'Default Org', 'is_personal' => false]);
    $admin->assignToTeam($defaultTeam);

    $this->actingAs($admin);

    $team = app(CreateTeam::class)->handle($admin, 'Operations Unit');

    expect($team->created_by)->toBe($admin->id);
    expect(AuditLog::where('event', 'team_created')->where('auditable_id', $team->id)->exists())->toBeTrue();

    Livewire::test('pages::teams.delete-team-modal', ['team' => $team])
        ->set('deleteName', 'Operations Unit')
        ->call('deleteTeam')
        ->assertHasNoErrors();

    $this->assertSoftDeleted('teams', [
        'id' => $team->id,
        'deleted_by' => $admin->id,
    ]);

    expect(AuditLog::where('event', 'team_soft_deleted')->where('auditable_id', $team->id)->exists())->toBeTrue();
});
