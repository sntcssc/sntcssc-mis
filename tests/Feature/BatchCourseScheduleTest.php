<?php

use App\Models\Batch;
use App\Models\BatchCourse;
use App\Models\Classroom;
use App\Models\Course;
use App\Models\Faculty;
use App\Models\PartnerInstitute;
use App\Models\Section;
use App\Models\User;
use App\Services\Academic\AcademicService;
use Database\Seeders\AcademicSeeder;
use Database\Seeders\ClassroomSeeder;
use Database\Seeders\FacultySeeder;
use Database\Seeders\PartnerInstituteSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RbacSeeder::class);
    $this->seed(AcademicSeeder::class);
});

it('seeds 2021 through 2027 batches with exact inauguration, start, end dates, and milestones', function () {
    foreach (['BATCH-2021', 'BATCH-2022', 'BATCH-2023', 'BATCH-2024', 'BATCH-2025', 'BATCH-2026', 'BATCH-2027'] as $code) {
        expect(Batch::where('code', $code)->exists())->toBeTrue();
    }

    $b2021 = Batch::where('code', 'BATCH-2021')->firstOrFail();
    $pcc = Course::where('code', 'PCC')->firstOrFail();
    $igp = Course::where('code', 'IGP')->firstOrFail();
    $cc = Course::where('code', 'CC')->firstOrFail();
    $mgp = Course::where('code', 'MGP')->firstOrFail();
    $sfg = Course::where('code', 'SFG')->firstOrFail();

    expect((float) $cc->fee)->toBe(1000.0)
        ->and((float) $cc->fee_reserved)->toBe(500.0)
        ->and($cc->fee_type)->toBe('monthly')
        ->and((float) $pcc->fee)->toBe(1500.0)
        ->and((float) $pcc->fee_reserved)->toBe(750.0)
        ->and($mgp->isFree())->toBeTrue()
        ->and($igp->isFree())->toBeTrue()
        ->and($sfg->isFree())->toBeTrue()
        ->and(Section::where('course_id', '!=', $cc->id)->count())->toBe(0);

    $pcc2021 = BatchCourse::where('batch_id', $b2021->id)->where('course_id', $pcc->id)->firstOrFail();
    expect($pcc2021->mode)->toBe('online')
        ->and($pcc2021->start_date?->format('Y-m-d'))->toBe('2021-07-10');

    $b2026 = Batch::where('code', 'BATCH-2026')->firstOrFail();
    $igp2026 = BatchCourse::where('batch_id', $b2026->id)->where('course_id', $igp->id)->firstOrFail();
    expect($igp2026->inauguration_date?->format('Y-m-d'))->toBe('2026-11-20')
        ->and($igp2026->start_date?->format('Y-m-d'))->toBe('2026-11-20')
        ->and($igp2026->is_end_date_expected)->toBeTrue()
        ->and($igp2026->milestones)->toHaveCount(2)
        ->and($igp2026->milestones[0]['date'])->toBe('2026-12-12')
        ->and($igp2026->milestones[1]['date'])->toBe('2026-12-19');

    $b2027 = Batch::where('code', 'BATCH-2027')->firstOrFail();
    $cc2027 = BatchCourse::where('batch_id', $b2027->id)->where('course_id', $cc->id)->firstOrFail();
    expect($cc2027->inauguration_date?->format('Y-m-d'))->toBe('2026-08-03')
        ->and($cc2027->start_date?->format('Y-m-d'))->toBe('2026-08-04')
        ->and($cc2027->end_date?->format('Y-m-d'))->toBe('2027-04-30')
        ->and($cc2027->is_end_date_expected)->toBeTrue();
});

it('seeds classrooms, optional paper faculties, and partner institutes with batch mappings', function () {
    $this->seed(ClassroomSeeder::class);
    $this->seed(FacultySeeder::class);
    $this->seed(PartnerInstituteSeeder::class);

    expect(Classroom::count())->toBe(5)
        ->and(Classroom::where('name', 'like', 'Common Study Room%')->exists())->toBeTrue()
        ->and(Classroom::where('name', 'like', 'Seminar Hall 3%')->exists())->toBeTrue()
        ->and(Classroom::where('name', 'like', 'Audio-Visual (AV) Room%')->exists())->toBeTrue()
        ->and(Classroom::where('name', 'like', 'Uttaran%')->exists())->toBeTrue()
        ->and(Classroom::where('name', 'like', 'Rishi Arabindo Kakshya%')->exists())->toBeTrue();

    expect(Faculty::count())->toBe(32)
        ->and(Faculty::where('department', 'History')->count())->toBe(8)
        ->and(Faculty::where('department', 'Anthropology')->count())->toBe(4);

    $sia = PartnerInstitute::where('code', 'SIA')->firstOrFail();
    $ksg = PartnerInstitute::where('code', 'KSG')->firstOrFail();
    $dhyeya = PartnerInstitute::where('code', 'DHYEYA')->firstOrFail();
    $shubhra = PartnerInstitute::where('code', 'SHUBHRA')->firstOrFail();

    expect($sia->batches()->pluck('code')->sort()->values()->all())->toBe(['BATCH-2021', 'BATCH-2022', 'BATCH-2023', 'BATCH-2024'])
        ->and($ksg->batches()->pluck('code')->sort()->values()->all())->toBe(['BATCH-2021', 'BATCH-2022', 'BATCH-2023', 'BATCH-2024'])
        ->and($dhyeya->batches()->pluck('code')->sort()->values()->all())->toBe(['BATCH-2025', 'BATCH-2026'])
        ->and($shubhra->batches()->pluck('code')->sort()->values()->all())->toBe(['BATCH-2025', 'BATCH-2027']);
});

it('updates batch-course schedule via AcademicService with audit logging', function () {
    $admin = User::factory()->create();
    $admin->assignRole('Super Administrator');

    $batch = Batch::where('code', 'BATCH-2027')->firstOrFail();
    $pcc = Course::where('code', 'PCC')->firstOrFail();

    $offering = app(AcademicService::class)->attachCourseToBatch($batch, $pcc->id, [
        'inauguration_date' => '2026-12-10',
        'inauguration_type' => 'orientation',
        'mode' => 'hybrid',
        'start_date' => '2026-12-11',
        'end_date' => '2027-05-15',
        'is_end_date_expected' => true,
        'schedule_label' => 'Expected May 2027',
        'status' => 'upcoming',
        'milestones' => [
            ['title' => 'Orientation Session', 'date' => '2026-12-10'],
        ],
    ], $admin);

    expect($offering->inauguration_date?->format('Y-m-d'))->toBe('2026-12-10')
        ->and($offering->inauguration_type)->toBe('orientation')
        ->and($offering->mode)->toBe('hybrid')
        ->and($offering->start_date?->format('Y-m-d'))->toBe('2026-12-11')
        ->and($offering->end_date?->format('Y-m-d'))->toBe('2027-05-15')
        ->and($offering->is_end_date_expected)->toBeTrue()
        ->and($offering->milestones)->toHaveCount(1);
});

it('exposes and validates batch-course schedules through AcademicApiController', function () {
    $admin = User::factory()->create();
    $admin->assignRole('Super Administrator');
    Sanctum::actingAs($admin);

    $batch = Batch::where('code', 'BATCH-2026')->firstOrFail();
    $cc = Course::where('code', 'CC')->firstOrFail();

    $this->getJson("/api/v1/academics/batches/{$batch->code}/courses")
        ->assertOk()
        ->assertJsonFragment([
            'course_code' => 'CC',
            'inauguration_date' => '2025-07-11',
            'start_date' => '2025-07-12',
            'end_date' => '2026-04-25',
        ]);

    $this->getJson('/api/v1/academics/batches')
        ->assertOk()
        ->assertJsonFragment([
            'inauguration_date' => '2025-07-11',
            'start_date' => '2025-07-12',
        ]);

    $this->getJson('/api/v1/catalog/courses')
        ->assertOk()
        ->assertJsonFragment([
            'inauguration_date' => '2025-07-11',
            'start_date' => '2025-07-12',
        ]);

    $this->putJson("/api/v1/academics/batches/{$batch->code}/courses/999999", [
        'mode' => 'online',
    ])->assertStatus(404);

    $this->putJson("/api/v1/academics/batches/{$batch->code}/courses/{$cc->id}", [
        'start_date' => '2025-07-20',
        'end_date' => '2025-07-01',
    ])->assertStatus(422);
});

it('allows authorized admins to manage batch-course schedules in Livewire and blocks unauthorized users', function () {
    $admin = User::factory()->create();
    $admin->assignRole('Super Administrator');

    $batch = Batch::where('code', 'BATCH-2027')->firstOrFail();
    $cc = Course::where('code', 'CC')->firstOrFail();

    Livewire::actingAs($admin)
        ->test('pages::admin.batches')
        ->assertOk()
        ->call('manageCourseSchedules', $batch->id, $cc->id)
        ->set('offeringForm.inauguration_date', '2026-08-03')
        ->set('offeringForm.start_date', '2026-08-04')
        ->set('offeringForm.end_date', '2027-04-30')
        ->set('offeringForm.is_end_date_expected', true)
        ->call('saveCourseOffering')
        ->assertHasNoErrors();

    $regularUser = User::factory()->create();
    Livewire::actingAs($regularUser)
        ->test('pages::admin.batches')
        ->call('manageCourseSchedules', $batch->id, $cc->id)
        ->assertForbidden();

    Livewire::actingAs($regularUser)
        ->test('pages::admin.batches')
        ->call('selectForDelete', $batch->id)
        ->assertForbidden();
});
