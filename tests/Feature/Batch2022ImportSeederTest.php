<?php

use App\Models\Alumni;
use App\Models\AlumniCourseBatch;
use App\Models\AlumniExamination;
use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Database\Seeders\AcademicSeeder;
use Database\Seeders\Batch2022ImportSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Database\QueryException;

test('batch 2022 seeder imports unique students, multi-course enrollments, and upsc 2022 alumni idempotently', function () {
    $excelPath = storage_path('app/private/imports/batch_2022_students.xlsx');
    if (! file_exists($excelPath)) {
        $this->markTestSkipped('2022 Batch Excel file is not present in private storage.');
    }

    $this->seed(RbacSeeder::class);
    $this->seed(AcademicSeeder::class);

    putenv('RUN_BATCH_2022_SEEDER_IN_TESTS=true');
    $_ENV['RUN_BATCH_2022_SEEDER_IN_TESTS'] = true;

    $this->seed(Batch2022ImportSeeder::class);

    $batch2022 = Batch::where('code', 'BATCH-2022')->firstOrFail();

    // 245 CC + 14 additional MGP/IGP (Paramita Malakar is shared across CC, MGP, IGP) = 259 unique students
    expect(User::role('Student')->count())->toBe(259);

    // Course-wise enrollments: 245 CC, 15 MGP, 15 IGP
    $ccCourse = Course::where('code', 'CC')->firstOrFail();
    $mgpCourse = Course::where('code', 'MGP')->firstOrFail();
    $igpCourse = Course::where('code', 'IGP')->firstOrFail();

    expect(Enrollment::where('batch_id', $batch2022->id)->where('course_id', $ccCourse->id)->count())->toBe(245)
        ->and(Enrollment::where('batch_id', $batch2022->id)->where('course_id', $mgpCourse->id)->count())->toBe(15)
        ->and(Enrollment::where('batch_id', $batch2022->id)->where('course_id', $igpCourse->id)->count())->toBe(15);

    // Paramita Malakar appears once in users table but has 3 enrollments (CC, MGP, IGP)
    $paramita = User::where('email', 'paramita.malakar0911@gmail.com')->firstOrFail();
    expect($paramita->enrollments()->where('batch_id', $batch2022->id)->count())->toBe(3)
        ->and(str_starts_with((string) $paramita->student_id, '2022'))->toBeTrue()
        ->and(str_starts_with((string) $paramita->urn, '2022'))->toBeTrue();

    // 7 successful UPSC CSE 2022 alumni records
    expect(Alumni::count())->toBe(7)
        ->and(AlumniExamination::where('exam_year', 2022)->count())->toBe(7)
        ->and(AlumniCourseBatch::count())->toBeGreaterThanOrEqual(14);

    // Idempotent second run produces exact same counts
    $this->seed(Batch2022ImportSeeder::class);
    expect(User::role('Student')->count())->toBe(259)
        ->and(Enrollment::where('batch_id', $batch2022->id)->count())->toBe(275)
        ->and(Alumni::count())->toBe(7);

    // Database-level uniqueness prevents duplicate (user_id, batch_id, course_id) enrollment
    expect(fn () => Enrollment::create([
        'enrollment_no' => 'EN-2022-CC-9999',
        'user_id' => $paramita->id,
        'student_id' => $paramita->student_id,
        'batch_id' => $batch2022->id,
        'course_id' => $ccCourse->id,
        'enrolled_at' => '2021-11-27',
        'status' => Enrollment::STATUS_COMPLETED,
    ]))->toThrow(QueryException::class);

    // Fallback deduplication: matching by student name + guardian/father name when email & phone differ
    $anwesha = User::where('email', 'anweshabiswas97@gmail.com')->firstOrFail();
    $seeder = new class extends Batch2022ImportSeeder
    {
        public function matchByNameAndGuardian(string $name, string $guardian, Course $course, ?Section $section): User
        {
            return $this->findOrCreateStudent(
                name: $name,
                email: 'different.email@example.com',
                phone: '9999988888',
                whatsapp: '9999988888',
                course: $course,
                section: $section,
                academicYear: '2022',
                adminId: null,
                guardianName: $guardian
            );
        }
    };

    $matched = $seeder->matchByNameAndGuardian('ANWESHA BISWAS', 'Mr. Tarit Kumar Biswas', $ccCourse, null);
    expect($matched->id)->toBe($anwesha->id)
        ->and(User::role('Student')->count())->toBe(259);

    putenv('RUN_BATCH_2022_SEEDER_IN_TESTS');
    unset($_ENV['RUN_BATCH_2022_SEEDER_IN_TESTS']);
});
