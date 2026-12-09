<?php

use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Database\Seeders\AcademicSeeder;
use Database\Seeders\Batch2025ImportSeeder;
use Database\Seeders\RbacSeeder;

test('batch 2025 seeder imports unique students across cc, pcc, mgp, igp idempotently', function () {
    $excel2025 = storage_path('app/private/imports/batch_2025_students.xlsx');
    if (! file_exists($excel2025)) {
        $this->markTestSkipped('2025 Batch Excel file is not present in private storage.');
    }

    $this->seed(RbacSeeder::class);
    $this->seed(AcademicSeeder::class);

    putenv('RUN_BATCH_2025_SEEDER_IN_TESTS=true');
    $_ENV['RUN_BATCH_2025_SEEDER_IN_TESTS'] = true;

    $this->seed(Batch2025ImportSeeder::class);

    $batch2025 = Batch::where('code', 'BATCH-2025')->firstOrFail();
    $ccCourse = Course::where('code', 'CC')->firstOrFail();
    $pccCourse = Course::where('code', 'PCC')->firstOrFail();
    $mgpCourse = Course::where('code', 'MGP')->firstOrFail();
    $igpCourse = Course::where('code', 'IGP')->firstOrFail();

    expect(Enrollment::where('batch_id', $batch2025->id)->where('course_id', $ccCourse->id)->count())->toBe(226)
        ->and(Enrollment::where('batch_id', $batch2025->id)->where('course_id', $pccCourse->id)->count())->toBe(273)
        ->and(Enrollment::where('batch_id', $batch2025->id)->where('course_id', $mgpCourse->id)->count())->toBe(86)
        ->and(Enrollment::where('batch_id', $batch2025->id)->where('course_id', $igpCourse->id)->count())->toBe(28);

    // Abdullah Nayeem appears in CC 2025 and MGP 2025: 1 user, 2 enrollments
    $abdullah = User::where('email', 'anayeem365@gmail.com')->firstOrFail();
    expect(User::where('email', 'anayeem365@gmail.com')->count())->toBe(1)
        ->and($abdullah->enrollments()->where('batch_id', $batch2025->id)->count())->toBe(2)
        ->and(str_starts_with((string) $abdullah->urn, '2025'))->toBeTrue();

    // Idempotent second run
    $usersBefore = User::count();
    $enrollmentsBefore = Enrollment::where('batch_id', $batch2025->id)->count();
    $this->seed(Batch2025ImportSeeder::class);

    expect(User::count())->toBe($usersBefore)
        ->and(Enrollment::where('batch_id', $batch2025->id)->count())->toBe($enrollmentsBefore);

    putenv('RUN_BATCH_2025_SEEDER_IN_TESTS');
    unset($_ENV['RUN_BATCH_2025_SEEDER_IN_TESTS']);
});
