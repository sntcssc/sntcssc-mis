<?php

namespace Database\Seeders;

use App\Models\Batch;
use App\Models\BatchCourse;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\FeeType;
use App\Models\OtrImportLog;
use App\Models\PaymentTransaction;
use App\Models\Section;
use App\Models\StudentAddress;
use App\Models\StudentDocument;
use App\Models\StudentEducation;
use App\Models\StudentEmployment;
use App\Models\StudentFeeInvoice;
use App\Models\StudentLedger;
use App\Models\StudentOtherDetail;
use App\Models\StudentProfile;
use App\Models\UpscAttempt;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\UserStudentSyncService;
use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class Batch2027ImportSeeder extends Seeder
{
    /**
     * Seed 2027 Batch Composite Course admitted students from Excel + OTR database.
     */
    public function run(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $excelPath = env('BATCH_2027_EXCEL_PATH') ?: storage_path('app/private/imports/batch_2027_cc_admitted_students.xlsx');
        if (! is_string($excelPath) || ! file_exists($excelPath)) {
            $this->command?->warn("Batch2027ImportSeeder skipped: Excel file not found at [{$excelPath}].");

            return;
        }

        try {
            $otrDb = DB::connection('otr');
            $otrDb->getPdo();
        } catch (\Throwable $e) {
            $this->command?->warn('Batch2027ImportSeeder skipped: OTR database connection unavailable ('.$e->getMessage().').');

            return;
        }

        $spreadsheet = IOFactory::load($excelPath);
        $sheet = $spreadsheet->getSheetByName('CC 2027 Batch') ?? $spreadsheet->getActiveSheet();
        $rows = $sheet->toArray(null, true, true, false);

        if (count($rows) < 2) {
            $this->command?->warn('Batch2027ImportSeeder: No data rows found in CC 2027 Batch sheet.');

            return;
        }

        // Remove header row
        array_shift($rows);
        $dataRows = array_values(array_filter($rows, fn (array $row): bool => ! empty(array_filter($row, fn ($v) => $v !== null && $v !== ''))));

        $adminUser = User::role('Super Administrator')->first() ?? User::first();
        $adminId = $adminUser?->id;

        // Ensure 2027 Batch exists & is active
        $batch = Batch::firstOrCreate(
            ['code' => 'BATCH-2027'],
            [
                'name' => '2027 Batch',
                'academic_year' => '2027',
                'start_date' => '2026-08-03',
                'end_date' => '2027-10-31',
                'status' => 'active',
                'description' => 'Academic session for UPSC Civil Services Examination 2027.',
                'max_students' => 250,
            ]
        );
        if ($batch->status === 'upcoming') {
            $batch->update(['status' => 'active']);
        }

        // Ensure Composite Course exists
        $course = Course::firstOrCreate(
            ['code' => 'CC'],
            [
                'name' => 'Composite Course (CC)',
                'category' => 'comprehensive',
                'fee_type' => 'one_time',
                'fee' => 1000.00,
                'fee_reserved' => 500.00,
                'has_sections' => true,
                'identifier_code' => '1',
                'status' => 'active',
            ]
        );

        // Ensure BatchCourse capacity accommodates all 211+ students
        $batchCourse = BatchCourse::firstOrCreate(
            ['batch_id' => $batch->id, 'course_id' => $course->id],
            [
                'capacity' => 220,
                'fee' => $course->fee,
                'inauguration_date' => '2026-08-03',
                'inauguration_type' => 'inauguration',
                'mode' => 'offline',
                'start_date' => '2026-08-04',
                'end_date' => '2027-04-30',
                'is_end_date_expected' => true,
                'status' => 'active',
            ]
        );
        if (($batchCourse->capacity ?? 0) < count($dataRows)) {
            $batchCourse->update(['capacity' => max(220, count($dataRows))]);
        }

        // Ensure Section A & Section B exist with adequate capacity
        $sectionA = Section::firstOrCreate(
            ['batch_id' => $batch->id, 'course_id' => $course->id, 'code' => '1'],
            [
                'batch_course_id' => $batchCourse->id,
                'name' => 'Section A',
                'capacity' => 115,
                'status' => 'active',
            ]
        );
        $sectionB = Section::firstOrCreate(
            ['batch_id' => $batch->id, 'course_id' => $course->id, 'code' => '2'],
            [
                'batch_course_id' => $batchCourse->id,
                'name' => 'Section B',
                'capacity' => 115,
                'status' => 'active',
            ]
        );
        if (($sectionA->capacity ?? 0) < 115) {
            $sectionA->update(['capacity' => 115]);
        }
        if (($sectionB->capacity ?? 0) < 115) {
            $sectionB->update(['capacity' => 115]);
        }

        $tuitionFeeType = FeeType::firstOrCreate(
            ['code' => 'tuition'],
            [
                'name' => 'Monthly Tuition Fee',
                'category' => 'academic',
                'frequency' => 'monthly',
                'default_amount' => 1000.00,
                'is_refundable' => false,
                'status' => 'active',
            ]
        );

        $otrStoragePath = rtrim((string) env('OTR_STORAGE_PATH', 'c:\\Users\\nilan\\Downloads\\Antigravity Workspace\\otr\\storage\\app\\public'), '\\/');

        $imported = 0;
        $updated = 0;
        $failed = 0;

        foreach ($dataRows as $index => $row) {
            $appNo = trim((string) ($row[5] ?? ''));
            $excelStudentId = trim((string) ($row[3] ?? ''));
            $sectionCode = strtoupper(trim((string) ($row[4] ?? 'A')));
            $section = $sectionCode === 'B' ? $sectionB : $sectionA;

            if ($appNo === '') {
                continue;
            }

            try {
                $result = $this->importRow(
                    $otrDb,
                    $row,
                    $appNo,
                    $excelStudentId,
                    $batch,
                    $course,
                    $section,
                    $tuitionFeeType,
                    $otrStoragePath,
                    $adminId
                );

                if ($result === 'created') {
                    $imported++;
                } else {
                    $updated++;
                }
            } catch (\Throwable $e) {
                $failed++;
                Log::error('Batch2027ImportSeeder failed for application '.$appNo, [
                    'row' => $index + 2,
                    'error' => $e->getMessage(),
                ]);
                $this->command?->error('Row '.($index + 2)." (App {$appNo}): ".$e->getMessage());
            }
        }

        AuditLogService::log(
            event: 'batch_2027_seeder_completed',
            description: "Batch 2027 Composite Course import completed: {$imported} created, {$updated} synced/updated, {$failed} failed.",
            newValues: [
                'batch_id' => $batch->id,
                'course_id' => $course->id,
                'total_rows' => count($dataRows),
                'imported' => $imported,
                'updated' => $updated,
                'failed' => $failed,
            ],
            userId: $adminId
        );

        $this->command?->info("Batch2027ImportSeeder finished: {$imported} newly enrolled, {$updated} updated/already enrolled, {$failed} failed.");
    }

    /**
     * Import a single Excel row enriched with full OTR database records.
     */
    protected function importRow(
        ConnectionInterface $otrDb,
        array $row,
        string $appNo,
        string $excelStudentId,
        Batch $batch,
        Course $course,
        Section $section,
        FeeType $tuitionFeeType,
        string $otrStoragePath,
        ?int $adminId
    ): string {
        $otrApp = $otrDb->table('applications')->where('application_number', $appNo)->first();
        if (! $otrApp) {
            throw new \RuntimeException("Application {$appNo} not found in OTR database.");
        }

        $otrUser = $otrDb->table('users')->where('id', $otrApp->user_id)->first();
        $otrProfile = $otrDb->table('otr_profiles')->where('user_id', $otrApp->user_id)->first();
        $appProfile = $otrDb->table('application_profiles')->where('application_id', $otrApp->id)->first();
        $appAddresses = $otrDb->table('application_addresses')->where('application_id', $otrApp->id)->get();
        $appEducations = $otrDb->table('appl_edu_qualifications')->where('application_id', $otrApp->id)->get();
        $appEmployments = $otrDb->table('appl_empl_histories')->where('application_id', $otrApp->id)->get();
        $appCurrentEnrollments = $otrDb->table('appl_current_enrollments')->where('application_id', $otrApp->id)->get();
        $examAttempts = $otrDb->table('exam_attempts')->where('application_id', $otrApp->id)->get();
        $appDocuments = $otrDb->table('appl_documents')->where('application_id', $otrApp->id)->get();
        $appOther = $otrDb->table('appl_other_details')->where('application_id', $otrApp->id)->first();
        $admSelection = $otrDb->table('admission_selections')->where('application_id', $otrApp->id)->first();
        $admForm = $otrDb->table('admission_forms')->where('application_id', $otrApp->id)->first();
        $otrExam = $otrDb->table('exams')->where('id', $otrApp->exam_id)->first();

        $candidateName = trim((string) ($otrUser->name ?? ($appProfile->full_name ?? ($row[6] ?? ''))));
        $candidateEmail = strtolower(trim((string) ($otrUser->email ?? ($row[11] ?? ''))));
        $candidatePhone = trim((string) ($otrUser->mobile ?? ($row[12] ?? '')));
        $whatsappRaw = trim((string) ($otrUser->whatsapp ?? ($row[13] ?? '')));
        $whatsapp = ($whatsappRaw !== '' && strtoupper($whatsappRaw) !== 'N/A') ? $whatsappRaw : ($candidatePhone ?: null);
        $urn = trim((string) ($otrUser->urn ?? ''));

        $dob = $this->parseDate($otrUser->dob ?? ($appProfile->dob ?? ($row[10] ?? null)));
        $gender = $this->normalizeGender($otrUser->gender ?? ($appProfile->gender ?? ($row[8] ?? null)));

        $rollNo = trim((string) ($row[27] ?? ($admForm->roll_no ?? '')));
        $formNo = trim((string) ($row[26] ?? ($admForm->admission_form_number ?? '')));
        $feeApplicableMonth = trim((string) ($row[1] ?? 'August 2026'));
        $selectionList = trim((string) ($row[30] ?? ($admSelection->selection_list ?? '')));
        $paymentStatusRaw = trim((string) ($row[18] ?? ($admForm->payment_status ?? 'Paid')));
        $amountPaid = (float) str_replace([',', '₹', ' '], '', (string) ($row[19] ?? ($admForm->amount_paid ?? $course->fee)));
        $transactionId = trim((string) ($row[20] ?? ($admForm->transaction_id ?? '')));
        $paymentDate = $this->parseDate($row[21] ?? ($admForm->transaction_date ?? null));
        $paymentMode = trim((string) ($row[22] ?? ($admForm->payment_mode ?? 'UPI')));
        $selectedAt = $this->parseDateTime($row[16] ?? ($admSelection->selected_at ?? null));
        $verifiedAt = $this->parseDateTime($row[24] ?? ($admForm->verified_at ?? null));
        $discontinuation = $this->parseDiscontinuation($row[2] ?? null, $row[17] ?? null);

        return DB::transaction(function () use (
            $otrApp, $otrUser, $otrProfile, $appProfile, $appAddresses, $appEducations,
            $appEmployments, $appCurrentEnrollments, $examAttempts, $appDocuments, $appOther,
            $admSelection, $admForm, $otrExam,
            $appNo, $excelStudentId, $batch, $course, $section, $tuitionFeeType, $otrStoragePath, $adminId,
            $candidateName, $candidateEmail, $candidatePhone, $whatsapp, $urn, $dob, $gender,
            $rollNo, $formNo, $feeApplicableMonth, $selectionList, $paymentStatusRaw, $amountPaid,
            $transactionId, $paymentDate, $paymentMode, $selectedAt, $verifiedAt, $discontinuation
        ): string {
            // 1. Find or Create User
            $user = null;
            if ($urn !== '') {
                $user = User::where('urn', $urn)->first();
            }
            if (! $user && $candidateEmail !== '') {
                $user = User::where('email', $candidateEmail)->first();
            }
            if (! $user && $candidatePhone !== '') {
                $user = User::where('phone', $candidatePhone)->first();
            }

            $isNewUser = false;
            if (! $user) {
                $isNewUser = true;
                $firstName = trim((string) ($otrUser->first_name ?? ($appProfile->first_name ?? '')));
                $lastName = trim((string) ($otrUser->last_name ?? ($appProfile->last_name ?? '')));
                if ($firstName === '') {
                    $parts = explode(' ', $candidateName, 2);
                    $firstName = $parts[0] ?? $candidateName;
                    $lastName = $parts[1] ?? '';
                }

                $user = User::create([
                    'uuid' => (string) Str::uuid(),
                    'urn' => $urn ?: null,
                    'student_id' => $excelStudentId ?: null,
                    'name' => $candidateName,
                    'first_name' => $firstName,
                    'last_name' => $lastName ?: null,
                    'email' => $candidateEmail,
                    'phone' => $candidatePhone ?: null,
                    'whatsapp_no' => $whatsapp,
                    'dob' => $dob,
                    'gender' => $gender,
                    'tenth_roll' => $otrUser->tenth_roll ?? null,
                    'id_type' => $otrUser->id_type ?? null,
                    'id_number' => $otrUser->id_number ?? null,
                    'status' => 'active',
                    'password' => Hash::make(Str::random(16)),
                    'email_verified_at' => $this->parseDateTime($otrUser->email_verified_at ?? null) ?? now(),
                    'phone_verified_at' => $this->parseDateTime($otrUser->mobile_verified_at ?? null) ?? now(),
                    'created_by' => $adminId,
                ]);
            } else {
                $userUpdates = [];
                if (empty($user->urn) && $urn !== '') {
                    $userUpdates['urn'] = $urn;
                }
                if (empty($user->student_id) && $excelStudentId !== '') {
                    $userUpdates['student_id'] = $excelStudentId;
                }
                if (empty($user->whatsapp_no) && $whatsapp) {
                    $userUpdates['whatsapp_no'] = $whatsapp;
                }
                if (empty($user->tenth_roll) && ! empty($otrUser->tenth_roll)) {
                    $userUpdates['tenth_roll'] = $otrUser->tenth_roll;
                }
                if (empty($user->id_type) && ! empty($otrUser->id_type)) {
                    $userUpdates['id_type'] = $otrUser->id_type;
                }
                if (empty($user->id_number) && ! empty($otrUser->id_number)) {
                    $userUpdates['id_number'] = $otrUser->id_number;
                }
                if (! empty($userUpdates)) {
                    $user->updateQuietly($userUpdates);
                }
            }

            if (! $user->hasRole('Student')) {
                $user->assignRole('Student');
            }

            // 2. StudentProfile
            $isWorkingProfessional = $appEmployments->contains(fn ($e) => (bool) ($e->is_current ?? false));
            $profileFields = [
                'father_name' => $this->cleanText($appProfile->father_name ?? null),
                'mother_name' => $this->cleanText($appProfile->mother_name ?? null),
                'dob' => $dob,
                'gender' => $gender,
                'category' => $appProfile->category ?? null,
                'verified_category' => $appProfile->verified_category ?? null,
                'verified_by' => ! empty($appProfile->verified_at) ? $adminId : null,
                'verified_at' => $this->parseDateTime($appProfile->verified_at ?? null),
                'category_remark' => $appProfile->category_remark ?? null,
                'distance' => isset($otrProfile->distance) && $otrProfile->distance !== '' ? (float) $otrProfile->distance : null,
                'subcaste' => $this->cleanText($appProfile->subcaste ?? null),
                'cert_no' => $this->cleanText($appProfile->cert_no ?? null),
                'issued_date' => $this->parseDate($appProfile->issued_date ?? null),
                'issued_by' => $this->cleanText($appProfile->issued_by ?? null),
                'is_pwbd' => (bool) ($appProfile->is_pwbd ?? false),
                'pwbd_type' => $appProfile->pwbd_type ?? null,
                'pwd_percentage' => (int) ($appProfile->pwd_percentage ?? 0),
                'occupation' => $this->cleanText($appProfile->occupation ?? null),
                'is_working_professional' => $isWorkingProfessional,
                'father_occupation' => $this->cleanText($appProfile->father_occupation ?? null),
                'mother_occupation' => $this->cleanText($appProfile->mother_occupation ?? null),
                'family_income' => isset($appProfile->family_income) && is_numeric($appProfile->family_income) ? (float) $appProfile->family_income : null,
                'highest_edu' => $this->cleanText($appProfile->highest_edu ?? null),
                'school_language' => $this->cleanText($appProfile->school_language ?? null),
                'upsc_community' => $this->cleanText($appProfile->upsc_community ?? null),
                'activities' => $this->cleanJsonOrText($appProfile->activities ?? ($appOther->activities ?? null)),
                'hobbies' => $this->cleanJsonOrText($appProfile->hobbies ?? ($appOther->hobbies ?? null)),
            ];

            $profile = StudentProfile::where('user_id', $user->id)->first();
            if (! $profile) {
                $profile = StudentProfile::create(array_merge(['user_id' => $user->id], $profileFields));
            } else {
                $profile->update(array_filter($profileFields, fn ($v) => $v !== null));
            }
            UserStudentSyncService::syncFromProfile($profile);

            // 3. StudentAddresses
            foreach ($appAddresses as $addr) {
                $type = ucfirst(strtolower(trim((string) ($addr->address_type ?? 'Permanent'))));
                StudentAddress::updateOrCreate(
                    ['user_id' => $user->id, 'address_type' => $type],
                    [
                        'state' => $this->limitText($this->cleanText($addr->state ?? null), 100),
                        'district' => $this->limitText($this->cleanText($addr->district ?? null), 100),
                        'subdistrict' => $this->limitText($this->cleanText($addr->subdistrict ?? null), 100),
                        'address_line1' => $this->limitText($this->cleanText($addr->address_line1 ?? null), 255),
                        'address_line2' => $this->limitText($this->cleanText($addr->address_line2 ?? null), 255),
                        'post_office' => $this->limitText($this->cleanText($addr->post_office ?? null), 100),
                        'police_station' => $this->limitText($this->cleanText($addr->police_station ?? null), 100),
                        'pin_code' => $this->limitText($this->cleanText($addr->pin_code ?? null), 15),
                    ]
                );
            }

            // 4. StudentEducations
            foreach ($appEducations as $edu) {
                $level = trim((string) ($edu->level ?? ''));
                if ($level === '') {
                    continue;
                }
                StudentEducation::updateOrCreate(
                    ['user_id' => $user->id, 'level' => $level],
                    [
                        'board_university' => $this->limitText($this->cleanText($edu->board_university ?? null), 200),
                        'institute' => $this->limitText($this->cleanText($edu->institute ?? null), 200),
                        'stream_subject' => $this->limitText($this->cleanText($edu->stream_subject ?? null), 200),
                        'passing_year' => $edu->passing_year ?? null,
                        'total_marks' => ! empty($edu->total_marks) ? (int) $edu->total_marks : null,
                        'marks_obtained' => ! empty($edu->marks_obtained) ? (int) $edu->marks_obtained : null,
                        'percentage' => ! empty($edu->percentage) ? (float) $edu->percentage : null,
                        'cgpa' => ! empty($edu->cgpa) ? (float) $edu->cgpa : null,
                        'division' => $this->limitText($this->cleanText($edu->division ?? null), 50),
                        'completion_status' => $edu->completion_status ?? 'Completed',
                        'is_highest' => (bool) ($edu->is_highest ?? false),
                    ]
                );
            }

            // 5. StudentEmployments
            foreach ($appEmployments as $emp) {
                $employer = trim((string) ($emp->employer_name ?? ''));
                if ($employer === '') {
                    continue;
                }
                StudentEmployment::updateOrCreate(
                    ['user_id' => $user->id, 'employer_name' => $employer],
                    [
                        'designation' => $this->cleanText($emp->designation ?? null),
                        'nature_of_employment' => $this->cleanText($emp->nature_of_employment ?? null),
                        'location' => $this->cleanText($emp->location ?? null),
                        'from_date' => $this->parseDate($emp->from_date ?? null),
                        'to_date' => $this->parseDate($emp->to_date ?? null),
                        'is_current' => (bool) ($emp->is_current ?? false),
                        'description' => $this->cleanText($emp->description ?? null),
                    ]
                );
            }

            // 6. StudentOtherDetail
            $dynamicFields = [];
            if (! empty($appOther->dynamic_fields)) {
                $decoded = is_string($appOther->dynamic_fields) ? json_decode($appOther->dynamic_fields, true) : $appOther->dynamic_fields;
                if (is_array($decoded)) {
                    $dynamicFields = $decoded;
                }
            }
            if ($appCurrentEnrollments->isNotEmpty()) {
                $dynamicFields['otr_current_enrollments'] = $appCurrentEnrollments->map(fn ($ce) => [
                    'course_name' => $ce->course_name,
                    'institute' => $ce->institute,
                ])->values()->all();
            }
            if ($selectionList !== '') {
                $dynamicFields['selection_list'] = $selectionList;
            }
            if ($feeApplicableMonth !== '') {
                $dynamicFields['fee_applicable_month'] = $feeApplicableMonth;
            }
            if ($formNo !== '') {
                $dynamicFields['admission_form_number'] = $formNo;
            }

            StudentOtherDetail::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'attempts_already_given' => (int) ($appOther->attempts_already_given ?? 0),
                    'attempts_left' => isset($appOther->attempts_left) ? (int) $appOther->attempts_left : null,
                    'optional_subject' => $this->cleanText($appOther->optional_subject ?? null),
                    'year_of_appearing' => $appOther->year_of_appearing ?? null,
                    'activities' => $this->cleanJsonOrText($appOther->activities ?? null),
                    'hobbies' => $this->cleanJsonOrText($appOther->hobbies ?? null),
                    'dynamic_fields' => ! empty($dynamicFields) ? json_encode($dynamicFields) : null,
                ]
            );

            // 7. UPSC Attempts
            foreach ($examAttempts as $attempt) {
                if (empty($attempt->exam_year)) {
                    continue;
                }
                UpscAttempt::updateOrCreate(
                    ['user_id' => $user->id, 'exam_year' => (int) $attempt->exam_year],
                    [
                        'roll_number' => $this->cleanText($attempt->roll_number ?? null),
                        'prelims_cleared' => (bool) ($attempt->prelims_cleared ?? false),
                        'mains_cleared' => (bool) ($attempt->mains_cleared ?? false),
                        'interview_cleared' => (bool) ($attempt->interview_cleared ?? false),
                    ]
                );
            }

            // 8. StudentDocuments (+ copy physical files if present on disk)
            $docsCount = 0;
            foreach ($appDocuments as $doc) {
                $docType = strtolower(trim((string) ($doc->type ?? 'document')));
                $remotePath = trim((string) ($doc->file_path ?? ''));
                if ($remotePath === '') {
                    continue;
                }

                $localPath = $remotePath;
                $sourceFull = $otrStoragePath.DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim($remotePath, '/\\'));

                if (is_file($sourceFull)) {
                    $ext = pathinfo($sourceFull, PATHINFO_EXTENSION) ?: 'bin';
                    $destRel = "student_documents/{$user->id}/{$docType}_".basename($remotePath);
                    Storage::disk('public')->put($destRel, (string) file_get_contents($sourceFull));
                    $localPath = $destRel;
                    $docsCount++;

                    if ($docType === 'photo' && empty($user->avatar)) {
                        $avatarRel = "avatars/student_{$user->id}_".time().".{$ext}";
                        Storage::disk('public')->put($avatarRel, (string) file_get_contents($sourceFull));
                        $user->updateQuietly(['avatar' => $avatarRel]);
                    }
                }

                StudentDocument::updateOrCreate(
                    ['user_id' => $user->id, 'type' => $docType],
                    [
                        'file_path' => $localPath,
                        'file_name' => basename($localPath),
                        'file_hash' => $doc->file_hash ?? null,
                        'is_active' => (bool) ($doc->is_active ?? true),
                        'verified' => (bool) ($doc->verified ?? false),
                        'verified_by' => ! empty($doc->verified) ? $adminId : null,
                        'verified_at' => $this->parseDateTime($doc->verified_at ?? null),
                        'uploaded_at' => $this->parseDateTime($doc->uploaded_at ?? null) ?? now(),
                    ]
                );
            }

            // 9. Enrollment in 2027 Batch Composite Course
            $isPaid = strtolower($paymentStatusRaw) === 'paid';
            $feeStatus = $isPaid ? 'paid' : 'pending';
            $enrolledDate = $paymentDate?->toDateString() ?? $selectedAt?->toDateString() ?? '2026-08-03';

            $enrollment = Enrollment::where('user_id', $user->id)
                ->where('batch_id', $batch->id)
                ->where('course_id', $course->id)
                ->first();

            $outcome = 'updated';
            if (! $enrollment) {
                $outcome = 'created';
                $enrollment = Enrollment::create([
                    'user_id' => $user->id,
                    'student_id' => $excelStudentId ?: $user->student_id,
                    'batch_id' => $batch->id,
                    'course_id' => $course->id,
                    'section_id' => $section->id,
                    'roll_no' => $rollNo ?: null,
                    'application_no' => $appNo,
                    'enrolled_at' => $enrolledDate,
                    'status' => $discontinuation['status'],
                    'discontinued_at' => $discontinuation['discontinued_at'],
                    'discontinued_by' => $discontinuation['is_discontinued'] ? $adminId : null,
                    'cancellation_reason' => $discontinuation['reason'],
                    'fee_amount' => $amountPaid,
                    'fee_status' => $feeStatus,
                    'remarks' => "Imported from 2027 Batch Excel + OTR (Form: {$formNo}, List: {$selectionList}, Fee Month: {$feeApplicableMonth})",
                    'created_by' => $adminId,
                ]);
            } else {
                $enrUpdates = [
                    'student_id' => $excelStudentId ?: $enrollment->student_id,
                    'section_id' => $section->id,
                    'roll_no' => $rollNo ?: $enrollment->roll_no,
                    'application_no' => $appNo,
                    'fee_amount' => $amountPaid,
                    'fee_status' => $feeStatus,
                ];

                if ($discontinuation['is_discontinued']) {
                    $enrUpdates['status'] = $discontinuation['status'];
                    $enrUpdates['discontinued_at'] = $discontinuation['discontinued_at'];
                    $enrUpdates['discontinued_by'] = $enrollment->discontinued_by ?? $adminId;
                    $enrUpdates['cancellation_reason'] = $discontinuation['reason'];
                } elseif (in_array($enrollment->status, [Enrollment::STATUS_DISCONTINUED, Enrollment::STATUS_CANCELLED], true)) {
                    $enrUpdates['status'] = Enrollment::STATUS_ACTIVE;
                    $enrUpdates['discontinued_at'] = null;
                    $enrUpdates['reinstated_at'] = now();
                    $enrUpdates['reinstated_by'] = $adminId;
                    $enrUpdates['reinstatement_reason'] = 'Reinstated from updated 2027 Batch Excel sheet';
                }

                $enrollment->update($enrUpdates);
            }

            // 10. Fee Invoice, Payment Transaction & Student Ledger
            if ($amountPaid > 0) {
                $period = $this->parseFeeMonth($feeApplicableMonth);
                $invoice = StudentFeeInvoice::where('enrollment_id', $enrollment->id)
                    ->where('fee_type_id', $tuitionFeeType->id)
                    ->where('period_month', $period['month'])
                    ->where('period_year', $period['year'])
                    ->first();

                if (! $invoice) {
                    $invoice = StudentFeeInvoice::create([
                        'invoice_no' => StudentFeeInvoice::generateInvoiceNo(),
                        'user_id' => $user->id,
                        'student_id' => $enrollment->student_id,
                        'enrollment_id' => $enrollment->id,
                        'fee_type_id' => $tuitionFeeType->id,
                        'title' => "Monthly Tuition Fee - {$feeApplicableMonth} (2027 Batch - CC)",
                        'description' => "Monthly Tuition Fee for {$feeApplicableMonth} - {$course->name} ({$batch->name}) | Form: {$formNo}",
                        'period_month' => $period['month'],
                        'period_year' => $period['year'],
                        'amount' => $amountPaid,
                        'discount_amount' => 0,
                        'late_fee_amount' => 0,
                        'total_amount' => $amountPaid,
                        'paid_amount' => $isPaid ? $amountPaid : 0,
                        'balance_amount' => $isPaid ? 0 : $amountPaid,
                        'due_date' => Carbon::createFromDate($period['year'], $period['month'], 15),
                        'status' => $isPaid ? StudentFeeInvoice::STATUS_PAID : StudentFeeInvoice::STATUS_PENDING,
                        'paid_at' => $isPaid ? ($verifiedAt ?? $paymentDate ?? now()) : null,
                        'created_by' => $adminId,
                    ]);

                    StudentLedger::create([
                        'ledger_no' => StudentLedger::generateLedgerNo(),
                        'user_id' => $user->id,
                        'student_id' => $enrollment->student_id,
                        'entry_type' => StudentLedger::ENTRY_DEBIT,
                        'amount' => $amountPaid,
                        'balance_after' => $amountPaid,
                        'reference_type' => StudentLedger::REF_INVOICE,
                        'reference_id' => $invoice->id,
                        'description' => "Invoice {$invoice->invoice_no} issued for Monthly Tuition Fee - {$feeApplicableMonth} (2027 Batch)",
                        'transaction_date' => $paymentDate ?? Carbon::parse('2026-08-01'),
                        'created_by' => $adminId,
                    ]);
                }

                $existingTxn = PaymentTransaction::where('invoice_id', $invoice->id)->first();
                if (! $existingTxn) {
                    $txnStatus = $isPaid ? PaymentTransaction::STATUS_SUCCESSFUL : PaymentTransaction::STATUS_UNDER_REVIEW;
                    $txn = PaymentTransaction::create([
                        'transaction_no' => PaymentTransaction::generateTransactionNo(),
                        'invoice_id' => $invoice->id,
                        'user_id' => $user->id,
                        'student_id' => $enrollment->student_id,
                        'fee_type_id' => $tuitionFeeType->id,
                        'amount' => $amountPaid,
                        'currency' => 'INR',
                        'gateway' => PaymentTransaction::GATEWAY_OFFLINE,
                        'payment_method' => strtolower($paymentMode ?: 'upi') === 'upi' ? PaymentTransaction::METHOD_UPI : PaymentTransaction::METHOD_BANK_TRANSFER,
                        'status' => $txnStatus,
                        'is_offline' => true,
                        'offline_reference_id' => $transactionId ?: null,
                        'offline_payment_date' => $paymentDate,
                        'user_remarks' => $admForm->remarks ?? "Admission Form {$formNo}",
                        'verified_by' => $isPaid ? $adminId : null,
                        'verified_at' => $isPaid ? ($verifiedAt ?? $paymentDate ?? now()) : null,
                        'admin_remarks' => 'Imported from 2027 Batch OTR Admission Records',
                        'receipt_no' => $isPaid ? PaymentTransaction::generateReceiptNo() : null,
                        'receipt_generated_at' => $isPaid ? ($verifiedAt ?? $paymentDate ?? now()) : null,
                        'created_by' => $adminId,
                    ]);

                    if ($isPaid) {
                        StudentLedger::create([
                            'ledger_no' => StudentLedger::generateLedgerNo(),
                            'user_id' => $user->id,
                            'student_id' => $enrollment->student_id,
                            'entry_type' => StudentLedger::ENTRY_CREDIT,
                            'amount' => $amountPaid,
                            'balance_after' => 0.00,
                            'reference_type' => StudentLedger::REF_PAYMENT,
                            'reference_id' => $txn->id,
                            'description' => "Payment {$txn->transaction_no} (Ref: {$transactionId}) for {$invoice->invoice_no}",
                            'transaction_date' => $paymentDate ?? Carbon::parse('2026-08-01'),
                            'created_by' => $adminId,
                        ]);
                    }
                }
            }

            // 11. OTR Import Log
            OtrImportLog::updateOrCreate(
                [
                    'application_number' => $appNo,
                    'batch_id' => $batch->id,
                    'course_id' => $course->id,
                ],
                [
                    'user_id' => $user->id,
                    'enrollment_id' => $enrollment->id,
                    'section_id' => $section->id,
                    'imported_by' => $adminId,
                    'admission_selection_id' => $admSelection->id ?? null,
                    'admission_form_id' => $admForm->id ?? null,
                    'admission_form_number' => $formNo ?: null,
                    'application_id' => $otrApp->id,
                    'exam_id' => $otrApp->exam_id,
                    'exam_code' => $otrExam->exam_code ?? null,
                    'urn' => $urn ?: $user->urn,
                    'candidate_name' => $candidateName,
                    'candidate_email' => $candidateEmail,
                    'candidate_phone' => $candidatePhone,
                    'status' => OtrImportLog::STATUS_SUCCESS,
                    'action_taken' => $isNewUser ? OtrImportLog::ACTION_CREATED_AND_ENROLLED : OtrImportLog::ACTION_ENROLLED_EXISTING,
                    'downloaded_documents_count' => $docsCount,
                    'payload_snapshot' => [
                        'excel_student_id' => $excelStudentId,
                        'section' => $section->name,
                        'roll_no' => $rollNo,
                        'selection_list' => $selectionList,
                        'fee_applicable_month' => $feeApplicableMonth,
                        'payment_status' => $paymentStatusRaw,
                        'amount_paid' => $amountPaid,
                        'transaction_id' => $transactionId,
                    ],
                    'error_message' => null,
                ]
            );

            return $outcome;
        });
    }

    protected function cleanText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);
        if ($trimmed === '' || strtoupper($trimmed) === 'N/A') {
            return null;
        }

        return $trimmed;
    }

    protected function limitText(?string $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }

    protected function cleanJsonOrText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value)) {
            return json_encode($value);
        }
        $str = trim((string) $value);
        if ($str === '' || strtoupper($str) === 'N/A') {
            return null;
        }
        // Unwrap double-encoded JSON strings from OTR
        $first = json_decode($str, true);
        if (is_string($first)) {
            $second = json_decode($first, true);
            if (is_array($second)) {
                return json_encode($second);
            }

            return $first;
        }
        if (is_array($first)) {
            return json_encode($first);
        }

        return $str;
    }

    protected function normalizeGender(mixed $value): ?string
    {
        $g = strtolower(trim((string) $value));

        return match ($g) {
            'male', 'm' => 'Male',
            'female', 'f' => 'Female',
            'other', 'transgender', 'third gender' => 'Other',
            default => $g !== '' ? ucfirst($g) : null,
        };
    }

    protected function parseDate(mixed $value): ?Carbon
    {
        if ($value === null || $value === '' || strtoupper((string) $value) === 'N/A') {
            return null;
        }
        try {
            if (is_numeric($value)) {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value));
            }

            return Carbon::parse((string) $value);
        } catch (\Throwable) {
            return null;
        }
    }

    protected function parseDateTime(mixed $value): ?Carbon
    {
        return $this->parseDate($value);
    }

    /**
     * @return array{month: int, year: int}
     */
    protected function parseFeeMonth(string $label): array
    {
        try {
            $dt = Carbon::parse('1 '.$label);

            return ['month' => (int) $dt->month, 'year' => (int) $dt->year];
        } catch (\Throwable) {
            return ['month' => 8, 'year' => 2026];
        }
    }

    /**
     * Parse Discontinued Status column (date or text keyword) and Admission Status.
     *
     * @return array{is_discontinued: bool, status: string, discontinued_at: ?string, reason: ?string}
     */
    protected function parseDiscontinuation(mixed $discontinuedCol, mixed $admissionStatusCol): array
    {
        $rawDisc = is_string($discontinuedCol) ? trim($discontinuedCol) : $discontinuedCol;
        $rawAdm = strtolower(trim((string) ($admissionStatusCol ?? '')));

        if ($rawDisc !== null && $rawDisc !== '' && ! in_array(strtoupper((string) $rawDisc), ['N/A', 'ACTIVE', 'NONE'], true)) {
            $dt = $this->parseDate($rawDisc);
            if ($dt) {
                return [
                    'is_discontinued' => true,
                    'status' => Enrollment::STATUS_DISCONTINUED,
                    'discontinued_at' => $dt->toDateString(),
                    'reason' => "Discontinued from Composite Course (effective {$dt->format('d M Y')})",
                ];
            }

            $lower = strtolower((string) $rawDisc);
            if (str_contains($lower, 'withdraw') || str_contains($lower, 'cancel')) {
                return [
                    'is_discontinued' => true,
                    'status' => Enrollment::STATUS_CANCELLED,
                    'discontinued_at' => now()->toDateString(),
                    'reason' => "Withdrawn from Composite Course ({$rawDisc})",
                ];
            }

            return [
                'is_discontinued' => true,
                'status' => Enrollment::STATUS_DISCONTINUED,
                'discontinued_at' => now()->toDateString(),
                'reason' => "Discontinued from Composite Course ({$rawDisc})",
            ];
        }

        if (str_contains($rawAdm, 'discontinu') || str_contains($rawAdm, 'withdraw')) {
            return [
                'is_discontinued' => true,
                'status' => str_contains($rawAdm, 'withdraw') ? Enrollment::STATUS_CANCELLED : Enrollment::STATUS_DISCONTINUED,
                'discontinued_at' => now()->toDateString(),
                'reason' => "Marked {$admissionStatusCol} in 2027 Batch Excel",
            ];
        }

        return [
            'is_discontinued' => false,
            'status' => Enrollment::STATUS_ACTIVE,
            'discontinued_at' => null,
            'reason' => null,
        ];
    }
}
