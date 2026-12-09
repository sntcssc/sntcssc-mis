# Changelog: 2027 Batch Composite Course OTR Import Seeder & Pre-Production Audit

**Date:** 2026-12-05
**Application:** `sntcssc-mis`
**Source Data:** `d:\SNTCSSC\STUDENTS DATABASE\6. 2027 Batch.xlsx` (`CC 2027 Batch`) + `otr2027` MySQL Database

---

## 1. OTR Database Connection & Environment Configuration
- Added a dedicated `otr` MySQL connection in `config/database.php` (`OTR_DB_HOST`, `OTR_DB_PORT`, `OTR_DB_DATABASE`, `OTR_DB_USERNAME`, `OTR_DB_PASSWORD`).
- Added `OTR_DB_*`, `BATCH_2027_EXCEL_PATH`, and `OTR_STORAGE_PATH` configuration entries to `.env` and `.env.example`.

## 2. 2027 Batch Composite Course Seeder (`Batch2027ImportSeeder`)
- Created `database/seeders/Batch2027ImportSeeder.php` and registered it in `database/seeders/DatabaseSeeder.php` (with graceful skip when the Excel file or OTR database is unavailable in CI/testing environments).
- **Excel + OTR Enrichment:** Reads all **211** admitted students from `CC 2027 Batch` sheet, matches each `Application No.` against `otr2027.applications`, and imports full student records inside per-student `DB::transaction()` blocks with `try/catch` error handling:
  - **Users (`users`):** Preserves exact 9-digit `Student ID` (`202710001`–`202710106` for Section A, `202720001`–`202720105` for Section B), `urn`, `tenth_roll`, `id_type`, `id_number`, `whatsapp_no`, `dob`, normalized `gender`, and assigns the `Student` role. Idempotent lookup by `urn`, `email`, or `phone`.
  - **Profiles (`student_profiles`):** Imports `father_name`, `mother_name`, `category`, `verified_category`, `subcaste`, `cert_no`, `issued_date`, `issued_by`, `is_pwbd`, `pwbd_type`, `pwd_percentage`, `occupation`, `is_working_professional`, `father_occupation`, `mother_occupation`, `family_income`, `distance` (from `otr_profiles`), `highest_edu`, `school_language`, `upsc_community`, `activities`, and `hobbies`.
  - **Addresses (`student_addresses`):** Imports Permanent and Correspondence addresses (`422` records) with safe column-length truncation.
  - **Education & Employment (`student_educations`, `student_employments`):** Imports `694` educational qualifications and `81` employment history records.
  - **Other Details & UPSC Attempts (`student_other_details`, `upsc_attempts`):** Imports `211` other-detail records (unwrapping double-encoded JSON and preserving `selection_list`, `fee_applicable_month`, `admission_form_number`, and `otr_current_enrollments` in `dynamic_fields`) and `73` UPSC exam attempt records.
  - **Documents (`student_documents`):** Imports `1,134` document records and copies local OTR files when present on disk.
  - **Enrollments (`enrollments`):** Activates `2027 Batch` (`BATCH-2027`), updates `batch_courses` capacity (`220`) and `Section A` / `Section B` capacities (`115` each), and creates `211` active enrollments (`106` Section A, `105` Section B) with exact `roll_no` and `application_no`.
  - **Fees, Transactions & Ledgers (`student_fee_invoices`, `payment_transactions`, `student_ledgers`):** Creates `211` Admission Registration Fee invoices, `211` offline payment transactions (`173` `successful`, `38` `under_review`), and `384` balanced ledger entries (`211` debits + `173` credits).
  - **OTR Import & Audit Logs (`otr_import_logs`, `audit_logs`):** Logs each imported candidate in `otr_import_logs` and writes a summary audit entry via `AuditLogService`.

## 3. Pre-Production Audit, Translations, Icons, RBAC & UI/UX Checks
- **RBAC Verification:** Verified all `can:` route middleware permissions across `routes/*.php` match the `permissions` table (`0` missing permissions across `258` permissions and `8` roles).
- **Icons Verification:** Verified all `261` unique `<x-icon name="...">` usages across `resources/views` resolve in `App\Support\LucideIcons::get()` (`0` missing icons).
- **UI/UX & Security Scan:** Confirmed `0` browser `alert()` / `confirm()` / `prompt()` calls in `resources/`, confirmed safe escaping on Blade `{!! !!}` usages, and confirmed real-time database integration on Admin & Student dashboards.
- **Translations (`lang/en.json`, `lang/hi.json`, `lang/bn.json`):** Added all missing static `__()` translation keys (`168` in `en.json`, `205` in `hi.json`, `168` in `bn.json`) covering Site Mode, CCAvenue, Batch Course Schedules, Library Deposit, and Captcha messages.
- **Code Style & Build:** Formatted new/modified PHP files with `vendor/bin/pint` and verified production frontend build via `npm.cmd run build` (built in 4.31s).
- **Automated Verification (`php artisan test`):** Ran `DatabaseSeederTest`, `PreProductionAuditTest`, `OtrAdmissionImportTest`, `BatchCourseEnrollmentStudentTest`, `PaymentAndFeeCollectionTest`, `RbacTest`, `DashboardTest`, `LocaleTest`, and `SiteModeAndEnterpriseMetaTest` — **95 passed, 0 failed (643 assertions)**.

---

## 4. August–November 2026 Monthly Tuition Fee Conversion & Import (`Batch2027TuitionFeesSeeder`)
- Updated `Batch2027ImportSeeder.php` to record initial 2027 Batch fee invoices/transactions under `Monthly Tuition Fee` (`tuition`) instead of `Admission Registration Fee` (`registration`), and sanitized comma-formatted numeric cells.
- Created `database/seeders/Batch2027TuitionFeesSeeder.php` and registered it in `DatabaseSeeder.php` (configured via `BATCH_2027_TUITION_EXCEL_PATH` in `.env` / `.env.example`).
- Converted existing 2027 Batch registration-fee invoices/transactions/ledgers to `Monthly Tuition Fee` (`tuition`) and imported all 4 sheets from `2027 batch Tuition Fees Payments.xlsx`:
  - **August 2026 (`FS-2026-08-CC`):** `194` paid invoices — `₹138,000.00`
  - **September 2026 (`FS-2026-09-CC`):** `186` paid invoices — `₹136,500.00`
  - **October 2026 (`FS-2026-10-CC`):** `170` paid invoices — `₹125,000.00`
  - **November 2026 (`FS-2026-11-CC`):** `150` paid invoices — `₹108,500.00`
  - **Total:** `700` `successful` payment transactions and `700` debit + `700` credit balanced `student_ledgers` entries totaling `₹508,000.00`.
---

## 5. Gateway, Offline UPI QR Details & Library Security Deposits (`Payment of Tuition Fees Monthwise.xlsx`)
- Updated `Batch2027TuitionFeesSeeder.php` and `.env` (`BATCH_2027_TUITION_EXCEL_PATH`) to ingest full gateway & offline QR metadata from `Payment of Tuition Fees Monthwise.xlsx`:
  - **August 2026 (`194`):** Offline UPI (`gateway = offline`, `payment_method = upi`, `is_offline = true`, `offline_reference_id`).
  - **September–November 2026 (`506`):** Enriched with **CCAvenue Online Gateway** fields (`316` transactions: `gateway = ccavenue`, `gateway_order_id`, `gateway_payment_id`, `gateway_tracking_id`, `gateway_bank_ref_no`, `gateway_payment_mode`, `gateway_card_name`, `gateway_fee`, `gateway_charged_amount`, `receipt_no = RCPT-...`) and **Offline UPI QR** fields (`payment_method = static_qr`, `proof_document_path` Google Drive proof URLs).
  - **Library Security Deposits (`3` students):** Seeded `student_fee_invoices`, `payment_transactions`, `student_ledgers`, and active `library_deposits` (`LIB-DEP-2026-00001` to `LIB-DEP-2026-00003`) for `202710064`, `202720021`, and `202720006`.
  - **Final Ledger Totals:** `703` debit entries (`₹511,000.00`) and `703` credit entries (`₹511,000.00`) — 100% balanced.
- Copied and renamed both source Excel workbooks into `storage/app/private/imports/` (`batch_2027_cc_admitted_students.xlsx` and `batch_2027_cc_tuition_and_library_payments.xlsx`) and updated `Batch2027ImportSeeder.php` and `Batch2027TuitionFeesSeeder.php` to default to `storage_path('app/private/imports/...')`.

---

## 6. Dynamic Monthly Schedules, 15th Due Date & Unpaid/Overdue Invoice Generation
- Updated `Batch2027ImportSeeder.php` and `Batch2027TuitionFeesSeeder.php` so all monthly tuition fee schedules and invoices use the **15th of each month** as `due_date`.
- Refactored `Batch2027TuitionFeesSeeder.php` to **dynamically discover all monthly tuition sheets** in chronological order (supporting future months such as December 2026, January 2027, etc. without code changes).
- Generated monthly tuition invoices for **all eligible 2027 Batch CC students** based on `max(course_start_month, enrolled_at_month)` (`194` eligible in August 2026; `211` eligible from September 2026 onwards):
  - **August 2026 (`FS-2026-08-CC`, Due `2026-08-15`):** `194` targeted — `194` paid (`₹138,000.00`), `0` overdue.
  - **September 2026 (`FS-2026-09-CC`, Due `2026-09-15`):** `211` targeted (`₹152,000.00`) — `186` paid (`₹136,500.00`), `25` overdue (`₹15,500.00`).
  - **October 2026 (`FS-2026-10-CC`, Due `2026-10-15`):** `211` targeted (`₹152,000.00`) — `170` paid (`₹125,000.00`), `41` overdue (`₹27,000.00`).
  - **November 2026 (`FS-2026-11-CC`, Due `2026-11-15`):** `211` targeted (`₹152,000.00`) — `150` paid (`₹108,500.00`), `61` overdue (`₹43,500.00`).
- Reconciled `student_ledgers` running balances (`recalculateStudentLedgerBalances`): `830` debits (`₹597,000.00`) minus `703` credits (`₹511,000.00`) = `₹86,000.00` unpaid invoice balance.

---

## 7. Automatic Unpaid Invoice Cancellation & Billing Exclusion for Discontinued Students
- **Automatic Cancellation (`FeePaymentService::cancelUnpaidInvoicesForEnrollment` & `Enrollment::booted`):** Whenever an enrollment's status transitions to `discontinued` or `cancelled`, any `pending`, `overdue`, or `partial` invoices linked to that enrollment are automatically cancelled/waived via `FeePaymentService::cancelInvoice()`, a credit adjustment is posted to `student_ledgers`, affected `fee_schedules` totals are refreshed, and full audit logs are recorded.
- **Future Fee Billing Exclusion (`Enrollment::scopeActiveForBilling`):** Updated `FeeScheduleService::initiateBatchCourseFeeSchedule()`, `FeeReminderService::sendScheduleBulkReminders()`, and `Batch2027TuitionFeesSeeder` to exclude `discontinued` / `cancelled` enrollments (`status = 'active'` and `discontinued_at IS NULL`) from future fee schedules, invoices, and payment reminders.
- **Automated Feature Tests:** Added `tests/Feature/DiscontinuedStudentFeeCancellationTest.php` covering automatic unpaid invoice cancellation, ledger adjustment, schedule aggregate updates, and exclusion from future fee schedules.

---

## 8. UI/UX Enhancements: Student Status Filter, Direct Withdrawal, Fee Month Filter & Info Sheet Pagination
- **Student Management (`resources/views/pages/admin/⚡students.blade.php`):**
  - Added the `Active` / `Inactive` / `Discontinued` / `Suspended` / `Banned` status filter dropdown (`$statusFilter`) in the filter toolbar.
  - Added a direct **Withdraw / Discontinue Course** row action button and interactive modal (`student-withdraw-enrollment-modal`) with validation, `DB::beginTransaction()`, `AuditLog::record()`, optional account deactivation, and automatic cancellation of unpaid invoices.
- **Fee Management & Invoices (`resources/views/pages/admin/payments/⚡fees.blade.php`):**
  - Added a dynamic **Month** filter (`$monthFilter`) that appears when `Fee Type` is selected as `Monthly Tuition Fee` (`tuition` / `monthly`), filtering invoices by `period_month` (January–December).
- **Student Information Sheets (`resources/views/pages/admin/students/⚡information-sheet.blade.php`):**
  - Replaced the overflowing default pagination links in the candidate sidebar with a compact, mobile-responsive pagination bar featuring a `perPage` selector (`10`, `15`, `25`, `50`, `100`), range counter (`firstItem–lastItem of total`), and Previous/Next controls.
- **Translations:** Added all `18` new UI translation keys to `lang/en.json`, `lang/hi.json`, and `lang/bn.json`.

---

## 9. Student Information Sheet PDF Performance/Deadlock Fix & Literal `&rarr;` Cleanup
- **Student Information Sheet PDF & Bulk Preview (`StudentInformationSheetService`, `StudentInformationSheetController`, `pdf/student-information-sheet.blade.php`, `⚡information-sheet.blade.php`):**
  - Eliminated DomPDF self-HTTP requests (`isRemoteEnabled = false` and removed remote HTTP fallback URLs from PDF `<img>` tags) to prevent single-threaded `php artisan serve` deadlocks and timeouts when student document images are not on local disk.
  - Optimized `StudentInformationSheetService::getMultipleStudentsData()` to eager-load all student relationships in a single `whereIn` query instead of N+1 `User::find()` calls, and raised memory/time limits (`512M` / `300s`) for bulk PDF exports.
  - Added null-safety for `$studentIds` in `StudentInformationSheetController::download()`, `try/catch` toast error handling in `exportPdf()`, and capped the Livewire on-screen DOM preview to the first 15 selected sheets while PDF export still includes all selected students (up to 100).
- **Literal `&rarr;` HTML Entity Fixes:** Moved `&rarr;` outside `{{ __('...') }}` Blade escaping in `pages/student/⚡academic-calendar.blade.php` (`View Details`), `pages/admin/payments/⚡ledger.blade.php` (`View Statement`, `Full Dossier`), and `pages/student/⚡library.blade.php` (`Details & Hold`).

---

## 10. Smart Attendance Import System (Students & Staff) with Pre-Import Analysis & Calendar Sync
- **Database & Model (`attendance_import_logs`, `AttendanceImportLog`):** Added migration `2026_12_05_230000_create_attendance_import_logs_table.php` and `App\Models\AttendanceImportLog` with `SoftDeletes`, batch codes (`ATT-IMP-YYYY-XXXXX`), status/count telemetry, calendar sync counters, and audit fields.
- **Service (`App\Services\Attendance\SmartAttendanceImportService`):**
  - Predefined `.xlsx` template builder (`generateTemplateSpreadsheet` / `downloadTemplate`) pre-populated with active Student (filtered by batch/course/section) or Staff rosters plus an `Instructions & Codes` sheet.
  - Two-phase import: `analyzeFile()` validates rows, resolves users (`student_id`, `employee_id`, `email`, `urn`, `biometric_pin`), calculates working hours & late minutes against `WorkingCalendar`, flags `AttendanceHoliday` / `AcademicCalendarActivity` / `LeaveApplication` / duplicate conflicts without writing to DB; `confirmImport()` commits inside `DB::transaction()` with `AuditLogService` logging.
  - Bidirectional Calendar & Holiday Sync (`syncCalendarsAndHolidays()`) comparing `AttendanceHoliday`, `AcademicCalendarActivity`, and holiday rows from the uploaded sheet.
- **UI & API:**
  - Created `resources/views/pages/admin/attendance/⚡import.blade.php` (`admin.attendance.import`, `can:attendance.import`) with template download, upload & pre-import review dashboard, interactive confirmation & archive modals, and linked it from `pages/admin/attendance/⚡index.blade.php`.
  - Added API endpoints in `AttendanceApiController` & `routes/api.php`: `/api/v1/attendance/import/template`, `/import/analyze`, `/import/confirm`, `/import/{id}/revert`, `/calendar/sync-holidays`, and `/import/history`.
  - Updated `SmartAttendanceImportService` to use `Illuminate\Support\Carbon` (matching `WorkingCalendar::isWorkingDay()`), parse `dd/mm/yyyy` dates, strip leading apostrophes, and resolve users across both `users` (`student_id`, `employee_id`, `email`, `urn`, `biometric_pin`, `phone`) and `enrollments` (`student_id`, `application_no`, `enrollment_no`).
- **Translations & Tests:** Added `31` translation keys to `en.json`, `hi.json`, `bn.json`, and added `tests/Feature/SmartAttendanceImportTest.php` (covering template generation, two-phase analysis/confirmation, calendar holiday sync, `WorkingCalendar` compatibility, enrollment ID matching, and RBAC).

---

## 11. Fee Invoices Overdue Filter Fix & App-Wide Form Field `id`/`name` Accessibility Remediation
- **Fee Management & Invoices (`resources/views/pages/admin/payments/⚡fees.blade.php`):**
  - Fixed the `Overdue Only` (`statusFilter === 'overdue'`) query to include invoices with `status = 'overdue'` in addition to past-due `pending` / `partial` invoices.
  - Added `Cancelled` and `Waived` options to the `statusFilter` dropdown.
- **App-Wide Form Field `id`/`name` Attributes:**
  - Updated all reusable UI form components (`components/ui/input.blade.php`, `select.blade.php`, `textarea.blade.php`, `checkbox.blade.php`, `switch.blade.php`, `password.blade.php`, `file-upload.blade.php`) to automatically resolve deterministic `id` and `name` attributes from `wire:model` when not explicitly provided.
  - Added `name` attributes across `1,693` raw `<input>`, `<select>`, and `<textarea>` elements across `131` Blade views to eliminate browser accessibility warnings (`A form field element should have an id or name attribute`).
  - Added `<label for="...">` and `aria-label` associations across all reusable UI form components (`input`, `select`, `textarea`, `password`, `file-upload`) and `1,465` raw form elements across `133` Blade views to eliminate `No label associated with a form field` browser warnings.
  - Bound `1,071` unassociated `<label>` tags to matching form field `id` / `for` pairs across `104` Blade views and converted `145` non-field display captions (including `rich-text-editor.blade.php`) from `<label>` to `<span>` to eliminate `A <label> isn't associated with a form field` warnings.
  - Verified full Blade compilation via `php artisan view:cache` (`0` errors).

---

## 12. Batch 2027 Discontinued Students Seeder Sync & Future-Month Exclusion
- Updated `Batch2027ImportSeeder.php` (`parseDiscontinuation()`) to read the `Discontinued Status` column (`row[2]`) from `batch_2027_cc_admitted_students.xlsx` (supporting Excel dates, date strings, and status keywords) and seamlessly create, update, discontinue, or reinstate enrollments on re-runs.
- Updated `Batch2027TuitionFeesSeeder.php` so any student marked discontinued is excluded from unpaid/overdue tuition invoices **from their discontinuation month onwards** (`targetYm >= discontinuedYm`), any existing unpaid/overdue invoices for those months are automatically cancelled via `FeePaymentService::cancelInvoice()`, and `fee_schedules` totals exclude cancelled invoices.
- Re-ran both seeders against `laravelx`:
  - Marked `4` students as `discontinued` (`202710007` effective `2026-08-23`, `202710067` effective `2026-08-22`, `202720098` effective `2026-09-10`, `202710020` effective `2026-11-05`).
  - Cancelled `11` unpaid future-month invoices (`₹11,000.00` ledger credit adjustments); updated `fee_schedules` (`FS-2026-09-CC`: `208` targeted / `₹150,000.00`; `FS-2026-10-CC` & `FS-2026-11-CC`: `207` targeted / `₹149,000.00`); final unpaid balance reconciled to `₹75,000.00`.
