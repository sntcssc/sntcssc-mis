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

class Batch2025ImportSeeder extends Seeder
{
    use ImportsBatchStudents;

    /**
     * Seed 2025 Batch students across CC, PCC, MGP, and IGP.
     */
    public function run(): void
    {
        if (app()->runningUnitTests() && ! env('RUN_BATCH_2025_SEEDER_IN_TESTS', false)) {
            return;
        }

        $excelPath = env('BATCH_2025_EXCEL_PATH') ?: storage_path('app/private/imports/batch_2025_students.xlsx');
        if (! is_string($excelPath) || ! file_exists($excelPath)) {
            $this->command?->warn("Batch2025ImportSeeder skipped: Excel file not found at [{$excelPath}].");

            return;
        }

        $adminUser = User::role('Super Administrator')->first() ?? User::first();
        $adminId = $adminUser?->id;

        $spreadsheet = IOFactory::load($excelPath);

        $batch = Batch::firstOrCreate(
            ['code' => 'BATCH-2025'],
            [
                'name' => '2025 Batch',
                'academic_year' => '2025',
                'start_date' => '2024-07-29',
                'end_date' => '2026-02-12',
                'status' => 'completed',
                'description' => 'Academic session for UPSC Civil Services Examination 2025.',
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

        // 1. Composite Course (CC 2025 Batch)
        $ccSheet = $spreadsheet->getSheetByName('CC 2025 Batch');
        if ($ccSheet) {
            $ccRows = $this->extractNonEmptyRows($ccSheet->toArray(null, true, true, false), 1);
            foreach ($ccRows as $idx => $row) {
                try {
                    $res = $this->importCcRow($row, $batch, $courses['CC'], $batchCourses['CC'], $sectionA, $sectionB, $adminId);
                    $stats[$res === 'created' ? 'cc_created' : 'cc_updated']++;
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::error('Batch2025ImportSeeder CC failed', ['row' => $idx + 2, 'error' => $e->getMessage()]);
                    $this->command?->error('CC Row '.($idx + 2).': '.$e->getMessage());
                }
            }
        }

        // 2. Prelims Crash Course (PCC 2025 Batch)
        $pccSheet = $spreadsheet->getSheetByName('PCC 2025 Batch');
        if ($pccSheet) {
            $pccRows = $this->extractNonEmptyRows($pccSheet->toArray(null, true, true, false), 1);
            foreach ($pccRows as $idx => $row) {
                try {
                    $res = $this->importPccRow($row, $batch, $courses['PCC'], $batchCourses['PCC'], $adminId);
                    $stats[$res === 'created' ? 'pcc_created' : 'pcc_updated']++;
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::error('Batch2025ImportSeeder PCC failed', ['row' => $idx + 2, 'error' => $e->getMessage()]);
                    $this->command?->error('PCC Row '.($idx + 2).': '.$e->getMessage());
                }
            }
        }

        // 3. Mains Guidance Programme (MGP 2025 Batch)
        $mgpSheet = $spreadsheet->getSheetByName('MGP 2025 Batch');
        if ($mgpSheet) {
            $mgpRows = $this->extractNonEmptyRows($mgpSheet->toArray(null, true, true, false), 1);
            foreach ($mgpRows as $idx => $row) {
                try {
                    $res = $this->importMgpRow($row, $batch, $courses['MGP'], $batchCourses['MGP'], $adminId);
                    $stats[$res === 'created' ? 'mgp_created' : 'mgp_updated']++;
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::error('Batch2025ImportSeeder MGP failed', ['row' => $idx + 2, 'error' => $e->getMessage()]);
                    $this->command?->error('MGP Row '.($idx + 2).': '.$e->getMessage());
                }
            }
        }

        // 4. Interview Guidance Programme (IGP 2025 Batch)
        $igpSheet = $spreadsheet->getSheetByName('IGP 2025 Batch');
        if ($igpSheet) {
            $igpRows = $this->extractNonEmptyRows($igpSheet->toArray(null, true, true, false), 1);
            foreach ($igpRows as $idx => $row) {
                try {
                    $res = $this->importIgpRow($row, $batch, $courses['IGP'], $batchCourses['IGP'], $adminId);
                    $stats[$res === 'created' ? 'igp_created' : 'igp_updated']++;
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::error('Batch2025ImportSeeder IGP failed', ['row' => $idx + 2, 'error' => $e->getMessage()]);
                    $this->command?->error('IGP Row '.($idx + 2).': '.$e->getMessage());
                }
            }
        }

        AuditLogService::log(
            event: 'batch_2025_seeder_completed',
            description: 'Batch 2025 multi-course import completed.',
            newValues: array_merge(['batch_id' => $batch->id], $stats),
            userId: $adminId
        );

        $this->command?->info(sprintf(
            'Batch2025ImportSeeder finished: CC(%d new, %d updated), PCC(%d new, %d updated), MGP(%d new, %d updated), IGP(%d new, %d updated), Failed(%d).',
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
            'CC' => ['capacity' => 250, 'start_date' => '2024-07-29', 'end_date' => '2025-05-31', 'fee' => $courses['CC']->fee],
            'PCC' => ['capacity' => 300, 'start_date' => '2024-11-20', 'end_date' => '2025-05-31', 'fee' => $courses['PCC']->fee],
            'MGP' => ['capacity' => 100, 'start_date' => '2025-06-15', 'end_date' => '2025-09-30', 'fee' => 0.00],
            'IGP' => ['capacity' => 50, 'start_date' => '2026-01-05', 'end_date' => '2026-02-28', 'fee' => 0.00],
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
            ['batch_course_id' => $ccBatchCourse->id, 'name' => 'Section A', 'capacity' => 130, 'status' => 'inactive']
        );
        if (($sectionA->capacity ?? 0) < 130) {
            $sectionA->update(['capacity' => 130]);
        }

        $sectionB = Section::firstOrCreate(
            ['batch_id' => $batch->id, 'course_id' => $ccCourse->id, 'code' => '2'],
            ['batch_course_id' => $ccBatchCourse->id, 'name' => 'Section B', 'capacity' => 130, 'status' => 'inactive']
        );
        if (($sectionB->capacity ?? 0) < 130) {
            $sectionB->update(['capacity' => 130]);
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
        $slNo = trim((string) ($row[2] ?? ''));
        $excelStudentId = trim((string) ($row[3] ?? ''));
        $regNo = trim((string) ($row[4] ?? ($row[34] ?? '')));
        $gender = $this->normalizeGender((string) ($row[5] ?? ($row[31] ?? '')));
        $dob = $this->parseExcelDate($row[6] ?? null);
        $category = $this->normalizeCategory((string) ($row[7] ?? ''));
        $secCode = strtoupper(trim((string) ($row[8] ?? 'A')));
        $section = $secCode === 'B' ? $sectionB : $sectionA;
        $name = $this->cleanName((string) ($row[9] ?? ''));
        $admissionDate = $this->parseExcelDate($row[11] ?? null);
        $mrNo = trim((string) ($row[13] ?? ''));
        $amountRaw = (float) preg_replace('/[^0-9.]/', '', (string) ($row[14] ?? '0'));
        $isPh = strtolower(trim((string) ($row[17] ?? ''))) === 'yes';
        [$email, $altEmails] = $this->parseEmails((string) ($row[18] ?? ''));
        [$phone] = $this->parsePhones((string) ($row[19] ?? ''));
        $whatsapp = $this->normalizePhone((string) ($row[20] ?? '')) ?: $phone;
        $state = $this->titleCase((string) ($row[28] ?? ''));
        $district = $this->titleCase((string) ($row[29] ?? ''));
        $address = $this->cleanText((string) ($row[30] ?? ''));
        $optional = $this->cleanText((string) ($row[32] ?? ''));
        $remarks = $this->cleanText((string) ($row[33] ?? ''));

        if ($name === '' || ($email === null && $phone === null)) {
            throw new \RuntimeException('Missing required CC student name or contact.');
        }

        return DB::transaction(function () use (
            $row, $slNo, $excelStudentId, $regNo, $gender, $dob, $category, $section, $name,
            $admissionDate, $mrNo, $amountRaw, $isPh, $email, $altEmails, $phone, $whatsapp,
            $state, $district, $address, $optional, $remarks,
            $batch, $course, $batchCourse, $adminId
        ): string {
            $user = $this->findOrCreateStudent(
                name: $name,
                email: $email,
                phone: $phone,
                whatsapp: $whatsapp,
                course: $course,
                section: $section,
                academicYear: '2025',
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
            if ($isPh) {
                $profile->is_pwbd = true;
            }
            $gradSubj = $this->cleanText((string) ($row[57] ?? ''));
            if ($gradSubj && empty($profile->highest_edu)) {
                $profile->highest_edu = Str::limit($gradSubj, 100, '');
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

            // Education: Secondary (37..45), HS (46..53), Graduation (54..62)
            $this->syncCcEducations($user, $row);

            // Other details & prior UPSC attempts
            $other = StudentOtherDetail::firstOrNew(['user_id' => $user->id]);
            if ($optional !== '') {
                $other->optional_subject = Str::limit($optional, 150, '');
            }
            $other->year_of_appearing = $other->year_of_appearing ?: 2025;
            $attemptsCount = (int) preg_replace('/\D/', '', (string) ($row[72] ?? '0'));
            if ($attemptsCount > 0) {
                $other->attempts_already_given = max((int) $other->attempts_already_given, $attemptsCount);
            }
            $other->save();

            $attemptYearsRaw = $this->cleanText((string) ($row[73] ?? ''));
            $preClearedYearsRaw = $this->cleanText((string) ($row[75] ?? ''));
            $mainsCleared = strtolower(trim((string) ($row[76] ?? ''))) === 'yes';
            if ($attemptYearsRaw !== '' && $attemptYearsRaw !== '0') {
                preg_match_all('/\b(20\d{2})\b/', $attemptYearsRaw, $ym);
                preg_match_all('/\b(20\d{2})\b/', $preClearedYearsRaw, $cm);
                $clearedSet = array_flip($cm[1] ?? []);
                foreach (array_unique($ym[1] ?? []) as $yr) {
                    UpscAttempt::updateOrCreate(
                        ['user_id' => $user->id, 'exam_year' => (int) $yr],
                        [
                            'prelims_cleared' => isset($clearedSet[$yr]),
                            'mains_cleared' => $mainsCleared && isset($clearedSet[$yr]),
                        ]
                    );
                }
            }

            // Documents: payment_screenshot (67), photo (68), attach_caste (69)
            $docMap = [
                'payment_receipt' => trim((string) ($row[67] ?? '')),
                'photo' => trim((string) ($row[68] ?? '')),
                'caste_certificate' => trim((string) ($row[69] ?? '')),
            ];
            foreach ($docMap as $docType => $url) {
                if ($url !== '' && str_starts_with($url, 'http')) {
                    StudentDocument::updateOrCreate(
                        ['user_id' => $user->id, 'type' => $docType],
                        [
                            'file_url' => Str::limit($url, 500, ''),
                            'file_name' => "{$docType}_2025_cc",
                            'is_active' => true,
                            'uploaded_at' => now(),
                        ]
                    );
                }
            }

            $feeAmount = $amountRaw > 0
                ? $amountRaw
                : (in_array($category, ['SC', 'ST', 'OBCA', 'OBCB', 'EWS'], true) ? (float) ($course->fee_reserved ?? 500.00) : (float) ($course->fee ?? 1000.00));

            $remarksParts = [$remarks ?: 'Imported from 2025 Batch CC sheet'];
            if ($mrNo) {
                $remarksParts[] = "MR: {$mrNo}";
            }

            return $this->upsertEnrollment(
                user: $user,
                batch: $batch,
                course: $course,
                section: $section,
                applicationNo: $regNo ?: null,
                rollNo: $slNo ?: null,
                enrolledAt: $admissionDate ?: ($batchCourse->start_date?->format('Y-m-d') ?? '2024-07-29'),
                completedAt: $batchCourse->end_date?->format('Y-m-d') ?? '2025-05-31',
                feeAmount: $feeAmount,
                feeStatus: 'paid',
                remarks: implode(' | ', $remarksParts),
                adminId: $adminId,
                preferredStudentId: $excelStudentId ?: null
            );
        });
    }

    protected function syncCcEducations(User $user, array $row): void
    {
        $levels = [
            ['level' => 'Secondary (10th)', 'inst' => 37, 'board' => 38, 'subj' => 39, 'yr' => 41, 'pct' => 44, 'highest' => false],
            ['level' => 'Higher Secondary (12th)', 'inst' => 46, 'board' => 47, 'subj' => 48, 'yr' => 49, 'pct' => 52, 'highest' => false],
            ['level' => 'Graduate', 'inst' => 55, 'board' => 56, 'subj' => 57, 'yr' => 58, 'pct' => 61, 'highest' => true],
        ];

        foreach ($levels as $cfg) {
            $inst = $this->cleanText((string) ($row[$cfg['inst']] ?? ''));
            $board = $this->cleanText((string) ($row[$cfg['board']] ?? ''));
            $subj = $this->cleanText((string) ($row[$cfg['subj']] ?? ''));
            $yr = (int) preg_replace('/\D/', '', (string) ($row[$cfg['yr']] ?? '0'));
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
                    'passing_year' => ($yr >= 1990 && $yr <= 2030) ? $yr : null,
                    'percentage' => $pct,
                    'completion_status' => 'completed',
                    'is_highest' => $cfg['highest'],
                ]
            );
        }
    }

    protected function importPccRow(
        array $row,
        Batch $batch,
        Course $course,
        BatchCourse $batchCourse,
        ?int $adminId
    ): string {
        $slNo = trim((string) ($row[0] ?? ''));
        $pccAppNo = trim((string) ($row[1] ?? ''));
        $name = $this->cleanName((string) ($row[3] ?? ''));
        [$email, $altEmails] = $this->parseEmails((string) ($row[5] ?? ''));
        [$phone] = $this->parsePhones((string) ($row[6] ?? ''));
        $whatsapp = $this->normalizePhone((string) ($row[7] ?? '')) ?: $phone;
        $dob = $this->parseExcelDate($row[8] ?? null);
        $gender = $this->normalizeGender((string) ($row[9] ?? ''));
        $category = $this->normalizeCategory((string) ($row[10] ?? ''));
        $fatherName = $this->titleCase((string) ($row[11] ?? ''));
        $motherName = $this->titleCase((string) ($row[12] ?? ''));
        $state = $this->titleCase((string) ($row[13] ?? ''));
        $district = $this->titleCase((string) ($row[14] ?? ''));
        $address = $this->cleanText((string) ($row[15] ?? ''));
        $occupation = $this->cleanText((string) ($row[16] ?? ''));
        $feeAmount = (float) preg_replace('/[^0-9.]/', '', (string) ($row[44] ?? '0'));
        $paymentDate = $this->parseExcelDate($row[45] ?? null);
        $remarks = $this->cleanText((string) ($row[50] ?? ''));

        if ($name === '' || ($email === null && $phone === null)) {
            throw new \RuntimeException('Missing required PCC student name or contact.');
        }

        return DB::transaction(function () use (
            $row, $slNo, $pccAppNo, $name, $email, $altEmails, $phone, $whatsapp, $dob, $gender, $category,
            $fatherName, $motherName, $state, $district, $address, $occupation, $feeAmount, $paymentDate, $remarks,
            $batch, $course, $batchCourse, $adminId
        ): string {
            $user = $this->findOrCreateStudent(
                name: $name,
                email: $email,
                phone: $phone,
                whatsapp: $whatsapp,
                course: $course,
                section: null,
                academicYear: '2025',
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
                    && ! str_contains(strtolower($occupation), 'unemployed');
            }
            $pgDegree = $this->cleanText((string) ($row[35] ?? ''));
            $gradDegree = $this->cleanText((string) ($row[29] ?? ''));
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
            $appearedBefore = strtolower(trim((string) ($row[40] ?? ''))) === 'yes';
            $appearedYears = $this->cleanText((string) ($row[41] ?? ''));
            $clearedPrelims = strtolower(trim((string) ($row[42] ?? ''))) === 'yes';
            $clearedYears = $this->cleanText((string) ($row[43] ?? ''));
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
                'payment_receipt' => trim((string) ($row[47] ?? '')),
                'photo' => trim((string) ($row[48] ?? '')),
                'caste_certificate' => trim((string) ($row[49] ?? '')),
            ];
            foreach ($docMap as $docType => $url) {
                if ($url !== '' && str_starts_with($url, 'http')) {
                    StudentDocument::updateOrCreate(
                        ['user_id' => $user->id, 'type' => $docType],
                        [
                            'file_url' => Str::limit($url, 500, ''),
                            'file_name' => "{$docType}_2025_pcc",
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
                enrolledAt: $paymentDate ?: ($batchCourse->start_date?->format('Y-m-d') ?? '2024-11-20'),
                completedAt: $batchCourse->end_date?->format('Y-m-d') ?? '2025-05-31',
                feeAmount: $resolvedFee,
                feeStatus: 'paid',
                remarks: $remarks ?: 'Imported from 2025 Batch PCC sheet',
                adminId: $adminId
            );
        });
    }

    protected function syncPccEducations(User $user, array $row): void
    {
        $levels = [
            ['level' => 'Secondary (10th)', 'board' => 17, 'inst' => 18, 'subj' => 19, 'pct' => 20, 'cgpa' => 21, 'highest' => false],
            ['level' => 'Higher Secondary (12th)', 'board' => 22, 'inst' => 23, 'subj' => 24, 'pct' => 25, 'cgpa' => 26, 'highest' => false],
            ['level' => 'Graduate', 'board' => 27, 'inst' => 28, 'subj' => 30, 'pct' => 31, 'cgpa' => 32, 'highest' => empty(trim((string) ($row[35] ?? ''))) || strtoupper(trim((string) ($row[35] ?? ''))) === 'N/A'],
            ['level' => 'Post Graduate', 'board' => 33, 'inst' => 34, 'subj' => 36, 'pct' => 37, 'cgpa' => 38, 'highest' => true],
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

            if (($board === '' || strtoupper($board) === 'N/A') && ($inst === '' || strtoupper($inst) === 'N/A') && $pct === null) {
                continue;
            }

            StudentEducation::updateOrCreate(
                ['user_id' => $user->id, 'level' => $cfg['level']],
                [
                    'board_university' => ($board && strtoupper($board) !== 'N/A') ? Str::limit($board, 150, '') : null,
                    'institute' => ($inst && strtoupper($inst) !== 'N/A') ? Str::limit($inst, 150, '') : null,
                    'stream_subject' => ($subj && strtoupper($subj) !== 'N/A') ? Str::limit($subj, 150, '') : null,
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
        $sourceSection = $this->cleanText((string) ($row[1] ?? ''));
        $excelStudentId = trim((string) ($row[3] ?? ''));
        $name = $this->cleanName((string) ($row[4] ?? ''));
        $upscRollNo = trim((string) ($row[5] ?? ''));
        $category = $this->normalizeCategory((string) ($row[6] ?? ''));
        $optional = $this->cleanText((string) ($row[7] ?? ''));
        $priorBatch = $this->cleanText((string) ($row[8] ?? ''));
        [$phone, $whatsapp] = $this->parsePhones((string) ($row[9] ?? ''));
        [$email, $altEmails] = $this->parseEmails((string) ($row[10] ?? ''));
        $remarksNote = $this->cleanText((string) ($row[11] ?? ''));

        if ($name === '' || ($email === null && $phone === null)) {
            throw new \RuntimeException('Missing required MGP student name or contact.');
        }

        return DB::transaction(function () use (
            $slNo, $sourceSection, $excelStudentId, $name, $upscRollNo, $category, $optional,
            $priorBatch, $phone, $whatsapp, $email, $altEmails, $remarksNote,
            $batch, $course, $batchCourse, $adminId
        ): string {
            $user = $this->findOrCreateStudent(
                name: $name,
                email: $email,
                phone: $phone,
                whatsapp: $whatsapp ?: $phone,
                course: $course,
                section: null,
                academicYear: '2025',
                adminId: $adminId,
                upscRollNo: $upscRollNo ?: null,
                alternateEmails: $altEmails
            );

            $profile = StudentProfile::firstOrNew(['user_id' => $user->id]);
            if ($category && empty($profile->category)) {
                $profile->category = $category;
                $profile->verified_category = $category;
            }
            $profile->save();

            $other = StudentOtherDetail::firstOrNew(['user_id' => $user->id]);
            if ($optional !== '') {
                $other->optional_subject = Str::limit($optional, 150, '');
            }
            $other->year_of_appearing = $other->year_of_appearing ?: 2025;
            $dynamic = is_array($other->dynamic_fields) ? $other->dynamic_fields : [];
            if ($upscRollNo !== '') {
                $dynamic['upsc_roll_no_2025'] = $upscRollNo;
            }
            $other->dynamic_fields = $dynamic;
            $other->save();

            if ($upscRollNo !== '') {
                $attempt = UpscAttempt::firstOrNew(['user_id' => $user->id, 'exam_year' => 2025]);
                $attempt->roll_number = $upscRollNo;
                $attempt->prelims_cleared = true;
                $attempt->save();
            }

            $remarksParts = ['Imported from 2025 Batch MGP sheet'];
            if ($sourceSection) {
                $remarksParts[] = $sourceSection;
            }
            if ($priorBatch) {
                $remarksParts[] = "Prior: {$priorBatch}";
            }
            if ($remarksNote) {
                $remarksParts[] = $remarksNote;
            }

            return $this->upsertEnrollment(
                user: $user,
                batch: $batch,
                course: $course,
                section: null,
                applicationNo: $excelStudentId && ! preg_match('/^\d{8,10}$/', $excelStudentId) ? $excelStudentId : null,
                rollNo: $upscRollNo ?: ($slNo ?: null),
                enrolledAt: $batchCourse->start_date?->format('Y-m-d') ?? '2025-06-15',
                completedAt: $batchCourse->end_date?->format('Y-m-d') ?? '2025-09-30',
                feeAmount: 0.00,
                feeStatus: 'exempted',
                remarks: implode(' | ', $remarksParts),
                adminId: $adminId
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
        $excelStudentId = trim((string) ($row[1] ?? ''));
        $name = $this->cleanName((string) ($row[2] ?? ''));
        $interviewDate = $this->cleanText((string) ($row[3] ?? ''));
        $upscRollNo = trim((string) ($row[4] ?? ''));
        $category = $this->normalizeCategory((string) ($row[5] ?? ''));
        $optional = $this->cleanText((string) ($row[6] ?? ''));
        $priorBatch = $this->cleanText((string) ($row[7] ?? ''));
        [$email, $altEmails] = $this->parseEmails((string) ($row[8] ?? ''));
        [$phone, $whatsapp] = $this->parsePhones((string) ($row[9] ?? ''));
        $remarksNote = $this->cleanText((string) ($row[10] ?? ''));

        if ($name === '' && $email === null && $phone === null) {
            return 'skipped';
        }
        if ($name === '' || ($email === null && $phone === null)) {
            throw new \RuntimeException('Missing required IGP student name or contact.');
        }

        return DB::transaction(function () use (
            $slNo, $excelStudentId, $name, $interviewDate, $upscRollNo, $category, $optional,
            $priorBatch, $email, $altEmails, $phone, $whatsapp, $remarksNote,
            $batch, $course, $batchCourse, $adminId
        ): string {
            $user = $this->findOrCreateStudent(
                name: $name,
                email: $email,
                phone: $phone,
                whatsapp: $whatsapp ?: $phone,
                course: $course,
                section: null,
                academicYear: '2025',
                adminId: $adminId,
                upscRollNo: $upscRollNo ?: null,
                alternateEmails: $altEmails
            );

            $profile = StudentProfile::firstOrNew(['user_id' => $user->id]);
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
            if ($interviewDate !== '') {
                $dynamic['igp_interview_date_2025'] = $interviewDate;
            }
            $other->dynamic_fields = $dynamic;
            $other->save();

            if ($upscRollNo !== '') {
                UpscAttempt::updateOrCreate(
                    ['user_id' => $user->id, 'exam_year' => 2025],
                    [
                        'roll_number' => $upscRollNo,
                        'prelims_cleared' => true,
                        'mains_cleared' => true,
                    ]
                );
            }

            $remarksParts = ['Imported from 2025 Batch IGP sheet'];
            if ($interviewDate) {
                $remarksParts[] = "Interview: {$interviewDate}";
            }
            if ($priorBatch) {
                $remarksParts[] = "Prior: {$priorBatch}";
            }
            if ($remarksNote) {
                $remarksParts[] = $remarksNote;
            }

            return $this->upsertEnrollment(
                user: $user,
                batch: $batch,
                course: $course,
                section: null,
                applicationNo: $excelStudentId && ! preg_match('/^\d{8,10}$/', $excelStudentId) ? $excelStudentId : null,
                rollNo: $upscRollNo ?: ($slNo ?: null),
                enrolledAt: $batchCourse->start_date?->format('Y-m-d') ?? '2026-01-05',
                completedAt: $batchCourse->end_date?->format('Y-m-d') ?? '2026-02-28',
                feeAmount: 0.00,
                feeStatus: 'exempted',
                remarks: implode(' | ', $remarksParts),
                adminId: $adminId
            );
        });
    }
}
