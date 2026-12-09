<?php

namespace Database\Seeders;

use App\Models\Alumni;
use App\Models\AlumniCourseBatch;
use App\Models\AlumniExamination;
use App\Models\Batch;
use App\Models\BatchCourse;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Section;
use App\Models\StudentAddress;
use App\Models\StudentEducation;
use App\Models\StudentOtherDetail;
use App\Models\StudentProfile;
use App\Models\UpscAttempt;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\StudentIdGeneratorService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

class Batch2022ImportSeeder extends Seeder
{
    /**
     * Seed 2022 Batch students across CC, PCC, MGP, IGP, and UPSC CSE 2022 Final Selection.
     */
    public function run(): void
    {
        if (app()->runningUnitTests() && ! env('RUN_BATCH_2022_SEEDER_IN_TESTS', false)) {
            return;
        }

        $excelPath = env('BATCH_2022_EXCEL_PATH') ?: storage_path('app/private/imports/batch_2022_students.xlsx');
        if (! is_string($excelPath) || ! file_exists($excelPath)) {
            $this->command?->warn("Batch2022ImportSeeder skipped: Excel file not found at [{$excelPath}].");

            return;
        }

        $adminUser = User::role('Super Administrator')->first() ?? User::first();
        $adminId = $adminUser?->id;

        $spreadsheet = IOFactory::load($excelPath);

        $batch = Batch::firstOrCreate(
            ['code' => 'BATCH-2022'],
            [
                'name' => '2022 Batch',
                'academic_year' => '2022',
                'start_date' => '2021-11-27',
                'end_date' => '2022-05-12',
                'status' => 'completed',
                'description' => 'Academic session for UPSC Civil Services Examination 2022.',
                'max_students' => 300,
            ]
        );
        if (($batch->max_students ?? 0) < 300) {
            $batch->update(['max_students' => 300]);
        }

        $courses = $this->ensureCourses();
        $batchCourses = $this->ensureBatchCourses($batch, $courses);
        [$sectionA, $sectionB] = $this->ensureCcSections($batch, $courses['CC'], $batchCourses['CC']);

        $stats = [
            'cc_created' => 0,
            'cc_updated' => 0,
            'pcc_created' => 0,
            'pcc_updated' => 0,
            'mgp_created' => 0,
            'mgp_updated' => 0,
            'igp_created' => 0,
            'igp_updated' => 0,
            'success_synced' => 0,
            'failed' => 0,
        ];

        // 1. Import Composite Course (CC 2022 Batch)
        $ccSheet = $spreadsheet->getSheetByName('CC 2022 Batch');
        if ($ccSheet) {
            $ccRows = $this->extractNonEmptyRows($ccSheet->toArray(null, true, true, false), 1);
            foreach ($ccRows as $idx => $row) {
                try {
                    $res = $this->importCcRow($row, $batch, $courses['CC'], $batchCourses['CC'], $sectionA, $sectionB, $adminId);
                    $stats[$res === 'created' ? 'cc_created' : 'cc_updated']++;
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::error('Batch2022ImportSeeder CC failed', ['row' => $idx + 2, 'error' => $e->getMessage()]);
                    $this->command?->error('CC Row '.($idx + 2).': '.$e->getMessage());
                }
            }
        }

        // 2. Import Prelims Crash Course (PCC 2022 Batch) if populated
        $pccSheet = $spreadsheet->getSheetByName('PCC 2022 Batch');
        if ($pccSheet) {
            $pccRows = $this->extractNonEmptyRows($pccSheet->toArray(null, true, true, false), 1);
            foreach ($pccRows as $idx => $row) {
                try {
                    $res = $this->importGuidanceRow($row, 'PCC', $batch, $courses['PCC'], $batchCourses['PCC'], $adminId);
                    $stats[$res === 'created' ? 'pcc_created' : 'pcc_updated']++;
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::error('Batch2022ImportSeeder PCC failed', ['row' => $idx + 2, 'error' => $e->getMessage()]);
                    $this->command?->error('PCC Row '.($idx + 2).': '.$e->getMessage());
                }
            }
        }

        // 3. Import Mains Guidance Programme (MGP 2022 Batch)
        $mgpSheet = $spreadsheet->getSheetByName('MGP 2022 Batch');
        if ($mgpSheet) {
            $mgpRows = $this->extractNonEmptyRows($mgpSheet->toArray(null, true, true, false), 1);
            foreach ($mgpRows as $idx => $row) {
                try {
                    $res = $this->importGuidanceRow($row, 'MGP', $batch, $courses['MGP'], $batchCourses['MGP'], $adminId);
                    $stats[$res === 'created' ? 'mgp_created' : 'mgp_updated']++;
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::error('Batch2022ImportSeeder MGP failed', ['row' => $idx + 2, 'error' => $e->getMessage()]);
                    $this->command?->error('MGP Row '.($idx + 2).': '.$e->getMessage());
                }
            }
        }

        // 4. Import Interview Guidance Programme (IGP 2022 Batch)
        $igpSheet = $spreadsheet->getSheetByName('IGP 2022 Batch');
        if ($igpSheet) {
            $igpRows = $this->extractNonEmptyRows($igpSheet->toArray(null, true, true, false), 1);
            foreach ($igpRows as $idx => $row) {
                try {
                    $res = $this->importGuidanceRow($row, 'IGP', $batch, $courses['IGP'], $batchCourses['IGP'], $adminId);
                    $stats[$res === 'created' ? 'igp_created' : 'igp_updated']++;
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::error('Batch2022ImportSeeder IGP failed', ['row' => $idx + 2, 'error' => $e->getMessage()]);
                    $this->command?->error('IGP Row '.($idx + 2).': '.$e->getMessage());
                }
            }
        }

        // 5. Import Final Selection (Success UPSC CSE 2022)
        $successSheet = $spreadsheet->getSheetByName('Success UPSC CSE 2022');
        if ($successSheet) {
            // Row 1 is title banner, Row 2 is header row
            $successRows = $this->extractNonEmptyRows($successSheet->toArray(null, true, true, false), 2);
            foreach ($successRows as $idx => $row) {
                try {
                    $this->importSuccessRow($row, $batch, $courses['IGP'], $batchCourses['IGP'], $adminId);
                    $stats['success_synced']++;
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::error('Batch2022ImportSeeder Success UPSC CSE 2022 failed', ['row' => $idx + 3, 'error' => $e->getMessage()]);
                    $this->command?->error('Success Row '.($idx + 3).': '.$e->getMessage());
                }
            }
        }

        AuditLogService::log(
            event: 'batch_2022_seeder_completed',
            description: 'Batch 2022 multi-course import completed.',
            newValues: array_merge(['batch_id' => $batch->id], $stats),
            userId: $adminId
        );

        $this->command?->info(sprintf(
            'Batch2022ImportSeeder finished: CC(%d new, %d updated), PCC(%d new, %d updated), MGP(%d new, %d updated), IGP(%d new, %d updated), Success(%d synced), Failed(%d).',
            $stats['cc_created'],
            $stats['cc_updated'],
            $stats['pcc_created'],
            $stats['pcc_updated'],
            $stats['mgp_created'],
            $stats['mgp_updated'],
            $stats['igp_created'],
            $stats['igp_updated'],
            $stats['success_synced'],
            $stats['failed']
        ));
    }

    /**
     * @return array<string, Course>
     */
    protected function ensureCourses(): array
    {
        return [
            'CC' => Course::firstOrCreate(
                ['code' => 'CC'],
                [
                    'name' => 'Composite Course (CC)',
                    'category' => 'Classroom',
                    'duration' => '10 Months',
                    'fee' => 1000.00,
                    'fee_type' => 'monthly',
                    'fee_reserved' => 500.00,
                    'has_sections' => true,
                    'identifier_code' => '1',
                    'admit_once_only' => true,
                    'status' => 'active',
                ]
            ),
            'PCC' => Course::firstOrCreate(
                ['code' => 'PCC'],
                [
                    'name' => 'Prelims Crash Course (PCC)',
                    'category' => 'Crash Course',
                    'duration' => '3 Months',
                    'fee' => 1500.00,
                    'fee_type' => 'one_time',
                    'fee_reserved' => 750.00,
                    'has_sections' => false,
                    'identifier_code' => '3',
                    'admit_once_only' => false,
                    'status' => 'active',
                ]
            ),
            'MGP' => Course::firstOrCreate(
                ['code' => 'MGP'],
                [
                    'name' => 'Mains Guidance Programme (MGP)',
                    'category' => 'Guidance',
                    'duration' => '16 Weeks',
                    'fee' => 0.00,
                    'fee_type' => 'free',
                    'fee_reserved' => 0.00,
                    'has_sections' => false,
                    'identifier_code' => '4',
                    'admit_once_only' => false,
                    'status' => 'active',
                ]
            ),
            'IGP' => Course::firstOrCreate(
                ['code' => 'IGP'],
                [
                    'name' => 'Interview Guidance Programme (IGP)',
                    'category' => 'Interview',
                    'duration' => '4 Weeks',
                    'fee' => 0.00,
                    'fee_type' => 'free',
                    'fee_reserved' => 0.00,
                    'has_sections' => false,
                    'identifier_code' => '5',
                    'admit_once_only' => false,
                    'status' => 'active',
                ]
            ),
        ];
    }

    /**
     * @param  array<string, Course>  $courses
     * @return array<string, BatchCourse>
     */
    protected function ensureBatchCourses(Batch $batch, array $courses): array
    {
        $configs = [
            'CC' => ['capacity' => 260, 'start_date' => '2021-11-27', 'end_date' => '2022-05-12', 'fee' => $courses['CC']->fee],
            'PCC' => ['capacity' => 100, 'start_date' => '2022-02-01', 'end_date' => '2022-05-12', 'fee' => $courses['PCC']->fee],
            'MGP' => ['capacity' => 50, 'start_date' => '2022-06-15', 'end_date' => '2022-09-15', 'fee' => 0.00],
            'IGP' => ['capacity' => 50, 'start_date' => '2023-01-15', 'end_date' => '2023-04-30', 'fee' => 0.00],
        ];

        $result = [];
        foreach ($configs as $code => $cfg) {
            $bc = BatchCourse::firstOrCreate(
                ['batch_id' => $batch->id, 'course_id' => $courses[$code]->id],
                [
                    'capacity' => $cfg['capacity'],
                    'fee' => $cfg['fee'],
                    'start_date' => $cfg['start_date'],
                    'end_date' => $cfg['end_date'],
                    'status' => 'completed',
                ]
            );
            if (($bc->capacity ?? 0) < $cfg['capacity']) {
                $bc->update(['capacity' => $cfg['capacity']]);
            }
            $result[$code] = $bc;
        }

        return $result;
    }

    /**
     * @return array{0: Section, 1: Section}
     */
    protected function ensureCcSections(Batch $batch, Course $ccCourse, BatchCourse $ccBatchCourse): array
    {
        $sectionA = Section::firstOrCreate(
            ['batch_id' => $batch->id, 'course_id' => $ccCourse->id, 'code' => '1'],
            [
                'batch_course_id' => $ccBatchCourse->id,
                'name' => 'Section A',
                'capacity' => 135,
                'status' => 'inactive',
            ]
        );
        if (($sectionA->capacity ?? 0) < 135) {
            $sectionA->update(['capacity' => 135]);
        }

        $sectionB = Section::firstOrCreate(
            ['batch_id' => $batch->id, 'course_id' => $ccCourse->id, 'code' => '2'],
            [
                'batch_course_id' => $ccBatchCourse->id,
                'name' => 'Section B',
                'capacity' => 125,
                'status' => 'inactive',
            ]
        );
        if (($sectionB->capacity ?? 0) < 125) {
            $sectionB->update(['capacity' => 125]);
        }

        return [$sectionA, $sectionB];
    }

    protected function importCcRow(
        array $row,
        Batch $batch,
        Course $course,
        BatchCourse $batchCourse,
        Section $sectionA,
        Section $sectionB,
        ?int $adminId
    ): string {
        $slNo = trim((string) ($row[0] ?? ''));
        $secCode = strtoupper(trim((string) ($row[1] ?? 'A')));
        $section = $secCode === 'B' ? $sectionB : $sectionA;
        $name = $this->cleanName((string) ($row[2] ?? ''));
        $regNo = trim((string) ($row[3] ?? ''));
        [$phone, $whatsapp] = $this->parsePhones((string) ($row[4] ?? ''));
        $altMobile = $this->normalizePhone((string) ($row[11] ?? ''));
        $email = strtolower(trim((string) ($row[6] ?? '')));
        $guardian = $this->cleanText((string) ($row[7] ?? ''));
        $address = $this->cleanText((string) ($row[8] ?? ''));
        $state = $this->titleCase((string) ($row[9] ?? ''));
        $district = $this->titleCase((string) ($row[10] ?? ''));
        $category = $this->normalizeCategory((string) ($row[5] ?? ($row[12] ?? '')));
        $highestEdu = $this->cleanText((string) ($row[13] ?? ''));

        if ($name === '' || ($email === '' && $phone === null)) {
            throw new \RuntimeException('Missing required student name or contact identifier.');
        }

        return DB::transaction(function () use (
            $slNo, $section, $name, $regNo, $phone, $whatsapp, $altMobile, $email,
            $guardian, $address, $state, $district, $category, $highestEdu,
            $batch, $course, $batchCourse, $adminId
        ): string {
            $user = $this->findOrCreateStudent(
                name: $name,
                email: $email ?: null,
                phone: $phone,
                whatsapp: $whatsapp ?: $phone,
                course: $course,
                section: $section,
                academicYear: '2022',
                adminId: $adminId,
                guardianName: $guardian ?: null
            );

            // Profile
            $profile = StudentProfile::firstOrNew(['user_id' => $user->id]);
            if (! $profile->exists || empty($profile->father_name)) {
                $profile->father_name = $guardian ?: $profile->father_name;
            }
            if ($category) {
                $profile->category = $category;
                $profile->verified_category = $category;
            }
            if ($highestEdu) {
                $profile->highest_edu = Str::limit($highestEdu, 255, '');
            }
            $profile->save();

            // Addresses
            if ($address || $state || $district) {
                foreach (['permanent', 'correspondence'] as $addrType) {
                    StudentAddress::updateOrCreate(
                        ['user_id' => $user->id, 'address_type' => $addrType],
                        [
                            'address_line1' => Str::limit($address ?: 'N/A', 255, ''),
                            'district' => Str::limit($district ?: '', 100, '') ?: null,
                            'state' => Str::limit($state ?: '', 100, '') ?: null,
                        ]
                    );
                }
            }

            // Highest Education
            if ($highestEdu) {
                StudentEducation::updateOrCreate(
                    ['user_id' => $user->id, 'is_highest' => true],
                    [
                        'level' => $this->inferEducationLevel($highestEdu),
                        'stream_subject' => Str::limit($highestEdu, 150, ''),
                        'completion_status' => 'completed',
                    ]
                );
            }

            // Other details (guardian alternate phone)
            if ($altMobile && $altMobile !== $phone) {
                $other = StudentOtherDetail::firstOrNew(['user_id' => $user->id]);
                $dynamic = is_array($other->dynamic_fields) ? $other->dynamic_fields : [];
                $dynamic['guardian_mobile'] = $altMobile;
                $other->dynamic_fields = $dynamic;
                $other->save();
            }

            // Enrollment
            $feeAmount = in_array($category, ['SC', 'ST', 'OBCA', 'OBCB', 'EWS'], true)
                ? (float) ($course->fee_reserved ?? 500.00)
                : (float) ($course->fee ?? 1000.00);

            return $this->upsertEnrollment(
                user: $user,
                batch: $batch,
                course: $course,
                section: $section,
                applicationNo: $regNo ?: null,
                rollNo: $slNo ?: null,
                enrolledAt: $batchCourse->start_date?->format('Y-m-d') ?? '2021-11-27',
                completedAt: $batchCourse->end_date?->format('Y-m-d') ?? '2022-05-12',
                feeAmount: $feeAmount,
                feeStatus: 'paid',
                remarks: 'Imported from 2022 Batch CC sheet',
                adminId: $adminId
            );
        });
    }

    protected function importGuidanceRow(
        array $row,
        string $courseCode,
        Batch $batch,
        Course $course,
        BatchCourse $batchCourse,
        ?int $adminId
    ): string {
        $isIgp = $courseCode === 'IGP';
        $slNo = trim((string) ($row[0] ?? ''));
        $upscRollNo = trim((string) ($row[1] ?? ''));
        $name = $this->cleanName((string) ($row[2] ?? ''));

        if ($isIgp) {
            $interviewDate = $this->cleanText((string) ($row[3] ?? ''));
            $sourceBatch = $this->cleanText((string) ($row[4] ?? ''));
            [$phone, $whatsapp] = $this->parsePhones((string) ($row[5] ?? ''));
            $email = strtolower(trim((string) ($row[6] ?? '')));
            $optional = $this->cleanText((string) ($row[7] ?? ''));
        } else {
            $interviewDate = null;
            $sourceBatch = $this->cleanText((string) ($row[3] ?? ''));
            [$phone, $whatsapp] = $this->parsePhones((string) ($row[4] ?? ''));
            $email = strtolower(trim((string) ($row[5] ?? '')));
            $optional = $this->cleanText((string) ($row[6] ?? ''));
        }

        if ($name === '' || ($email === '' && $phone === null)) {
            throw new \RuntimeException("Missing required {$courseCode} student name or contact.");
        }

        return DB::transaction(function () use (
            $slNo, $upscRollNo, $name, $interviewDate, $sourceBatch, $phone, $whatsapp, $email, $optional,
            $courseCode, $isIgp, $batch, $course, $batchCourse, $adminId
        ): string {
            $user = $this->findOrCreateStudent(
                name: $name,
                email: $email ?: null,
                phone: $phone,
                whatsapp: $whatsapp ?: $phone,
                course: $course,
                section: null,
                academicYear: '2022',
                adminId: $adminId,
                upscRollNo: $upscRollNo ?: null
            );

            StudentProfile::firstOrCreate(['user_id' => $user->id]);

            // Other details (optional subject + UPSC roll + interview date)
            $other = StudentOtherDetail::firstOrNew(['user_id' => $user->id]);
            if ($optional !== '') {
                $other->optional_subject = Str::limit($optional, 150, '');
            }
            $other->year_of_appearing = $other->year_of_appearing ?: 2022;
            $dynamic = is_array($other->dynamic_fields) ? $other->dynamic_fields : [];
            if ($upscRollNo !== '') {
                $dynamic['upsc_roll_no'] = $upscRollNo;
            }
            if ($sourceBatch !== '' && ! preg_match('/^\d{10}$/', $sourceBatch)) {
                $dynamic[strtolower($courseCode).'_source_batch'] = $sourceBatch;
            }
            if ($interviewDate) {
                $dynamic['igp_interview_date'] = $interviewDate;
            }
            $other->dynamic_fields = $dynamic;
            $other->save();

            // Record UPSC CSE 2022 Attempt milestone
            if ($upscRollNo !== '') {
                $attempt = UpscAttempt::firstOrNew([
                    'user_id' => $user->id,
                    'exam_year' => 2022,
                ]);
                $attempt->roll_number = $upscRollNo;
                $attempt->prelims_cleared = true;
                if ($isIgp) {
                    $attempt->mains_cleared = true;
                }
                $attempt->save();
            }

            $remarksParts = ["Imported from 2022 Batch {$courseCode} sheet"];
            if ($sourceBatch !== '' && ! preg_match('/^\d{10}$/', $sourceBatch)) {
                $remarksParts[] = "Prior Batch: {$sourceBatch}";
            }
            if ($interviewDate) {
                $remarksParts[] = "UPSC Interview: {$interviewDate}";
            }

            return $this->upsertEnrollment(
                user: $user,
                batch: $batch,
                course: $course,
                section: null,
                applicationNo: null,
                rollNo: $upscRollNo ?: ($slNo ?: null),
                enrolledAt: $batchCourse->start_date?->format('Y-m-d') ?? '2022-06-15',
                completedAt: $batchCourse->end_date?->format('Y-m-d') ?? '2023-04-30',
                feeAmount: (float) ($course->fee ?? 0.00),
                feeStatus: ($course->fee_type === 'free' || (float) $course->fee === 0.0) ? 'exempted' : 'paid',
                remarks: implode(' | ', $remarksParts),
                adminId: $adminId
            );
        });
    }

    protected function importSuccessRow(
        array $row,
        Batch $batch,
        Course $igpCourse,
        BatchCourse $igpBatchCourse,
        ?int $adminId
    ): void {
        $rank = (int) trim((string) ($row[0] ?? '0'));
        $upscRollNo = trim((string) ($row[1] ?? ''));
        $name = $this->cleanName((string) ($row[2] ?? ''));
        $interviewDate = $this->cleanText((string) ($row[3] ?? ''));
        $sourceBatch = $this->cleanText((string) ($row[4] ?? ''));
        [$phone, $whatsapp] = $this->parsePhones((string) ($row[5] ?? ''));
        $email = strtolower(trim((string) ($row[6] ?? '')));
        $optional = $this->cleanText((string) ($row[7] ?? ''));
        $address = $this->cleanText((string) ($row[8] ?? ''));
        $postOffice = $this->titleCase((string) ($row[9] ?? ''));
        $city = $this->titleCase((string) ($row[10] ?? ''));
        $district = $this->titleCase((string) ($row[11] ?? ''));
        $state = $this->titleCase((string) ($row[12] ?? ''));
        $pincode = trim((string) ($row[13] ?? ''));

        if ($name === '' || ($email === '' && $phone === null)) {
            return;
        }

        DB::transaction(function () use (
            $rank, $upscRollNo, $name, $interviewDate, $sourceBatch, $phone, $whatsapp, $email,
            $optional, $address, $postOffice, $city, $district, $state, $pincode,
            $batch, $igpCourse, $igpBatchCourse, $adminId
        ): void {
            $user = $this->findOrCreateStudent(
                name: $name,
                email: $email ?: null,
                phone: $phone,
                whatsapp: $whatsapp ?: $phone,
                course: $igpCourse,
                section: null,
                academicYear: '2022',
                adminId: $adminId,
                upscRollNo: $upscRollNo ?: null
            );

            $profile = StudentProfile::firstOrCreate(['user_id' => $user->id]);

            // Update detailed address from Success sheet
            if ($address !== '' || $district !== '' || $state !== '' || $pincode !== '') {
                foreach (['permanent', 'correspondence'] as $addrType) {
                    StudentAddress::updateOrCreate(
                        ['user_id' => $user->id, 'address_type' => $addrType],
                        [
                            'address_line1' => Str::limit($address ?: ($city ?: 'N/A'), 255, ''),
                            'address_line2' => $city && $city !== $district ? Str::limit($city, 255, '') : null,
                            'post_office' => $postOffice ? Str::limit($postOffice, 100, '') : null,
                            'district' => $district ? Str::limit($district, 100, '') : null,
                            'state' => $state ? Str::limit($state, 100, '') : null,
                            'pin_code' => $pincode ? Str::limit($pincode, 20, '') : null,
                        ]
                    );
                }
            }

            // Ensure UPSC attempt marks final selection (all 3 stages cleared)
            if ($upscRollNo !== '') {
                UpscAttempt::updateOrCreate(
                    ['user_id' => $user->id, 'exam_year' => 2022],
                    [
                        'roll_number' => $upscRollNo,
                        'prelims_cleared' => true,
                        'mains_cleared' => true,
                        'interview_cleared' => true,
                    ]
                );
            }

            // Ensure enrollment exists in IGP if they weren't already enrolled
            if (! Enrollment::where('user_id', $user->id)->where('batch_id', $batch->id)->exists()) {
                $this->upsertEnrollment(
                    user: $user,
                    batch: $batch,
                    course: $igpCourse,
                    section: null,
                    applicationNo: null,
                    rollNo: $upscRollNo ?: null,
                    enrolledAt: $igpBatchCourse->start_date?->format('Y-m-d') ?? '2023-01-15',
                    completedAt: $igpBatchCourse->end_date?->format('Y-m-d') ?? '2023-04-30',
                    feeAmount: 0.00,
                    feeStatus: 'exempted',
                    remarks: 'Imported from Success UPSC CSE 2022 sheet',
                    adminId: $adminId
                );
            }

            // Create / update Alumni record
            [$firstName, $lastName] = $this->splitName($user->name ?: $name);
            $formattedAddress = implode(', ', array_filter([$address, $postOffice ? "PO: {$postOffice}" : null, $city, $district, $state, $pincode]));

            $alumni = Alumni::withTrashed()->where('user_id', $user->id)->first();
            if ($alumni && $alumni->trashed()) {
                $alumni->restore();
            }
            if (! $alumni) {
                $alumni = new Alumni(['uuid' => (string) Str::uuid()]);
            }

            $alumni->fill([
                'user_id' => $user->id,
                'student_profile_id' => $profile->id,
                'first_name' => $firstName,
                'last_name' => $lastName ?: '-',
                'full_name' => $user->name ?: $name,
                'email' => $user->email,
                'phone' => $user->phone,
                'alternate_phone' => $user->whatsapp_no !== $user->phone ? $user->whatsapp_no : null,
                'passing_year' => 2022,
                'service_type' => 'UPSC CSE',
                'service_name' => 'UPSC Civil Services Examination 2022',
                'designation' => $rank > 0 ? "UPSC CSE 2022 Qualifier (AIR {$rank})" : 'UPSC CSE 2022 Qualifier',
                'all_india_rank' => $rank > 0 ? $rank : null,
                'exam_year' => 2022,
                'roll_number' => $upscRollNo ?: null,
                'current_address' => $formattedAddress ?: null,
                'permanent_address' => $formattedAddress ?: null,
                'is_verified' => true,
                'status' => Alumni::STATUS_ACTIVE,
                'source' => Alumni::SOURCE_IMPORT,
                'updated_by' => $adminId,
            ]);
            if (! $alumni->exists) {
                $alumni->created_by = $adminId;
            }
            $alumni->save();

            AlumniExamination::updateOrCreate(
                [
                    'alumni_id' => $alumni->id,
                    'examination_name' => 'UPSC CSE',
                    'exam_year' => 2022,
                ],
                [
                    'all_india_rank' => $rank > 0 ? $rank : null,
                    'roll_number' => $upscRollNo ?: null,
                    'optional_subject' => $optional ?: null,
                    'is_primary' => true,
                    'remarks' => implode(' | ', array_filter([
                        $interviewDate ? "Interview: {$interviewDate}" : null,
                        $sourceBatch ? "Batch: {$sourceBatch}" : null,
                    ])) ?: null,
                ]
            );

            // Link all of this student's enrollments to AlumniCourseBatch
            $enrollments = Enrollment::with('course', 'batch')->where('user_id', $user->id)->get();
            foreach ($enrollments as $enr) {
                AlumniCourseBatch::updateOrCreate(
                    [
                        'alumni_id' => $alumni->id,
                        'course_id' => $enr->course_id,
                        'batch_id' => $enr->batch_id,
                    ],
                    [
                        'course_name' => $enr->course?->name ?? 'Course',
                        'batch_name' => $enr->batch?->name ?? '2022 Batch',
                        'enrollment_no' => $enr->enrollment_no,
                        'roll_no' => $enr->roll_no,
                        'academic_year' => $enr->batch?->academic_year ?? '2022',
                        'start_year' => 2022,
                        'completion_year' => 2022,
                        'status' => 'completed',
                    ]
                );
            }
        });
    }

    /**
     * Find an existing student by email, phone, UPSC roll number, or (name + guardian/father name)
     * to preserve uniqueness in users table, or create a new student with 2022-prefixed URN and Student ID.
     */
    protected function findOrCreateStudent(
        string $name,
        ?string $email,
        ?string $phone,
        ?string $whatsapp,
        Course $course,
        ?Section $section,
        string $academicYear,
        ?int $adminId,
        ?string $guardianName = null,
        ?string $upscRollNo = null
    ): User {
        $user = null;
        if ($email) {
            $user = User::withTrashed()->where('email', $email)->first();
        }
        if (! $user && $phone) {
            $user = User::withTrashed()->where('phone', $phone)->first();
        }
        if (! $user && $upscRollNo) {
            $attemptUserId = UpscAttempt::where('exam_year', (int) $academicYear)
                ->where('roll_number', $upscRollNo)
                ->value('user_id');
            if ($attemptUserId) {
                $user = User::withTrashed()->find($attemptUserId);
            }
        }
        if (! $user && $name !== '' && $guardianName) {
            $user = $this->findStudentByNameAndGuardian($name, $guardianName);
        }

        if ($user) {
            if ($user->trashed()) {
                $user->restore();
            }

            $updates = [];
            if (empty($user->urn)) {
                $updates['urn'] = $this->generateUniqueUrn($academicYear);
            }
            if (empty($user->whatsapp_no) && $whatsapp) {
                $updates['whatsapp_no'] = $whatsapp;
            }
            if (! empty($updates)) {
                $user->updateQuietly($updates);
            }
        } else {
            [$firstName, $lastName] = $this->splitName($name);
            $urn = $this->generateUniqueUrn($academicYear);

            $user = User::create([
                'uuid' => (string) Str::uuid(),
                'urn' => $urn,
                'name' => $name,
                'first_name' => $firstName,
                'last_name' => $lastName ?: null,
                'email' => $email ?: ($urn.'@students.sntcssc.in'),
                'phone' => $phone,
                'whatsapp_no' => $whatsapp,
                'status' => 'active',
                'password' => Hash::make($phone ?: ($urn.'@Sntcssc2022')),
                'email_verified_at' => now(),
                'created_by' => $adminId,
            ]);

            // Generate 2022-cohort Student ID BEFORE assigning Student role so UserStudentSyncService preserves it
            StudentIdGeneratorService::generateForEnrollment($user, $course, $section, $academicYear, true);
        }

        if (! $user->hasRole('Student')) {
            $user->assignRole('Student');
        }

        return $user;
    }

    /**
     * Create or update a course-and-batch enrollment without duplicating.
     */
    protected function upsertEnrollment(
        User $user,
        Batch $batch,
        Course $course,
        ?Section $section,
        ?string $applicationNo,
        ?string $rollNo,
        string $enrolledAt,
        string $completedAt,
        float $feeAmount,
        string $feeStatus,
        string $remarks,
        ?int $adminId
    ): string {
        $enrollment = Enrollment::withTrashed()
            ->where('user_id', $user->id)
            ->where('batch_id', $batch->id)
            ->where('course_id', $course->id)
            ->first();

        if ($enrollment) {
            if ($enrollment->trashed()) {
                $enrollment->restore();
            }

            $enrollment->update([
                'section_id' => $section?->id ?? $enrollment->section_id,
                'application_no' => $applicationNo ?: $enrollment->application_no,
                'roll_no' => $rollNo ?: $enrollment->roll_no,
                'status' => Enrollment::STATUS_COMPLETED,
                'completed_at' => $enrollment->completed_at ?? $completedAt,
                'updated_by' => $adminId,
            ]);

            return 'updated';
        }

        $courseStudentId = StudentIdGeneratorService::generateForEnrollment(
            $user,
            $course,
            $section,
            $batch->academic_year,
            empty($user->student_id)
        );

        Enrollment::create([
            'enrollment_no' => Enrollment::generateEnrollmentNo($batch->id, $course->id),
            'application_no' => $applicationNo,
            'user_id' => $user->id,
            'student_id' => $courseStudentId,
            'batch_id' => $batch->id,
            'course_id' => $course->id,
            'section_id' => $section?->id,
            'roll_no' => $rollNo,
            'enrolled_at' => $enrolledAt,
            'completed_at' => $completedAt,
            'status' => Enrollment::STATUS_COMPLETED,
            'fee_amount' => $feeAmount,
            'fee_status' => $feeStatus,
            'remarks' => $remarks,
            'created_by' => $adminId,
        ]);

        return 'created';
    }

    /**
     * Generate a 14-digit unique URN prefixed with the batch year (e.g. 20220101000001).
     */
    protected function generateUniqueUrn(string $academicYear): string
    {
        $year = preg_match('/^(\d{4})/', $academicYear, $m) ? $m[1] : '2022';
        $prefix = $year.'0101';

        $latest = User::withTrashed()
            ->where('urn', 'like', $prefix.'%')
            ->orderByRaw('LENGTH(urn) DESC, urn DESC')
            ->value('urn');

        $seq = 1;
        if ($latest && strlen($latest) > strlen($prefix)) {
            $tail = substr($latest, strlen($prefix));
            if (is_numeric($tail)) {
                $seq = ((int) $tail) + 1;
            }
        }

        do {
            $candidate = $prefix.str_pad((string) $seq, 6, '0', STR_PAD_LEFT);
            $exists = User::withTrashed()->where('urn', $candidate)->exists();
            if ($exists) {
                $seq++;
            }
        } while ($exists);

        return $candidate;
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     * @return array<int, array<int, mixed>>
     */
    protected function extractNonEmptyRows(array $rows, int $headerRowCount = 1): array
    {
        $sliced = array_slice($rows, $headerRowCount);

        return array_values(array_filter(
            $sliced,
            fn (array $row): bool => ! empty(array_filter($row, fn ($v) => $v !== null && trim((string) $v) !== ''))
        ));
    }

    /**
     * Extract primary 10-digit phone and optional WhatsApp number from raw cell.
     *
     * @return array{0: string|null, 1: string|null}
     */
    protected function parsePhones(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [null, null];
        }

        if (preg_match_all('/(?:\+?91[\s-]*)?([6-9]\d{9})/', $raw, $matches) && ! empty($matches[1])) {
            $primary = $matches[1][0];
            $secondary = $matches[1][1] ?? null;

            return [$primary, $secondary];
        }

        $digits = preg_replace('/\D/', '', $raw);
        if (strlen($digits) >= 10) {
            return [substr($digits, -10), null];
        }

        return [null, null];
    }

    protected function normalizePhone(string $raw): ?string
    {
        [$primary] = $this->parsePhones($raw);

        return $primary;
    }

    protected function normalizeCategory(string $raw): ?string
    {
        $upper = strtoupper(trim($raw));
        if ($upper === '') {
            return null;
        }

        return match (true) {
            in_array($upper, ['GEN', 'GENERAL', 'UR', 'UNRESERVED'], true) => 'UR',
            in_array($upper, ['OBC-A', 'OBCA', 'OBC A'], true) => 'OBCA',
            in_array($upper, ['OBC-B', 'OBCB', 'OBC B'], true) => 'OBCB',
            $upper === 'SC' => 'SC',
            $upper === 'ST' => 'ST',
            $upper === 'EWS' => 'EWS',
            default => Str::limit($upper, 20, ''),
        };
    }

    protected function inferEducationLevel(string $raw): string
    {
        $lower = strtolower($raw);

        return match (true) {
            str_contains($lower, 'phd') || str_contains($lower, 'ph.d') => 'Doctorate',
            str_contains($lower, 'master') || str_contains($lower, 'm.a') || str_contains($lower, 'm.sc') || str_contains($lower, 'm.com') || str_contains($lower, 'm.tech') || str_contains($lower, 'll.m') || str_contains($lower, 'pg') => 'Post Graduate',
            str_contains($lower, 'hs') || str_contains($lower, '12') || str_contains($lower, 'higher secondary') => 'Higher Secondary',
            default => 'Graduate',
        };
    }

    protected function cleanName(string $raw): string
    {
        $cleaned = preg_replace('/\s+/', ' ', trim($raw));

        return $this->titleCase($cleaned ?? '');
    }

    protected function cleanText(string $raw): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $raw));
    }

    protected function titleCase(string $raw): string
    {
        $cleaned = $this->cleanText($raw);
        if ($cleaned === '') {
            return '';
        }

        return Str::title(strtolower($cleaned));
    }

    /**
     * Fallback deduplication: match an existing student by normalized full name (or first + last name)
     * combined with normalized guardian/father name.
     */
    protected function findStudentByNameAndGuardian(string $name, string $guardianName): ?User
    {
        $normName = $this->normalizePersonName($name);
        $normGuardian = $this->normalizePersonName($guardianName);

        if ($normName === '' || $normGuardian === '') {
            return null;
        }

        $candidates = User::withTrashed()
            ->with('studentProfile')
            ->where(function ($q) use ($normName): void {
                $q->whereRaw('LOWER(TRIM(name)) = ?', [$normName])
                    ->orWhereRaw("LOWER(TRIM(CONCAT_WS(' ', first_name, last_name))) = ?", [$normName]);
            })
            ->get();

        foreach ($candidates as $candidate) {
            $fatherName = $candidate->studentProfile?->father_name;
            if ($fatherName && $this->normalizePersonName($fatherName) === $normGuardian) {
                return $candidate;
            }
        }

        return null;
    }

    protected function normalizePersonName(string $raw): string
    {
        $lower = strtolower(trim($raw));
        // Strip common honorifics/prefixes at the start of guardian/student names
        $stripped = preg_replace('/^(?:mr|mrs|ms|dr|late|shri|sri|smt|prof|md)\.?\s+/i', '', $lower) ?? $lower;

        return trim((string) preg_replace('/\s+/', ' ', $stripped));
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function splitName(string $fullName): array
    {
        $parts = explode(' ', trim($fullName), 2);

        return [$parts[0] ?? $fullName, $parts[1] ?? ''];
    }
}
