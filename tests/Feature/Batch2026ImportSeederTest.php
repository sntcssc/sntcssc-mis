<?php

use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Database\Seeders\AcademicSeeder;
use Database\Seeders\Batch2026ImportSeeder;
use Database\Seeders\RbacSeeder;

test('batch 2026 seeder imports unique active students across cc, pcc, mgp, igp idempotently', function () {
    $excel2026 = storage_path('app/private/imports/batch_2026_students.xlsx');
    if (! file_exists($excel2026)) {
        $this->markTestSkipped('2026 Batch Excel file is not present in private storage.');
    }

    $this->seed(RbacSeeder::class);
    $this->seed(AcademicSeeder::class);

    putenv('RUN_BATCH_2026_SEEDER_IN_TESTS=true');
    $_ENV['RUN_BATCH_2026_SEEDER_IN_TESTS'] = true;

    $this->seed(Batch2026ImportSeeder::class);

    $batch2026 = Batch::where('code', 'BATCH-2026')->firstOrFail();
    $ccCourse = Course::where('code', 'CC')->firstOrFail();
    $pccCourse = Course::where('code', 'PCC')->firstOrFail();
    $mgpCourse = Course::where('code', 'MGP')->firstOrFail();
    $igpCourse = Course::where('code', 'IGP')->firstOrFail();

    expect(Enrollment::where('batch_id', $batch2026->id)->where('course_id', $ccCourse->id)->count())->toBe(277)
        ->and(Enrollment::where('batch_id', $batch2026->id)->where('course_id', $pccCourse->id)->count())->toBe(267)
        ->and(Enrollment::where('batch_id', $batch2026->id)->where('course_id', $mgpCourse->id)->count())->toBe(53)
        ->and(Enrollment::where('batch_id', $batch2026->id)->where('course_id', $igpCourse->id)->count())->toBe(20);

    // Pratik Mete appears in CC 2026 (202610050) and MGP 2026: 1 user, 2 active enrollments
    $pratik = User::where('email', 'pratikmete5@gmail.com')->firstOrFail();
    expect(User::where('email', 'pratikmete5@gmail.com')->count())->toBe(1)
        ->and($pratik->enrollments()->where('batch_id', $batch2026->id)->where('status', Enrollment::STATUS_ACTIVE)->count())->toBe(2)
        ->and($pratik->student_id)->toBe('202610050');

    // Idempotent second run
    $usersBefore = User::count();
    $enrollmentsBefore = Enrollment::where('batch_id', $batch2026->id)->count();
    $this->seed(Batch2026ImportSeeder::class);

    expect(User::count())->toBe($usersBefore)
        ->and(Enrollment::where('batch_id', $batch2026->id)->count())->toBe($enrollmentsBefore);

    putenv('RUN_BATCH_2026_SEEDER_IN_TESTS');
    unset($_ENV['RUN_BATCH_2026_SEEDER_IN_TESTS']);
});
