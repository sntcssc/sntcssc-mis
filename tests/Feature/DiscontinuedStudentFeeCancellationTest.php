<?php

use App\Models\Batch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\FeeSchedule;
use App\Models\FeeType;
use App\Models\StudentFeeInvoice;
use App\Models\StudentLedger;
use App\Models\User;
use App\Services\Payment\FeeScheduleService;

it('automatically cancels unpaid invoices and adjusts ledger when an enrollment is discontinued', function () {
    $admin = User::factory()->create();
    $student = User::factory()->create(['student_id' => '202710999']);
    $batch = Batch::create(['name' => '2027 Batch', 'code' => 'BATCH-2027-T', 'academic_year' => '2027', 'status' => 'active']);
    $course = Course::create(['name' => 'Composite Course', 'code' => 'CC-T', 'fee' => 1000, 'fee_reserved' => 500, 'fee_type' => 'monthly', 'status' => 'active']);
    $feeType = FeeType::firstOrCreate(['code' => 'tuition'], ['name' => 'Monthly Tuition Fee', 'category' => 'academic', 'frequency' => 'monthly', 'default_amount' => 1000, 'status' => 'active']);

    $enrollment = Enrollment::create([
        'user_id' => $student->id,
        'student_id' => '202710999',
        'batch_id' => $batch->id,
        'course_id' => $course->id,
        'enrolled_at' => '2026-08-01',
        'status' => Enrollment::STATUS_ACTIVE,
        'fee_amount' => 1000,
        'fee_status' => 'pending',
    ]);

    $schedule = FeeSchedule::create([
        'schedule_no' => 'FS-TEST-01',
        'fee_type_id' => $feeType->id,
        'batch_id' => $batch->id,
        'course_id' => $course->id,
        'title' => 'Test Schedule',
        'academic_year' => '2027',
        'period_month' => 9,
        'period_year' => 2026,
        'billing_cycle' => 'monthly',
        'due_date' => '2026-09-15',
        'status' => FeeSchedule::STATUS_ACTIVE,
        'total_targeted_students' => 1,
        'total_invoiced_amount' => 1000,
        'total_collected_amount' => 0,
    ]);

    $paidInvoice = StudentFeeInvoice::create([
        'invoice_no' => StudentFeeInvoice::generateInvoiceNo(),
        'user_id' => $student->id,
        'student_id' => '202710999',
        'enrollment_id' => $enrollment->id,
        'fee_type_id' => $feeType->id,
        'title' => 'Aug Tuition',
        'period_month' => 8,
        'period_year' => 2026,
        'amount' => 1000,
        'total_amount' => 1000,
        'paid_amount' => 1000,
        'balance_amount' => 0,
        'due_date' => '2026-08-15',
        'status' => StudentFeeInvoice::STATUS_PAID,
        'paid_at' => now(),
    ]);

    $overdueInvoice = StudentFeeInvoice::create([
        'invoice_no' => StudentFeeInvoice::generateInvoiceNo(),
        'user_id' => $student->id,
        'student_id' => '202710999',
        'enrollment_id' => $enrollment->id,
        'fee_schedule_id' => $schedule->id,
        'fee_type_id' => $feeType->id,
        'title' => 'Sep Tuition',
        'period_month' => 9,
        'period_year' => 2026,
        'amount' => 1000,
        'total_amount' => 1000,
        'paid_amount' => 0,
        'balance_amount' => 1000,
        'due_date' => '2026-09-15',
        'status' => StudentFeeInvoice::STATUS_OVERDUE,
    ]);

    StudentLedger::recordDebit(
        userId: $student->id,
        amount: 1000,
        referenceType: StudentLedger::REF_INVOICE,
        referenceId: $overdueInvoice->id,
        description: 'Sep Tuition Debit',
        studentId: '202710999',
        createdBy: $admin->id
    );

    // Mark enrollment as discontinued
    $enrollment->update([
        'status' => Enrollment::STATUS_DISCONTINUED,
        'discontinued_at' => now()->toDateString(),
        'discontinued_by' => $admin->id,
        'cancellation_reason' => 'Student withdrew from course',
    ]);

    expect($paidInvoice->fresh()->status)->toBe(StudentFeeInvoice::STATUS_PAID)
        ->and($overdueInvoice->fresh()->status)->toBe(StudentFeeInvoice::STATUS_CANCELLED)
        ->and((float) $overdueInvoice->fresh()->balance_amount)->toBe(0.0)
        ->and((float) StudentLedger::where('user_id', $student->id)->orderByDesc('id')->value('balance_after'))->toBe(0.0)
        ->and($schedule->fresh()->total_targeted_students)->toBe(0)
        ->and((float) $schedule->fresh()->total_invoiced_amount)->toBe(0.0);
});

it('excludes discontinued students when initiating future fee schedules', function () {
    $admin = User::factory()->create();
    $activeStudent = User::factory()->create(['student_id' => '202710991']);
    $discontinuedStudent = User::factory()->create(['student_id' => '202710992']);
    $batch = Batch::create(['name' => '2027 Batch', 'code' => 'BATCH-2027-T', 'academic_year' => '2027', 'status' => 'active']);
    $course = Course::create(['name' => 'Composite Course', 'code' => 'CC-T', 'fee' => 1000, 'fee_reserved' => 500, 'fee_type' => 'monthly', 'status' => 'active']);
    $feeType = FeeType::firstOrCreate(['code' => 'tuition'], ['name' => 'Monthly Tuition Fee', 'category' => 'academic', 'frequency' => 'monthly', 'default_amount' => 1000, 'status' => 'active']);

    Enrollment::create([
        'user_id' => $activeStudent->id,
        'student_id' => '202710991',
        'batch_id' => $batch->id,
        'course_id' => $course->id,
        'enrolled_at' => '2026-08-01',
        'status' => Enrollment::STATUS_ACTIVE,
        'fee_amount' => 1000,
        'fee_status' => 'paid',
    ]);

    Enrollment::create([
        'user_id' => $discontinuedStudent->id,
        'student_id' => '202710992',
        'batch_id' => $batch->id,
        'course_id' => $course->id,
        'enrolled_at' => '2026-08-01',
        'discontinued_at' => '2026-10-01',
        'status' => Enrollment::STATUS_DISCONTINUED,
        'fee_amount' => 1000,
        'fee_status' => 'paid',
    ]);

    $schedule = FeeScheduleService::initiateBatchCourseFeeSchedule([
        'batch_id' => $batch->id,
        'course_id' => $course->id,
        'fee_type_id' => $feeType->id,
        'title' => 'December 2026 Tuition',
        'period_month' => 12,
        'period_year' => 2026,
        'due_date' => '2026-12-15',
    ], $admin->id);

    expect($schedule->total_targeted_students)->toBe(1)
        ->and(StudentFeeInvoice::where('user_id', $activeStudent->id)->where('fee_schedule_id', $schedule->id)->exists())->toBeTrue()
        ->and(StudentFeeInvoice::where('user_id', $discontinuedStudent->id)->where('fee_schedule_id', $schedule->id)->exists())->toBeFalse();
});
