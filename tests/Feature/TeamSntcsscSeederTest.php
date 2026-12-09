<?php

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\TeamSntcsscSeeder;

test('team sntcssc seeder creates all office team members with expected roles and permissions', function () {
    $this->seed(TeamSntcsscSeeder::class);

    $expectedMembers = [
        [
            'email' => 'chairmancssc@gmail.com',
            'phone' => null,
            'designation' => 'Chairman, SNTCSSC',
            'roles' => ['Super Administrator'],
            'can' => ['users.view', 'audit.prune', 'settings.general'],
        ],
        [
            'email' => 'sen.rosni@gmail.com',
            'phone' => '+919432331563',
            'designation' => 'Consultant, SNTCSSC',
            'roles' => ['Administrator'],
            'can' => ['users.view', 'students.view', 'reports.view'],
            'cannot' => ['audit.prune'],
        ],
        [
            'email' => 'nitinsinghania.ca@gmail.com',
            'phone' => '+919711840658',
            'designation' => 'Course Director, SNTCSSC',
            'roles' => ['Administrator', 'Faculty'],
            'can' => ['users.view', 'courses.manage', 'classes.create'],
            'cannot' => ['audit.prune'],
        ],
        [
            'email' => 'jcd@sntcssc.in',
            'phone' => null,
            'designation' => 'Joint Course Director, SNTCSSC',
            'roles' => ['Administrator'],
            'can' => ['users.view', 'admissions.review', 'batches.manage'],
            'cannot' => ['audit.prune'],
        ],
        [
            'email' => 'fa@sntcssc.in',
            'phone' => '+919830648652',
            'designation' => 'Financial Advisor, SNTCSSC',
            'roles' => ['Accountant'],
            'can' => ['payments.view', 'payments.verify', 'reports.export'],
            'cannot' => ['users.delete', 'settings.general'],
        ],
        [
            'email' => 'kaushik.gh@gmail.com',
            'phone' => '+919830419290',
            'designation' => 'Coordinator, SNTCSSC',
            'roles' => ['Administrator'],
            'can' => ['students.view', 'classes.manage', 'admissions.review'],
            'cannot' => ['audit.prune'],
        ],
        [
            'email' => 'sushobhangst@gmail.com',
            'phone' => '+919609301174',
            'designation' => 'Faculty, SNTCSSC',
            'roles' => ['Faculty'],
            'can' => ['classes.create', 'tests.results.manage', 'study_materials.create'],
            'cannot' => ['users.delete', 'payments.verify'],
        ],
        [
            'email' => 'subhankarbasakmail@gmail.com',
            'phone' => '+917001399732',
            'designation' => 'Software Support Personnel (SSP), SNTCSSC',
            'roles' => ['Super Administrator'],
            'can' => ['users.view', 'settings.backup', 'audit.prune'],
        ],
        [
            'email' => 'tridipbaidya143@gmail.com',
            'phone' => '+919830348539',
            'designation' => 'Office Assistant, SNTCSSC',
            'roles' => ['Staff'],
            'can' => ['students.view', 'tickets.view', 'hostel.view'],
            'cannot' => ['users.delete', 'payments.refund'],
        ],
        [
            'email' => 'smondal.mondal104@gmail.com',
            'phone' => '+918444985049',
            'designation' => 'Library Assistant, SNTCSSC',
            'roles' => ['Librarian'],
            'can' => ['library.view', 'library.books.manage', 'library.issue.manage'],
            'cannot' => ['users.delete', 'payments.refund'],
        ],
    ];

    $team = Team::where('slug', 'sntcssc')->first();
    expect($team)->not->toBeNull();

    foreach ($expectedMembers as $expected) {
        $user = User::where('email', $expected['email'])->first();

        expect($user)->not->toBeNull()
            ->and($user->phone)->toBe($expected['phone'])
            ->and($user->designation)->toBe($expected['designation'])
            ->and($user->status)->toBe('active')
            ->and($user->current_team_id)->toBe($team->id)
            ->and($user->belongsToTeam($team))->toBeTrue();

        foreach ($expected['roles'] as $role) {
            expect($user->hasRole($role))->toBeTrue();
        }

        foreach ($expected['can'] as $permission) {
            expect($user->can($permission))->toBeTrue();
        }

        foreach ($expected['cannot'] ?? [] as $permission) {
            expect($user->can($permission))->toBeFalse();
        }
    }

    $chairman = User::where('email', 'chairmancssc@gmail.com')->first();
    expect($chairman->teamRole($team))->toBe(TeamRole::Owner);
});

test('team sntcssc seeder is idempotent and restores soft-deleted members', function () {
    $this->seed(TeamSntcsscSeeder::class);

    $initialCount = User::count();

    $officeAssistant = User::where('email', 'tridipbaidya143@gmail.com')->firstOrFail();
    $officeAssistant->delete();
    expect($officeAssistant->fresh()->trashed())->toBeTrue();

    $this->seed(TeamSntcsscSeeder::class);

    expect(User::count())->toBe($initialCount)
        ->and($officeAssistant->fresh()->trashed())->toBeFalse()
        ->and($officeAssistant->fresh()->hasRole('Staff'))->toBeTrue();
});
