<?php

namespace Database\Seeders;

use App\Models\StudentAddress;
use App\Models\StudentEducation;
use App\Models\StudentEmployment;
use App\Models\StudentOtherDetail;
use App\Models\StudentProfile;
use App\Models\UpscAttempt;
use App\Models\User;
use App\Services\AuditLogService;
use Database\Seeders\Concerns\ImportsBatchStudents;
use Database\Seeders\Concerns\ImportsLegacyDocuments;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class Legacy2024PortalEnrichmentSeeder extends Seeder
{
    use ImportsBatchStudents;
    use ImportsLegacyDocuments;

    /**
     * Enrich MIS student records and documents from 2024 Batch Portal (only is_updated = 1).
     */
    public function run(): void
    {
        if (app()->runningUnitTests() && ! env('RUN_LEGACY_SEEDERS_IN_TESTS', false)) {
            return;
        }

        $legacyDb = $this->connectLegacyDb(env('LEGACY_2024_PORTAL_DB', 'legacy_2024_portal'));
        if (! $legacyDb) {
            $this->command?->warn('Legacy2024PortalEnrichmentSeeder skipped: legacy_2024_portal database unavailable.');

            return;
        }

        $uploadsPath = rtrim((string) env('LEGACY_2024_PORTAL_UPLOADS_PATH', 'C:\\Users\\nilan\\Downloads\\Antigravity Workspace\\old apps\\2024 Batch Portal\\uploads\\student'), '\\/');
        $adminId = User::role('Super Administrator')->value('id') ?? User::value('id');

        $students = $legacyDb->query('SELECT * FROM students WHERE is_updated = 1')->fetchAll();

        $matched = 0;
        $unmatched = 0;
        $docsCopied = 0;
        $failed = 0;

        foreach ($students as $row) {
            try {
                $email = strtolower(trim((string) ($row['email'] ?? '')));
                $phone = $this->normalizePhone((string) ($row['phone'] ?? ''));
                $fullName = $this->cleanName(trim(($row['first_name'] ?? '').' '.($row['last_name'] ?? '')));
                $fatherName = $this->titleCase((string) ($row['father_name'] ?? ''));
                $legacyStudentId = trim((string) ($row['student_id'] ?? ''));

                $user = null;
                if ($email !== '') {
                    $user = User::withTrashed()->where('email', $email)->first();
                }
                if (! $user && $phone) {
                    $user = User::withTrashed()->where('phone', $phone)->first();
                }
                if (! $user && $legacyStudentId !== '') {
                    $user = User::withTrashed()->where('student_id', $legacyStudentId)->first();
                }
                if (! $user && $fullName !== '' && $fatherName !== '') {
                    $user = $this->findStudentByNameAndGuardian($fullName, $fatherName);
                }

                if (! $user) {
                    $unmatched++;

                    continue;
                }

                DB::transaction(function () use ($legacyDb, $row, $user, $uploadsPath, $adminId, &$docsCopied): void {
                    if ($user->trashed()) {
                        $user->restore();
                    }

                    $dob = $this->parseExcelDate($row['dob'] ?? null);
                    $gender = $this->normalizeGender($row['gender'] ?? null);
                    $whatsapp = $this->normalizePhone((string) ($row['whatsapp'] ?? ''));
                    $idProofType = $this->cleanText((string) ($row['id_proof_type'] ?? ''));
                    $idProofNo = $this->cleanText((string) ($row['id_proofno'] ?? ($row['voter_id'] ?? '')));

                    $userUpdates = [];
                    if (empty($user->dob) && $dob) {
                        $userUpdates['dob'] = $dob;
                    }
                    if (empty($user->gender) && $gender) {
                        $userUpdates['gender'] = $gender;
                    }
                    if (empty($user->whatsapp_no) && $whatsapp) {
                        $userUpdates['whatsapp_no'] = $whatsapp;
                    }
                    if (empty($user->id_type) && $idProofType !== '') {
                        $userUpdates['id_type'] = Str::limit($idProofType, 50, '');
                    }
                    if (empty($user->id_number) && $idProofNo !== '') {
                        $userUpdates['id_number'] = Str::limit($idProofNo, 100, '');
                    }
                    if (empty($user->tenth_roll) && ! empty($row['secondary_admit'])) {
                        $userUpdates['tenth_roll'] = Str::limit(trim((string) $row['secondary_admit']), 50, '');
                    }
                    if (! empty($userUpdates)) {
                        $user->updateQuietly($userUpdates);
                    }

                    // Profile
                    $profile = StudentProfile::firstOrNew(['user_id' => $user->id]);
                    $fillIfEmpty = [
                        'father_name' => $this->titleCase((string) ($row['father_name'] ?? '')),
                        'mother_name' => $this->titleCase((string) ($row['mother_name'] ?? '')),
                        'father_occupation' => $this->cleanText((string) ($row['father_occupation'] ?? '')),
                        'mother_occupation' => $this->cleanText((string) ($row['mother_occupation'] ?? '')),
                        'subcaste' => $this->cleanText((string) ($row['caste'] ?? '')),
                        'cert_no' => $this->cleanText((string) ($row['caste_certificate_no'] ?? '')),
                        'issued_by' => $this->cleanText((string) ($row['caste_issued_by'] ?? '')),
                        'school_language' => $this->cleanText((string) ($row['school_medium'] ?? '')),
                        'upsc_community' => $this->cleanText((string) ($row['upsc_category'] ?? '')),
                        'highest_edu' => Str::limit($this->cleanText((string) ($row['highest_qualification'] ?? '')), 100, ''),
                        'hobbies' => $this->cleanText((string) ($row['hobbies'] ?? '')),
                        'activities' => $this->cleanText((string) ($row['other_activities'] ?? '')),
                    ];
                    foreach ($fillIfEmpty as $field => $val) {
                        if (empty($profile->{$field}) && $val !== '') {
                            $profile->{$field} = $val;
                        }
                    }
                    if (empty($profile->dob) && $dob) {
                        $profile->dob = $dob;
                    }
                    if (empty($profile->gender) && $gender) {
                        $profile->gender = $gender;
                    }
                    if (empty($profile->issued_date) && ! empty($row['caste_date_of_issue'])) {
                        $profile->issued_date = $this->parseExcelDate($row['caste_date_of_issue']);
                    }
                    if (empty($profile->family_income) && is_numeric($row['family_income'] ?? null)) {
                        $profile->family_income = (float) $row['family_income'];
                    }
                    if (empty($profile->distance) && is_numeric($row['distance_saltlake'] ?? null)) {
                        $profile->distance = (float) $row['distance_saltlake'];
                    }
                    if (strtolower(trim((string) ($row['is_ph'] ?? ''))) === 'yes' || (int) ($row['is_ph'] ?? 0) === 1) {
                        $profile->is_pwbd = true;
                        $profile->pwbd_type = $profile->pwbd_type ?: ($this->cleanText((string) ($row['pwbd_type'] ?? '')) ?: null);
                        $profile->pwbd_cert_no = $profile->pwbd_cert_no ?: ($this->cleanText((string) ($row['pwbd_certificate_no'] ?? '')) ?: null);
                        $profile->pwbd_issued_by = $profile->pwbd_issued_by ?: ($this->cleanText((string) ($row['pwbd_issued_by'] ?? '')) ?: null);
                    }
                    $profile->save();

                    // Addresses (Permanent & Correspondence)
                    foreach ([
                        'permanent' => ['addr' => 'permanent_address', 'dist' => 'permanent_district', 'state' => 'permanent_province', 'pin' => 'permanent_pincode'],
                        'correspondence' => ['addr' => 'present_address', 'dist' => 'present_district', 'state' => 'present_province', 'pin' => 'present_pincode'],
                    ] as $type => $cols) {
                        $addrLine = $this->cleanText((string) ($row[$cols['addr']] ?? ''));
                        $dist = $this->titleCase((string) ($row[$cols['dist']] ?? ''));
                        $state = $this->titleCase((string) ($row[$cols['state']] ?? ''));
                        $pin = trim((string) ($row[$cols['pin']] ?? ''));
                        if ($addrLine !== '' || $dist !== '' || $pin !== '') {
                            StudentAddress::updateOrCreate(
                                ['user_id' => $user->id, 'address_type' => $type],
                                [
                                    'address_line1' => Str::limit($addrLine ?: 'N/A', 255, ''),
                                    'district' => $dist ? Str::limit($dist, 100, '') : null,
                                    'state' => $state ? Str::limit($state, 100, '') : null,
                                    'pin_code' => $pin ? Str::limit($pin, 20, '') : null,
                                ]
                            );
                        }
                    }

                    // Educations (10th, 12th, UG, PG)
                    $eduConfigs = [
                        ['level' => 'Secondary (10th)', 'board' => 'secondary_board', 'inst' => 'school_name', 'subj' => 'school_subjects', 'yr' => 'school_year', 'tot' => 'school_total', 'obt' => 'school_obtain', 'pct' => 'school_percentage', 'gpa' => 'school_gpa', 'highest' => false],
                        ['level' => 'Higher Secondary (12th)', 'board' => 'hs_board', 'inst' => 'hschool_name', 'subj' => 'hschool_subjects', 'yr' => 'hschool_year', 'tot' => 'hschool_total', 'obt' => 'hschool_obtain', 'pct' => 'hschool_percentage', 'gpa' => 'hschool_gpa', 'highest' => false],
                        ['level' => 'Graduate', 'board' => 'uguniversity_name', 'inst' => 'ugcollage_name', 'subj' => 'ug_subjects', 'yr' => 'ug_year', 'tot' => 'ug_total', 'obt' => 'ug_obtain', 'pct' => 'ug_percentage', 'gpa' => 'ug_gpa', 'highest' => empty($row['pg_subjects'])],
                        ['level' => 'Post Graduate', 'board' => 'pguniversity_name', 'inst' => 'pginstitute_name', 'subj' => 'pg_subjects', 'yr' => 'pg_year', 'tot' => 'pg_total', 'obt' => 'pg_obtain', 'pct' => 'pg_percentage', 'gpa' => 'pg_gpa', 'highest' => true],
                    ];
                    foreach ($eduConfigs as $cfg) {
                        $board = $this->cleanText((string) ($row[$cfg['board']] ?? ''));
                        $inst = $this->cleanText((string) ($row[$cfg['inst']] ?? ''));
                        $subj = $this->cleanText((string) ($row[$cfg['subj']] ?? ''));
                        $pct = $this->normalizePercentage($row[$cfg['pct']] ?? null);
                        if ($board === '' && $inst === '' && $subj === '' && $pct === null) {
                            continue;
                        }
                        $yr = (int) preg_replace('/\D/', '', (string) ($row[$cfg['yr']] ?? '0'));
                        $cgpaRaw = $row[$cfg['gpa']] ?? null;
                        $cgpa = (is_numeric($cgpaRaw) && (float) $cgpaRaw > 0 && (float) $cgpaRaw <= 10.0) ? round((float) $cgpaRaw, 2) : null;

                        StudentEducation::updateOrCreate(
                            ['user_id' => $user->id, 'level' => $cfg['level']],
                            [
                                'board_university' => $board ? Str::limit($board, 150, '') : null,
                                'institute' => $inst ? Str::limit($inst, 150, '') : null,
                                'stream_subject' => $subj ? Str::limit($subj, 150, '') : null,
                                'passing_year' => ($yr >= 1990 && $yr <= 2030) ? $yr : null,
                                'total_marks' => (is_numeric($row[$cfg['tot']] ?? null) && (int) $row[$cfg['tot']] > 0) ? (int) $row[$cfg['tot']] : null,
                                'marks_obtained' => (is_numeric($row[$cfg['obt']] ?? null) && (int) $row[$cfg['obt']] >= 0) ? (int) $row[$cfg['obt']] : null,
                                'percentage' => $pct,
                                'cgpa' => $cgpa,
                                'completion_status' => 'completed',
                                'is_highest' => $cfg['highest'],
                            ]
                        );
                    }

                    // Employments
                    $empStmt = $legacyDb->prepare('SELECT * FROM employments_details WHERE student_id = ?');
                    $empStmt->execute([$row['id']]);
                    foreach ($empStmt->fetchAll() as $emp) {
                        $employer = $this->cleanText((string) ($emp['employer_name'] ?? ''));
                        $desig = $this->cleanText((string) ($emp['employer_designation'] ?? ''));
                        if ($employer === '' && $desig === '') {
                            continue;
                        }
                        StudentEmployment::updateOrCreate(
                            ['user_id' => $user->id, 'employer_name' => Str::limit($employer ?: 'N/A', 150, '')],
                            [
                                'designation' => $desig ? Str::limit($desig, 150, '') : null,
                                'location' => $this->cleanText((string) ($emp['employer_place'] ?? '')) ?: null,
                                'nature_of_employment' => $this->cleanText((string) ($emp['nature'] ?? '')) ?: null,
                            ]
                        );
                    }

                    // UPSC Attempts & Other Details
                    $other = StudentOtherDetail::firstOrNew(['user_id' => $user->id]);
                    if (! empty($row['upsc_optional']) && empty($other->optional_subject)) {
                        $other->optional_subject = Str::limit($this->cleanText((string) $row['upsc_optional']), 150, '');
                    }
                    if (is_numeric($row['attempt_no'] ?? null) && (int) $row['attempt_no'] > (int) $other->attempts_already_given) {
                        $other->attempts_already_given = (int) $row['attempt_no'];
                    }
                    $other->save();

                    $examStmt = $legacyDb->prepare('SELECT * FROM student_appeared_exams WHERE student_id = ?');
                    $examStmt->execute([$row['id']]);
                    foreach ($examStmt->fetchAll() as $ex) {
                        $yr = (int) ($ex['year'] ?? 0);
                        if ($yr < 2000 || $yr > 2030) {
                            continue;
                        }
                        $status = strtolower((string) ($ex['exam_status'] ?? ''));
                        UpscAttempt::updateOrCreate(
                            ['user_id' => $user->id, 'exam_year' => $yr],
                            [
                                'roll_number' => $this->cleanText((string) ($ex['roll_no'] ?? '')) ?: null,
                                'prelims_cleared' => str_contains($status, 'prelims') || str_contains($status, 'mains') || str_contains($status, 'interview'),
                                'mains_cleared' => str_contains($status, 'mains') || str_contains($status, 'interview'),
                                'interview_cleared' => str_contains($status, 'select'),
                            ]
                        );
                    }

                    // Documents (exclude payment attachments)
                    $docFields = [
                        'photo' => 'photo',
                        'signature' => 'signature',
                        'voter_id_attachment' => 'id_proof',
                        'secondary_admit_attachement' => 'secondary_admit',
                        'category_certificate_attachment' => 'caste_certificate',
                        'pwbd_certificate_attachment' => 'pwbd_certificate',
                    ];
                    foreach ($docFields as $col => $docType) {
                        $fileName = trim((string) ($row[$col] ?? ''));
                        if ($fileName === '' || $fileName === '0') {
                            continue;
                        }
                        $fullPath = $uploadsPath.DIRECTORY_SEPARATOR.$fileName;
                        if ($this->importLocalStudentDocument($user, $docType, $fullPath, $fileName, adminId: $adminId)) {
                            $docsCopied++;
                        }
                    }
                });

                $matched++;
            } catch (\Throwable $e) {
                $failed++;
                Log::error('Legacy2024PortalEnrichmentSeeder failed', ['legacy_id' => $row['id'] ?? null, 'error' => $e->getMessage()]);
            }
        }

        AuditLogService::log(
            event: 'legacy_2024_portal_enrichment_completed',
            description: "2024 Batch Portal enrichment (is_updated=1) completed: {$matched} matched, {$unmatched} unmatched, {$docsCopied} docs copied, {$failed} failed.",
            newValues: compact('matched', 'unmatched', 'docsCopied', 'failed'),
            userId: $adminId
        );

        $this->command?->info("Legacy2024PortalEnrichmentSeeder finished: matched={$matched}, unmatched={$unmatched}, docs_copied={$docsCopied}, failed={$failed}.");
    }
}
