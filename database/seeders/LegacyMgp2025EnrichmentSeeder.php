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

class LegacyMgp2025EnrichmentSeeder extends Seeder
{
    use ImportsBatchStudents;
    use ImportsLegacyDocuments;

    /**
     * Enrich MIS student records and documents from MGP AND IGP 2025 DB & storage.
     */
    public function run(): void
    {
        if (app()->runningUnitTests() && ! env('RUN_LEGACY_SEEDERS_IN_TESTS', false)) {
            return;
        }

        $legacyDb = $this->connectLegacyDb(env('LEGACY_MGP_2025_DB', 'legacy_mgp_2025'));
        if (! $legacyDb) {
            $this->command?->warn('LegacyMgp2025EnrichmentSeeder skipped: legacy_mgp_2025 database unavailable.');

            return;
        }

        $storagePath = rtrim((string) env('LEGACY_MGP_2025_STORAGE_PATH', 'C:\\Users\\nilan\\Downloads\\Antigravity Workspace\\old apps\\MGP AND IGP 2025\\storage\\app\\public'), '\\/');
        $adminId = User::role('Super Administrator')->value('id') ?? User::value('id');

        $registrations = $legacyDb->query('SELECT * FROM registrations WHERE deleted_at IS NULL')->fetchAll();

        $matched = 0;
        $unmatched = 0;
        $docsCopied = 0;
        $failed = 0;

        foreach ($registrations as $row) {
            try {
                [$email, $altEmails] = $this->parseEmails(trim((string) ($row['email'] ?? '')).' '.trim((string) ($row['alternate_email'] ?? '')));
                $phone = $this->normalizePhone((string) ($row['mobile_no'] ?? ''));
                $altPhone = $this->normalizePhone((string) ($row['alternate_mobile_no'] ?? ''));
                $whatsapp = $this->normalizePhone((string) ($row['whatsapp_no'] ?? ''));
                $fullName = $this->cleanName(trim(($row['first_name'] ?? '').' '.($row['last_name'] ?? '')));
                $fatherName = $this->titleCase((string) ($row['fathers_name'] ?? ''));
                $sntRoll = trim((string) ($row['sntcssc_roll_no'] ?? ''));

                $user = null;
                foreach (array_values(array_unique(array_filter(array_merge([$email], $altEmails)))) as $em) {
                    $user = User::withTrashed()->where('email', $em)->first();
                    if ($user) {
                        break;
                    }
                }
                if (! $user) {
                    foreach (array_values(array_unique(array_filter([$phone, $altPhone, $whatsapp]))) as $ph) {
                        $user = User::withTrashed()->where('phone', $ph)->first();
                        if ($user) {
                            break;
                        }
                    }
                }
                if (! $user && $sntRoll !== '') {
                    $user = User::withTrashed()->where('student_id', $sntRoll)->first();
                }
                if (! $user && $fullName !== '' && $fatherName !== '') {
                    $user = $this->findStudentByNameAndGuardian($fullName, $fatherName);
                }

                if (! $user) {
                    $unmatched++;

                    continue;
                }

                DB::transaction(function () use ($legacyDb, $row, $user, $storagePath, $adminId, $whatsapp, &$docsCopied): void {
                    if ($user->trashed()) {
                        $user->restore();
                    }

                    $dob = $this->parseExcelDate($row['dob'] ?? null);
                    $gender = $this->normalizeGender($row['gender'] ?? null);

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
                    if (empty($user->tenth_roll) && ! empty($row['secondary_level_roll_no'])) {
                        $userUpdates['tenth_roll'] = Str::limit(trim((string) $row['secondary_level_roll_no']), 50, '');
                    }
                    if (! empty($userUpdates)) {
                        $user->updateQuietly($userUpdates);
                    }

                    $profile = StudentProfile::firstOrNew(['user_id' => $user->id]);
                    $fillIfEmpty = [
                        'father_name' => $this->titleCase((string) ($row['fathers_name'] ?? '')),
                        'mother_name' => $this->titleCase((string) ($row['mothers_name'] ?? '')),
                        'occupation' => $this->cleanText((string) ($row['students_occupation'] ?? '')),
                        'father_occupation' => $this->cleanText((string) ($row['fathers_occupation'] ?? '')),
                        'mother_occupation' => $this->cleanText((string) ($row['mothers_occupation'] ?? '')),
                        'school_language' => $this->cleanText((string) ($row['medium_instruction'] ?? '')),
                    ];
                    foreach ($fillIfEmpty as $field => $val) {
                        if (empty($profile->{$field}) && $val !== '') {
                            $profile->{$field} = Str::limit($val, 150, '');
                        }
                    }
                    if (empty($profile->dob) && $dob) {
                        $profile->dob = $dob;
                    }
                    if (empty($profile->gender) && $gender) {
                        $profile->gender = $gender;
                    }
                    $cat = $this->normalizeCategory((string) ($row['category'] ?? ''));
                    if (empty($profile->category) && $cat) {
                        $profile->category = $cat;
                        $profile->verified_category = $cat;
                    }
                    if (strtolower(trim((string) ($row['pwbd_status'] ?? ''))) === 'yes') {
                        $profile->is_pwbd = true;
                        $profile->pwbd_type = $profile->pwbd_type ?: ($this->cleanText((string) ($row['pwbd_description'] ?? '')) ?: null);
                    }
                    $profile->save();

                    foreach ([
                        'permanent' => ['addr' => 'permanent_address', 'state' => 'permanent_state', 'dist' => 'permanent_district', 'pin' => 'permanent_pincode'],
                        'correspondence' => ['addr' => 'present_address', 'state' => 'present_state', 'dist' => 'present_district', 'pin' => 'present_pincode'],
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

                    if (! empty($row['subject_graduation']) || ! empty($row['institution_graduation'])) {
                        StudentEducation::updateOrCreate(
                            ['user_id' => $user->id, 'level' => 'Graduate'],
                            [
                                'institute' => $this->cleanText((string) ($row['institution_graduation'] ?? '')) ?: null,
                                'stream_subject' => Str::limit($this->cleanText((string) ($row['subject_graduation'] ?? '')), 150, '') ?: null,
                                'completion_status' => 'completed',
                                'is_highest' => empty($row['subject_post_graduation']),
                            ]
                        );
                    }
                    if (! empty($row['subject_post_graduation']) || ! empty($row['institution_post_graduation'])) {
                        StudentEducation::updateOrCreate(
                            ['user_id' => $user->id, 'level' => 'Post Graduate'],
                            [
                                'institute' => $this->cleanText((string) ($row['institution_post_graduation'] ?? '')) ?: null,
                                'stream_subject' => Str::limit($this->cleanText((string) ($row['subject_post_graduation'] ?? '')), 150, '') ?: null,
                                'completion_status' => 'completed',
                                'is_highest' => true,
                            ]
                        );
                    }

                    if (strtolower(trim((string) ($row['currently_employed'] ?? ''))) === 'yes' && ! empty($row['employment_details'])) {
                        StudentEmployment::updateOrCreate(
                            ['user_id' => $user->id, 'employer_name' => Str::limit($this->cleanText((string) $row['employment_details']), 150, '')],
                            ['is_current' => true]
                        );
                    }

                    $other = StudentOtherDetail::firstOrNew(['user_id' => $user->id]);
                    if (! empty($row['optional_subject']) && empty($other->optional_subject)) {
                        $other->optional_subject = Str::limit($this->cleanText((string) $row['optional_subject']), 150, '');
                    }
                    $dynamic = is_array($other->dynamic_fields) ? $other->dynamic_fields : [];
                    if (! empty($row['registration_no'])) {
                        $dynamic['mgp_2025_registration_no'] = $row['registration_no'];
                    }
                    $other->dynamic_fields = $dynamic;
                    $other->save();

                    if (! empty($row['cse_prelims_roll_no'])) {
                        $isIgp = str_contains(strtolower((string) ($row['programme_enrolled'] ?? '')), 'interview');
                        UpscAttempt::updateOrCreate(
                            ['user_id' => $user->id, 'exam_year' => 2025],
                            [
                                'roll_number' => trim((string) $row['cse_prelims_roll_no']),
                                'prelims_cleared' => true,
                                'mains_cleared' => $isIgp,
                            ]
                        );
                    }

                    $docStmt = $legacyDb->prepare('SELECT * FROM documents WHERE registration_id = ? AND deleted_at IS NULL');
                    $docStmt->execute([$row['id']]);
                    foreach ($docStmt->fetchAll() as $doc) {
                        $relPath = ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) ($doc['path'] ?? '')), DIRECTORY_SEPARATOR);
                        if ($relPath === '') {
                            continue;
                        }
                        $fullPath = $storagePath.DIRECTORY_SEPARATOR.$relPath;
                        if ($this->importLocalStudentDocument(
                            user: $user,
                            docType: (string) ($doc['type'] ?? 'document'),
                            sourceFullPath: $fullPath,
                            originalName: $doc['name'] ?? basename($relPath),
                            uploadedAt: $doc['created_at'] ?? null,
                            adminId: $adminId
                        )) {
                            $docsCopied++;
                        }
                    }
                });

                $matched++;
            } catch (\Throwable $e) {
                $failed++;
                Log::error('LegacyMgp2025EnrichmentSeeder failed', ['reg_id' => $row['id'] ?? null, 'error' => $e->getMessage()]);
            }
        }

        AuditLogService::log(
            event: 'legacy_mgp_2025_enrichment_completed',
            description: "MGP & IGP 2025 enrichment completed: {$matched} matched, {$unmatched} unmatched, {$docsCopied} docs copied, {$failed} failed.",
            newValues: compact('matched', 'unmatched', 'docsCopied', 'failed'),
            userId: $adminId
        );

        $this->command?->info("LegacyMgp2025EnrichmentSeeder finished: matched={$matched}, unmatched={$unmatched}, docs_copied={$docsCopied}, failed={$failed}.");
    }
}
