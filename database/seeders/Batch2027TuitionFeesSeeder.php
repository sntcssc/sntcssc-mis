<?php

namespace Database\Seeders;

use App\Models\Batch;
use App\Models\BatchCourse;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\FeeSchedule;
use App\Models\FeeType;
use App\Models\LibraryDeposit;
use App\Models\PaymentTransaction;
use App\Models\StudentFeeInvoice;
use App\Models\StudentLedger;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\Payment\FeePaymentService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class Batch2027TuitionFeesSeeder extends Seeder
{
    /**
     * Dynamically process all monthly tuition fee sheets (August 2026 onwards)
     * with a 15th-of-month payment deadline, generate invoices for all eligible
     * 2027 Batch CC students based on their enrolled_at month, reconcile paid
     * transactions (CCAvenue & offline UPI/QR), mark unpaid past-due invoices as
     * overdue, and seed Library Security Deposits.
     */
    public function run(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $batch = Batch::where('code', 'BATCH-2027')->first();
        $course = Course::where('code', 'CC')->first();

        if (! $batch || ! $course) {
            $this->command?->warn('Batch2027TuitionFeesSeeder skipped: 2027 Batch or Composite Course not found.');

            return;
        }

        $tuitionFeeType = FeeType::firstOrCreate(
            ['code' => 'tuition'],
            [
                'name' => 'Monthly Tuition Fee',
                'category' => 'academic',
                'frequency' => 'monthly',
                'default_amount' => 1000.00,
                'is_refundable' => false,
                'status' => 'active',
            ]
        );

        $libraryDepositFeeType = FeeType::firstOrCreate(
            ['code' => 'library_security'],
            [
                'name' => 'Library Security Deposit',
                'category' => 'library',
                'frequency' => 'one_time',
                'default_amount' => 1000.00,
                'is_refundable' => true,
                'status' => 'active',
            ]
        );

        $registrationFeeType = FeeType::where('code', 'registration')->first();
        $adminUser = User::role('Super Administrator')->first() ?? User::first();
        $adminId = $adminUser?->id;

        // Course start month floor (e.g. 2026-08 for 2027 Batch CC; July 2026 payments apply to August 2026)
        $batchCourse = BatchCourse::where('batch_id', $batch->id)->where('course_id', $course->id)->first();
        $courseStartDate = $batchCourse?->start_date ? Carbon::parse($batchCourse->start_date) : Carbon::create(2026, 8, 1);
        $courseStartYm = ($courseStartDate->year * 100) + $courseStartDate->month;

        // Step 1: Convert any remaining registration-fee invoices/txns for 2027 Batch CC -> tuition
        $convertedCount = $this->convertRegistrationToTuition($batch, $course, $tuitionFeeType, $registrationFeeType);

        // Step 2: Load Excel workbook
        $excelPath = env('BATCH_2027_TUITION_EXCEL_PATH') ?: storage_path('app/private/imports/batch_2027_cc_tuition_and_library_payments.xlsx');
        if (! is_string($excelPath) || ! file_exists($excelPath)) {
            $this->command?->warn("Batch2027TuitionFeesSeeder: Converted {$convertedCount} invoices; Excel file not found at [{$excelPath}].");

            return;
        }

        $spreadsheet = IOFactory::load($excelPath);

        // Dynamically discover all monthly tuition sheets in chronological order
        $monthlySheets = $this->discoverMonthlySheets($spreadsheet);

        // Load all active 2027 Batch CC enrollments once
        $enrollments = Enrollment::with('user')
            ->where('batch_id', $batch->id)
            ->where('course_id', $course->id)
            ->where('status', '!=', Enrollment::STATUS_CANCELLED)
            ->orderBy('student_id')
            ->get();

        $totalPaidSynced = 0;
        $totalUnpaidInvoiced = 0;
        $totalFailed = 0;

        foreach ($monthlySheets as $meta) {
            $sheetName = $meta['sheet_name'];
            $month = $meta['month'];
            $year = $meta['year'];
            $monthLabel = $meta['label'];
            $targetYm = ($year * 100) + $month;
            $dueDate = Carbon::createFromDate($year, $month, 15)->startOfDay();

            $schedule = FeeSchedule::updateOrCreate(
                [
                    'fee_type_id' => $tuitionFeeType->id,
                    'batch_id' => $batch->id,
                    'course_id' => $course->id,
                    'period_month' => $month,
                    'period_year' => $year,
                ],
                [
                    'schedule_no' => sprintf('FS-%d-%02d-CC', $year, $month),
                    'title' => "Monthly Tuition Fee - {$monthLabel} (2027 Batch - CC)",
                    'academic_year' => $batch->academic_year,
                    'billing_cycle' => 'monthly',
                    'due_date' => $dueDate->toDateString(),
                    'grace_period_days' => 0,
                    'late_fee_amount' => 0,
                    'description' => "Monthly tuition fee schedule for {$course->name} ({$batch->name}) - {$monthLabel} (Due 15th of month).",
                    'status' => FeeSchedule::STATUS_ACTIVE,
                    'created_by' => $adminId,
                ]
            );

            // Parse paid rows from this sheet indexed by Student ID
            $sheet = $spreadsheet->getSheetByName($sheetName);
            $paidMap = $this->parseSheetPaidRows($sheet, $monthLabel, $dueDate);

            $monthPaid = 0;
            $monthUnpaid = 0;

            foreach ($enrollments as $enrollment) {
                $enrolledAt = $enrollment->enrolled_at ? Carbon::parse($enrollment->enrolled_at) : $courseStartDate;
                $enrolledYm = ($enrolledAt->year * 100) + $enrolledAt->month;
                $applicableStartYm = max($courseStartYm, $enrolledYm);

                // Skip students who had not yet enrolled by this month
                if ($applicableStartYm > $targetYm) {
                    continue;
                }

                $sid = trim((string) $enrollment->student_id);

                try {
                    if (isset($paidMap[$sid])) {
                        $this->upsertPaidTuition(
                            $enrollment,
                            $tuitionFeeType,
                            $schedule,
                            $monthLabel,
                            $month,
                            $year,
                            $dueDate,
                            $paidMap[$sid],
                            $adminId
                        );
                        $monthPaid++;
                        $totalPaidSynced++;
                    } else {
                        // Discontinued/cancelled students: from their discontinuation month onwards, cancel any unpaid invoices and never assign new fees
                        $discontinuedYm = $enrollment->discontinued_at
                            ? (($enrollment->discontinued_at->year * 100) + $enrollment->discontinued_at->month)
                            : null;

                        $isDiscontinuedForMonth = $enrollment->status !== Enrollment::STATUS_ACTIVE
                            || ($discontinuedYm !== null && $targetYm >= $discontinuedYm);

                        if ($isDiscontinuedForMonth) {
                            $this->cancelUnpaidMonthInvoiceIfPresent($enrollment, $tuitionFeeType, $month, $year, $adminId);

                            continue;
                        }

                        $this->upsertUnpaidTuition(
                            $enrollment,
                            $tuitionFeeType,
                            $schedule,
                            $monthLabel,
                            $month,
                            $year,
                            $dueDate,
                            $adminId
                        );
                        $monthUnpaid++;
                        $totalUnpaidInvoiced++;
                    }
                } catch (\Throwable $e) {
                    $totalFailed++;
                    Log::error("Batch2027TuitionFeesSeeder failed [{$monthLabel}] Student {$sid}", [
                        'error' => $e->getMessage(),
                    ]);
                    $this->command?->error("[{$monthLabel}] Student {$sid}: ".$e->getMessage());
                }
            }

            // Refresh schedule totals (excluding cancelled invoices)
            $baseInvoicesQuery = StudentFeeInvoice::where('fee_type_id', $tuitionFeeType->id)
                ->where('period_month', $month)
                ->where('period_year', $year)
                ->whereHas('enrollment', fn ($q) => $q->where('batch_id', $batch->id)->where('course_id', $course->id));

            (clone $baseInvoicesQuery)->whereNull('fee_schedule_id')->update(['fee_schedule_id' => $schedule->id]);

            $activeScheduleInvoices = (clone $baseInvoicesQuery)->where('status', '!=', StudentFeeInvoice::STATUS_CANCELLED);

            $schedule->update([
                'total_targeted_students' => (clone $activeScheduleInvoices)->count(),
                'total_invoiced_amount' => (float) (clone $activeScheduleInvoices)->sum('total_amount'),
                'total_collected_amount' => (float) (clone $activeScheduleInvoices)->sum('paid_amount'),
            ]);

            $this->command?->info("{$monthLabel} (Due {$dueDate->toDateString()}): {$monthPaid} paid, {$monthUnpaid} unpaid/overdue.");
        }

        // Step 3: Seed Library Security Deposits
        $libResult = $this->seedLibraryDeposits($spreadsheet, $batch, $course, $libraryDepositFeeType, $adminId);

        AuditLogService::log(
            event: 'batch_2027_tuition_fees_seeded',
            description: '2027 Batch Monthly Tuition Fees & Library Deposits synced across '.count($monthlySheets)." months: {$totalPaidSynced} paid, {$totalUnpaidInvoiced} unpaid/overdue, {$libResult['count']} library deposits, {$totalFailed} failed.",
            newValues: [
                'batch_id' => $batch->id,
                'course_id' => $course->id,
                'months_processed' => array_column($monthlySheets, 'label'),
                'paid_synced' => $totalPaidSynced,
                'unpaid_invoiced' => $totalUnpaidInvoiced,
                'library_deposits' => $libResult['count'],
                'failed' => $totalFailed,
            ],
            userId: $adminId
        );
    }

    /**
     * Discover all monthly tuition sheets in the workbook and sort chronologically.
     *
     * @return array<int, array{sheet_name: string, label: string, month: int, year: int, is_august_format: bool}>
     */
    protected function discoverMonthlySheets(Spreadsheet $spreadsheet): array
    {
        $discovered = [];

        foreach ($spreadsheet->getSheetNames() as $name) {
            if (preg_match('/\b(January|February|March|April|May|June|July|August|September|October|November|December)\b[\s\-_]*(\d{4})/i', $name, $m)) {
                $dt = Carbon::parse("1 {$m[1]} {$m[2]}");
                $headers = $spreadsheet->getSheetByName($name)?->rangeToArray('A1:Z1', null, true, false, false)[0] ?? [];
                $isAugustFormat = ! in_array('Order ID', $headers, true) && ! in_array('Receipt No', $headers, true);

                $discovered[] = [
                    'sheet_name' => $name,
                    'label' => $dt->format('F Y'),
                    'month' => (int) $dt->month,
                    'year' => (int) $dt->year,
                    'sort_key' => ($dt->year * 100) + $dt->month,
                    'is_august_format' => $isAugustFormat,
                ];
            }
        }

        usort($discovered, fn (array $a, array $b): int => $a['sort_key'] <=> $b['sort_key']);

        return $discovered;
    }

    /**
     * Parse paid rows from a monthly sheet keyed by Student ID.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function parseSheetPaidRows(?Worksheet $sheet, string $monthLabel, Carbon $dueDate): array
    {
        if (! $sheet) {
            return [];
        }

        $rows = $sheet->toArray(null, true, false, false);
        if (count($rows) < 2) {
            return [];
        }

        $headers = array_map(fn ($h) => trim((string) $h), array_shift($rows));
        $isDetailedFormat = in_array('Order ID', $headers, true) || in_array('Receipt No', $headers, true);

        $paidMap = [];
        foreach ($rows as $row) {
            if (empty(array_filter($row, fn ($v) => $v !== null && $v !== ''))) {
                continue;
            }

            $studentId = trim((string) ($row[1] ?? ''));
            $feeAmount = $this->parseAmount($row[4] ?? 0);
            $txnRef = ltrim(trim((string) ($row[5] ?? '')), "'");
            $paymentDate = $this->parseDateTime($row[6] ?? null) ?? $dueDate->copy();

            if ($studentId === '' || $feeAmount <= 0) {
                continue;
            }

            $txMeta = $isDetailedFormat
                ? $this->extractDetailedMeta($row, $monthLabel, $txnRef, $feeAmount)
                : [
                    'is_online' => false,
                    'gateway' => PaymentTransaction::GATEWAY_OFFLINE,
                    'payment_method' => PaymentTransaction::METHOD_UPI,
                    'gateway_order_id' => null,
                    'gateway_payment_id' => null,
                    'gateway_tracking_id' => null,
                    'gateway_bank_ref_no' => null,
                    'gateway_payment_mode' => null,
                    'gateway_card_name' => null,
                    'gateway_fee' => 0.00,
                    'gateway_charged_amount' => null,
                    'currency' => 'INR',
                    'offline_reference_id' => $txnRef ?: null,
                    'proof_url' => null,
                    'receipt_no' => null,
                    'user_remarks' => "Monthly Tuition Fee - {$monthLabel} (Offline UPI)",
                ];

            $paidMap[$studentId] = [
                'fee_amount' => $feeAmount,
                'txn_ref' => $txnRef,
                'payment_date' => $paymentDate,
                'tx_meta' => $txMeta,
            ];
        }

        return $paidMap;
    }

    protected function convertRegistrationToTuition(
        Batch $batch,
        Course $course,
        FeeType $tuitionFeeType,
        ?FeeType $registrationFeeType
    ): int {
        if (! $registrationFeeType) {
            return 0;
        }

        $enrollmentIds = Enrollment::where('batch_id', $batch->id)
            ->where('course_id', $course->id)
            ->pluck('id');

        $regInvoices = StudentFeeInvoice::whereIn('enrollment_id', $enrollmentIds)
            ->where('fee_type_id', $registrationFeeType->id)
            ->get();

        $convertedCount = 0;
        foreach ($regInvoices as $inv) {
            DB::transaction(function () use ($inv, $tuitionFeeType, $registrationFeeType, &$convertedCount): void {
                $monthLabel = Carbon::createFromDate($inv->period_year ?: 2026, $inv->period_month ?: 8, 1)->format('F Y');

                $inv->update([
                    'fee_type_id' => $tuitionFeeType->id,
                    'title' => "Monthly Tuition Fee - {$monthLabel} (2027 Batch - CC)",
                    'description' => str_replace(
                        ['Admission fee for', 'Admission Registration Fee'],
                        ["Monthly Tuition Fee for {$monthLabel} -", "Monthly Tuition Fee - {$monthLabel}"],
                        (string) $inv->description
                    ),
                ]);

                PaymentTransaction::where('invoice_id', $inv->id)
                    ->where('fee_type_id', $registrationFeeType->id)
                    ->update(['fee_type_id' => $tuitionFeeType->id]);

                StudentLedger::where('reference_type', StudentLedger::REF_INVOICE)
                    ->where('reference_id', $inv->id)
                    ->where('description', 'like', '%Admission Registration Fee%')
                    ->update([
                        'description' => "Invoice {$inv->invoice_no} issued for Monthly Tuition Fee - {$monthLabel} (2027 Batch)",
                    ]);

                $convertedCount++;
            });
        }

        return $convertedCount;
    }

    /**
     * Extract online CCAvenue vs offline UPI QR metadata from detailed monthly sheets.
     *
     * @return array<string, mixed>
     */
    protected function extractDetailedMeta(array $row, string $monthLabel, string $txnRef, float $feeAmount): array
    {
        $paymentModeRaw = trim((string) ($row[13] ?? ''));
        $convFee = $this->parseAmount($row[15] ?? 0);
        $totalCharged = $this->parseAmount($row[16] ?? 0);
        $receiptOrProof = trim((string) ($row[17] ?? ''));
        $orderId = trim((string) ($row[18] ?? ''));
        $gatewayTxnId = trim((string) ($row[19] ?? ''));
        $currency = trim((string) ($row[20] ?? 'INR')) ?: 'INR';
        $cardBank = trim((string) ($row[21] ?? ''));

        $isOnline = $orderId !== '' || $gatewayTxnId !== '';
        $isProofUrl = str_starts_with(strtolower($receiptOrProof), 'http');

        if ($isOnline) {
            return [
                'is_online' => true,
                'gateway' => PaymentTransaction::GATEWAY_CCAVENUE,
                'payment_method' => $this->mapPaymentMethod($paymentModeRaw, $cardBank),
                'gateway_order_id' => $orderId ?: null,
                'gateway_payment_id' => $gatewayTxnId ?: null,
                'gateway_tracking_id' => $gatewayTxnId ?: null,
                'gateway_bank_ref_no' => $txnRef ?: null,
                'gateway_payment_mode' => $paymentModeRaw ?: null,
                'gateway_card_name' => $cardBank ?: null,
                'gateway_fee' => $convFee > 0 ? $convFee : 0.00,
                'gateway_charged_amount' => $totalCharged > 0 ? $totalCharged : $feeAmount,
                'currency' => $currency,
                'offline_reference_id' => null,
                'proof_url' => null,
                'receipt_no' => ! $isProofUrl && $receiptOrProof !== '' ? $receiptOrProof : null,
                'user_remarks' => "Monthly Tuition Fee - {$monthLabel} (CCAvenue Online)",
            ];
        }

        return [
            'is_online' => false,
            'gateway' => PaymentTransaction::GATEWAY_OFFLINE,
            'payment_method' => $isProofUrl ? PaymentTransaction::METHOD_STATIC_QR : PaymentTransaction::METHOD_UPI,
            'gateway_order_id' => null,
            'gateway_payment_id' => null,
            'gateway_tracking_id' => null,
            'gateway_bank_ref_no' => null,
            'gateway_payment_mode' => null,
            'gateway_card_name' => null,
            'gateway_fee' => 0.00,
            'gateway_charged_amount' => null,
            'currency' => $currency,
            'offline_reference_id' => $txnRef ?: null,
            'proof_url' => $isProofUrl ? $receiptOrProof : null,
            'receipt_no' => ! $isProofUrl && $receiptOrProof !== '' ? $receiptOrProof : null,
            'user_remarks' => $isProofUrl
                ? "Monthly Tuition Fee - {$monthLabel} (Offline UPI QR | Proof: {$receiptOrProof})"
                : "Monthly Tuition Fee - {$monthLabel} (Offline UPI)",
        ];
    }

    protected function mapPaymentMethod(string $mode, string $cardBank): string
    {
        $m = strtolower($mode);
        $c = strtolower($cardBank);

        if (str_contains($m, 'unified') || str_contains($m, 'upi') || $c === 'upi') {
            return PaymentTransaction::METHOD_UPI;
        }
        if (str_contains($m, 'net banking') || str_contains($m, 'netbanking')) {
            return PaymentTransaction::METHOD_NETBANKING;
        }
        if (str_contains($m, 'card')) {
            return PaymentTransaction::METHOD_CARD;
        }

        return PaymentTransaction::METHOD_UPI;
    }

    /**
     * Upsert a paid monthly tuition invoice, transaction, and ledger entries.
     *
     * @param  array<string, mixed>  $paidData
     */
    protected function upsertPaidTuition(
        Enrollment $enrollment,
        FeeType $tuitionFeeType,
        FeeSchedule $schedule,
        string $monthLabel,
        int $month,
        int $year,
        Carbon $dueDate,
        array $paidData,
        ?int $adminId
    ): void {
        $feeAmount = $paidData['fee_amount'];
        $txnRef = $paidData['txn_ref'];
        /** @var Carbon $paymentDate */
        $paymentDate = $paidData['payment_date'];
        $txMeta = $paidData['tx_meta'];

        DB::transaction(function () use (
            $enrollment, $tuitionFeeType, $schedule, $monthLabel, $month, $year, $dueDate,
            $feeAmount, $txnRef, $paymentDate, $txMeta, $adminId
        ): void {
            $invoice = StudentFeeInvoice::where('enrollment_id', $enrollment->id)
                ->where('fee_type_id', $tuitionFeeType->id)
                ->where('period_month', $month)
                ->where('period_year', $year)
                ->first();

            if (! $invoice) {
                $invoice = StudentFeeInvoice::create([
                    'invoice_no' => StudentFeeInvoice::generateInvoiceNo(),
                    'user_id' => $enrollment->user_id,
                    'student_id' => $enrollment->student_id,
                    'enrollment_id' => $enrollment->id,
                    'fee_schedule_id' => $schedule->id,
                    'fee_type_id' => $tuitionFeeType->id,
                    'title' => "Monthly Tuition Fee - {$monthLabel} (2027 Batch - CC)",
                    'description' => "Monthly Tuition Fee for {$monthLabel} ({$enrollment->student_id})",
                    'period_month' => $month,
                    'period_year' => $year,
                    'amount' => $feeAmount,
                    'discount_amount' => 0,
                    'late_fee_amount' => 0,
                    'total_amount' => $feeAmount,
                    'paid_amount' => $feeAmount,
                    'balance_amount' => 0,
                    'due_date' => $dueDate->toDateString(),
                    'status' => StudentFeeInvoice::STATUS_PAID,
                    'paid_at' => $paymentDate,
                    'created_by' => $adminId,
                ]);

                StudentLedger::create([
                    'ledger_no' => StudentLedger::generateLedgerNo(),
                    'user_id' => $enrollment->user_id,
                    'student_id' => $enrollment->student_id,
                    'entry_type' => StudentLedger::ENTRY_DEBIT,
                    'amount' => $feeAmount,
                    'balance_after' => $feeAmount,
                    'reference_type' => StudentLedger::REF_INVOICE,
                    'reference_id' => $invoice->id,
                    'description' => "Invoice {$invoice->invoice_no} issued for Monthly Tuition Fee - {$monthLabel} (2027 Batch)",
                    'transaction_date' => $dueDate->copy()->startOfMonth()->toDateString(),
                    'created_by' => $adminId,
                ]);
            } else {
                $invoice->update([
                    'fee_schedule_id' => $schedule->id,
                    'title' => "Monthly Tuition Fee - {$monthLabel} (2027 Batch - CC)",
                    'amount' => $feeAmount,
                    'total_amount' => $feeAmount,
                    'paid_amount' => $feeAmount,
                    'balance_amount' => 0,
                    'due_date' => $dueDate->toDateString(),
                    'status' => StudentFeeInvoice::STATUS_PAID,
                    'paid_at' => $paymentDate,
                ]);

                StudentLedger::where('reference_type', StudentLedger::REF_INVOICE)
                    ->where('reference_id', $invoice->id)
                    ->where('entry_type', StudentLedger::ENTRY_DEBIT)
                    ->where('amount', '!=', $feeAmount)
                    ->update(['amount' => $feeAmount]);
            }

            $txn = PaymentTransaction::where('invoice_id', $invoice->id)->first();
            $needsCreditLedger = false;

            $receiptNo = $txMeta['receipt_no'] ?: ($txn?->receipt_no ?: PaymentTransaction::generateReceiptNo());
            if ($txMeta['receipt_no'] && PaymentTransaction::where('receipt_no', $txMeta['receipt_no'])->where('id', '!=', $txn?->id ?? 0)->exists()) {
                $receiptNo = $txn?->receipt_no ?: PaymentTransaction::generateReceiptNo();
            }

            $txnAttributes = [
                'fee_type_id' => $tuitionFeeType->id,
                'amount' => $feeAmount,
                'gateway_charged_amount' => $txMeta['gateway_charged_amount'],
                'gateway_fee' => $txMeta['gateway_fee'],
                'currency' => $txMeta['currency'],
                'gateway' => $txMeta['gateway'],
                'payment_method' => $txMeta['payment_method'],
                'status' => PaymentTransaction::STATUS_SUCCESSFUL,
                'is_offline' => ! $txMeta['is_online'],
                'gateway_order_id' => $txMeta['gateway_order_id'],
                'gateway_payment_id' => $txMeta['gateway_payment_id'],
                'gateway_tracking_id' => $txMeta['gateway_tracking_id'],
                'gateway_bank_ref_no' => $txMeta['gateway_bank_ref_no'],
                'gateway_payment_mode' => $txMeta['gateway_payment_mode'],
                'gateway_card_name' => $txMeta['gateway_card_name'],
                'offline_reference_id' => $txMeta['offline_reference_id'],
                'offline_payment_date' => $txMeta['is_online'] ? null : $paymentDate->toDateString(),
                'offline_payment_time' => $txMeta['is_online'] ? null : $paymentDate->format('H:i:s'),
                'proof_document_path' => $txMeta['proof_url'],
                'user_remarks' => $txMeta['user_remarks'],
                'verified_by' => $adminId,
                'verified_at' => $paymentDate,
                'admin_remarks' => $txMeta['is_online']
                    ? "Verified via CCAvenue Gateway ({$monthLabel})"
                    : "Verified Offline UPI/QR Payment ({$monthLabel})",
                'receipt_no' => $receiptNo,
                'receipt_generated_at' => $paymentDate,
            ];

            if (! $txn) {
                $txn = PaymentTransaction::create(array_merge([
                    'transaction_no' => PaymentTransaction::generateTransactionNo(),
                    'invoice_id' => $invoice->id,
                    'user_id' => $enrollment->user_id,
                    'student_id' => $enrollment->student_id,
                    'created_by' => $adminId,
                ], $txnAttributes));
                $needsCreditLedger = true;
            } else {
                $wasSuccessful = $txn->status === PaymentTransaction::STATUS_SUCCESSFUL;
                $txn->update($txnAttributes);

                StudentLedger::where('reference_type', StudentLedger::REF_PAYMENT)
                    ->where('reference_id', $txn->id)
                    ->where('entry_type', StudentLedger::ENTRY_CREDIT)
                    ->where('amount', '!=', $feeAmount)
                    ->update(['amount' => $feeAmount]);

                if (! $wasSuccessful) {
                    $needsCreditLedger = ! StudentLedger::where('reference_type', StudentLedger::REF_PAYMENT)
                        ->where('reference_id', $txn->id)
                        ->exists();
                }
            }

            if ($needsCreditLedger) {
                StudentLedger::create([
                    'ledger_no' => StudentLedger::generateLedgerNo(),
                    'user_id' => $enrollment->user_id,
                    'student_id' => $enrollment->student_id,
                    'entry_type' => StudentLedger::ENTRY_CREDIT,
                    'amount' => $feeAmount,
                    'balance_after' => 0.00,
                    'reference_type' => StudentLedger::REF_PAYMENT,
                    'reference_id' => $txn->id,
                    'description' => "Payment {$txn->transaction_no} (Ref: {$txnRef}) for {$invoice->invoice_no} ({$monthLabel})",
                    'transaction_date' => $paymentDate->toDateString(),
                    'created_by' => $adminId,
                ]);
            }

            $this->recalculateStudentLedgerBalances($enrollment->user_id);

            if ($enrollment->fee_status !== 'paid') {
                $enrollment->updateQuietly(['fee_status' => 'paid']);
            }
        });
    }

    /**
     * Ensure an unpaid/overdue monthly tuition invoice exists for an eligible student.
     */
    protected function upsertUnpaidTuition(
        Enrollment $enrollment,
        FeeType $tuitionFeeType,
        FeeSchedule $schedule,
        string $monthLabel,
        int $month,
        int $year,
        Carbon $dueDate,
        ?int $adminId
    ): void {
        $feeAmount = $this->resolveStudentMonthlyFee($enrollment);
        $status = $dueDate->copy()->endOfDay()->isPast()
            ? StudentFeeInvoice::STATUS_OVERDUE
            : StudentFeeInvoice::STATUS_PENDING;

        DB::transaction(function () use (
            $enrollment, $tuitionFeeType, $schedule, $monthLabel, $month, $year, $dueDate,
            $feeAmount, $status, $adminId
        ): void {
            $invoice = StudentFeeInvoice::where('enrollment_id', $enrollment->id)
                ->where('fee_type_id', $tuitionFeeType->id)
                ->where('period_month', $month)
                ->where('period_year', $year)
                ->first();

            if (! $invoice) {
                $invoice = StudentFeeInvoice::create([
                    'invoice_no' => StudentFeeInvoice::generateInvoiceNo(),
                    'user_id' => $enrollment->user_id,
                    'student_id' => $enrollment->student_id,
                    'enrollment_id' => $enrollment->id,
                    'fee_schedule_id' => $schedule->id,
                    'fee_type_id' => $tuitionFeeType->id,
                    'title' => "Monthly Tuition Fee - {$monthLabel} (2027 Batch - CC)",
                    'description' => "Monthly Tuition Fee for {$monthLabel} ({$enrollment->student_id})",
                    'period_month' => $month,
                    'period_year' => $year,
                    'amount' => $feeAmount,
                    'discount_amount' => 0,
                    'late_fee_amount' => 0,
                    'total_amount' => $feeAmount,
                    'paid_amount' => 0,
                    'balance_amount' => $feeAmount,
                    'due_date' => $dueDate->toDateString(),
                    'status' => $status,
                    'paid_at' => null,
                    'created_by' => $adminId,
                ]);

                StudentLedger::create([
                    'ledger_no' => StudentLedger::generateLedgerNo(),
                    'user_id' => $enrollment->user_id,
                    'student_id' => $enrollment->student_id,
                    'entry_type' => StudentLedger::ENTRY_DEBIT,
                    'amount' => $feeAmount,
                    'balance_after' => $feeAmount,
                    'reference_type' => StudentLedger::REF_INVOICE,
                    'reference_id' => $invoice->id,
                    'description' => "Invoice {$invoice->invoice_no} issued for Monthly Tuition Fee - {$monthLabel} (2027 Batch)",
                    'transaction_date' => $dueDate->copy()->startOfMonth()->toDateString(),
                    'created_by' => $adminId,
                ]);

                $this->recalculateStudentLedgerBalances($enrollment->user_id);
            } elseif ($invoice->status !== StudentFeeInvoice::STATUS_PAID && $invoice->status !== StudentFeeInvoice::STATUS_WAIVED) {
                $invoice->update([
                    'fee_schedule_id' => $schedule->id,
                    'due_date' => $dueDate->toDateString(),
                    'status' => $status,
                ]);
            }
        });
    }

    protected function cancelUnpaidMonthInvoiceIfPresent(
        Enrollment $enrollment,
        FeeType $tuitionFeeType,
        int $month,
        int $year,
        ?int $adminId
    ): void {
        $invoice = StudentFeeInvoice::where('enrollment_id', $enrollment->id)
            ->where('fee_type_id', $tuitionFeeType->id)
            ->where('period_month', $month)
            ->where('period_year', $year)
            ->whereIn('status', [
                StudentFeeInvoice::STATUS_PENDING,
                StudentFeeInvoice::STATUS_OVERDUE,
                StudentFeeInvoice::STATUS_PARTIAL,
            ])
            ->first();

        if ($invoice) {
            FeePaymentService::cancelInvoice(
                $invoice,
                $enrollment->cancellation_reason ?: "Discontinued from course (effective {$enrollment->discontinued_at?->format('d M Y')})",
                $adminId
            );
            $this->recalculateStudentLedgerBalances($enrollment->user_id);
        }
    }

    protected function resolveStudentMonthlyFee(Enrollment $enrollment): float
    {
        if ((float) $enrollment->fee_amount > 0) {
            return (float) $enrollment->fee_amount;
        }

        $profile = $enrollment->user?->studentProfile;
        $cat = strtoupper(trim((string) ($profile?->verified_category ?: $profile?->category ?: 'UR')));
        if ($profile?->is_pwbd || in_array($cat, ['SC', 'ST', 'OBC', 'OBCA', 'OBCB', 'OBC-A', 'OBC-B', 'EWS'], true)) {
            return 500.00;
        }

        return 1000.00;
    }

    protected function recalculateStudentLedgerBalances(int $userId): void
    {
        $entries = StudentLedger::where('user_id', $userId)
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get();

        $running = 0.0;
        foreach ($entries as $entry) {
            if ($entry->entry_type === StudentLedger::ENTRY_DEBIT) {
                $running += (float) $entry->amount;
            } else {
                $running -= (float) $entry->amount;
            }
            $newBalance = round($running, 2);
            if ((float) $entry->balance_after !== $newBalance) {
                $entry->updateQuietly(['balance_after' => $newBalance]);
            }
        }
    }

    /**
     * Seed Library Security Deposits from the "Library Security Deposit" sheet.
     *
     * @return array{count: int}
     */
    protected function seedLibraryDeposits(
        Spreadsheet $spreadsheet,
        Batch $batch,
        Course $course,
        FeeType $libraryDepositFeeType,
        ?int $adminId
    ): array {
        $sheet = $spreadsheet->getSheetByName('Library Security Deposit');
        if (! $sheet) {
            return ['count' => 0];
        }

        $rows = $sheet->toArray(null, true, false, false);
        array_shift($rows);
        $dataRows = array_values(array_filter($rows, fn (array $r): bool => ! empty(array_filter($r, fn ($v) => $v !== null && $v !== ''))));

        $count = 0;

        foreach ($dataRows as $row) {
            $studentId = trim((string) ($row[0] ?? ''));
            $amount = $this->parseAmount($row[9] ?? 0);
            $bankRef = ltrim(trim((string) ($row[10] ?? '')), "'");
            $paymentDate = $this->parseDateTime($row[11] ?? null) ?? Carbon::parse('2026-08-11');
            $paymentModeRaw = trim((string) ($row[12] ?? 'UPI'));
            $convFee = $this->parseAmount($row[14] ?? 0);
            $totalCharged = $this->parseAmount($row[15] ?? 0);
            $receiptOrProof = trim((string) ($row[16] ?? ''));
            $orderId = trim((string) ($row[17] ?? ''));
            $gatewayTxnId = trim((string) ($row[18] ?? ''));
            $currency = trim((string) ($row[19] ?? 'INR')) ?: 'INR';
            $cardBank = trim((string) ($row[20] ?? ''));

            if ($studentId === '' || $amount <= 0) {
                continue;
            }

            $enrollment = Enrollment::where('batch_id', $batch->id)
                ->where('course_id', $course->id)
                ->where('student_id', $studentId)
                ->where('status', '!=', Enrollment::STATUS_CANCELLED)
                ->first();

            if (! $enrollment) {
                $this->command?->warn("LibraryDeposit skipped: Student {$studentId} not found in 2027 Batch CC.");

                continue;
            }

            $isOnline = $orderId !== '' || $gatewayTxnId !== '';
            $isProofUrl = str_starts_with(strtolower($receiptOrProof), 'http');

            DB::transaction(function () use (
                $enrollment, $libraryDepositFeeType, $amount, $bankRef, $paymentDate,
                $paymentModeRaw, $convFee, $totalCharged, $receiptOrProof, $orderId,
                $gatewayTxnId, $currency, $cardBank, $isOnline, $isProofUrl, $adminId
            ): void {
                $invoice = StudentFeeInvoice::where('user_id', $enrollment->user_id)
                    ->where('fee_type_id', $libraryDepositFeeType->id)
                    ->first();

                if (! $invoice) {
                    $invoice = StudentFeeInvoice::create([
                        'invoice_no' => StudentFeeInvoice::generateInvoiceNo(),
                        'user_id' => $enrollment->user_id,
                        'student_id' => $enrollment->student_id,
                        'enrollment_id' => $enrollment->id,
                        'fee_type_id' => $libraryDepositFeeType->id,
                        'title' => 'Library Security Deposit (2027 Batch - CC)',
                        'description' => "Refundable Library Security Deposit for {$enrollment->student_id}",
                        'period_month' => (int) $paymentDate->month,
                        'period_year' => (int) $paymentDate->year,
                        'amount' => $amount,
                        'discount_amount' => 0,
                        'late_fee_amount' => 0,
                        'total_amount' => $amount,
                        'paid_amount' => $amount,
                        'balance_amount' => 0,
                        'due_date' => $paymentDate->toDateString(),
                        'status' => StudentFeeInvoice::STATUS_PAID,
                        'paid_at' => $paymentDate,
                        'created_by' => $adminId,
                    ]);

                    StudentLedger::create([
                        'ledger_no' => StudentLedger::generateLedgerNo(),
                        'user_id' => $enrollment->user_id,
                        'student_id' => $enrollment->student_id,
                        'entry_type' => StudentLedger::ENTRY_DEBIT,
                        'amount' => $amount,
                        'balance_after' => $amount,
                        'reference_type' => StudentLedger::REF_INVOICE,
                        'reference_id' => $invoice->id,
                        'description' => "Invoice {$invoice->invoice_no} issued for Library Security Deposit",
                        'transaction_date' => $paymentDate->toDateString(),
                        'created_by' => $adminId,
                    ]);
                }

                $txn = PaymentTransaction::where('invoice_id', $invoice->id)->first();
                $receiptNo = (! $isProofUrl && $receiptOrProof !== '')
                    ? $receiptOrProof
                    : ($txn?->receipt_no ?: PaymentTransaction::generateReceiptNo());

                $txnData = [
                    'fee_type_id' => $libraryDepositFeeType->id,
                    'amount' => $amount,
                    'gateway_charged_amount' => $isOnline ? ($totalCharged > 0 ? $totalCharged : $amount) : null,
                    'gateway_fee' => $isOnline && $convFee > 0 ? $convFee : 0.00,
                    'currency' => $currency,
                    'gateway' => $isOnline ? PaymentTransaction::GATEWAY_CCAVENUE : PaymentTransaction::GATEWAY_OFFLINE,
                    'payment_method' => $isOnline
                        ? $this->mapPaymentMethod($paymentModeRaw, $cardBank)
                        : ($isProofUrl ? PaymentTransaction::METHOD_STATIC_QR : PaymentTransaction::METHOD_UPI),
                    'status' => PaymentTransaction::STATUS_SUCCESSFUL,
                    'is_offline' => ! $isOnline,
                    'gateway_order_id' => $isOnline ? ($orderId ?: null) : null,
                    'gateway_payment_id' => $isOnline ? ($gatewayTxnId ?: null) : null,
                    'gateway_tracking_id' => $isOnline ? ($gatewayTxnId ?: null) : null,
                    'gateway_bank_ref_no' => $isOnline ? ($bankRef ?: null) : null,
                    'gateway_payment_mode' => $isOnline ? ($paymentModeRaw ?: null) : null,
                    'gateway_card_name' => $isOnline ? ($cardBank ?: null) : null,
                    'offline_reference_id' => $isOnline ? null : ($bankRef ?: null),
                    'offline_payment_date' => $isOnline ? null : $paymentDate->toDateString(),
                    'offline_payment_time' => $isOnline ? null : $paymentDate->format('H:i:s'),
                    'proof_document_path' => $isProofUrl ? $receiptOrProof : null,
                    'user_remarks' => $isProofUrl
                        ? "Library Security Deposit (Offline UPI QR | Proof: {$receiptOrProof})"
                        : ($isOnline ? 'Library Security Deposit (CCAvenue Online)' : 'Library Security Deposit (Offline UPI)'),
                    'verified_by' => $adminId,
                    'verified_at' => $paymentDate,
                    'admin_remarks' => 'Imported from 2027 Batch Library Security Deposit Sheet',
                    'receipt_no' => $receiptNo,
                    'receipt_generated_at' => $paymentDate,
                ];

                if (! $txn) {
                    $txn = PaymentTransaction::create(array_merge([
                        'transaction_no' => PaymentTransaction::generateTransactionNo(),
                        'invoice_id' => $invoice->id,
                        'user_id' => $enrollment->user_id,
                        'student_id' => $enrollment->student_id,
                        'created_by' => $adminId,
                    ], $txnData));

                    StudentLedger::create([
                        'ledger_no' => StudentLedger::generateLedgerNo(),
                        'user_id' => $enrollment->user_id,
                        'student_id' => $enrollment->student_id,
                        'entry_type' => StudentLedger::ENTRY_CREDIT,
                        'amount' => $amount,
                        'balance_after' => 0.00,
                        'reference_type' => StudentLedger::REF_PAYMENT,
                        'reference_id' => $txn->id,
                        'description' => "Payment {$txn->transaction_no} (Ref: {$bankRef}) for Library Security Deposit",
                        'transaction_date' => $paymentDate->toDateString(),
                        'created_by' => $adminId,
                    ]);
                } else {
                    $txn->update($txnData);
                }

                $this->recalculateStudentLedgerBalances($enrollment->user_id);

                LibraryDeposit::updateOrCreate(
                    ['user_id' => $enrollment->user_id],
                    [
                        'deposit_no' => LibraryDeposit::where('user_id', $enrollment->user_id)->value('deposit_no')
                            ?? LibraryDeposit::generateDepositNo(),
                        'student_id' => $enrollment->student_id,
                        'amount' => $amount,
                        'payment_transaction_id' => $txn->id,
                        'deposit_date' => $paymentDate->toDateString(),
                        'status' => LibraryDeposit::STATUS_ACTIVE,
                        'clearance_status' => LibraryDeposit::CLEARANCE_NOT_REQUIRED,
                        'admin_notes' => $isOnline
                            ? "CCAvenue Order {$orderId} (Ref: {$bankRef})"
                            : "Offline UPI/QR Ref: {$bankRef}",
                        'created_by' => $adminId,
                    ]
                );
            });

            $count++;
        }

        $this->command?->info("Library Security Deposit: {$count} seeded/updated.");

        return ['count' => $count];
    }

    protected function parseAmount(mixed $value): float
    {
        return (float) str_replace([',', '₹', ' '], '', (string) ($value ?? '0'));
    }

    protected function parseDateTime(mixed $value): ?Carbon
    {
        if ($value === null || $value === '' || strtoupper((string) $value) === 'N/A') {
            return null;
        }
        try {
            if (is_numeric($value)) {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value));
            }
            $str = trim((string) $value);
            if (preg_match('/^\d{2}-\d{2}-\d{4}/', $str)) {
                return Carbon::createFromFormat(strlen($str) > 10 ? 'd-m-Y H:i:s' : 'd-m-Y', $str);
            }

            return Carbon::parse($str);
        } catch (\Throwable) {
            return null;
        }
    }
}
