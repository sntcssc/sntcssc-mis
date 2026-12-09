<?php

namespace Database\Seeders;

use App\Models\Enrollment;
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

class Legacy2026OtrEnrichmentSeeder extends Seeder
{
    use ImportsBatchStudents;
    use ImportsLegacyDocuments;

    /**
     * Enrich 2026 Batch students from 2026 Batch OTR DB & storage (matching Application No., email, phone, or name+father).
     */
    public function run(): void
    {
        if (app()->runningUnitTests() && ! env('RUN_LEGACY_SEEDERS_IN_TESTS', false)) {
            return;
        }

        $legacyDb = $this->connectLegacyDb(env('LEGACY_2026_OTR_DB', 'legacy_2026_otr'));
        if (! $legacyDb) {
            $this->command?->warn('Legacy2026OtrEnrichmentSeeder skipped: legacy_2026_otr database unavailable.');

            return;
        }

        $storagePath = rtrim((string) env('LEGACY_2026_OTR_STORAGE_PATH', 'C:\\Users\\nilan\\Downloads\\Antigravity Workspace\\old apps\\2026 Batch OTR\\storage\\app\\public'), '\\/');
        $adminId = User::role('Super Administrator')->value('id') ?? User::value('id');

        $applications = $legacyDb->query('SELECT * FROM applications ORDER BY id ASC')->fetchAll();

        $matched = 0;
        $docsCopied = 0;
        $failed = 0;

        foreach ($applications as $appRow) {
            try {
                $appNo = trim((string) ($appRow['application_number'] ?? ''));

                $stuStmt = $legacyDb->prepare('SELECT * FROM students WHERE id = ? LIMIT 1');
                $stuStmt->execute([$appRow['student_id']]);
                $stu = $stuStmt->fetch() ?: [];

                $profStmt = $legacyDb->prepare('SELECT * FROM student_profiles WHERE id = ? LIMIT 1');
                $profStmt->execute([$appRow['student_profile_id']]);
                $prof = $profStmt->fetch() ?: [];

                $email = strtolower(trim((string) ($prof['email'] ?? ($stu['email'] ?? ''))));
                $phone = $this->normalizePhone((string) ($prof['mobile'] ?? ($stu['mobile'] ?? '')));
                $fullName = $this->cleanName(trim(($prof['first_name'] ?? ($stu['first_name'] ?? '')).' '.($prof['last_name'] ?? ($stu['last_name'] ?? ''))));
                $fatherName = $this->titleCase((string) ($prof['father_name'] ?? ''));

                // 1. Match by Application No. in enrollments (primary for CC 2026 Batch)
                $user = null;
                if ($appNo !== '') {
                    $enrUserId = Enrollment::where('application_no', $appNo)->value('user_id');
                    if ($enrUserId) {
                        $user = User::withTrashed()->find($enrUserId);
                    }
                }
                if (! $user && $email !== '') {
                    $user = User::withTrashed()->where('email', $email)->first();
                }
                if (! $user && $phone) {
                    $user = User::withTrashed()->where('phone', $phone)->first();
                }
                if (! $user && $fullName !== '' && $fatherName !== '') {
                    $user = $this->findStudentByNameAndGuardian($fullName, $fatherName);
                }

                if (! $user) {
                    continue;
                }

                DB::transaction(function () use ($legacyDb, $appRow, $stu, $prof, $user, $storagePath, $adminId, &$docsCopied): void {
                    if ($user->trashed()) {
                        $user->restore();
                    }

                    $dob = $this->parseExcelDate($prof['dob'] ?? ($stu['dob'] ?? null));
                    $gender = $this->normalizeGender($prof['gender'] ?? ($stu['gender'] ?? null));
                    $whatsapp = $this->normalizePhone((string) ($prof['whatsapp'] ?? ''));
                    $tenthRoll = trim((string) ($prof['secondary_roll'] ?? ($stu['secondary_roll'] ?? '')));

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
                    if (empty($user->tenth_roll) && $tenthRoll !== '') {
                        $userUpdates['tenth_roll'] = Str::limit($tenthRoll, 50, '');
                    }
                    if (! empty($userUpdates)) {
                        $user->updateQuietly($userUpdates);
                    }

                    // StudentProfile
                    $profile = StudentProfile::firstOrNew(['user_id' => $user->id]);
                    $fillIfEmpty = [
                        'father_name' => $this->titleCase((string) ($prof['father_name'] ?? '')),
                        'mother_name' => $this->titleCase((string) ($prof['mother_name'] ?? '')),
                        'father_occupation' => $this->cleanText((string) ($prof['father_occupation'] ?? '')),
                        'mother_occupation' => $this->cleanText((string) ($prof['mother_occupation'] ?? '')),
                        'occupation' => $this->cleanText((string) ($prof['occupation'] ?? '')),
                        'cert_no' => $this->cleanText((string) ($prof['cat_cert_no'] ?? ($stu['cat_cert_no'] ?? ''))),
                        'issued_by' => $this->cleanText((string) ($prof['cat_issue_by'] ?? ($stu['cat_issue_by'] ?? ''))),
                        'school_language' => $this->cleanText((string) ($prof['school_language'] ?? '')),
                        'upsc_community' => $this->cleanText((string) ($prof['upsc_community'] ?? '')),
                        'highest_edu' => Str::limit($this->cleanText((string) ($prof['highest_qualification'] ?? ($stu['highest_qualification'] ?? ''))), 100, ''),
                        'activities' => $this->cleanText((string) ($prof['activities'] ?? '')),
                        'hobbies' => $this->cleanText((string) ($prof['hobbies'] ?? '')),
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
                    $cat = $this->normalizeCategory((string) ($prof['category'] ?? ($stu['category'] ?? '')));
                    if (empty($profile->category) && $cat) {
                        $profile->category = $cat;
                        $profile->verified_category = $cat;
                    }
                    if (empty($profile->issued_date)) {
                        $profile->issued_date = $this->parseExcelDate($prof['cat_issue_date'] ?? ($stu['cat_issue_date'] ?? null));
                    }
                    if (empty($profile->family_income) && is_numeric($prof['family_income'] ?? null)) {
                        $profile->family_income = (float) $prof['family_income'];
                    }
                    if (empty($profile->distance) && is_numeric($prof['distance'] ?? null)) {
                        $profile->distance = (float) $prof['distance'];
                    }
                    if (! empty($prof['is_pwbd'])) {
                        $profile->is_pwbd = true;
                    }
                    $profile->save();

                    // Application Addresses
                    $addrStmt = $legacyDb->prepare('SELECT * FROM application_addresses WHERE application_id = ?');
                    $addrStmt->execute([$appRow['id']]);
                    foreach ($addrStmt->fetchAll() as $addr) {
                        $addrType = strtolower(trim((string) ($addr['type'] ?? 'permanent')));
                        if (! in_array($addrType, ['permanent', 'correspondence'], true)) {
                            $addrType = 'correspondence';
                        }
                        StudentAddress::updateOrCreate(
                            ['user_id' => $user->id, 'address_type' => $addrType],
                            [
                                'state' => $this->titleCase((string) ($addr['state'] ?? '')) ?: null,
                                'district' => $this->titleCase((string) ($addr['district'] ?? '')) ?: null,
                                'subdistrict' => $this->titleCase((string) ($addr['subdistrict'] ?? '')) ?: null,
                                'address_line1' => Str::limit($this->cleanText((string) ($addr['address_line1'] ?? '')) ?: 'N/A', 255, ''),
                                'address_line2' => $this->cleanText((string) ($addr['address_line2'] ?? '')) ?: null,
                                'post_office' => $this->titleCase((string) ($addr['post_office'] ?? '')) ?: null,
                                'police_station' => $this->titleCase((string) ($addr['police_station'] ?? '')) ?: null,
                                'pin_code' => trim((string) ($addr['pin_code'] ?? '')) ?: null,
                            ]
                        );
                    }

                    // Academic Qualifications
                    $eduStmt = $legacyDb->prepare('SELECT * FROM application_academic_qualifications WHERE application_id = ?');
                    $eduStmt->execute([$appRow['id']]);
                    foreach ($eduStmt->fetchAll() as $edu) {
                        $level = $this->cleanText((string) ($edu['level'] ?? ''));
                        if ($level === '') {
                            continue;
                        }
                        $cgpaRaw = $edu['cgpa'] ?? null;
                        $cgpa = (is_numeric($cgpaRaw) && (float) $cgpaRaw > 0 && (float) $cgpaRaw <= 10.0) ? round((float) $cgpaRaw, 2) : null;
                        StudentEducation::updateOrCreate(
                            ['user_id' => $user->id, 'level' => Str::limit($level, 50, '')],
                            [
                                'institute' => Str::limit($this->cleanText((string) ($edu['institute'] ?? '')), 150, '') ?: null,
                                'board_university' => Str::limit($this->cleanText((string) ($edu['board_university'] ?? '')), 150, '') ?: null,
                                'stream_subject' => Str::limit($this->cleanText((string) ($edu['subjects'] ?? '')), 150, '') ?: null,
                                'passing_year' => is_numeric($edu['year_passed'] ?? null) ? (int) $edu['year_passed'] : null,
                                'total_marks' => is_numeric($edu['total_marks'] ?? null) ? (int) $edu['total_marks'] : null,
                                'marks_obtained' => is_numeric($edu['marks_obtained'] ?? null) ? (int) $edu['marks_obtained'] : null,
                                'percentage' => $this->normalizePercentage($edu['percentage'] ?? null),
                                'cgpa' => $cgpa,
                                'division' => $this->cleanText((string) ($edu['division'] ?? '')) ?: null,
                                'completion_status' => ! empty($edu['is_completed']) ? 'completed' : 'pursuing',
                            ]
                        );
                    }

                    // Employment Histories
                    $empStmt = $legacyDb->prepare('SELECT * FROM employment_histories WHERE application_id = ?');
                    $empStmt->execute([$appRow['id']]);
                    foreach ($empStmt->fetchAll() as $emp) {
                        if (empty($emp['is_employed']) && empty($emp['employer']) && empty($emp['designation'])) {
                            continue;
                        }
                        StudentEmployment::updateOrCreate(
                            ['user_id' => $user->id, 'employer_name' => Str::limit($this->cleanText((string) ($emp['employer'] ?? '')) ?: 'Self / Other', 150, '')],
                            [
                                'designation' => Str::limit($this->cleanText((string) ($emp['designation'] ?? '')), 150, '') ?: null,
                                'location' => $this->cleanText((string) ($emp['location'] ?? '')) ?: null,
                                'is_current' => (bool) ($emp['is_employed'] ?? false),
                            ]
                        );
                    }

                    // Other Details + Current Enrollments
                    $other = StudentOtherDetail::firstOrNew(['user_id' => $user->id]);
                    if (! empty($appRow['optional_subject']) && empty($other->optional_subject)) {
                        $other->optional_subject = Str::limit($this->cleanText((string) $appRow['optional_subject']), 150, '');
                    }
                    if (is_numeric($appRow['upsc_attempts_count'] ?? null) && (int) $appRow['upsc_attempts_count'] > (int) $other->attempts_already_given) {
                        $other->attempts_already_given = (int) $appRow['upsc_attempts_count'];
                    }
                    $ceStmt = $legacyDb->prepare('SELECT course_name, institute FROM current_enrollments WHERE application_id = ?');
                    $ceStmt->execute([$appRow['id']]);
                    $ceRows = $ceStmt->fetchAll();
                    if (! empty($ceRows)) {
                        $dynamic = is_array($other->dynamic_fields) ? $other->dynamic_fields : [];
                        $dynamic['otr_2026_current_enrollments'] = $ceRows;
                        $other->dynamic_fields = $dynamic;
                    }
                    $other->save();

                    // UPSC Attempts
                    $attStmt = $legacyDb->prepare('SELECT * FROM upsc_attempts WHERE application_id = ?');
                    $attStmt->execute([$appRow['id']]);
                    foreach ($attStmt->fetchAll() as $att) {
                        $yr = (int) ($att['exam_year'] ?? 0);
                        if ($yr < 2000 || $yr > 2030) {
                            continue;
                        }
                        UpscAttempt::updateOrCreate(
                            ['user_id' => $user->id, 'exam_year' => $yr],
                            [
                                'roll_number' => $this->cleanText((string) ($att['roll_number'] ?? '')) ?: null,
                                'prelims_cleared' => (bool) ($att['prelims_cleared'] ?? false),
                                'mains_cleared' => (bool) ($att['mains_cleared'] ?? false),
                            ]
                        );
                    }

                    // Documents (strictly exclude payment_ss)
                    $docStmt = $legacyDb->prepare("SELECT * FROM documents WHERE application_id = ? AND type != 'payment_ss'");
                    $docStmt->execute([$appRow['id']]);
                    foreach ($docStmt->fetchAll() as $doc) {
                        $relPath = ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) ($doc['file_path'] ?? '')), DIRECTORY_SEPARATOR);
                        if ($relPath === '') {
                            continue;
                        }
                        $fullPath = $storagePath.DIRECTORY_SEPARATOR.$relPath;
                        if ($this->importLocalStudentDocument(
                            user: $user,
                            docType: (string) ($doc['type'] ?? 'document'),
                            sourceFullPath: $fullPath,
                            originalName: basename($relPath),
                            verifiedAt: $doc['verified_at'] ?? null,
                            uploadedAt: $doc['uploaded_at'] ?? null,
                            verified: ($doc['verification_status'] ?? '') === 'verified',
                            adminId: $adminId
                        )) {
                            $docsCopied++;
                        }
                    }
                });

                $matched++;
            } catch (\Throwable $e) {
                $failed++;
                Log::error('Legacy2026OtrEnrichmentSeeder failed', ['app_no' => $appRow['application_number'] ?? null, 'error' => $e->getMessage()]);
            }
        }

        AuditLogService::log(
            event: 'legacy_2026_otr_enrichment_completed',
            description: "2026 Batch OTR enrichment completed: {$matched} matched, {$docsCopied} docs copied, {$failed} failed.",
            newValues: compact('matched', 'docsCopied', 'failed'),
            userId: $adminId
        );

        $this->command?->info("Legacy2026OtrEnrichmentSeeder finished: matched={$matched}, docs_copied={$docsCopied}, failed={$failed}.");
    }
}
