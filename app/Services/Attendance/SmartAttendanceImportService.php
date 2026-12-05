<?php

namespace App\Services\Attendance;

use App\Models\AcademicCalendar;
use App\Models\AcademicCalendarActivity;
use App\Models\Attendance;
use App\Models\AttendanceHoliday;
use App\Models\AttendanceImportLog;
use App\Models\Batch;
use App\Models\Enrollment;
use App\Models\LeaveApplication;
use App\Models\User;
use App\Models\WorkingCalendar;
use App\Services\AuditLogService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SmartAttendanceImportService
{
    /**
     * Build a pre-populated Excel template for Student or Staff attendance import.
     */
    public static function generateTemplateSpreadsheet(
        string $targetType = 'student',
        ?int $batchId = null,
        ?int $courseId = null,
        ?int $sectionId = null,
        ?string $date = null
    ): Spreadsheet {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Attendance Import');

        $headers = [
            'Identifier (Student ID / Employee ID / Email / URN)',
            'Name (Reference)',
            'User Type (student/staff)',
            'Date (YYYY-MM-DD)',
            'Status (present/absent/late/half_day/on_leave/holiday/weekly_off)',
            'Check-In (HH:MM)',
            'Check-Out (HH:MM)',
            'Holiday Title (Optional - if holiday)',
            'Remarks',
        ];

        $sheet->fromArray($headers, null, 'A1');
        $sheet->getStyle('A1:I1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E3A8A']],
        ]);

        $targetDate = $date ?: now()->toDateString();
        $rows = [];

        if ($targetType === 'staff') {
            $staffUsers = User::query()
                ->where('status', 'active')
                ->whereHas('roles', fn ($q) => $q->whereNotIn('name', ['Student']))
                ->orderBy('name')
                ->limit(300)
                ->get();

            foreach ($staffUsers as $u) {
                $rows[] = [
                    $u->employee_id ?: $u->email,
                    $u->name,
                    'staff',
                    $targetDate,
                    'present',
                    '09:30',
                    '17:30',
                    '',
                    '',
                ];
            }
        } else {
            $enrollments = Enrollment::with('user')
                ->where('status', Enrollment::STATUS_ACTIVE)
                ->when($batchId, fn ($q) => $q->where('batch_id', $batchId))
                ->when($courseId, fn ($q) => $q->where('course_id', $courseId))
                ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
                ->orderBy('student_id')
                ->limit(500)
                ->get();

            foreach ($enrollments as $enr) {
                if (! $enr->user) {
                    continue;
                }
                $rows[] = [
                    $enr->student_id ?: ($enr->user->student_id ?: $enr->user->email),
                    $enr->user->name,
                    'student',
                    $targetDate,
                    'present',
                    '10:00',
                    '16:00',
                    '',
                    '',
                ];
            }
        }

        if (empty($rows)) {
            $rows[] = [
                $targetType === 'staff' ? 'EMP-001' : '202710001',
                'Sample Name',
                $targetType,
                $targetDate,
                'present',
                '10:00',
                '16:00',
                '',
                'Sample entry',
            ];
        }

        $sheet->fromArray($rows, null, 'A2');
        foreach (range('A', 'I') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        // Sheet 2: Instructions & Status Codes
        $infoSheet = $spreadsheet->createSheet();
        $infoSheet->setTitle('Instructions & Codes');
        $infoSheet->fromArray([
            ['Smart Attendance Import Template Guide'],
            ['Column', 'Description'],
            ['Identifier', 'Student ID (e.g. 202710001), Employee ID, Email, URN, or Biometric PIN'],
            ['User Type', 'student or staff (auto-detected if left blank)'],
            ['Date', 'YYYY-MM-DD (or DD-MM-YYYY)'],
            ['Status', 'present (P), absent (A), late (L), half_day (HD), on_leave (OL), holiday (H), weekly_off (WO)'],
            ['Check-In / Check-Out', '24-hour HH:MM format (e.g. 09:45, 17:30). Used to compute working hours & late minutes.'],
            ['Holiday Title', 'If Status is holiday, enter the Holiday Title to auto-sync with Attendance Holidays & Academic Calendar.'],
        ], null, 'A1');
        $infoSheet->getColumnDimension('A')->setAutoSize(true);
        $infoSheet->getColumnDimension('B')->setAutoSize(true);

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * Stream download of the predefined Excel attendance template.
     */
    public static function downloadTemplate(
        string $targetType = 'student',
        ?int $batchId = null,
        ?int $courseId = null,
        ?int $sectionId = null,
        ?string $date = null
    ): StreamedResponse {
        $spreadsheet = static::generateTemplateSpreadsheet($targetType, $batchId, $courseId, $sectionId, $date);
        $filename = 'attendance-import-template-'.$targetType.'-'.now()->format('Ymd').'.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Analyze uploaded Excel/CSV file and return detailed review + statistics WITHOUT writing to DB.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public static function analyzeFile(string $filePath, array $options = []): array
    {
        if (! is_file($filePath)) {
            throw new \InvalidArgumentException('Uploaded attendance file could not be located.');
        }

        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getSheetByName('Attendance Import') ?? $spreadsheet->getActiveSheet();
        $rawRows = $sheet->toArray(null, true, false, false);

        if (count($rawRows) < 2) {
            throw new \RuntimeException('The uploaded file contains no attendance data rows.');
        }

        array_shift($rawRows); // remove header

        $defaultType = in_array(($options['user_type'] ?? 'student'), ['student', 'staff'], true)
            ? ($options['user_type'] ?? 'student')
            : 'student';
        $overwriteExisting = (bool) ($options['overwrite_existing'] ?? true);
        $filterBatchId = ! empty($options['batch_id']) ? (int) $options['batch_id'] : null;
        $filterCourseId = ! empty($options['course_id']) ? (int) $options['course_id'] : null;
        $filterSectionId = ! empty($options['section_id']) ? (int) $options['section_id'] : null;

        // Preload calendars, holidays, and active enrollments for fast comparison
        $defaultCalendar = WorkingCalendar::where('is_default', true)->first() ?? WorkingCalendar::first();
        $holidays = AttendanceHoliday::all();
        $currentAcademicCalendar = AcademicCalendar::where('is_current', true)->first() ?? AcademicCalendar::latest('id')->first();
        $academicHolidays = $currentAcademicCalendar
            ? AcademicCalendarActivity::where('academic_calendar_id', $currentAcademicCalendar->id)
                ->whereIn('category', ['holiday', 'vacation'])
                ->get()
            : collect();

        $analyzedRows = [];
        $sheetHolidays = [];
        $stats = [
            'total_rows' => 0,
            'valid_rows' => 0,
            'error_rows' => 0,
            'new_records' => 0,
            'existing_updates' => 0,
            'existing_skips' => 0,
            'present' => 0,
            'absent' => 0,
            'late' => 0,
            'half_day' => 0,
            'on_leave' => 0,
            'holiday' => 0,
            'weekly_off' => 0,
            'holiday_conflicts' => 0,
            'leave_conflicts' => 0,
            'weekly_off_warnings' => 0,
        ];

        $seenKeys = [];

        foreach ($rawRows as $idx => $row) {
            if (empty(array_filter($row, fn ($v) => $v !== null && trim((string) $v) !== ''))) {
                continue;
            }

            $rowNo = $idx + 2;
            $stats['total_rows']++;

            $identifier = trim((string) ($row[0] ?? ''));
            $refName = trim((string) ($row[1] ?? ''));
            $rowUserType = strtolower(trim((string) ($row[2] ?? '')));
            $rawDate = $row[3] ?? null;
            $rawStatus = trim((string) ($row[4] ?? ''));
            $rawCheckIn = trim((string) ($row[5] ?? ''));
            $rawCheckOut = trim((string) ($row[6] ?? ''));
            $holidayTitle = trim((string) ($row[7] ?? ''));
            $remarks = trim((string) ($row[8] ?? ''));

            $errors = [];
            $warnings = [];

            // 1. Match User
            $user = static::findUserByIdentifier($identifier);
            if (! $user) {
                $errors[] = "User not found for identifier [{$identifier}].";
            }

            // 2. Parse Date
            $parsedDate = static::parseDate($rawDate);
            if (! $parsedDate) {
                $errors[] = 'Invalid or missing date.';
            }
            $dateStr = $parsedDate?->toDateString();

            // 3. Normalize Status
            $status = static::normalizeStatus($rawStatus);
            if (! $status) {
                $errors[] = "Invalid attendance status [{$rawStatus}].";
            }

            // 4. Deduplicate inside the same uploaded file
            if ($user && $dateStr) {
                $dupKey = "{$user->id}:{$dateStr}";
                if (isset($seenKeys[$dupKey])) {
                    $errors[] = "Duplicate row in uploaded file for {$user->name} on {$dateStr} (first seen at row {$seenKeys[$dupKey]}).";
                } else {
                    $seenKeys[$dupKey] = $rowNo;
                }
            }

            // 5. Resolve User Type & Enrollment
            $resolvedType = in_array($rowUserType, ['student', 'staff'], true)
                ? $rowUserType
                : ($user?->hasRole('Student') || $user?->student_id ? 'student' : $defaultType);

            $enrollment = null;
            if ($user && $resolvedType === 'student') {
                $enrollment = Enrollment::where('user_id', $user->id)
                    ->where('status', Enrollment::STATUS_ACTIVE)
                    ->when($filterBatchId, fn ($q) => $q->where('batch_id', $filterBatchId))
                    ->when($filterCourseId, fn ($q) => $q->where('course_id', $filterCourseId))
                    ->when($filterSectionId, fn ($q) => $q->where('section_id', $filterSectionId))
                    ->first()
                    ?? Enrollment::where('user_id', $user->id)->where('status', Enrollment::STATUS_ACTIVE)->first();
            }

            // 6. Parse Times, Working Hours & Late Minutes
            $checkIn = static::parseTime($rawCheckIn);
            $checkOut = static::parseTime($rawCheckOut);
            $workingHours = null;
            $lateMinutes = 0;

            if ($checkIn && $checkOut && $dateStr) {
                $inDt = Carbon::parse("{$dateStr} {$checkIn}");
                $outDt = Carbon::parse("{$dateStr} {$checkOut}");
                if ($outDt->greaterThan($inDt)) {
                    $workingHours = round($inDt->diffInMinutes($outDt) / 60, 2);
                } else {
                    $warnings[] = 'Check-Out time is earlier than Check-In time.';
                }
            }

            if ($checkIn && $dateStr && $defaultCalendar && $defaultCalendar->expected_start_time) {
                $expectedStart = Carbon::parse("{$dateStr} {$defaultCalendar->expected_start_time}");
                $grace = (int) ($defaultCalendar->late_grace_minutes ?? 15);
                $inDt = Carbon::parse("{$dateStr} {$checkIn}");
                $diff = $expectedStart->diffInMinutes($inDt, false);
                if ($diff > $grace) {
                    $lateMinutes = (int) $diff;
                    if ($status === Attendance::STATUS_PRESENT) {
                        $warnings[] = "Arrived {$lateMinutes} min after expected start (exceeds {$grace}m grace).";
                    }
                }
            }

            // 7. Calendar, Holiday & Leave Comparison
            if ($parsedDate && $dateStr) {
                $matchedHoliday = $holidays->first(function (AttendanceHoliday $h) use ($parsedDate) {
                    $start = $h->date?->copy()->startOfDay();
                    $end = ($h->to_date ?? $h->date)?->copy()->endOfDay();

                    return $start && $end && $parsedDate->between($start, $end);
                });

                $matchedAcadHoliday = $academicHolidays->first(function (AcademicCalendarActivity $a) use ($parsedDate) {
                    $start = $a->start_date?->copy()->startOfDay();
                    $end = ($a->end_date ?? $a->start_date)?->copy()->endOfDay();

                    return $start && $end && $parsedDate->between($start, $end);
                });

                if (($matchedHoliday || $matchedAcadHoliday) && $status !== Attendance::STATUS_HOLIDAY) {
                    $hTitle = $matchedHoliday?->title ?? $matchedAcadHoliday?->title;
                    $warnings[] = "Calendar Holiday on {$dateStr}: {$hTitle}.";
                    $stats['holiday_conflicts']++;
                }

                if ($status === Attendance::STATUS_HOLIDAY) {
                    $effectiveHolidayTitle = $holidayTitle ?: ($matchedHoliday?->title ?? $matchedAcadHoliday?->title ?? "Holiday ({$dateStr})");
                    if (! $matchedHoliday || ! $matchedAcadHoliday) {
                        $sheetHolidays[$dateStr] = $effectiveHolidayTitle;
                    }
                }

                if ($defaultCalendar && ! $defaultCalendar->isWorkingDay($parsedDate) && ! in_array($status, [Attendance::STATUS_WEEKLY_OFF, Attendance::STATUS_HOLIDAY], true)) {
                    $warnings[] = "{$parsedDate->format('l')} is a configured Weekly Off in Working Calendar.";
                    $stats['weekly_off_warnings']++;
                }

                if ($user) {
                    $approvedLeave = LeaveApplication::where('user_id', $user->id)
                        ->where('status', 'approved')
                        ->whereDate('from_date', '<=', $dateStr)
                        ->whereDate('to_date', '>=', $dateStr)
                        ->first();

                    if ($approvedLeave && $status !== Attendance::STATUS_ON_LEAVE) {
                        $warnings[] = "User has Approved Leave ({$approvedLeave->application_no}) on {$dateStr}.";
                        $stats['leave_conflicts']++;
                    }
                }
            }

            // 8. Check Existing Attendance Record
            $existingAtt = ($user && $dateStr)
                ? Attendance::where('user_id', $user->id)->whereDate('date', $dateStr)->first()
                : null;

            $action = 'error';
            if (empty($errors)) {
                $stats['valid_rows']++;
                if ($status && isset($stats[$status])) {
                    $stats[$status]++;
                }
                if ($existingAtt) {
                    if ($overwriteExisting) {
                        $action = 'update';
                        $stats['existing_updates']++;
                    } else {
                        $action = 'skip';
                        $stats['existing_skips']++;
                    }
                } else {
                    $action = 'insert';
                    $stats['new_records']++;
                }
            } else {
                $stats['error_rows']++;
            }

            $analyzedRows[] = [
                'row_no' => $rowNo,
                'identifier' => $identifier,
                'user_id' => $user?->id,
                'user_name' => $user?->name ?? ($refName ?: 'Unknown'),
                'user_type' => $resolvedType,
                'course_id' => $enrollment?->course_id ?? $filterCourseId,
                'batch_id' => $enrollment?->batch_id ?? $filterBatchId,
                'section_id' => $enrollment?->section_id ?? $filterSectionId,
                'date' => $dateStr,
                'status' => $status,
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'working_hours' => $workingHours,
                'late_minutes' => $lateMinutes,
                'holiday_title' => $holidayTitle,
                'remarks' => $remarks,
                'action' => $action,
                'existing_status' => $existingAtt?->status,
                'warnings' => $warnings,
                'errors' => $errors,
            ];
        }

        $calendarSyncDiff = static::computeCalendarSyncDiff($holidays, $academicHolidays, $sheetHolidays);

        return [
            'file_name' => basename($filePath),
            'user_type' => $defaultType,
            'overwrite_existing' => $overwriteExisting,
            'stats' => $stats,
            'rows' => $analyzedRows,
            'sheet_holidays' => $sheetHolidays,
            'calendar_sync_diff' => $calendarSyncDiff,
        ];
    }

    /**
     * Confirm and commit analyzed attendance rows into database inside a transaction.
     *
     * @param  array<string, mixed>  $analysis
     * @param  array<string, mixed>  $options
     */
    public static function confirmImport(array $analysis, array $options = [], ?int $actorId = null): AttendanceImportLog
    {
        $actorId = $actorId ?? auth()->id();
        $overwriteExisting = (bool) ($options['overwrite_existing'] ?? ($analysis['overwrite_existing'] ?? true));
        $syncCalendar = (bool) ($options['sync_calendar_holidays'] ?? true);

        return DB::transaction(function () use ($analysis, $options, $overwriteExisting, $syncCalendar, $actorId): AttendanceImportLog {
            $inserted = 0;
            $updated = 0;
            $skipped = 0;
            $errorRows = [];

            foreach ($analysis['rows'] ?? [] as $row) {
                if (! empty($row['errors']) || empty($row['user_id']) || empty($row['date']) || empty($row['status'])) {
                    $errorRows[] = $row;

                    continue;
                }

                $existing = Attendance::where('user_id', $row['user_id'])
                    ->whereDate('date', $row['date'])
                    ->first();

                $payload = [
                    'user_type' => $row['user_type'],
                    'course_id' => $row['course_id'],
                    'batch_id' => $row['batch_id'],
                    'section_id' => $row['section_id'],
                    'status' => $row['status'],
                    'check_in_time' => $row['check_in'],
                    'check_out_time' => $row['check_out'],
                    'working_hours' => $row['working_hours'] ?? 0.00,
                    'late_minutes' => $row['late_minutes'] ?? 0,
                    'entry_source' => Attendance::SOURCE_IMPORT,
                    'marked_by' => $actorId,
                    'remarks' => $row['remarks'] ?: ($row['holiday_title'] ? "Holiday: {$row['holiday_title']}" : 'Imported via Smart Attendance Import'),
                ];

                if ($existing) {
                    if ($overwriteExisting) {
                        $existing->update(array_merge($payload, ['updated_by' => $actorId]));
                        $updated++;
                    } else {
                        $skipped++;
                    }
                } else {
                    Attendance::create(array_merge([
                        'user_id' => $row['user_id'],
                        'date' => $row['date'],
                        'created_by' => $actorId,
                    ], $payload));
                    $inserted++;
                }
            }

            $holidaysSynced = 0;
            if ($syncCalendar) {
                $syncRes = static::syncCalendarsAndHolidays($actorId, $analysis['sheet_holidays'] ?? []);
                $holidaysSynced = $syncRes['total_synced'];
            }

            $stats = $analysis['stats'] ?? [];
            $log = AttendanceImportLog::create([
                'batch_code' => AttendanceImportLog::generateBatchCode(),
                'user_type' => $analysis['user_type'] ?? 'student',
                'course_id' => $options['course_id'] ?? null,
                'batch_id' => $options['batch_id'] ?? null,
                'section_id' => $options['section_id'] ?? null,
                'file_name' => $analysis['file_name'] ?? 'attendance-import.xlsx',
                'file_path' => $options['stored_file_path'] ?? null,
                'status' => AttendanceImportLog::STATUS_CONFIRMED,
                'total_rows' => (int) ($stats['total_rows'] ?? 0),
                'valid_rows' => (int) ($stats['valid_rows'] ?? 0),
                'error_rows' => (int) ($stats['error_rows'] ?? 0),
                'inserted_count' => $inserted,
                'updated_count' => $updated,
                'skipped_count' => $skipped,
                'present_count' => (int) ($stats['present'] ?? 0),
                'absent_count' => (int) ($stats['absent'] ?? 0),
                'late_count' => (int) ($stats['late'] ?? 0),
                'half_day_count' => (int) ($stats['half_day'] ?? 0),
                'on_leave_count' => (int) ($stats['on_leave'] ?? 0),
                'holiday_count' => (int) ($stats['holiday'] ?? 0),
                'calendar_holidays_synced' => $holidaysSynced,
                'overwrite_existing' => $overwriteExisting,
                'sync_calendar_holidays' => $syncCalendar,
                'analysis_summary' => $stats,
                'errors_summary' => array_slice($errorRows, 0, 50),
                'imported_by' => $actorId,
                'confirmed_at' => now(),
                'created_by' => $actorId,
            ]);

            AuditLogService::log(
                event: 'attendance_smart_import_confirmed',
                description: "Confirmed Smart Attendance Import {$log->batch_code} ({$log->file_name}): {$inserted} inserted, {$updated} updated, {$skipped} skipped, {$holidaysSynced} calendar holidays synced.",
                auditable: $log,
                newValues: [
                    'batch_code' => $log->batch_code,
                    'inserted' => $inserted,
                    'updated' => $updated,
                    'skipped' => $skipped,
                    'calendar_holidays_synced' => $holidaysSynced,
                ],
                userId: $actorId
            );

            return $log;
        });
    }

    /**
     * Compare and bidirectionally sync AttendanceHoliday <-> AcademicCalendarActivity (and sheet holidays).
     *
     * @param  array<string, string>  $extraSheetHolidays  [YYYY-MM-DD => Title]
     * @return array{to_attendance_holidays: int, to_academic_calendar: int, from_sheet: int, total_synced: int}
     */
    public static function syncCalendarsAndHolidays(?int $actorId = null, array $extraSheetHolidays = []): array
    {
        $actorId = $actorId ?? auth()->id();

        return DB::transaction(function () use ($actorId, $extraSheetHolidays): array {
            $toAtt = 0;
            $toAcad = 0;
            $fromSheet = 0;

            $currentCal = AcademicCalendar::where('is_current', true)->first()
                ?? AcademicCalendar::latest('id')->first();

            // 1. Sync extra sheet holidays into both AttendanceHoliday and AcademicCalendarActivity
            foreach ($extraSheetHolidays as $dateStr => $title) {
                $dt = Carbon::parse($dateStr);
                $existsAtt = AttendanceHoliday::whereDate('date', $dateStr)->exists();
                if (! $existsAtt) {
                    AttendanceHoliday::create([
                        'title' => $title,
                        'date' => $dateStr,
                        'type' => AttendanceHoliday::TYPE_INSTITUTION_HOLIDAY,
                        'target_type' => 'all',
                        'description' => 'Synced automatically from Smart Attendance Import',
                        'created_by' => $actorId,
                    ]);
                    $fromSheet++;
                }

                if ($currentCal) {
                    $existsAcad = AcademicCalendarActivity::where('academic_calendar_id', $currentCal->id)
                        ->whereDate('start_date', $dateStr)
                        ->whereIn('category', ['holiday', 'vacation'])
                        ->exists();
                    if (! $existsAcad) {
                        AcademicCalendarActivity::create([
                            'academic_calendar_id' => $currentCal->id,
                            'title' => $title,
                            'category' => 'holiday',
                            'start_date' => $dateStr,
                            'end_date' => $dateStr,
                            'month' => (int) $dt->month,
                            'year' => (int) $dt->year,
                            'target_audience' => 'all',
                            'status' => 'planned',
                            'description' => 'Synced automatically from Smart Attendance Import',
                            'created_by' => $actorId,
                        ]);
                    }
                }
            }

            // 2. Sync AcademicCalendarActivity holidays -> AttendanceHoliday
            if ($currentCal) {
                $acadHolidays = AcademicCalendarActivity::where('academic_calendar_id', $currentCal->id)
                    ->whereIn('category', ['holiday', 'vacation'])
                    ->get();

                foreach ($acadHolidays as $ah) {
                    if (! $ah->start_date) {
                        continue;
                    }
                    $exists = AttendanceHoliday::whereDate('date', $ah->start_date->toDateString())->exists();
                    if (! $exists) {
                        AttendanceHoliday::create([
                            'title' => $ah->title,
                            'date' => $ah->start_date->toDateString(),
                            'to_date' => $ah->end_date?->toDateString(),
                            'type' => AttendanceHoliday::TYPE_INSTITUTION_HOLIDAY,
                            'target_type' => 'all',
                            'description' => 'Synced from Academic Calendar',
                            'created_by' => $actorId,
                        ]);
                        $toAtt++;
                    }
                }
            }

            // 3. Sync AttendanceHoliday -> AcademicCalendarActivity
            if ($currentCal) {
                $attHolidays = AttendanceHoliday::all();
                foreach ($attHolidays as $ath) {
                    if (! $ath->date) {
                        continue;
                    }
                    $dateStr = $ath->date->toDateString();
                    $exists = AcademicCalendarActivity::where('academic_calendar_id', $currentCal->id)
                        ->whereDate('start_date', $dateStr)
                        ->whereIn('category', ['holiday', 'vacation'])
                        ->exists();

                    if (! $exists) {
                        AcademicCalendarActivity::create([
                            'academic_calendar_id' => $currentCal->id,
                            'title' => $ath->title,
                            'category' => 'holiday',
                            'start_date' => $dateStr,
                            'end_date' => ($ath->to_date ?? $ath->date)->toDateString(),
                            'month' => (int) $ath->date->month,
                            'year' => (int) $ath->date->year,
                            'target_audience' => 'all',
                            'status' => 'planned',
                            'description' => 'Synced from Attendance Holidays',
                            'created_by' => $actorId,
                        ]);
                        $toAcad++;
                    }
                }
            }

            $total = $toAtt + $toAcad + $fromSheet;
            if ($total > 0) {
                AuditLogService::log(
                    event: 'attendance_calendar_holidays_synced',
                    description: "Synced holidays between Attendance Holidays & Academic Calendar: {$toAtt} to Attendance, {$toAcad} to Academic Calendar, {$fromSheet} from import sheet.",
                    newValues: [
                        'to_attendance_holidays' => $toAtt,
                        'to_academic_calendar' => $toAcad,
                        'from_sheet' => $fromSheet,
                    ],
                    userId: $actorId
                );
            }

            return [
                'to_attendance_holidays' => $toAtt,
                'to_academic_calendar' => $toAcad,
                'from_sheet' => $fromSheet,
                'total_synced' => $total,
            ];
        });
    }

    /**
     * Soft-delete/mark an import batch log as reverted.
     */
    public static function revertLog(int $logId, ?int $actorId = null): AttendanceImportLog
    {
        $actorId = $actorId ?? auth()->id();
        $log = AttendanceImportLog::findOrFail($logId);

        DB::transaction(function () use ($log, $actorId): void {
            $log->update([
                'status' => AttendanceImportLog::STATUS_REVERTED,
                'reverted_at' => now(),
                'reverted_by' => $actorId,
                'deleted_by' => $actorId,
            ]);
            $log->delete();

            AuditLogService::log(
                event: 'attendance_smart_import_reverted',
                description: "Archived/reverted Smart Attendance Import log {$log->batch_code}.",
                auditable: $log,
                userId: $actorId
            );
        });

        return $log;
    }

    /**
     * @param  Collection<int, AttendanceHoliday>  $attHolidays
     * @param  Collection<int, AcademicCalendarActivity>  $acadHolidays
     * @param  array<string, string>  $sheetHolidays
     * @return array<int, array<string, string>>
     */
    protected static function computeCalendarSyncDiff($attHolidays, $acadHolidays, array $sheetHolidays): array
    {
        $diff = [];

        foreach ($sheetHolidays as $dateStr => $title) {
            $diff[] = [
                'date' => $dateStr,
                'title' => $title,
                'source' => 'Uploaded Sheet',
                'target' => 'Attendance Holidays & Academic Calendar',
            ];
        }

        $attDates = $attHolidays->map(fn ($h) => $h->date?->toDateString())->filter()->flip();
        $acadDates = $acadHolidays->map(fn ($a) => $a->start_date?->toDateString())->filter()->flip();

        foreach ($acadHolidays as $ah) {
            $d = $ah->start_date?->toDateString();
            if ($d && ! isset($attDates[$d])) {
                $diff[] = [
                    'date' => $d,
                    'title' => $ah->title,
                    'source' => 'Academic Calendar',
                    'target' => 'Attendance Holidays',
                ];
            }
        }

        foreach ($attHolidays as $ath) {
            $d = $ath->date?->toDateString();
            if ($d && ! isset($acadDates[$d])) {
                $diff[] = [
                    'date' => $d,
                    'title' => $ath->title,
                    'source' => 'Attendance Holidays',
                    'target' => 'Academic Calendar',
                ];
            }
        }

        return $diff;
    }

    protected static function findUserByIdentifier(string $identifier): ?User
    {
        $clean = ltrim(trim($identifier), "'");
        if ($clean === '') {
            return null;
        }

        $user = User::where('student_id', $clean)
            ->orWhere('employee_id', $clean)
            ->orWhere('email', strtolower($clean))
            ->orWhere('urn', $clean)
            ->orWhere('biometric_pin', $clean)
            ->orWhere('phone', $clean)
            ->first();

        if ($user) {
            return $user;
        }

        $enrollment = Enrollment::with('user')
            ->where('student_id', $clean)
            ->orWhere('application_no', $clean)
            ->orWhere('enrollment_no', $clean)
            ->first();

        return $enrollment?->user;
    }

    protected static function parseDate(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            if (is_numeric($value)) {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value));
            }
            $str = ltrim(trim((string) $value), "'");
            if (preg_match('/^\d{2}-\d{2}-\d{4}$/', $str)) {
                return Carbon::createFromFormat('d-m-Y', $str);
            }
            if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $str)) {
                return Carbon::createFromFormat('d/m/Y', $str);
            }

            return Carbon::parse($str);
        } catch (\Throwable) {
            return null;
        }
    }

    protected static function parseTime(string $value): ?string
    {
        if ($value === '' || strtoupper($value) === 'N/A') {
            return null;
        }
        try {
            if (is_numeric($value)) {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value))->format('H:i:s');
            }

            return Carbon::parse($value)->format('H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    protected static function normalizeStatus(string $raw): ?string
    {
        $s = strtolower(trim($raw));

        return match ($s) {
            'present', 'p', '1' => Attendance::STATUS_PRESENT,
            'absent', 'a', '0' => Attendance::STATUS_ABSENT,
            'late', 'l' => Attendance::STATUS_LATE,
            'half_day', 'half day', 'halfday', 'hd' => Attendance::STATUS_HALF_DAY,
            'on_leave', 'on leave', 'leave', 'ol' => Attendance::STATUS_ON_LEAVE,
            'holiday', 'h' => Attendance::STATUS_HOLIDAY,
            'weekly_off', 'weekly off', 'off', 'wo' => Attendance::STATUS_WEEKLY_OFF,
            default => null,
        };
    }
}
