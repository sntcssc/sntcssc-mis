<?php

use App\Models\InterviewBoardMember;
use App\Models\MockInterviewCandidate;
use App\Models\MockInterviewSession;
use App\Models\MockInterviewSessionMember;
use App\Models\User;
use App\Services\RbacService;
use Database\Seeders\MockInterviewDataSeeder;
use Livewire\Livewire;

test('mock interview data seeder imports sessions, panelists, candidates, recordings, and 2022 scores from private storage', function () {
    expect(file_exists(storage_path('app/private/imports/mock_interview/mock_interview_consolidated.json')))->toBeTrue();

    $this->seed(MockInterviewDataSeeder::class);

    expect(MockInterviewSession::count())->toBe(20)
        ->and(InterviewBoardMember::count())->toBe(54)
        ->and(MockInterviewSessionMember::count())->toBe(101)
        ->and(MockInterviewCandidate::count())->toBe(239)
        ->and(MockInterviewCandidate::whereNotNull('recording_url')->count())->toBe(185)
        ->and(MockInterviewCandidate::whereNotNull('interview_score')->count())->toBe(33);

    $first2025Session = MockInterviewSession::where('session_code', 'MIS-2025-S05')->first();
    expect($first2025Session)->not->toBeNull()
        ->and($first2025Session->academic_year)->toBe('2025')
        ->and($first2025Session->sessionMembers()->where('role', 'chairperson')->count())->toBe(1)
        ->and($first2025Session->candidates()->count())->toBeGreaterThan(0);
});

test('mock interview data seeder is idempotent and restores soft-deleted sessions', function () {
    $this->seed(MockInterviewDataSeeder::class);

    $initialSessions = MockInterviewSession::count();
    $initialCandidates = MockInterviewCandidate::count();

    $session = MockInterviewSession::where('session_code', 'MIS-2022-S01')->firstOrFail();
    $session->delete();
    expect($session->fresh()->trashed())->toBeTrue();

    $this->seed(MockInterviewDataSeeder::class);

    expect(MockInterviewSession::count())->toBe($initialSessions)
        ->and(MockInterviewCandidate::count())->toBe($initialCandidates)
        ->and($session->fresh()->trashed())->toBeFalse();
});

test('admin mock interviews component enforces create and delete permissions on livewire actions', function () {
    RbacService::seedDefaults();

    $viewer = User::factory()->create();
    $viewer->givePermissionTo('mock_interviews.view');

    $this->actingAs($viewer);

    Livewire::test('pages::admin.mock-interviews')
        ->set('sessionForm.title', 'Unauthorized Session')
        ->set('sessionForm.session_number', 99)
        ->set('sessionForm.academic_year', '2026')
        ->set('sessionForm.session_date', '2026-12-20')
        ->set('sessionForm.start_time', '10:00')
        ->set('sessionForm.end_time', '17:00')
        ->set('sessionForm.venue_address', 'SNTCSSC')
        ->set('sessionForm.default_interview_duration', 30)
        ->set('sessionForm.status', 'scheduled')
        ->call('saveSession')
        ->assertForbidden();
});
