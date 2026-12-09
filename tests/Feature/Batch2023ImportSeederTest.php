<?php

use App\Models\Alumni;
use App\Models\AlumniExamination;
use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\StudentDocument;
use App\Models\StudentEducation;
use App\Models\User;
use Database\Seeders\AcademicSeeder;
use Database\Seeders\Batch2022ImportSeeder;
use Database\Seeders\Batch2023ImportSeeder;
use Database\Seeders\RbacSeeder;

test('batch 2023 seeder imports unique students across courses, cross-batch continuity, and cse 2023 alumni idempotently', function () {
    $excel2023 = storage_path('app/private/imports/batch_2023_students.xlsx');
    if (! file_exists($excel2023)) {
        $this->markTestSkipped('2023 Batch Excel file is not present in private storage.');
    }

    $this->seed(RbacSeeder::class);
    $this->seed(AcademicSeeder::class);

    putenv('RUN_BATCH_2022_SEEDER_IN_TESTS=true');
    putenv('RUN_BATCH_2023_SEEDER_IN_TESTS=true');
    $_ENV['RUN_BATCH_2022_SEEDER_IN_TESTS'] = true;
    $_ENV['RUN_BATCH_2023_SEEDER_IN_TESTS'] = true;

    $excel2022 = storage_path('app/private/imports/batch_2022_students.xlsx');
    if (file_exists($excel2022)) {
        $this->seed(Batch2022ImportSeeder::class);
    }

    $this->seed(Batch2023ImportSeeder::class);

    $batch2023 = Batch::where('code', 'BATCH-2023')->firstOrFail();
    $ccCourse = Course::where('code', 'CC')->firstOrFail();
    $pccCourse = Course::where('code', 'PCC')->firstOrFail();
    $mgpCourse = Course::where('code', 'MGP')->firstOrFail();
    $igpCourse = Course::where('code', 'IGP')->firstOrFail();

    expect(Enrollment::where('batch_id', $batch2023->id)->where('course_id', $ccCourse->id)->count())->toBe(253)
        ->and(Enrollment::where('batch_id', $batch2023->id)->where('course_id', $pccCourse->id)->count())->toBe(323)
        ->and(Enrollment::where('batch_id', $batch2023->id)->where('course_id', $mgpCourse->id)->count())->toBe(67)
        ->and(Enrollment::where('batch_id', $batch2023->id)->where('course_id', $igpCourse->id)->count())->toBe(16);

    // Aroshi Bhattacharya appeared twice in PCC 2023 sheet but has 1 enrollment and 1 user
    expect(User::where('email', 'aroshibhattacharya00@gmail.com')->count())->toBe(1);

    // Paramita Malakar & Md Burhan Zaman have both 2022 and 2023 AlumniExamination records under 1 Alumni & 1 User
    $paramita = User::where('email', 'paramita.malakar0911@gmail.com')->firstOrFail();
    expect(User::where('email', 'paramita.malakar0911@gmail.com')->count())->toBe(1)
        ->and($paramita->enrollments()->where('batch_id', $batch2023->id)->count())->toBe(2);

    if (file_exists($excel2022)) {
        $burhan = User::where('email', 'mdburhanzaman@gmail.com')->firstOrFail();
        $burhanAlumni = Alumni::where('user_id', $burhan->id)->firstOrFail();
        expect(AlumniExamination::where('alumni_id', $burhanAlumni->id)->count())->toBe(2)
            ->and($paramita->enrollments()->count())->toBe(5);
    }

    // CSE 2023 Final Selected alumni examinations = 7
    expect(AlumniExamination::where('exam_year', 2023)->count())->toBe(7)
        ->and(StudentEducation::count())->toBeGreaterThan(300)
        ->and(StudentDocument::count())->toBeGreaterThan(200);

    // Idempotent second run
    $usersBefore = User::count();
    $enrollmentsBefore = Enrollment::where('batch_id', $batch2023->id)->count();
    $this->seed(Batch2023ImportSeeder::class);

    expect(User::count())->toBe($usersBefore)
        ->and(Enrollment::where('batch_id', $batch2023->id)->count())->toBe($enrollmentsBefore);

    putenv('RUN_BATCH_2022_SEEDER_IN_TESTS');
    putenv('RUN_BATCH_2023_SEEDER_IN_TESTS');
    unset($_ENV['RUN_BATCH_2022_SEEDER_IN_TESTS'], $_ENV['RUN_BATCH_2023_SEEDER_IN_TESTS']);
});
