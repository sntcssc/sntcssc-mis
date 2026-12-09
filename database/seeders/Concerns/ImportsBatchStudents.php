<?php

namespace Database\Seeders\Concerns;

use App\Models\Alumni;
use App\Models\AlumniCourseBatch;
use App\Models\AlumniExamination;
use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Section;
use App\Models\StudentProfile;
use App\Models\UpscAttempt;
use App\Models\User;
use App\Services\StudentIdGeneratorService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

trait ImportsBatchStudents
{
    /**
     * Find an existing student by email, phone, UPSC roll number, or (name + guardian/father name)
     * to preserve uniqueness in users table, or create a new student with batch-year-prefixed URN and Student ID.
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
        ?string $upscRollNo = null,
        ?string $dob = null,
        ?string $gender = null,
        array $alternateEmails = []
    ): User {
        $user = null;
        $emailsToCheck = array_values(array_unique(array_filter(array_merge([$email], $alternateEmails))));
        foreach ($emailsToCheck as $em) {
            $user = User::withTrashed()->where('email', $em)->first();
            if ($user) {
                break;
            }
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
            if (empty($user->dob) && $dob) {
                $updates['dob'] = $dob;
            }
            if (empty($user->gender) && $gender) {
                $updates['gender'] = $gender;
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
                'dob' => $dob,
                'gender' => $gender,
                'status' => 'active',
                'password' => Hash::make($phone ?: ($urn.'@Sntcssc'.$academicYear)),
                'email_verified_at' => now(),
                'created_by' => $adminId,
            ]);

            StudentIdGeneratorService::generateForEnrollment($user, $course, $section, $academicYear, true);
        }

        if (! $user->hasRole('Student')) {
            $user->assignRole('Student');
        }

        return $user;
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
        ?int $adminId,
        ?string $preferredStudentId = null,
        ?string $status = null
    ): string {
        $resolvedStatus = $status ?: Enrollment::STATUS_COMPLETED;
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
                'status' => $resolvedStatus,
                'completed_at' => $resolvedStatus === Enrollment::STATUS_COMPLETED ? ($enrollment->completed_at ?? $completedAt) : null,
                'updated_by' => $adminId,
            ]);

            return 'updated';
        }

        $courseStudentId = null;
        if ($preferredStudentId && preg_match('/^\d{8,10}$/', $preferredStudentId)) {
            $takenByOther = Enrollment::where('student_id', $preferredStudentId)->where('user_id', '!=', $user->id)->exists()
                || User::where('student_id', $preferredStudentId)->where('id', '!=', $user->id)->exists();
            if (! $takenByOther) {
                $courseStudentId = $preferredStudentId;
                if (empty($user->student_id)) {
                    $user->updateQuietly(['student_id' => $courseStudentId]);
                }
            }
        }

        if (! $courseStudentId) {
            $courseStudentId = StudentIdGeneratorService::generateForEnrollment(
                $user,
                $course,
                $section,
                $batch->academic_year,
                empty($user->student_id)
            );
        }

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
            'completed_at' => $resolvedStatus === Enrollment::STATUS_COMPLETED ? $completedAt : null,
            'status' => $resolvedStatus,
            'fee_amount' => $feeAmount,
            'fee_status' => $feeStatus,
            'remarks' => $remarks,
            'created_by' => $adminId,
        ]);

        return 'created';
    }

    /**
     * Sync an UPSC CSE final-selection qualifier into Alumni, AlumniExamination, and AlumniCourseBatch.
     */
    protected function syncAlumniSelection(
        User $user,
        StudentProfile $profile,
        int $examYear,
        int $rank,
        ?string $upscRollNo,
        ?string $optional,
        ?string $cadrePreference,
        ?string $formattedAddress,
        ?string $remarks,
        ?int $adminId
    ): void {
        [$firstName, $lastName] = $this->splitName($user->name ?: 'Candidate');

        $alumni = Alumni::withTrashed()->where('user_id', $user->id)->first();
        if ($alumni && $alumni->trashed()) {
            $alumni->restore();
        }
        if (! $alumni) {
            $alumni = new Alumni(['uuid' => (string) Str::uuid()]);
        }

        // Preserve earlier exam year if already set, or update to latest/best selection
        $shouldUpdatePrimary = ! $alumni->exists
            || ($alumni->exam_year ?? 0) <= $examYear;

        $payload = [
            'user_id' => $user->id,
            'student_profile_id' => $profile->id,
            'first_name' => $firstName,
            'last_name' => $lastName ?: '-',
            'full_name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'alternate_phone' => $user->whatsapp_no !== $user->phone ? $user->whatsapp_no : $alumni->alternate_phone,
            'dob' => $user->dob ?? $alumni->dob,
            'gender' => $user->gender ?? $alumni->gender,
            'is_verified' => true,
            'status' => Alumni::STATUS_ACTIVE,
            'source' => Alumni::SOURCE_IMPORT,
            'updated_by' => $adminId,
        ];

        if ($shouldUpdatePrimary) {
            $payload['passing_year'] = $examYear;
            $payload['exam_year'] = $examYear;
            $payload['service_type'] = 'UPSC CSE';
            $payload['service_name'] = "UPSC Civil Services Examination {$examYear}";
            $payload['designation'] = $rank > 0 ? "UPSC CSE {$examYear} Qualifier (AIR {$rank})" : "UPSC CSE {$examYear} Qualifier";
            $payload['all_india_rank'] = $rank > 0 ? $rank : $alumni->all_india_rank;
            $payload['roll_number'] = $upscRollNo ?: $alumni->roll_number;
            if ($cadrePreference) {
                $payload['cadre'] = $cadrePreference;
            }
        }

        if ($formattedAddress) {
            $payload['current_address'] = $formattedAddress;
            $payload['permanent_address'] = $formattedAddress;
        }

        $alumni->fill($payload);
        if (! $alumni->exists) {
            $alumni->created_by = $adminId;
        }
        $alumni->save();

        AlumniExamination::updateOrCreate(
            [
                'alumni_id' => $alumni->id,
                'examination_name' => 'UPSC CSE',
                'exam_year' => $examYear,
            ],
            [
                'all_india_rank' => $rank > 0 ? $rank : null,
                'roll_number' => $upscRollNo ?: null,
                'optional_subject' => $optional ?: null,
                'is_primary' => $shouldUpdatePrimary,
                'remarks' => $remarks,
            ]
        );

        $enrollments = Enrollment::with('course', 'batch')->where('user_id', $user->id)->get();
        foreach ($enrollments as $enr) {
            $yr = (int) ($enr->batch?->academic_year ?? $examYear);
            AlumniCourseBatch::updateOrCreate(
                [
                    'alumni_id' => $alumni->id,
                    'course_id' => $enr->course_id,
                    'batch_id' => $enr->batch_id,
                ],
                [
                    'course_name' => $enr->course?->name ?? 'Course',
                    'batch_name' => $enr->batch?->name ?? "{$yr} Batch",
                    'enrollment_no' => $enr->enrollment_no,
                    'roll_no' => $enr->roll_no,
                    'academic_year' => (string) $yr,
                    'start_year' => $yr,
                    'completion_year' => $yr,
                    'status' => 'completed',
                ]
            );
        }
    }

    /**
     * Generate a 14-digit unique URN prefixed with the batch year (e.g. 20230101000001).
     */
    protected function generateUniqueUrn(string $academicYear): string
    {
        $year = preg_match('/^(\d{4})/', $academicYear, $m) ? $m[1] : date('Y');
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
     * Extract primary and alternate lowercase email addresses from a raw cell.
     *
     * @return array{0: string|null, 1: array<int, string>}
     */
    protected function parseEmails(string $raw): array
    {
        $parts = preg_split('/[\s,;]+/', strtolower(trim($raw))) ?: [];
        $valid = array_values(array_unique(array_filter($parts, fn (string $e): bool => filter_var($e, FILTER_VALIDATE_EMAIL) !== false)));

        return [$valid[0] ?? null, array_slice($valid, 1)];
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

    protected function parseExcelDate(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        if (is_numeric($value) && (float) $value > 1000) {
            try {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value))->format('Y-m-d');
            } catch (\Throwable) {
                return null;
            }
        }

        try {
            return Carbon::parse(trim((string) $value))->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    protected function normalizeGender(?string $raw): ?string
    {
        $val = strtolower(trim((string) $raw));
        if ($val === '') {
            return null;
        }

        return match (true) {
            str_starts_with($val, 'm') => 'Male',
            str_starts_with($val, 'f') => 'Female',
            str_contains($val, 'other') || str_contains($val, 'trans') => 'Other',
            default => null,
        };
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
            in_array($upper, ['OBC-B', 'OBCB', 'OBC B', 'OBC'], true) => 'OBCB',
            $upper === 'SC' => 'SC',
            $upper === 'ST' => 'ST',
            $upper === 'EWS' => 'EWS',
            default => Str::limit($upper, 20, ''),
        };
    }

    protected function normalizePercentage(mixed $raw): ?float
    {
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }

        $num = (float) preg_replace('/[^0-9.]/', '', (string) $raw);
        if ($num <= 0) {
            return null;
        }

        if ($num <= 1.0) {
            $num *= 100;
        }

        return round(min(100.0, $num), 2);
    }

    protected function normalizePersonName(string $raw): string
    {
        $lower = strtolower(trim($raw));
        $stripped = preg_replace('/^(?:mr|mrs|ms|dr|late|shri|sri|smt|prof|md)\.?\s+/i', '', $lower) ?? $lower;

        return trim((string) preg_replace('/\s+/', ' ', $stripped));
    }

    protected function cleanName(string $raw): string
    {
        $cleaned = preg_replace('/\s*\(New Admission\)\s*/i', ' ', $raw);
        $cleaned = preg_replace('/\s+/', ' ', trim((string) $cleaned));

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
     * @return array{0: string, 1: string}
     */
    protected function splitName(string $fullName): array
    {
        $parts = explode(' ', trim($fullName), 2);

        return [$parts[0] ?? $fullName, $parts[1] ?? ''];
    }
}
