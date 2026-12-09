<?php

namespace Database\Seeders;

use App\Models\Batch;
use App\Models\BatchCourse;
use App\Models\Course;
use App\Models\Section;
use App\Models\StudentAddress;
use App\Models\StudentDocument;
use App\Models\StudentEducation;
use App\Models\StudentOtherDetail;
use App\Models\StudentProfile;
use App\Models\UpscAttempt;
use App\Models\User;
use App\Services\AuditLogService;
use Database\Seeders\Concerns\ImportsBatchStudents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

class Batch2023ImportSeeder extends Seeder
{
    use ImportsBatchStudents;

    /**
     * Seed 2023 Batch students across CC, PCC, MGP, IGP, and CSE 2023 Final Selection.
     */
    public function run(): void
    {
        if (app()->runningUnitTests() && ! env('RUN_BATCH_2023_SEEDER_IN_TESTS', false)) {
            return;
        }

        $excelPath = env('BATCH_2023_EXCEL_PATH') ?: storage_path('app/private/imports/batch_2023_students.xlsx');
        if (! is_string($excelPath) || ! file_exists($excelPath)) {
            $this->command?->warn("Batch2023ImportSeeder skipped: Excel file not found at [{$excelPath}].");

            return;
        }

        $adminUser = User::role('Super Administrator')->first() ?? User::first();
        $adminId = $adminUser?->id;

        $spreadsheet = IOFactory::load($excelPath);

        $batch = Batch::firstOrCreate(
            ['code' => 'BATCH-2023'],
            [
                'name' => '2023 Batch',
                'academic_year' => '2023',
                'start_date' => '2022-07-05',
                'end_date' => '2024-02-24',
                'status' => 'completed',
                'description' => 'Academic session for UPSC Civil Services Examination 2023.',
                'max_students' => 700,
            ]
        );
        if (($batch->max_students ?? 0) < 700) {
            $batch->update(['max_students' => 700]);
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

        // 1. Composite Course (CC 2023 Batch)
        $ccSheet = $spreadsheet->getSheetByName('CC 2023 Batch');
        if ($ccSheet) {
            $ccRows = $this->extractNonEmptyRows($ccSheet->toArray(null, true, true, false), 1);
            foreach ($ccRows as $idx => $row) {
                try {
                    $res = $this->importCcRow($row, $batch, $courses['CC'], $batchCourses['CC'], $sectionA, $sectionB, $adminId);
                    $stats[$res === 'created' ? 'cc_created' : 'cc_updated']++;
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::error('Batch2023ImportSeeder CC failed', ['row' => $idx + 2, 'error' => $e->getMessage()]);
                    $this->command?->error('CC Row '.($idx + 2).': '.$e->getMessage());
                }
            }
        }

        // 2. Prelims Crash Course (PCC 2023 Batch)
        $pccSheet = $spreadsheet->getSheetByName('PCC 2023 Batch');
        if ($pccSheet) {
            $pccRows = $this->extractNonEmptyRows($pccSheet->toArray(null, true, true, false), 1);
            foreach ($pccRows as $idx => $row) {
                try {
                    $res = $this->importPccRow($row, $batch, $courses['PCC'], $batchCourses['PCC'], $adminId);
                    $stats[$res === 'created' ? 'pcc_created' : 'pcc_updated']++;
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::error('Batch2023ImportSeeder PCC failed', ['row' => $idx + 2, 'error' => $e->getMessage()]);
                    $this->command?->error('PCC Row '.($idx + 2).': '.$e->getMessage());
                }
            }
        }

        // 3. Mains Guidance Programme (MGP 2023 Batch)
        $mgpSheet = $spreadsheet->getSheetByName('MGP 2023 Batch');
        if ($mgpSheet) {
            $mgpRows = $this->extractNonEmptyRows($mgpSheet->toArray(null, true, true, false), 1);
            foreach ($mgpRows as $idx => $row) {
                try {
                    $res = $this->importMgpRow($row, $batch, $courses['MGP'], $batchCourses['MGP'], $adminId);
                    $stats[$res === 'created' ? 'mgp_created' : 'mgp_updated']++;
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::error('Batch2023ImportSeeder MGP failed', ['row' => $idx + 2, 'error' => $e->getMessage()]);
                    $this->command?->error('MGP Row '.($idx + 2).': '.$e->getMessage());
                }
            }
        }

        // 4. Interview Guidance Programme (IGP 2023 Batch + Final Selected)
        $igpSheet = $spreadsheet->getSheetByName('IGP 2023 Batch');
        if ($igpSheet) {
            $igpRows = $this->extractNonEmptyRows($igpSheet->toArray(null, true, true, false), 1);
            foreach ($igpRows as $idx => $row) {
                try {
                    [$res, $isSelected] = $this->importIgpRow($row, $batch, $courses['IGP'], $batchCourses['IGP'], $adminId);
                    $stats[$res === 'created' ? 'igp_created' : 'igp_updated']++;
                    if ($isSelected) {
                        $stats['success_synced']++;
                    }
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::error('Batch2023ImportSeeder IGP failed', ['row' => $idx + 2, 'error' => $e->getMessage()]);
                    $this->command?->error('IGP Row '.($idx + 2).': '.$e->getMessage());
                }
            }
        }

        AuditLogService::log(
            event: 'batch_2023_seeder_completed',
            description: 'Batch 2023 multi-course import completed.',
            newValues: array_merge(['batch_id' => $batch->id], $stats),
            userId: $adminId
        );

        $this->command?->info(sprintf(
            'Batch2023ImportSeeder finished: CC(%d new, %d updated), PCC(%d new, %d updated), MGP(%d new, %d updated), IGP(%d new, %d updated), FinalSelected(%d synced), Failed(%d).',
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
            'CC' => Course::firstOrCreate(['code' => 'CC'], ['name' => 'Composite Course (CC)', 'category' => 'Classroom', 'fee' => 1000.00, 'fee_type' => 'monthly', 'fee_reserved' => 500.00, 'has_sections' => true, 'identifier_code' => '1', 'status' => 'active']),
            'PCC' => Course::firstOrCreate(['code' => 'PCC'], ['name' => 'Prelims Crash Course (PCC)', 'category' => 'Crash Course', 'fee' => 1500.00, 'fee_type' => 'one_time', 'fee_reserved' => 750.00, 'has_sections' => false, 'identifier_code' => '3', 'status' => 'active']),
            'MGP' => Course::firstOrCreate(['code' => 'MGP'], ['name' => 'Mains Guidance Programme (MGP)', 'category' => 'Guidance', 'fee' => 0.00, 'fee_type' => 'free', 'fee_reserved' => 0.00, 'has_sections' => false, 'identifier_code' => '4', 'status' => 'active']),
            'IGP' => Course::firstOrCreate(['code' => 'IGP'], ['name' => 'Interview Guidance Programme (IGP)', 'category' => 'Interview', 'fee' => 0.00, 'fee_type' => 'free', 'fee_reserved' => 0.00, 'has_sections' => false, 'identifier_code' => '5', 'status' => 'active']),
        ];
    }

    /**
     * @param  array<string, Course>  $courses
     * @return array<string, BatchCourse>
     */
    protected function ensureBatchCourses(Batch $batch, array $courses): array
    {
        $configs = [
            'CC' => ['capacity' => 270, 'start_date' => '2022-07-05', 'end_date' => '2023-05-15', 'fee' => $courses['CC']->fee],
            'PCC' => ['capacity' => 350, 'start_date' => '2023-01-15', 'end_date' => '2023-05-15', 'fee' => $courses['PCC']->fee],
            'MGP' => ['capacity' => 80, 'start_date' => '2023-06-15', 'end_date' => '2023-09-30', 'fee' => 0.00],
            'IGP' => ['capacity' => 40, 'start_date' => '2023-12-15', 'end_date' => '2024-02-24', 'fee' => 0.00],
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
            ['batch_course_id' => $ccBatchCourse->id, 'name' => 'Section A', 'capacity' => 140, 'status' => 'inactive']
        );
        if (($sectionA->capacity ?? 0) < 140) {
            $sectionA->update(['capacity' => 140]);
        }

        $sectionB = Section::firstOrCreate(
            ['batch_id' => $batch->id, 'course_id' => $ccCourse->id, 'code' => '2'],
            ['batch_course_id' => $ccBatchCourse->id, 'name' => 'Section B', 'capacity' => 140, 'status' => 'inactive']
        );
        if (($sectionB->capacity ?? 0) < 140) {
            $sectionB->update(['capacity' => 140]);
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
        $appRollNo = trim((string) ($row[1] ?? ''));
        $category = $this->normalizeCategory((string) ($row[2] ?? ''));
        $name = $this->cleanName((string) ($row[3] ?? ''));
        [$phone, $whatsapp] = $this->parsePhones((string) ($row[4] ?? ''));
        $email = strtolower(trim((string) ($row[5] ?? '')));
        $secCode = strtoupper(trim((string) ($row[6] ?? 'A')));
        $section = $secCode === 'B' ? $sectionB : $sectionA;
        $remarks = $this->cleanText((string) ($row[7] ?? ''));

        if ($name === '' || ($email === '' && $phone === null)) {
            throw new \RuntimeException('Missing required CC student name or contact.');
        }

        return DB::transaction(function () use (
            $slNo, $appRollNo, $category, $name, $phone, $whatsapp, $email, $section, $remarks,
            $batch, $course, $batchCourse, $adminId
        ): string {
            $user = $this->findOrCreateStudent(
                name: $name,
                email: $email ?: null,
                phone: $phone,
                whatsapp: $whatsapp ?: $phone,
                course: $course,
                section: $section,
                academicYear: '2023',
                adminId: $adminId
            );

            $profile = StudentProfile::firstOrNew(['user_id' => $user->id]);
            if ($category && empty($profile->category)) {
                $profile->category = $category;
                $profile->verified_category = $category;
            }
            $profile->save();

            $feeAmount = in_array($category, ['SC', 'ST', 'OBCA', 'OBCB', 'EWS'], true)
                ? (float) ($course->fee_reserved ?? 500.00)
                : (float) ($course->fee ?? 1000.00);

            return $this->upsertEnrollment(
                user: $user,
                batch: $batch,
                course: $course,
                section: $section,
                applicationNo: $appRollNo ?: null,
                rollNo: $slNo ?: null,
                enrolledAt: $batchCourse->start_date?->format('Y-m-d') ?? '2022-07-05',
                completedAt: $batchCourse->end_date?->format('Y-m-d') ?? '2023-05-15',
                feeAmount: $feeAmount,
                feeStatus: 'paid',
                remarks: $remarks ?: 'Imported from 2023 Batch CC sheet',
                adminId: $adminId
            );
        });
    }

    protected function importPccRow(
        array $row,
        Batch $batch,
        Course $course,
        BatchCourse $batchCourse,
        ?int $adminId
    ): string {
        $slNo = trim((string) ($row[0] ?? ''));
        $email = strtolower(trim((string) ($row[1] ?? '')));
        $name = $this->cleanName((string) ($row[2] ?? ''));
        $fatherName = $this->titleCase((string) ($row[3] ?? ''));
        $motherName = $this->titleCase((string) ($row[4] ?? ''));
        $address = $this->cleanText((string) ($row[5] ?? ''));
        $state = $this->titleCase((string) ($row[6] ?? ''));
        $district = $this->titleCase((string) ($row[7] ?? ''));
        [$phone, $whatsapp] = $this->parsePhones((string) ($row[8] ?? ''));
        $dob = $this->parseExcelDate($row[9] ?? null);
        $gender = $this->normalizeGender((string) ($row[10] ?? ''));
        $category = $this->normalizeCategory((string) ($row[11] ?? ''));
        $occupation = $this->cleanText((string) ($row[12] ?? ''));

        $appearedBefore = strtolower(trim((string) ($row[13] ?? ''))) === 'yes';
        $appearedYears = $this->cleanText((string) ($row[14] ?? ''));
        $clearedPrelimsBefore = strtolower(trim((string) ($row[15] ?? ''))) === 'yes';
        $clearedPrelimsYears = $this->cleanText((string) ($row[16] ?? ''));

        if ($name === '' || ($email === '' && $phone === null)) {
            throw new \RuntimeException('Missing required PCC student name or contact.');
        }

        return DB::transaction(function () use (
            $row, $slNo, $email, $name, $fatherName, $motherName, $address, $state, $district,
            $phone, $whatsapp, $dob, $gender, $category, $occupation,
            $appearedBefore, $appearedYears, $clearedPrelimsBefore, $clearedPrelimsYears,
            $batch, $course, $batchCourse, $adminId
        ): string {
            $user = $this->findOrCreateStudent(
                name: $name,
                email: $email ?: null,
                phone: $phone,
                whatsapp: $whatsapp ?: $phone,
                course: $course,
                section: null,
                academicYear: '2023',
                adminId: $adminId,
                guardianName: $fatherName ?: null,
                dob: $dob,
                gender: $gender
            );

            $profile = StudentProfile::firstOrNew(['user_id' => $user->id]);
            if ($fatherName && empty($profile->father_name)) {
                $profile->father_name = Str::limit($fatherName, 150, '');
            }
            if ($motherName && empty($profile->mother_name)) {
                $profile->mother_name = Str::limit($motherName, 150, '');
            }
            if ($dob && empty($profile->dob)) {
                $profile->dob = $dob;
            }
            if ($gender && empty($profile->gender)) {
                $profile->gender = $gender;
            }
            if ($category) {
                $profile->category = $profile->category ?: $category;
                $profile->verified_category = $profile->verified_category ?: $category;
            }
            if ($occupation && empty($profile->occupation)) {
                $profile->occupation = Str::limit($occupation, 150, '');
                $profile->is_working_professional = ! str_contains(strtolower($occupation), 'student')
                    && ! str_contains(strtolower($occupation), 'unemployed')
                    && ! str_contains(strtolower($occupation), 'preparing');
            }
            $pgDegree = $this->cleanText((string) ($row[32] ?? ''));
            $gradDegree = $this->cleanText((string) ($row[27] ?? ''));
            if (empty($profile->highest_edu) && ($pgDegree || $gradDegree)) {
                $profile->highest_edu = Str::limit($pgDegree ?: $gradDegree, 255, '');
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

            // Education Qualifications (10th, 12th, Graduation, Post-Graduation)
            $this->syncPccEducations($user, $row);

            // Previous UPSC Attempts
            $other = StudentOtherDetail::firstOrNew(['user_id' => $user->id]);
            if ($appearedBefore && $appearedYears !== '') {
                preg_match_all('/\b(20\d{2})\b/', $appearedYears, $yearMatches);
                $years = array_unique($yearMatches[1] ?? []);
                preg_match_all('/\b(20\d{2})\b/', $clearedPrelimsYears, $clearedMatches);
                $clearedSet = array_flip($clearedMatches[1] ?? []);

                if (! empty($years)) {
                    $other->attempts_already_given = max((int) $other->attempts_already_given, count($years));
                    foreach ($years as $yr) {
                        UpscAttempt::updateOrCreate(
                            ['user_id' => $user->id, 'exam_year' => (int) $yr],
                            ['prelims_cleared' => $clearedPrelimsBefore && isset($clearedSet[$yr])]
                        );
                    }
                }
            }
            $otherQuals = $this->cleanText((string) ($row[35] ?? ''));
            if ($otherQuals !== '') {
                $dynamic = is_array($other->dynamic_fields) ? $other->dynamic_fields : [];
                $dynamic['other_qualifications'] = $otherQuals;
                $other->dynamic_fields = $dynamic;
            }
            $other->save();

            // Google Drive Documents (fee slip, photo, caste certificate)
            $docMap = [
                'payment_receipt' => trim((string) ($row[36] ?? '')),
                'photo' => trim((string) ($row[37] ?? '')),
                'caste_certificate' => trim((string) ($row[38] ?? '')),
            ];
            foreach ($docMap as $docType => $url) {
                if ($url !== '' && str_starts_with($url, 'http')) {
                    StudentDocument::updateOrCreate(
                        ['user_id' => $user->id, 'type' => $docType],
                        [
                            'file_url' => Str::limit($url, 500, ''),
                            'file_name' => "{$docType}_2023_pcc",
                            'is_active' => true,
                            'uploaded_at' => now(),
                        ]
                    );
                }
            }

            $feeAmount = in_array($category, ['SC', 'ST', 'OBCA', 'OBCB', 'EWS'], true)
                ? (float) ($course->fee_reserved ?? 750.00)
                : (float) ($course->fee ?? 1500.00);

            return $this->upsertEnrollment(
                user: $user,
                batch: $batch,
                course: $course,
                section: null,
                applicationNo: null,
                rollNo: $slNo ?: null,
                enrolledAt: $batchCourse->start_date?->format('Y-m-d') ?? '2023-01-15',
                completedAt: $batchCourse->end_date?->format('Y-m-d') ?? '2023-05-15',
                feeAmount: $feeAmount,
                feeStatus: 'paid',
                remarks: 'Imported from 2023 Batch PCC sheet',
                adminId: $adminId
            );
        });
    }

    protected function syncPccEducations(User $user, array $row): void
    {
        $levels = [
            ['level' => 'Secondary (10th)', 'board' => 17, 'inst' => 18, 'subj' => 19, 'pct' => 20, 'highest' => false],
            ['level' => 'Higher Secondary (12th)', 'board' => 21, 'inst' => 22, 'subj' => 23, 'pct' => 24, 'highest' => false],
            ['level' => 'Graduate', 'board' => 25, 'inst' => 26, 'subj' => 28, 'pct' => 29, 'highest' => empty(trim((string) ($row[32] ?? '')))],
            ['level' => 'Post Graduate', 'board' => 30, 'inst' => 31, 'subj' => 33, 'pct' => 34, 'highest' => true],
        ];

        foreach ($levels as $cfg) {
            $board = $this->cleanText((string) ($row[$cfg['board']] ?? ''));
            $inst = $this->cleanText((string) ($row[$cfg['inst']] ?? ''));
            $subj = $this->cleanText((string) ($row[$cfg['subj']] ?? ''));
            $pct = $this->normalizePercentage($row[$cfg['pct']] ?? null);

            if ($board === '' && $inst === '' && $subj === '' && $pct === null) {
                continue;
            }

            StudentEducation::updateOrCreate(
                ['user_id' => $user->id, 'level' => $cfg['level']],
                [
                    'board_university' => $board ? Str::limit($board, 150, '') : null,
                    'institute' => $inst ? Str::limit($inst, 150, '') : null,
                    'stream_subject' => $subj ? Str::limit($subj, 150, '') : null,
                    'percentage' => $pct,
                    'completion_status' => 'completed',
                    'is_highest' => $cfg['highest'],
                ]
            );
        }
    }

    protected function importMgpRow(
        array $row,
        Batch $batch,
        Course $course,
        BatchCourse $batchCourse,
        ?int $adminId
    ): string {
        $slNo = trim((string) ($row[0] ?? ''));
        $name = $this->cleanName((string) ($row[1] ?? ''));
        $email = strtolower(trim((string) ($row[2] ?? '')));
        [$phone, $whatsapp] = $this->parsePhones((string) ($row[3] ?? ''));
        $upscRollNo = trim((string) ($row[4] ?? ''));
        $optional = $this->cleanText((string) ($row[5] ?? ''));
        $dob = $this->parseExcelDate($row[6] ?? null);
        $gender = $this->normalizeGender((string) ($row[7] ?? ''));
        $category = $this->normalizeCategory((string) ($row[8] ?? ''));
        $statusText = $this->cleanText((string) ($row[9] ?? ''));

        if ($name === '' || ($email === '' && $phone === null)) {
            throw new \RuntimeException('Missing required MGP student name or contact.');
        }

        return DB::transaction(function () use (
            $slNo, $name, $email, $phone, $whatsapp, $upscRollNo, $optional, $dob, $gender, $category, $statusText,
            $batch, $course, $batchCourse, $adminId
        ): string {
            $user = $this->findOrCreateStudent(
                name: $name,
                email: $email ?: null,
                phone: $phone,
                whatsapp: $whatsapp ?: $phone,
                course: $course,
                section: null,
                academicYear: '2023',
                adminId: $adminId,
                upscRollNo: $upscRollNo ?: null,
                dob: $dob,
                gender: $gender
            );

            $profile = StudentProfile::firstOrNew(['user_id' => $user->id]);
            if ($dob && empty($profile->dob)) {
                $profile->dob = $dob;
            }
            if ($gender && empty($profile->gender)) {
                $profile->gender = $gender;
            }
            if ($category && empty($profile->category)) {
                $profile->category = $category;
                $profile->verified_category = $category;
            }
            $profile->save();

            $other = StudentOtherDetail::firstOrNew(['user_id' => $user->id]);
            if ($optional !== '') {
                $other->optional_subject = Str::limit($optional, 150, '');
            }
            $other->year_of_appearing = $other->year_of_appearing ?: 2023;
            $dynamic = is_array($other->dynamic_fields) ? $other->dynamic_fields : [];
            if ($upscRollNo !== '') {
                $dynamic['upsc_roll_no_2023'] = $upscRollNo;
            }
            $other->dynamic_fields = $dynamic;
            $other->save();

            if ($upscRollNo !== '') {
                $attempt = UpscAttempt::firstOrNew(['user_id' => $user->id, 'exam_year' => 2023]);
                $attempt->roll_number = $upscRollNo;
                $attempt->prelims_cleared = true;
                if (stripos($statusText, 'cleared') !== false) {
                    $attempt->mains_cleared = true;
                }
                $attempt->save();
            }

            return $this->upsertEnrollment(
                user: $user,
                batch: $batch,
                course: $course,
                section: null,
                applicationNo: null,
                rollNo: $upscRollNo ?: ($slNo ?: null),
                enrolledAt: $batchCourse->start_date?->format('Y-m-d') ?? '2023-06-15',
                completedAt: $batchCourse->end_date?->format('Y-m-d') ?? '2023-09-30',
                feeAmount: 0.00,
                feeStatus: 'exempted',
                remarks: $statusText ? "MGP 2023 ({$statusText})" : 'Imported from 2023 Batch MGP sheet',
                adminId: $adminId
            );
        });
    }

    /**
     * @return array{0: string, 1: bool}
     */
    protected function importIgpRow(
        array $row,
        Batch $batch,
        Course $course,
        BatchCourse $batchCourse,
        ?int $adminId
    ): array {
        $slNo = trim((string) ($row[0] ?? ''));
        $rank = (int) trim((string) ($row[1] ?? '0'));
        $name = $this->cleanName((string) ($row[2] ?? ''));
        $email = strtolower(trim((string) ($row[3] ?? '')));
        [$phone, $whatsapp] = $this->parsePhones((string) ($row[4] ?? ''));
        $upscRollNo = trim((string) ($row[5] ?? ''));
        $optional = $this->cleanText((string) ($row[6] ?? ''));
        $dob = $this->parseExcelDate($row[7] ?? null);
        $category = $this->normalizeCategory((string) ($row[8] ?? ''));
        $cadrePreference = $this->cleanText((string) ($row[9] ?? ''));
        $selectionStatus = $this->cleanText((string) ($row[10] ?? ''));
        $isSelected = $rank > 0 || stripos($selectionStatus, 'selected') !== false;

        if ($name === '' || ($email === '' && $phone === null)) {
            throw new \RuntimeException('Missing required IGP student name or contact.');
        }

        return DB::transaction(function () use (
            $slNo, $rank, $name, $email, $phone, $whatsapp, $upscRollNo, $optional, $dob, $category,
            $cadrePreference, $selectionStatus, $isSelected, $batch, $course, $batchCourse, $adminId
        ): array {
            $user = $this->findOrCreateStudent(
                name: $name,
                email: $email ?: null,
                phone: $phone,
                whatsapp: $whatsapp ?: $phone,
                course: $course,
                section: null,
                academicYear: '2023',
                adminId: $adminId,
                upscRollNo: $upscRollNo ?: null,
                dob: $dob
            );

            $profile = StudentProfile::firstOrNew(['user_id' => $user->id]);
            if ($dob && empty($profile->dob)) {
                $profile->dob = $dob;
            }
            if ($category && empty($profile->category)) {
                $profile->category = $category;
                $profile->verified_category = $category;
            }
            $profile->save();

            $other = StudentOtherDetail::firstOrNew(['user_id' => $user->id]);
            if ($optional !== '') {
                $other->optional_subject = Str::limit($optional, 150, '');
            }
            $dynamic = is_array($other->dynamic_fields) ? $other->dynamic_fields : [];
            if ($cadrePreference !== '') {
                $dynamic['cadre_preference_2023'] = $cadrePreference;
            }
            $other->dynamic_fields = $dynamic;
            $other->save();

            if ($upscRollNo !== '') {
                UpscAttempt::updateOrCreate(
                    ['user_id' => $user->id, 'exam_year' => 2023],
                    [
                        'roll_number' => $upscRollNo,
                        'prelims_cleared' => true,
                        'mains_cleared' => true,
                        'interview_cleared' => $isSelected,
                    ]
                );
            }

            $res = $this->upsertEnrollment(
                user: $user,
                batch: $batch,
                course: $course,
                section: null,
                applicationNo: null,
                rollNo: $upscRollNo ?: ($slNo ?: null),
                enrolledAt: $batchCourse->start_date?->format('Y-m-d') ?? '2023-12-15',
                completedAt: $batchCourse->end_date?->format('Y-m-d') ?? '2024-02-24',
                feeAmount: 0.00,
                feeStatus: 'exempted',
                remarks: $isSelected ? "IGP 2023 | {$selectionStatus} (AIR {$rank})" : 'Imported from 2023 Batch IGP sheet',
                adminId: $adminId
            );

            if ($isSelected) {
                $this->syncAlumniSelection(
                    user: $user,
                    profile: $profile,
                    examYear: 2023,
                    rank: $rank,
                    upscRollNo: $upscRollNo ?: null,
                    optional: $optional ?: null,
                    cadrePreference: $cadrePreference ?: null,
                    formattedAddress: null,
                    remarks: $selectionStatus ?: 'Final Selected',
                    adminId: $adminId
                );
            }

            return [$res, $isSelected];
        });
    }
}
