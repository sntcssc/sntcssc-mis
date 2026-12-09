<?php

namespace Database\Seeders;

use App\Models\Batch;
use App\Models\BatchCourse;
use App\Models\Course;
use App\Models\Enrollment;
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

class Batch2026ImportSeeder extends Seeder
{
    use ImportsBatchStudents;

    /**
     * Seed 2026 Batch students across CC, PCC, MGP, and IGP.
     */
    public function run(): void
    {
        if (app()->runningUnitTests() && ! env('RUN_BATCH_2026_SEEDER_IN_TESTS', false)) {
            return;
        }

        $excelPath = env('BATCH_2026_EXCEL_PATH') ?: storage_path('app/private/imports/batch_2026_students.xlsx');
        if (! is_string($excelPath) || ! file_exists($excelPath)) {
            $this->command?->warn("Batch2026ImportSeeder skipped: Excel file not found at [{$excelPath}].");

            return;
        }

        $adminUser = User::role('Super Administrator')->first() ?? User::first();
        $adminId = $adminUser?->id;

        $spreadsheet = IOFactory::load($excelPath);

        $batch = Batch::firstOrCreate(
            ['code' => 'BATCH-2026'],
            [
                'name' => '2026 Batch',
                'academic_year' => '2026',
                'start_date' => '2025-07-11',
                'end_date' => '2027-02-28',
                'status' => 'active',
                'description' => 'Academic session for UPSC Civil Services Examination 2026.',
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
            'failed' => 0,
        ];

        // 1. Composite Course (CC 2026 Batch)
        $ccSheet = $spreadsheet->getSheetByName('CC 2026 Batch');
        if ($ccSheet) {
            $ccRows = $this->extractNonEmptyRows($ccSheet->toArray(null, true, true, false), 1);
            foreach ($ccRows as $idx => $row) {
                try {
                    $res = $this->importCcRow($row, $batch, $courses['CC'], $batchCourses['CC'], $sectionA, $sectionB, $adminId);
                    $stats[$res === 'created' ? 'cc_created' : 'cc_updated']++;
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::error('Batch2026ImportSeeder CC failed', ['row' => $idx + 2, 'error' => $e->getMessage()]);
                    $this->command?->error('CC Row '.($idx + 2).': '.$e->getMessage());
                }
            }
        }

        // 2. Prelims Crash Course (PCC 2026 Batch)
        $pccSheet = $spreadsheet->getSheetByName('PCC 2026 Batch');
        if ($pccSheet) {
            $pccRows = $this->extractNonEmptyRows($pccSheet->toArray(null, true, true, false), 1);
            foreach ($pccRows as $idx => $row) {
                try {
                    $res = $this->importPccRow($row, $batch, $courses['PCC'], $batchCourses['PCC'], $adminId);
                    $stats[$res === 'created' ? 'pcc_created' : 'pcc_updated']++;
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::error('Batch2026ImportSeeder PCC failed', ['row' => $idx + 2, 'error' => $e->getMessage()]);
                    $this->command?->error('PCC Row '.($idx + 2).': '.$e->getMessage());
                }
            }
        }

        // 3. Mains Guidance Programme (MGP 2026 Batch)
        $mgpSheet = $spreadsheet->getSheetByName('MGP 2026 Batch');
        if ($mgpSheet) {
            $mgpRows = $this->extractNonEmptyRows($mgpSheet->toArray(null, true, true, false), 1);
            foreach ($mgpRows as $idx => $row) {
                try {
                    $res = $this->importMgpRow($row, $batch, $courses['MGP'], $batchCourses['MGP'], $adminId);
                    $stats[$res === 'created' ? 'mgp_created' : 'mgp_updated']++;
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::error('Batch2026ImportSeeder MGP failed', ['row' => $idx + 2, 'error' => $e->getMessage()]);
                    $this->command?->error('MGP Row '.($idx + 2).': '.$e->getMessage());
                }
            }
        }

        // 4. Interview Guidance Programme (IGP 2026 Batch)
        $igpSheet = $spreadsheet->getSheetByName('IGP 2026 Batch');
        if ($igpSheet) {
            $igpRows = $this->extractNonEmptyRows($igpSheet->toArray(null, true, true, false), 1);
            foreach ($igpRows as $idx => $row) {
                try {
                    $res = $this->importIgpRow($row, $batch, $courses['IGP'], $batchCourses['IGP'], $adminId);
                    if ($res === 'created' || $res === 'updated') {
                        $stats[$res === 'created' ? 'igp_created' : 'igp_updated']++;
                    }
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::error('Batch2026ImportSeeder IGP failed', ['row' => $idx + 2, 'error' => $e->getMessage()]);
                    $this->command?->error('IGP Row '.($idx + 2).': '.$e->getMessage());
                }
            }
        }

        AuditLogService::log(
            event: 'batch_2026_seeder_completed',
            description: 'Batch 2026 multi-course import completed.',
            newValues: array_merge(['batch_id' => $batch->id], $stats),
            userId: $adminId
        );

        $this->command?->info(sprintf(
            'Batch2026ImportSeeder finished: CC(%d new, %d updated), PCC(%d new, %d updated), MGP(%d new, %d updated), IGP(%d new, %d updated), Failed(%d).',
            $stats['cc_created'],
            $stats['cc_updated'],
            $stats['pcc_created'],
            $stats['pcc_updated'],
            $stats['mgp_created'],
            $stats['mgp_updated'],
            $stats['igp_created'],
            $stats['igp_updated'],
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
            'CC' => ['capacity' => 300, 'start_date' => '2025-07-11', 'end_date' => '2026-06-30', 'fee' => $courses['CC']->fee],
            'PCC' => ['capacity' => 300, 'start_date' => '2025-11-25', 'end_date' => '2026-05-31', 'fee' => $courses['PCC']->fee],
            'MGP' => ['capacity' => 80, 'start_date' => '2026-06-15', 'end_date' => '2026-09-30', 'fee' => 0.00],
            'IGP' => ['capacity' => 40, 'start_date' => '2027-01-05', 'end_date' => '2027-02-28', 'fee' => 0.00],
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
                    'status' => 'active',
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
            ['batch_course_id' => $ccBatchCourse->id, 'name' => 'Section A', 'capacity' => 150, 'status' => 'active']
        );
        if (($sectionA->capacity ?? 0) < 150) {
            $sectionA->update(['capacity' => 150]);
        }

        $sectionB = Section::firstOrCreate(
            ['batch_id' => $batch->id, 'course_id' => $ccCourse->id, 'code' => '2'],
            ['batch_course_id' => $ccBatchCourse->id, 'name' => 'Section B', 'capacity' => 150, 'status' => 'active']
        );
        if (($sectionB->capacity ?? 0) < 150) {
            $sectionB->update(['capacity' => 150]);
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
        $appNo = trim((string) ($row[1] ?? ''));
        $rollNo = trim((string) ($row[2] ?? ''));
        $excelStudentId = trim((string) ($row[7] ?? ''));
        $secCode = strtoupper(trim((string) ($row[8] ?? 'A')));
        $section = $secCode === 'B' ? $sectionB : $sectionA;
        $name = $this->cleanName((string) ($row[9] ?? ''));
        $category = $this->normalizeCategory((string) ($row[10] ?? ''));
        $gender = $this->normalizeGender((string) ($row[11] ?? ''));
        [$email, $altEmails] = $this->parseEmails((string) ($row[12] ?? ''));
        [$phone, $whatsapp] = $this->parsePhones((string) ($row[13] ?? ''));
        $dob = $this->parseExcelDate($row[14] ?? null);
        $feeAmount = (float) preg_replace('/[^0-9.]/', '', (string) ($row[15] ?? '0'));
        $txDate = $this->parseExcelDate($row[17] ?? null);
        $formUrl = trim((string) ($row[19] ?? ''));
        $payUrl = trim((string) ($row[20] ?? ''));
        $selectionType = $this->cleanText((string) ($row[24] ?? ''));
        $remarks = $this->cleanText((string) ($row[23] ?? ($row[26] ?? '')));

        if ($name === '' || ($email === null && $phone === null)) {
            throw new \RuntimeException('Missing required CC student name or contact.');
        }

        return DB::transaction(function () use (
            $appNo, $rollNo, $excelStudentId, $section, $name, $category, $gender,
            $email, $altEmails, $phone, $whatsapp, $dob, $feeAmount, $txDate,
            $formUrl, $payUrl, $selectionType, $remarks,
            $batch, $course, $batchCourse, $adminId
        ): string {
            $user = $this->findOrCreateStudent(
                name: $name,
                email: $email,
                phone: $phone,
                whatsapp: $whatsapp ?: $phone,
                course: $course,
                section: $section,
                academicYear: '2026',
                adminId: $adminId,
                dob: $dob,
                gender: $gender,
                alternateEmails: $altEmails
            );

            $profile = StudentProfile::firstOrNew(['user_id' => $user->id]);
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
            $profile->save();

            $docMap = [
                'admission_form' => $formUrl,
                'payment_receipt' => $payUrl,
            ];
            foreach ($docMap as $docType => $url) {
                if ($url !== '' && str_starts_with($url, 'http') && ! str_ends_with($url, '/storage/')) {
                    StudentDocument::updateOrCreate(
                        ['user_id' => $user->id, 'type' => $docType],
                        [
                            'file_url' => Str::limit($url, 500, ''),
                            'file_name' => "{$docType}_2026_cc",
                            'is_active' => true,
                            'uploaded_at' => now(),
                        ]
                    );
                }
            }

            $resolvedFee = $feeAmount > 0
                ? $feeAmount
                : (in_array($category, ['SC', 'ST', 'OBCA', 'OBCB', 'EWS'], true) ? (float) ($course->fee_reserved ?? 500.00) : (float) ($course->fee ?? 1000.00));

            $remarksParts = ['Imported from 2026 Batch CC sheet'];
            if ($selectionType) {
                $remarksParts[] = $selectionType;
            }
            if ($remarks && strtoupper($remarks) !== 'NA') {
                $remarksParts[] = $remarks;
            }

            return $this->upsertEnrollment(
                user: $user,
                batch: $batch,
                course: $course,
                section: $section,
                applicationNo: $appNo ?: null,
                rollNo: $rollNo ?: null,
                enrolledAt: $txDate ?: ($batchCourse->start_date?->format('Y-m-d') ?? '2025-07-11'),
                completedAt: $batchCourse->end_date?->format('Y-m-d') ?? '2026-06-30',
                feeAmount: $resolvedFee,
                feeStatus: 'paid',
                remarks: implode(' | ', $remarksParts),
                adminId: $adminId,
                preferredStudentId: $excelStudentId ?: null,
                status: Enrollment::STATUS_ACTIVE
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
        $name = $this->cleanName((string) ($row[1] ?? ''));
        $pccAppNo = trim((string) ($row[2] ?? ''));
        [$email, $altEmails] = $this->parseEmails((string) ($row[4] ?? ''));
        [$phone] = $this->parsePhones((string) ($row[5] ?? ''));
        $whatsapp = $this->normalizePhone((string) ($row[6] ?? '')) ?: $phone;
        $dob = $this->parseExcelDate($row[7] ?? null);
        $gender = $this->normalizeGender((string) ($row[8] ?? ''));
        $category = $this->normalizeCategory((string) ($row[9] ?? ''));
        $fatherName = $this->titleCase((string) ($row[10] ?? ''));
        $motherName = $this->titleCase((string) ($row[11] ?? ''));
        $state = $this->titleCase((string) ($row[12] ?? ''));
        $district = $this->titleCase((string) ($row[13] ?? ''));
        $address = $this->cleanText((string) ($row[14] ?? ''));
        $occupation = $this->cleanText((string) ($row[15] ?? ''));
        $feeAmount = (float) preg_replace('/[^0-9.]/', '', (string) ($row[43] ?? '0'));
        $paymentDate = $this->parseExcelDate($row[44] ?? null);

        if ($name === '' || ($email === null && $phone === null)) {
            throw new \RuntimeException('Missing required PCC student name or contact.');
        }

        return DB::transaction(function () use (
            $row, $slNo, $name, $pccAppNo, $email, $altEmails, $phone, $whatsapp, $dob, $gender, $category,
            $fatherName, $motherName, $state, $district, $address, $occupation, $feeAmount, $paymentDate,
            $batch, $course, $batchCourse, $adminId
        ): string {
            $user = $this->findOrCreateStudent(
                name: $name,
                email: $email,
                phone: $phone,
                whatsapp: $whatsapp,
                course: $course,
                section: null,
                academicYear: '2026',
                adminId: $adminId,
                guardianName: $fatherName ?: null,
                dob: $dob,
                gender: $gender,
                alternateEmails: $altEmails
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
                    && strtoupper($occupation) !== 'NONE';
            }
            $pgDegree = $this->cleanText((string) ($row[34] ?? ''));
            $gradDegree = $this->cleanText((string) ($row[28] ?? ''));
            if (empty($profile->highest_edu) && ($pgDegree || $gradDegree)) {
                $profile->highest_edu = Str::limit($pgDegree ?: $gradDegree, 100, '');
            }
            $profile->save();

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

            $this->syncPccEducations($user, $row);

            $other = StudentOtherDetail::firstOrNew(['user_id' => $user->id]);
            $appearedBefore = strtolower(trim((string) ($row[39] ?? ''))) === 'yes';
            $appearedYears = $this->cleanText((string) ($row[40] ?? ''));
            $clearedPrelims = strtolower(trim((string) ($row[41] ?? ''))) === 'yes';
            $clearedYears = $this->cleanText((string) ($row[42] ?? ''));
            if ($appearedBefore && $appearedYears !== '') {
                preg_match_all('/\b(20\d{2})\b/', $appearedYears, $ym);
                preg_match_all('/\b(20\d{2})\b/', $clearedYears, $cm);
                $clearedSet = array_flip($cm[1] ?? []);
                $years = array_unique($ym[1] ?? []);
                if (! empty($years)) {
                    $other->attempts_already_given = max((int) $other->attempts_already_given, count($years));
                    foreach ($years as $yr) {
                        UpscAttempt::updateOrCreate(
                            ['user_id' => $user->id, 'exam_year' => (int) $yr],
                            ['prelims_cleared' => $clearedPrelims && isset($clearedSet[$yr])]
                        );
                    }
                }
            }
            $other->save();

            $docMap = [
                'payment_receipt' => trim((string) ($row[46] ?? '')),
                'photo' => trim((string) ($row[47] ?? '')),
                'caste_certificate' => trim((string) ($row[48] ?? '')),
            ];
            foreach ($docMap as $docType => $url) {
                if ($url !== '' && str_starts_with($url, 'http')) {
                    StudentDocument::updateOrCreate(
                        ['user_id' => $user->id, 'type' => $docType],
                        [
                            'file_url' => Str::limit($url, 500, ''),
                            'file_name' => "{$docType}_2026_pcc",
                            'is_active' => true,
                            'uploaded_at' => now(),
                        ]
                    );
                }
            }

            $resolvedFee = $feeAmount > 0
                ? $feeAmount
                : (in_array($category, ['SC', 'ST', 'OBCA', 'OBCB', 'EWS'], true) ? (float) ($course->fee_reserved ?? 750.00) : (float) ($course->fee ?? 1500.00));

            return $this->upsertEnrollment(
                user: $user,
                batch: $batch,
                course: $course,
                section: null,
                applicationNo: $pccAppNo ?: null,
                rollNo: $slNo ?: null,
                enrolledAt: $paymentDate ?: ($batchCourse->start_date?->format('Y-m-d') ?? '2025-11-25'),
                completedAt: $batchCourse->end_date?->format('Y-m-d') ?? '2026-05-31',
                feeAmount: $resolvedFee,
                feeStatus: 'paid',
                remarks: 'Imported from 2026 Batch PCC sheet',
                adminId: $adminId,
                status: Enrollment::STATUS_ACTIVE
            );
        });
    }

    protected function syncPccEducations(User $user, array $row): void
    {
        $levels = [
            ['level' => 'Secondary (10th)', 'board' => 16, 'inst' => 17, 'subj' => 18, 'pct' => 19, 'cgpa' => 20, 'highest' => false],
            ['level' => 'Higher Secondary (12th)', 'board' => 21, 'inst' => 22, 'subj' => 23, 'pct' => 24, 'cgpa' => 25, 'highest' => false],
            ['level' => 'Graduate', 'board' => 26, 'inst' => 27, 'subj' => 29, 'pct' => 30, 'cgpa' => 31, 'highest' => empty(trim((string) ($row[34] ?? '')))],
            ['level' => 'Post Graduate', 'board' => 32, 'inst' => 33, 'subj' => 35, 'pct' => 36, 'cgpa' => 37, 'highest' => true],
        ];

        foreach ($levels as $cfg) {
            $board = $this->cleanText((string) ($row[$cfg['board']] ?? ''));
            $inst = $this->cleanText((string) ($row[$cfg['inst']] ?? ''));
            $subj = $this->cleanText((string) ($row[$cfg['subj']] ?? ''));
            $pct = $this->normalizePercentage($row[$cfg['pct']] ?? null);
            $cgpaRaw = trim((string) ($row[$cfg['cgpa']] ?? ''));
            $cgpaVal = is_numeric($cgpaRaw) ? round((float) $cgpaRaw, 2) : null;
            $cgpa = ($cgpaVal !== null && $cgpaVal > 0 && $cgpaVal <= 10.0) ? $cgpaVal : null;
            $marksObtained = ($cgpaVal !== null && $cgpaVal > 10.0 && $cgpaVal <= 2000) ? (int) round($cgpaVal) : null;

            if ($board === '' && $inst === '' && $pct === null && $cgpa === null) {
                continue;
            }

            StudentEducation::updateOrCreate(
                ['user_id' => $user->id, 'level' => $cfg['level']],
                [
                    'board_university' => $board ? Str::limit($board, 150, '') : null,
                    'institute' => $inst ? Str::limit($inst, 150, '') : null,
                    'stream_subject' => $subj ? Str::limit($subj, 150, '') : null,
                    'percentage' => $pct,
                    'cgpa' => $cgpa,
                    'marks_obtained' => $marksObtained,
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
        $excelStudentId = trim((string) ($row[1] ?? ''));
        $name = $this->cleanName((string) ($row[2] ?? ''));
        $priorBatch = $this->cleanText((string) ($row[3] ?? ''));
        $priorCourse = $this->cleanText((string) ($row[4] ?? ''));
        [$email, $altEmails] = $this->parseEmails((string) ($row[5] ?? ''));
        [$phone, $whatsapp] = $this->parsePhones((string) ($row[6] ?? ''));
        $upscRollNo = trim((string) ($row[7] ?? ''));
        $optional = $this->cleanText((string) ($row[8] ?? ''));
        $mainsQualified = strtolower(trim((string) ($row[11] ?? ''))) === 'yes';

        if ($name === '' || ($email === null && $phone === null)) {
            throw new \RuntimeException('Missing required MGP student name or contact.');
        }

        return DB::transaction(function () use (
            $slNo, $excelStudentId, $name, $priorBatch, $priorCourse, $email, $altEmails,
            $phone, $whatsapp, $upscRollNo, $optional, $mainsQualified,
            $batch, $course, $batchCourse, $adminId
        ): string {
            $user = $this->findOrCreateStudent(
                name: $name,
                email: $email,
                phone: $phone,
                whatsapp: $whatsapp ?: $phone,
                course: $course,
                section: null,
                academicYear: '2026',
                adminId: $adminId,
                upscRollNo: $upscRollNo ?: null,
                alternateEmails: $altEmails
            );

            StudentProfile::firstOrCreate(['user_id' => $user->id]);

            $other = StudentOtherDetail::firstOrNew(['user_id' => $user->id]);
            if ($optional !== '') {
                $other->optional_subject = Str::limit($optional, 150, '');
            }
            $other->year_of_appearing = $other->year_of_appearing ?: 2026;
            $dynamic = is_array($other->dynamic_fields) ? $other->dynamic_fields : [];
            if ($upscRollNo !== '') {
                $dynamic['upsc_roll_no_2026'] = $upscRollNo;
            }
            $other->dynamic_fields = $dynamic;
            $other->save();

            if ($upscRollNo !== '') {
                UpscAttempt::updateOrCreate(
                    ['user_id' => $user->id, 'exam_year' => 2026],
                    [
                        'roll_number' => $upscRollNo,
                        'prelims_cleared' => true,
                        'mains_cleared' => $mainsQualified,
                    ]
                );
            }

            $remarksParts = ['Imported from 2026 Batch MGP sheet'];
            if ($priorBatch || $priorCourse) {
                $remarksParts[] = trim("Prior: {$priorBatch} {$priorCourse}");
            }
            if ($mainsQualified) {
                $remarksParts[] = 'Qualified in Mains 2026';
            }

            return $this->upsertEnrollment(
                user: $user,
                batch: $batch,
                course: $course,
                section: null,
                applicationNo: $excelStudentId ?: null,
                rollNo: $upscRollNo ?: ($slNo ?: null),
                enrolledAt: $batchCourse->start_date?->format('Y-m-d') ?? '2026-06-15',
                completedAt: $batchCourse->end_date?->format('Y-m-d') ?? '2026-09-30',
                feeAmount: 0.00,
                feeStatus: 'exempted',
                remarks: implode(' | ', $remarksParts),
                adminId: $adminId,
                status: Enrollment::STATUS_ACTIVE
            );
        });
    }

    protected function importIgpRow(
        array $row,
        Batch $batch,
        Course $course,
        BatchCourse $batchCourse,
        ?int $adminId
    ): string {
        $slNo = trim((string) ($row[0] ?? ''));
        $upscRollNo = trim((string) ($row[1] ?? ''));
        $name = $this->cleanName((string) ($row[2] ?? ''));
        [$email, $altEmails] = $this->parseEmails((string) ($row[3] ?? ''));
        [$phone, $whatsapp] = $this->parsePhones((string) ($row[4] ?? ''));
        $optional = $this->cleanText((string) ($row[5] ?? ''));
        $priorBatch = $this->cleanText((string) ($row[6] ?? ''));
        $priorCourse = $this->cleanText((string) ($row[7] ?? ''));
        $dafRemarks = $this->cleanText((string) ($row[8] ?? ''));

        if ($name === '' && $email === null && $phone === null) {
            return 'skipped';
        }
        if ($name === '' || ($email === null && $phone === null)) {
            throw new \RuntimeException('Missing required IGP student name or contact.');
        }

        return DB::transaction(function () use (
            $slNo, $upscRollNo, $name, $email, $altEmails, $phone, $whatsapp,
            $optional, $priorBatch, $priorCourse, $dafRemarks,
            $batch, $course, $batchCourse, $adminId
        ): string {
            $user = $this->findOrCreateStudent(
                name: $name,
                email: $email,
                phone: $phone,
                whatsapp: $whatsapp ?: $phone,
                course: $course,
                section: null,
                academicYear: '2026',
                adminId: $adminId,
                upscRollNo: $upscRollNo ?: null,
                alternateEmails: $altEmails
            );

            StudentProfile::firstOrCreate(['user_id' => $user->id]);

            $other = StudentOtherDetail::firstOrNew(['user_id' => $user->id]);
            if ($optional !== '') {
                $other->optional_subject = Str::limit($optional, 150, '');
            }
            $other->save();

            if ($upscRollNo !== '') {
                UpscAttempt::updateOrCreate(
                    ['user_id' => $user->id, 'exam_year' => 2026],
                    [
                        'roll_number' => $upscRollNo,
                        'prelims_cleared' => true,
                        'mains_cleared' => true,
                    ]
                );
            }

            $remarksParts = ['Imported from 2026 Batch IGP sheet'];
            if ($priorBatch || $priorCourse) {
                $remarksParts[] = trim("Prior: {$priorBatch} {$priorCourse}");
            }
            if ($dafRemarks) {
                $remarksParts[] = "DAF: {$dafRemarks}";
            }

            return $this->upsertEnrollment(
                user: $user,
                batch: $batch,
                course: $course,
                section: null,
                applicationNo: null,
                rollNo: $upscRollNo ?: ($slNo ?: null),
                enrolledAt: $batchCourse->start_date?->format('Y-m-d') ?? '2027-01-05',
                completedAt: $batchCourse->end_date?->format('Y-m-d') ?? '2027-02-28',
                feeAmount: 0.00,
                feeStatus: 'exempted',
                remarks: implode(' | ', $remarksParts),
                adminId: $adminId,
                status: Enrollment::STATUS_ACTIVE
            );
        });
    }
}
