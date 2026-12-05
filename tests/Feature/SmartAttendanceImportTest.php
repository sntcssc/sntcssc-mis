<?php

use App\Models\AcademicCalendar;
use App\Models\AcademicCalendarActivity;
use App\Models\Attendance;
use App\Models\AttendanceHoliday;
use App\Models\AttendanceImportLog;
use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use App\Models\WorkingCalendar;
use App\Services\Attendance\SmartAttendanceImportService;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

it('generates predefined student and staff attendance templates', function () {
    $studentSheet = SmartAttendanceImportService::generateTemplateSpreadsheet('student');
    $staffSheet = SmartAttendanceImportService::generateTemplateSpreadsheet('staff');

    expect($studentSheet->getSheetByName('Attendance Import'))->not->toBeNull()
        ->and($studentSheet->getSheetByName('Instructions & Codes'))->not->toBeNull()
        ->and($staffSheet->getSheetByName('Attendance Import'))->not->toBeNull();
});

it('analyzes uploaded attendance file without writing to database, then commits on confirmation and syncs holidays', function () {
    $admin = User::factory()->create();
    $student = User::factory()->create(['student_id' => '202710888']);
    $staff = User::factory()->create(['employee_id' => 'EMP-888']);

    WorkingCalendar::create([
        'name' => 'Default Calendar',
        'target_type' => 'all',
        'monday_active' => true,
        'tuesday_active' => true,
        'wednesday_active' => true,
        'thursday_active' => true,
        'friday_active' => true,
        'saturday_active' => true,
        'sunday_active' => false,
        'expected_start_time' => '10:00:00',
        'expected_end_time' => '17:00:00',
        'late_grace_minutes' => 15,
        'is_default' => true,
    ]);

    $calendar = AcademicCalendar::create([
        'calendar_code' => 'CAL-2026-TEST',
        'academic_year' => '2026-2027',
        'title' => 'Academic Calendar 2026-2027',
        'start_date' => '2026-08-01',
        'end_date' => '2027-07-31',
        'status' => 'published',
        'is_current' => true,
    ]);

    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Attendance Import');
    $sheet->fromArray([
        ['Identifier', 'Name', 'User Type', 'Date', 'Status', 'Check-In', 'Check-Out', 'Holiday Title', 'Remarks'],
        ['202710888', $student->name, 'student', '2026-10-12', 'present', '09:45', '16:30', '', 'On time'],
        ['EMP-888', $staff->name, 'staff', '2026-10-12', 'late', '10:45', '17:30', '', 'Traffic'],
        ['202710888', $student->name, 'student', '2026-10-15', 'holiday', '', '', 'Durga Puja Holiday', 'Festival'],
        ['INVALID-ID', 'Ghost', 'student', '2026-10-12', 'present', '', '', '', ''],
    ], null, 'A1');

    $tmpPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'smart_att_test_'.uniqid().'.xlsx';
    (new Xlsx($spreadsheet))->save($tmpPath);

    // Step 1: Analyze only (zero DB writes)
    $analysis = SmartAttendanceImportService::analyzeFile($tmpPath, ['overwrite_existing' => true]);

    expect($analysis['stats']['total_rows'])->toBe(4)
        ->and($analysis['stats']['valid_rows'])->toBe(3)
        ->and($analysis['stats']['error_rows'])->toBe(1)
        ->and($analysis['stats']['present'])->toBe(1)
        ->and($analysis['stats']['late'])->toBe(1)
        ->and($analysis['stats']['holiday'])->toBe(1)
        ->and(Attendance::count())->toBe(0)
        ->and(AttendanceImportLog::count())->toBe(0);

    // Step 2: Confirm & Commit
    $log = SmartAttendanceImportService::confirmImport($analysis, ['sync_calendar_holidays' => true], $admin->id);

    expect($log->status)->toBe(AttendanceImportLog::STATUS_CONFIRMED)
        ->and($log->inserted_count)->toBe(3)
        ->and($log->error_rows)->toBe(1)
        ->and(Attendance::count())->toBe(3)
        ->and(AttendanceHoliday::whereDate('date', '2026-10-15')->where('title', 'Durga Puja Holiday')->exists())->toBeTrue()
        ->and(AcademicCalendarActivity::where('academic_calendar_id', $calendar->id)->whereDate('start_date', '2026-10-15')->exists())->toBeTrue();

    @unlink($tmpPath);
});

it('renders smart attendance import page only for authorized users', function () {
    Permission::firstOrCreate(['name' => 'attendance.import', 'guard_name' => 'web']);
    $adminRole = Role::firstOrCreate(['name' => 'Super Administrator', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole($adminRole);

    $regular = User::factory()->create();

    $this->actingAs($regular);
    Livewire::test('pages::admin.attendance.import')->assertForbidden();

    $this->actingAs($admin);
    Livewire::test('pages::admin.attendance.import')->assertOk();
});

it('matches students by enrollment student_id and strips leading apostrophes', function () {
    $student = User::factory()->create(['student_id' => '202610001']);
    $batch = Batch::create(['name' => '2027 Batch', 'code' => 'BATCH-2027-ATT', 'academic_year' => '2027', 'status' => 'active']);
    $course = Course::create(['name' => 'Composite Course', 'code' => 'CC-ATT', 'fee' => 1000, 'status' => 'active']);
    Enrollment::create([
        'user_id' => $student->id,
        'student_id' => '202710995',
        'batch_id' => $batch->id,
        'course_id' => $course->id,
        'enrolled_at' => '2026-08-01',
        'status' => Enrollment::STATUS_ACTIVE,
    ]);

    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Attendance Import');
    $sheet->fromArray([
        ['Identifier', 'Name', 'User Type', 'Date', 'Status', 'Check-In', 'Check-Out', 'Holiday Title', 'Remarks'],
        ["'202710995", $student->name, 'student', '12/10/2026', 'present', '09:50', '16:00', '', ''],
    ], null, 'A1');

    $tmpPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'smart_att_enr_'.uniqid().'.xlsx';
    (new Xlsx($spreadsheet))->save($tmpPath);

    $analysis = SmartAttendanceImportService::analyzeFile($tmpPath);

    expect($analysis['stats']['valid_rows'])->toBe(1)
        ->and($analysis['stats']['error_rows'])->toBe(0)
        ->and($analysis['rows'][0]['user_id'])->toBe($student->id)
        ->and($analysis['rows'][0]['date'])->toBe('2026-10-12');

    @unlink($tmpPath);
});
