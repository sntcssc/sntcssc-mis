<?php

namespace Database\Seeders;

use App\Models\Enrollment;
use App\Models\StudentAddress;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\AuditLogService;
use Database\Seeders\Concerns\ImportsBatchStudents;
use Database\Seeders\Concerns\ImportsLegacyDocuments;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

class Legacy2024CcApplicantsEnrichmentSeeder extends Seeder
{
    use ImportsBatchStudents;
    use ImportsLegacyDocuments;

    /**
     * Enrich admitted 2024 Batch CC (and any matching MIS) students from the 2024 CC applicants Excel,
     * including guardian name, DOB, gender, caste, address, and Google Drive photo download.
     */
    public function run(): void
    {
        if (app()->runningUnitTests() && ! env('RUN_LEGACY_SEEDERS_IN_TESTS', false)) {
            return;
        }

        $excelPath = env('LEGACY_2024_CC_APPLICANTS_EXCEL_PATH') ?: storage_path('app/private/imports/batch_2024_cc_applicants.xlsx');
        if (! is_string($excelPath) || ! file_exists($excelPath)) {
            $this->command?->warn("Legacy2024CcApplicantsEnrichmentSeeder skipped: Excel file not found at [{$excelPath}].");

            return;
        }

        $adminId = User::role('Super Administrator')->value('id') ?? User::value('id');
        $spreadsheet = IOFactory::load($excelPath);
        $rows = $this->extractNonEmptyRows($spreadsheet->getActiveSheet()->toArray(null, true, true, false), 1);

        $cc2024ByRoll = Enrollment::whereHas('batch', fn ($q) => $q->where('academic_year', '2024'))
            ->whereHas('course', fn ($q) => $q->where('code', 'CC'))
            ->whereNotNull('application_no')
            ->pluck('user_id', 'application_no')
            ->toArray();

        $matched = 0;
        $photosSaved = 0;
        $failed = 0;

        foreach ($rows as $idx => $row) {
            try {
                $rollNo = trim((string) ($row[0] ?? ''));
                $name = $this->cleanName((string) ($row[1] ?? ''));
                $guardian = $this->titleCase((string) ($row[3] ?? ''));
                $email = strtolower(trim((string) ($row[4] ?? '')));
                $phone = $this->normalizePhone((string) ($row[5] ?? ''));
                $address = $this->cleanText((string) ($row[6] ?? ''));
                $dob = $this->parseExcelDate($row[7] ?? null);
                $genderRaw = trim((string) ($row[8] ?? ''));
                $gender = match ($genderRaw) {
                    '1' => 'Male',
                    '2' => 'Female',
                    '3' => 'Other',
                    default => $this->normalizeGender($genderRaw),
                };
                $caste = $this->normalizeCategory((string) ($row[9] ?? ''));
                $state = $this->titleCase((string) ($row[10] ?? ''));
                $district = $this->titleCase((string) ($row[11] ?? ''));
                $photoIdOrUrl = trim((string) ($row[12] ?? ''));

                $user = null;
                if ($rollNo !== '' && isset($cc2024ByRoll[$rollNo])) {
                    $user = User::withTrashed()->find($cc2024ByRoll[$rollNo]);
                }
                if (! $user && $email !== '') {
                    $user = User::withTrashed()->where('email', $email)->first();
                }
                if (! $user && $phone) {
                    $user = User::withTrashed()->where('phone', $phone)->first();
                }
                if (! $user && $name !== '' && $guardian !== '') {
                    $user = $this->findStudentByNameAndGuardian($name, $guardian);
                }

                // Only enrich admitted/existing MIS students
                if (! $user) {
                    continue;
                }

                DB::transaction(function () use (
                    $user, $guardian, $address, $dob, $gender, $caste, $state, $district, $photoIdOrUrl, &$photosSaved
                ): void {
                    if ($user->trashed()) {
                        $user->restore();
                    }

                    $userUpdates = [];
                    if (empty($user->dob) && $dob) {
                        $userUpdates['dob'] = $dob;
                    }
                    if (empty($user->gender) && $gender) {
                        $userUpdates['gender'] = $gender;
                    }
                    if (! empty($userUpdates)) {
                        $user->updateQuietly($userUpdates);
                    }

                    $profile = StudentProfile::firstOrNew(['user_id' => $user->id]);
                    if (empty($profile->father_name) && $guardian !== '') {
                        $profile->father_name = Str::limit($guardian, 150, '');
                    }
                    if (empty($profile->dob) && $dob) {
                        $profile->dob = $dob;
                    }
                    if (empty($profile->gender) && $gender) {
                        $profile->gender = $gender;
                    }
                    if (empty($profile->category) && $caste) {
                        $profile->category = $caste;
                        $profile->verified_category = $caste;
                    }
                    $profile->save();

                    if ($address !== '' || $district !== '' || $state !== '') {
                        foreach (['permanent', 'correspondence'] as $addrType) {
                            $existingAddr = StudentAddress::where('user_id', $user->id)->where('address_type', $addrType)->first();
                            if (! $existingAddr) {
                                StudentAddress::create([
                                    'user_id' => $user->id,
                                    'address_type' => $addrType,
                                    'address_line1' => Str::limit($address ?: 'N/A', 255, ''),
                                    'district' => $district ? Str::limit($district, 100, '') : null,
                                    'state' => $state ? Str::limit($state, 100, '') : null,
                                ]);
                            } else {
                                $addrUpdates = [];
                                if (empty($existingAddr->district) && $district !== '') {
                                    $addrUpdates['district'] = Str::limit($district, 100, '');
                                }
                                if (empty($existingAddr->state) && $state !== '') {
                                    $addrUpdates['state'] = Str::limit($state, 100, '');
                                }
                                if (! empty($addrUpdates)) {
                                    $existingAddr->update($addrUpdates);
                                }
                            }
                        }
                    }

                    if ($photoIdOrUrl !== '' && $photoIdOrUrl !== '0') {
                        $driveUrl = str_starts_with($photoIdOrUrl, 'http')
                            ? $photoIdOrUrl
                            : "https://drive.google.com/open?id={$photoIdOrUrl}";

                        if ($this->importGoogleDriveDocument($user, 'photo', $driveUrl, '2024_cc')) {
                            $photosSaved++;
                        }
                    }
                });

                $matched++;
            } catch (\Throwable $e) {
                $failed++;
                Log::error('Legacy2024CcApplicantsEnrichmentSeeder failed', ['row' => $idx + 2, 'error' => $e->getMessage()]);
            }
        }

        AuditLogService::log(
            event: 'legacy_2024_cc_applicants_enrichment_completed',
            description: "2024 CC applicants enrichment completed: {$matched} matched, {$photosSaved} photos saved, {$failed} failed.",
            newValues: compact('matched', 'photosSaved', 'failed'),
            userId: $adminId
        );

        $this->command?->info("Legacy2024CcApplicantsEnrichmentSeeder finished: matched={$matched}, photos_saved={$photosSaved}, failed={$failed}.");
    }
}
