# Changelog: 2027 Batch Composite Course (Section A & B) Attendance Seeder

**Date:** 2026-12-09
**Application:** `sntcssc-mis`
**Source Files:**
- `storage/app/private/imports/batch_2027_cc_section_a_attendance.xlsx` *(copied from `old apps/Section_A_2027_Batch_Composite Course.xlsx`)*
- `storage/app/private/imports/batch_2027_cc_section_b_attendance.xlsx` *(copied from `old apps/Section_B_2027_Batch_Composite Course.xlsx`)*

---

## 1. Seeder Implementation (`Batch2027AttendanceSeeder`)
- Created `database/seeders/Batch2027AttendanceSeeder.php` and registered it in `database/seeders/DatabaseSeeder.php` (guarded by `app()->runningUnitTests()` so automated SQLite tests remain isolated).
- Copied both Section A and Section B attendance workbooks into `storage/app/private/imports/` and defaulted `BATCH_2027_ATTENDANCE_A_PATH` / `BATCH_2027_ATTENDANCE_B_PATH` to `storage_path('app/private/imports/...')`.
- Implemented idempotent matrix parsing across `151` date columns (`2026-08-03` to `2026-12-31`), chunked bulk inserts (`1,000` rows/chunk), status change updates, and sequential `ATT-2026-XXXXXX` attendance numbering.
- Mapped all Excel cell statuses:
  - `Present` -> `present` (`10:00:00`–`16:00:00`, `6.00` working hours)
  - `Absent` -> `absent`
  - `Govt. Holiday` -> `holiday` (and synced to `attendance_holidays` & `academic_calendar_activities`)
  - `Weekly Holiday` -> `weekly_off`
  - `Weekly Test` -> `weekly_test` (and synced to `attendance_holidays` as `weekly_test`)
- Recorded import batch logs (`ATT-IMP-2026-00001`, `ATT-IMP-2026-00002`) in `attendance_import_logs` and wrote an audit entry via `AuditLogService`.

## 2. Verified Database Totals (`laravelx`)
- **Section A:** `12,654` records (`4,217` present, `4,091` absent, `2,332` holiday, weekly_off & weekly_test)
- **Section B:** `12,531` records (`3,562` present, `4,664` absent, `2,310` holiday, weekly_off & weekly_test)
- **Total Attendance Records:** `25,185` (`8,755` absent, `7,779` present, `4,642` holiday, `2,954` weekly_off, `1,055` weekly_test)
- **Holidays Synced:** `24` `govt_holiday` and `6` `weekly_test` entries in `attendance_holidays`.
- **Tests & Style:** `php vendor/bin/pint` passed; `SmartAttendanceImportTest`, `LeaveAndAttendanceManagementTest`, `LeaveAndAttendanceApiTest`, and `PreProductionAuditTest` passed **34 / 34 tests (335 assertions)**.

### Admin Attendance Overview Date Fallback
- **File:** `resources/views/pages/admin/attendance/⚡index.blade.php`
- **Fix:** Updated `mount()` so that when `selectedDate` is not explicitly set and today (`2026-12-09`) has no attendance records, it automatically falls back to the latest non-future recorded attendance date (`Attendance::whereDate('date', '<=', $today)->max('date')`) instead of showing an empty table.
- **Verification:** `LeaveAndAttendanceManagementTest` passed **14 / 14 tests (74 assertions)**.

### Default Latest Batch Selection Across Attendance Modules
- **Model Helper:** Added `scopeLatestFirst()` (`academic_year DESC, start_date DESC, id DESC`) and `Batch::latestBatch(?int $courseId = null)` in `app/Models/Batch.php`.
- **Pages Updated:**
  - `resources/views/pages/admin/attendance/⚡index.blade.php` (Attendance Command Center): Defaults `$batchFilter` to the latest batch on mount, updates `$batchFilter` to the course's latest batch when `$courseFilter` changes, ignores batch filter when viewing `staff` mode, and orders batch dropdown latest-first.
  - `resources/views/pages/admin/attendance/⚡reports.blade.php` (Attendance Matrix & Reports): Defaults `$selectedBatchId` to the latest batch on mount and on course change, and orders batch dropdown latest-first.
  - `resources/views/pages/admin/attendance/⚡mark.blade.php` (Daily Attendance Register): Defaults `$selectedBatchId` to the latest batch on mount and on course change, and orders batch dropdown latest-first.
  - `resources/views/pages/admin/attendance/⚡import.blade.php` (Smart Attendance Import): Defaults `$batchId` to the latest batch in `student` mode and orders batch dropdown latest-first.
  - `resources/views/pages/admin/attendance/⚡calendar.blade.php`: Orders batch dropdown latest-first.

### Batch-Scoped Student Attendance Card Stats
- **File:** `resources/views/pages/admin/attendance/⚡index.blade.php`
- **Fix:** Scoped `total_students`, `students_present`, `absent_count`, and `leave_count` in `stats()` by `$this->batchFilter` and `$this->courseFilter` so the **Student Attendance** card reflects the selected batch's total active students (e.g., `207` for `2027 Batch`) instead of all batches combined.
