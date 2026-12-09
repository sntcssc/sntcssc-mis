<?php

namespace Database\Seeders;

use App\Models\AcademicCalendar;
use App\Models\AcademicCalendarActivity;
use App\Models\Attendance;
use App\Models\AttendanceHoliday;
use App\Models\AttendanceImportLog;
use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Section;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class Batch2027AttendanceSeeder extends Seeder
{
    /**
     * Seed 2027 Batch Composite Course (Section A & Section B) attendance records,
     * Government Holidays, Weekly Test days, and import logs from Excel matrices.
     */
    public function run(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $batch = Batch::where('code', 'BATCH-2027')->first();
        $course = Course::where('code', 'CC')->first();

        if (! $batch || ! $course) {
            $this->command?->warn('Batch2027AttendanceSeeder skipped: 2027 Batch or Composite Course not found.');

            return;
        }

        $adminId = (User::role('Super Administrator')->first() ?? User::first())?->id;
        $sectionA = Section::where('batch_id', $batch->id)->where('course_id', $course->id)->where('code', '1')->first();
        $sectionB = Section::where('batch_id', $batch->id)->where('course_id', $course->id)->where('code', '2')->first();

        $sources = [
            [
                'label' => 'Section A',
                'section' => $sectionA,
                'path' => env('BATCH_2027_ATTENDANCE_A_PATH') ?: storage_path('app/private/imports/batch_2027_cc_section_a_attendance.xlsx'),
            ],
            [
                'label' => 'Section B',
                'section' => $sectionB,
                'path' => env('BATCH_2027_ATTENDANCE_B_PATH') ?: storage_path('app/private/imports/batch_2027_cc_section_b_attendance.xlsx'),
            ],
        ];

        $enrollmentsByStudentId = Enrollment::where('batch_id', $batch->id)
            ->where('course_id', $course->id)
            ->get()
            ->keyBy('student_id');

        $govtHolidayDates = [];
        $weeklyTestDates = [];

        $latestAttNo = Attendance::withTrashed()
            ->where('attendance_no', 'like', 'ATT-2026-%')
            ->orderByDesc('id')
            ->value('attendance_no');
        $nextSeq = 1;
        if ($latestAttNo && preg_match('/-(\d+)$/', $latestAttNo, $m)) {
            $nextSeq = ((int) $m[1]) + 1;
        }

        $totalInserted = 0;
        $totalUpdated = 0;

        foreach ($sources as $src) {
            $filePath = $src['path'];
            if (! is_string($filePath) || ! file_exists($filePath)) {
                $this->command?->warn("Batch2027AttendanceSeeder: File not found [{$filePath}].");

                continue;
            }

            $spreadsheet = IOFactory::load($filePath);
            $sheet = $spreadsheet->getActiveSheet();
            $rows = $sheet->toArray(null, true, false, false);

            if (count($rows) < 2) {
                continue;
            }

            $headers = array_shift($rows);
            $dateCols = [];
            foreach ($headers as $colIdx => $colVal) {
                if ($colIdx < 4) {
                    continue;
                }
                $dt = $this->parseDate($colVal);
                if ($dt) {
                    $dateCols[$colIdx] = $dt->toDateString();
                }
            }

            $userIds = [];
            $parsedRows = [];
            foreach ($rows as $row) {
                $sid = ltrim(trim((string) ($row[1] ?? '')), "'");
                if ($sid === '' || ! isset($enrollmentsByStudentId[$sid])) {
                    continue;
                }
                $enr = $enrollmentsByStudentId[$sid];
                $userIds[] = $enr->user_id;
                $parsedRows[] = ['enr' => $enr, 'row' => $row];
            }

            // Preload existing attendance rows for these users to keep seeding idempotent
            $existingMap = [];
            if (! empty($userIds)) {
                $existingRows = Attendance::whereIn('user_id', array_unique($userIds))
                    ->get(['id', 'user_id', 'date', 'status']);
                foreach ($existingRows as $er) {
                    $dStr = $er->date instanceof Carbon ? $er->date->toDateString() : substr((string) $er->date, 0, 10);
                    $existingMap["{$er->user_id}:{$dStr}"] = ['id' => $er->id, 'status' => $er->status];
                }
            }

            $toInsert = [];
            $toUpdate = [];
            $stats = [
                'total_rows' => 0,
                'present' => 0,
                'absent' => 0,
                'holiday' => 0,
                'weekly_off' => 0,
                'weekly_test' => 0,
            ];
            $now = now()->toDateTimeString();

            foreach ($parsedRows as $item) {
                /** @var Enrollment $enr */
                $enr = $item['enr'];
                $row = $item['row'];

                foreach ($dateCols as $colIdx => $dateStr) {
                    $rawVal = trim((string) ($row[$colIdx] ?? ''));
                    if ($rawVal === '') {
                        continue;
                    }

                    $status = $this->mapStatus($rawVal);
                    if (! $status) {
                        continue;
                    }

                    if ($status === Attendance::STATUS_HOLIDAY) {
                        $govtHolidayDates[$dateStr] = "Govt. Holiday ({$dateStr})";
                    } elseif ($status === 'weekly_test') {
                        $weeklyTestDates[$dateStr] = "Weekly Test ({$dateStr})";
                    }

                    $stats['total_rows']++;
                    if (isset($stats[$status])) {
                        $stats[$status]++;
                    }

                    $key = "{$enr->user_id}:{$dateStr}";
                    if (isset($existingMap[$key])) {
                        if ($existingMap[$key]['status'] !== $status) {
                            $toUpdate[] = ['id' => $existingMap[$key]['id'], 'status' => $status];
                        }
                    } else {
                        $toInsert[] = [
                            'attendance_no' => sprintf('ATT-2026-%06d', $nextSeq++),
                            'user_id' => $enr->user_id,
                            'date' => $dateStr,
                            'user_type' => 'student',
                            'course_id' => $course->id,
                            'batch_id' => $batch->id,
                            'section_id' => $enr->section_id ?? $src['section']?->id,
                            'status' => $status,
                            'check_in_time' => $status === Attendance::STATUS_PRESENT ? '10:00:00' : null,
                            'check_out_time' => $status === Attendance::STATUS_PRESENT ? '16:00:00' : null,
                            'working_hours' => $status === Attendance::STATUS_PRESENT ? 6.00 : 0.00,
                            'late_minutes' => 0,
                            'overtime_minutes' => 0,
                            'entry_source' => Attendance::SOURCE_IMPORT,
                            'marked_by' => $adminId,
                            'remarks' => "Imported from 2027 Batch {$src['label']} Attendance Register ({$rawVal})",
                            'created_by' => $adminId,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                }
            }

            DB::transaction(function () use ($toInsert, $toUpdate, $adminId, $now): void {
                foreach (array_chunk($toInsert, 1000) as $chunk) {
                    Attendance::insert($chunk);
                }

                foreach ($toUpdate as $upd) {
                    Attendance::where('id', $upd['id'])->update([
                        'status' => $upd['status'],
                        'updated_by' => $adminId,
                        'updated_at' => $now,
                    ]);
                }
            });

            $insertedCnt = count($toInsert);
            $updatedCnt = count($toUpdate);
            $totalInserted += $insertedCnt;
            $totalUpdated += $updatedCnt;

            AttendanceImportLog::create([
                'batch_code' => AttendanceImportLog::generateBatchCode(),
                'user_type' => 'student',
                'course_id' => $course->id,
                'batch_id' => $batch->id,
                'section_id' => $src['section']?->id,
                'file_name' => basename($filePath),
                'file_path' => 'imports/'.basename($filePath),
                'status' => AttendanceImportLog::STATUS_CONFIRMED,
                'total_rows' => $stats['total_rows'],
                'valid_rows' => $stats['total_rows'],
                'error_rows' => 0,
                'inserted_count' => $insertedCnt,
                'updated_count' => $updatedCnt,
                'skipped_count' => $stats['total_rows'] - $insertedCnt - $updatedCnt,
                'present_count' => $stats['present'],
                'absent_count' => $stats['absent'],
                'late_count' => 0,
                'half_day_count' => 0,
                'on_leave_count' => 0,
                'holiday_count' => $stats['holiday'],
                'calendar_holidays_synced' => 0,
                'overwrite_existing' => true,
                'sync_calendar_holidays' => true,
                'analysis_summary' => $stats,
                'imported_by' => $adminId,
                'confirmed_at' => now(),
                'created_by' => $adminId,
            ]);

            $this->command?->info("{$src['label']}: {$insertedCnt} inserted, {$updatedCnt} updated (total cells: {$stats['total_rows']}).");
        }

        // Sync Govt Holidays & Weekly Test Days into AttendanceHoliday + AcademicCalendarActivity
        $syncedHolidays = $this->syncHolidayDates($govtHolidayDates, $weeklyTestDates, $batch->id, $course->id, $adminId);

        AuditLogService::log(
            event: 'batch_2027_attendance_seeded',
            description: "Seeded 2027 Batch Composite Course (Section A & B) attendance: {$totalInserted} inserted, {$totalUpdated} updated, {$syncedHolidays} holiday/test dates synced.",
            newValues: [
                'batch_id' => $batch->id,
                'course_id' => $course->id,
                'inserted' => $totalInserted,
                'updated' => $totalUpdated,
                'holidays_synced' => $syncedHolidays,
            ],
            userId: $adminId
        );
    }

    /**
     * @param  array<string, string>  $govtHolidayDates
     * @param  array<string, string>  $weeklyTestDates
     */
    protected function syncHolidayDates(
        array $govtHolidayDates,
        array $weeklyTestDates,
        int $batchId,
        int $courseId,
        ?int $adminId
    ): int {
        $synced = 0;
        $currentCal = AcademicCalendar::where('is_current', true)->first() ?? AcademicCalendar::latest('id')->first();

        foreach ($govtHolidayDates as $dateStr => $title) {
            if (! AttendanceHoliday::whereDate('date', $dateStr)->exists()) {
                AttendanceHoliday::create([
                    'title' => $title,
                    'date' => $dateStr,
                    'type' => AttendanceHoliday::TYPE_GOVT_HOLIDAY,
                    'target_type' => 'all',
                    'description' => 'Synced from 2027 Batch Attendance Register',
                    'created_by' => $adminId,
                ]);
                $synced++;
            }

            if ($currentCal && ! AcademicCalendarActivity::where('academic_calendar_id', $currentCal->id)->whereDate('start_date', $dateStr)->whereIn('category', ['holiday', 'vacation'])->exists()) {
                $dt = Carbon::parse($dateStr);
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
                    'description' => 'Synced from 2027 Batch Attendance Register',
                    'created_by' => $adminId,
                ]);
            }
        }

        foreach ($weeklyTestDates as $dateStr => $title) {
            if (! AttendanceHoliday::whereDate('date', $dateStr)->where('type', AttendanceHoliday::TYPE_WEEKLY_TEST)->exists()) {
                AttendanceHoliday::create([
                    'title' => $title,
                    'date' => $dateStr,
                    'type' => AttendanceHoliday::TYPE_WEEKLY_TEST,
                    'target_type' => 'course',
                    'course_id' => $courseId,
                    'batch_id' => $batchId,
                    'description' => 'Synced from 2027 Batch Attendance Register',
                    'created_by' => $adminId,
                ]);
                $synced++;
            }
        }

        return $synced;
    }

    protected function mapStatus(string $raw): ?string
    {
        return match (strtolower(trim($raw))) {
            'present', 'p' => Attendance::STATUS_PRESENT,
            'absent', 'a' => Attendance::STATUS_ABSENT,
            'govt. holiday', 'govt holiday', 'holiday' => Attendance::STATUS_HOLIDAY,
            'weekly holiday', 'weekly off', 'weekly_off' => Attendance::STATUS_WEEKLY_OFF,
            'weekly test', 'weekly_test' => 'weekly_test',
            default => null,
        };
    }

    protected function parseDate(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            if (is_numeric($value)) {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value));
            }

            return Carbon::parse(trim((string) $value));
        } catch (\Throwable) {
            return null;
        }
    }
}
