# Changelog: 2023 Batch Multi-Course Import Seeder & Shared Batch Import Trait

**Date:** 2026-12-08
**Application:** `sntcssc-mis`
**Source Data:** `d:\SNTCSSC\STUDENTS DATABASE\2. 2023 Batch.xlsx` -> `storage/app/private/imports/batch_2023_students.xlsx`

---

## 1. Private Storage & Environment Configuration
- Copied `2. 2023 Batch.xlsx` into private storage at `storage/app/private/imports/batch_2023_students.xlsx`.
- Added `BATCH_2023_EXCEL_PATH=` to `.env` and `.env.example`.

## 2. Shared Batch Import Trait (`ImportsBatchStudents`)
- Created `database/seeders/Concerns/ImportsBatchStudents.php` centralizing:
  - Multi-factor student deduplication (`email`, 10-digit `phone`, `upsc_attempts.roll_number`, and normalized `name` + `guardian`/`father_name` with honorific stripping).
  - Batch-year-prefixed 14-digit URN generation (`YYYY0101xxxxxx`) and 9-digit cohort Student ID generation via `StudentIdGeneratorService::generateForEnrollment()`.
  - Idempotent `upsertEnrollment()` preserving `(user_id, batch_id, course_id)` uniqueness.
  - `syncAlumniSelection()` supporting multi-year `AlumniExamination` and `AlumniCourseBatch` records per alumnus.
  - Excel serial date parsing, phone/WhatsApp extraction, category normalization, and percentage normalization (`0.836` -> `83.60`).

## 3. 2023 Batch Multi-Course Seeder (`Batch2023ImportSeeder`)
- Created `database/seeders/Batch2023ImportSeeder.php` and registered it in `database/seeders/DatabaseSeeder.php`.
- Imported **659** course-wise enrollments across `BATCH-2023` with **0** failures:
  - **CC 2023 Batch (`CC`):** `253` enrollments (`127` Section A, `126` Section B), `20231xxxx` / `20232xxxx` IDs, `application_no`, and admission remarks.
  - **PCC 2023 Batch (`PCC`):** `323` unique enrollments (`20233xxxx` IDs; automatically deduplicated duplicate row for `aroshibhattacharya00@gmail.com`), full parent details, DOB, gender, occupation, addresses, 10th/12th/Graduation/PG education records (`student_educations`), prior UPSC attempts (`upsc_attempts`), and Google Drive document URLs (`student_documents`).
  - **MGP 2023 Batch (`MGP`):** `67` enrollments (`20234xxxx` IDs), optional subjects, UPSC roll numbers, and `upsc_attempts` (`mains_cleared = true` for cleared candidates).
  - **IGP 2023 Batch (`IGP`):** `16` enrollments (`20235xxxx` IDs), cadre preferences, and **7** `Final Selected` UPSC CSE 2023 qualifiers (`AIR 297, 346, 391, 426, 566, 812, 822`) synced into `alumni`, `alumni_examinations`, and `alumni_course_batches` (including multi-year continuity for `Paramita Malakar` and `Md. Burhan Zaman`).
- Wrapped per-row imports in `DB::transaction()` with `try/catch` error logging and summary audit logging via `AuditLogService::log()`.

## 4. Automated Verification
- Added `tests/Feature/Batch2023ImportSeederTest.php` covering multi-course enrollments, intra-sheet & cross-batch deduplication, multi-year alumni examinations, education/document imports, and idempotency.
- Formatted modified PHP files with `vendor/bin/pint --dirty --format agent` and verified production Vite build (`npm.cmd run build`).
