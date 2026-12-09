<?php

use App\Models\Alumni;
use App\Models\AlumniExamination;
use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Database\Seeders\AcademicSeeder;
use Database\Seeders\Batch2022ImportSeeder;
use Database\Seeders\Batch2023ImportSeeder;
use Database\Seeders\Batch2024ImportSeeder;
use Database\Seeders\RbacSeeder;

test('batch 2024 seeder imports unique students across courses, cross-batch continuity, and cse 2024 alumni idempotently', function () {
    $excel2024 = storage_path('app/private/imports/batch_2024_students.xlsx');
    if (! file_exists($excel2024)) {
        $this->markTestSkipped('2024 Batch Excel file is not present in private storage.');
    }

    $this->seed(RbacSeeder::class);
    $this->seed(AcademicSeeder::class);

    putenv('RUN_BATCH_2022_SEEDER_IN_TESTS=true');
    putenv('RUN_BATCH_2023_SEEDER_IN_TESTS=true');
    putenv('RUN_BATCH_2024_SEEDER_IN_TESTS=true');
    $_ENV['RUN_BATCH_2022_SEEDER_IN_TESTS'] = true;
    $_ENV['RUN_BATCH_2023_SEEDER_IN_TESTS'] = true;
    $_ENV['RUN_BATCH_2024_SEEDER_IN_TESTS'] = true;

    if (file_exists(storage_path('app/private/imports/batch_2022_students.xlsx'))) {
        $this->seed(Batch2022ImportSeeder::class);
    }
    if (file_exists(storage_path('app/private/imports/batch_2023_students.xlsx'))) {
        $this->seed(Batch2023ImportSeeder::class);
    }

    $this->seed(Batch2024ImportSeeder::class);

    $batch2024 = Batch::where('code', 'BATCH-2024')->firstOrFail();
    $ccCourse = Course::where('code', 'CC')->firstOrFail();
    $pccCourse = Course::where('code', 'PCC')->firstOrFail();
    $mgpCourse = Course::where('code', 'MGP')->firstOrFail();
    $igpCourse = Course::where('code', 'IGP')->firstOrFail();

    expect(Enrollment::where('batch_id', $batch2024->id)->where('course_id', $ccCourse->id)->count())->toBe(232)
        ->and(Enrollment::where('batch_id', $batch2024->id)->where('course_id', $pccCourse->id)->count())->toBe(482)
        ->and(Enrollment::where('batch_id', $batch2024->id)->where('course_id', $mgpCourse->id)->count())->toBe(55)
        ->and(Enrollment::where('batch_id', $batch2024->id)->where('course_id', $igpCourse->id)->count())->toBe(20);

    // CSE 2024 Final Selected alumni examinations = 5
    expect(AlumniExamination::where('exam_year', 2024)->count())->toBe(5);

    // Paramita Malakar remains 1 unique user with both 2023 and 2024 AlumniExamination records
    $paramita = User::where('email', 'paramita.malakar0911@gmail.com')->firstOrFail();
    $paramitaAlumni = Alumni::where('user_id', $paramita->id)->firstOrFail();
    expect(User::where('email', 'paramita.malakar0911@gmail.com')->count())->toBe(1)
        ->and(AlumniExamination::where('alumni_id', $paramitaAlumni->id)->where('exam_year', 2024)->exists())->toBeTrue();

    // Idempotent second run
    $usersBefore = User::count();
    $enrollmentsBefore = Enrollment::where('batch_id', $batch2024->id)->count();
    $this->seed(Batch2024ImportSeeder::class);

    expect(User::count())->toBe($usersBefore)
        ->and(Enrollment::where('batch_id', $batch2024->id)->count())->toBe($enrollmentsBefore);

    putenv('RUN_BATCH_2022_SEEDER_IN_TESTS');
    putenv('RUN_BATCH_2023_SEEDER_IN_TESTS');
    putenv('RUN_BATCH_2024_SEEDER_IN_TESTS');
    unset($_ENV['RUN_BATCH_2022_SEEDER_IN_TESTS'], $_ENV['RUN_BATCH_2023_SEEDER_IN_TESTS'], $_ENV['RUN_BATCH_2024_SEEDER_IN_TESTS']);
});
