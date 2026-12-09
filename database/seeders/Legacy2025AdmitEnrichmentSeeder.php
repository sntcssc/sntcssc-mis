<?php

namespace Database\Seeders;

use App\Models\StudentAddress;
use App\Models\StudentEducation;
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

class Legacy2025AdmitEnrichmentSeeder extends Seeder
{
    use ImportsBatchStudents;
    use ImportsLegacyDocuments;

    /**
     * Enrich existing MIS students from 2025 Batch Admit Card DB and download candidate photos & caste certificates from Google Drive.
     */
    public function run(): void
    {
        if (app()->runningUnitTests() && ! env('RUN_LEGACY_SEEDERS_IN_TESTS', false)) {
            return;
        }

        $legacyDb = $this->connectLegacyDb(env('LEGACY_2025_ADMIT_DB', 'legacy_2025_admit'));
        if (! $legacyDb) {
            $this->command?->warn('Legacy2025AdmitEnrichmentSeeder skipped: legacy_2025_admit database unavailable.');

            return;
        }

        $adminId = User::role('Super Administrator')->value('id') ?? User::value('id');
        $rows = $legacyDb->query('SELECT * FROM applications')->fetchAll();

        $matched = 0;
        $docsDownloaded = 0;
        $failed = 0;

        foreach ($rows as $row) {
            try {
                $email = strtolower(trim((string) ($row['email'] ?? '')));
                $phone = $this->normalizePhone((string) ($row['phone'] ?? ''));
                $fullName = $this->cleanName(trim(($row['first_name'] ?? '').' '.($row['last_name'] ?? '')));
                $fatherName = $this->titleCase((string) ($row['father_name'] ?? ''));

                $user = null;
                if ($email !== '') {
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

                DB::transaction(function () use ($row, $user, &$docsDownloaded): void {
                    $dob = $this->parseExcelDate($row['dob'] ?? null);
                    $gender = $this->normalizeGender($row['gender'] ?? null);
                    $whatsapp = $this->normalizePhone((string) ($row['whatsapp'] ?? ''));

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
                    if (! empty($userUpdates)) {
                        $user->updateQuietly($userUpdates);
                    }

                    $profile = StudentProfile::firstOrNew(['user_id' => $user->id]);
                    $fatherName = $this->titleCase((string) ($row['father_name'] ?? ''));
                    if (empty($profile->father_name) && $fatherName !== '') {
                        $profile->father_name = Str::limit($fatherName, 150, '');
                    }
                    if (empty($profile->dob) && $dob) {
                        $profile->dob = $dob;
                    }
                    if (empty($profile->gender) && $gender) {
                        $profile->gender = $gender;
                    }
                    $cat = $this->normalizeCategory((string) ($row['caste'] ?? ''));
                    if (empty($profile->category) && $cat) {
                        $profile->category = $cat;
                        $profile->verified_category = $cat;
                    }
                    if (strtolower(trim((string) ($row['is_ph'] ?? ''))) === 'yes') {
                        $profile->is_pwbd = true;
                    }
                    $profile->save();

                    $addr = $this->cleanText((string) ($row['full_address'] ?? ''));
                    $state = $this->titleCase((string) ($row['state'] ?? ''));
                    $dist = $this->titleCase((string) ($row['district'] ?? ''));
                    if ($addr !== '' || $dist !== '' || $state !== '') {
                        foreach (['permanent', 'correspondence'] as $addrType) {
                            if (! StudentAddress::where('user_id', $user->id)->where('address_type', $addrType)->exists()) {
                                StudentAddress::create([
                                    'user_id' => $user->id,
                                    'address_type' => $addrType,
                                    'address_line1' => Str::limit($addr ?: 'N/A', 255, ''),
                                    'district' => $dist ? Str::limit($dist, 100, '') : null,
                                    'state' => $state ? Str::limit($state, 100, '') : null,
                                ]);
                            }
                        }
                    }

                    foreach ([
                        ['level' => 'Secondary (10th)', 'board' => 'sec_board', 'inst' => 'sec_institute', 'subj' => 'sec_subjects', 'yr' => 'sec_year', 'pct' => 'sec_percentage', 'highest' => false],
                        ['level' => 'Higher Secondary (12th)', 'board' => 'hs_board', 'inst' => 'hs_institute', 'subj' => 'hs_subjects', 'yr' => 'hs_year', 'pct' => 'hs_percentage', 'highest' => false],
                        ['level' => 'Graduate', 'board' => 'graduation_university', 'inst' => 'graduation_institute', 'subj' => 'graduation_subjects', 'yr' => 'graduation_year', 'pct' => 'graduation_percentage', 'highest' => true],
                    ] as $cfg) {
                        $board = $this->cleanText((string) ($row[$cfg['board']] ?? ''));
                        $inst = $this->cleanText((string) ($row[$cfg['inst']] ?? ''));
                        $subj = $this->cleanText((string) ($row[$cfg['subj']] ?? ''));
                        $pct = $this->normalizePercentage($row[$cfg['pct']] ?? null);
                        if ($board === '' && $inst === '' && $subj === '' && $pct === null) {
                            continue;
                        }
                        if (! StudentEducation::where('user_id', $user->id)->where('level', $cfg['level'])->exists()) {
                            $yr = (int) preg_replace('/\D/', '', (string) ($row[$cfg['yr']] ?? '0'));
                            StudentEducation::create([
                                'user_id' => $user->id,
                                'level' => $cfg['level'],
                                'board_university' => $board ? Str::limit($board, 150, '') : null,
                                'institute' => $inst ? Str::limit($inst, 150, '') : null,
                                'stream_subject' => $subj ? Str::limit($subj, 150, '') : null,
                                'passing_year' => ($yr >= 1990 && $yr <= 2030) ? $yr : null,
                                'percentage' => $pct,
                                'completion_status' => 'completed',
                                'is_highest' => $cfg['highest'],
                            ]);
                        }
                    }

                    $other = StudentOtherDetail::firstOrNew(['user_id' => $user->id]);
                    $optional = $this->cleanText((string) ($row['optional_subject'] ?? ''));
                    if ($optional !== '' && empty($other->optional_subject)) {
                        $other->optional_subject = Str::limit($optional, 150, '');
                    }
                    $other->save();

                    $attemptYears = $this->cleanText((string) ($row['upsc_attempt_years'] ?? ''));
                    $preYears = $this->cleanText((string) ($row['upsc_preclearedyear'] ?? ''));
                    $mainsYears = $this->cleanText((string) ($row['upsc_mainsclearedyear'] ?? ''));
                    if ($attemptYears !== '' && $attemptYears !== '0') {
                        preg_match_all('/\b(20\d{2})\b/', $attemptYears, $ym);
                        preg_match_all('/\b(20\d{2})\b/', $preYears, $pm);
                        preg_match_all('/\b(20\d{2})\b/', $mainsYears, $mm);
                        $pSet = array_flip($pm[1] ?? []);
                        $mSet = array_flip($mm[1] ?? []);
                        foreach (array_unique($ym[1] ?? []) as $yr) {
                            UpscAttempt::updateOrCreate(
                                ['user_id' => $user->id, 'exam_year' => (int) $yr],
                                [
                                    'prelims_cleared' => isset($pSet[$yr]),
                                    'mains_cleared' => isset($mSet[$yr]),
                                ]
                            );
                        }
                    }

                    // Download photo & caste certificate from Google Drive (exclude payment_screenshot)
                    if (! empty($row['photo']) && $this->importGoogleDriveDocument($user, 'photo', (string) $row['photo'], '2025_admit')) {
                        $docsDownloaded++;
                    }
                    if (! empty($row['attach_caste']) && $this->importGoogleDriveDocument($user, 'caste_certificate', (string) $row['attach_caste'], '2025_admit')) {
                        $docsDownloaded++;
                    }
                });

                $matched++;
            } catch (\Throwable $e) {
                $failed++;
                Log::error('Legacy2025AdmitEnrichmentSeeder failed', ['app_id' => $row['application_id'] ?? null, 'error' => $e->getMessage()]);
            }
        }

        AuditLogService::log(
            event: 'legacy_2025_admit_enrichment_completed',
            description: "2025 Batch Admit Card enrichment completed: {$matched} matched, {$docsDownloaded} Drive docs saved, {$failed} failed.",
            newValues: compact('matched', 'docsDownloaded', 'failed'),
            userId: $adminId
        );

        $this->command?->info("Legacy2025AdmitEnrichmentSeeder finished: matched={$matched}, docs_saved={$docsDownloaded}, failed={$failed}.");
    }
}
