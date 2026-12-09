# Changelog: 2025 Batch Multi-Course Import Seeder

**Date:** 2026-12-08
**Application:** `sntcssc-mis`
**Source Data:** `d:\SNTCSSC\STUDENTS DATABASE\4. 2025 Batch.xlsx` -> `storage/app/private/imports/batch_2025_students.xlsx`

---

## 1. Private Storage & Environment Configuration
- Copied `4. 2025 Batch.xlsx` into private storage at `storage/app/private/imports/batch_2025_students.xlsx`.
- Added `BATCH_2025_EXCEL_PATH=` to `.env` and `.env.example`.

## 2. Shared Trait Enhancements (`ImportsBatchStudents`)
- Added `parseEmails()` to handle comma/space-separated alternate email addresses during student deduplication.
- Added optional `$preferredStudentId` support to `upsertEnrollment()` so explicit numeric Student IDs from Excel (e.g. `20251001`–`20252111`) are preserved when available, while missing or non-numeric IDs (`PCC2025xxx`, `OST2025xxx`) fall back to `StudentIdGeneratorService::generateForEnrollment()`.

## 3. 2025 Batch Multi-Course Seeder (`Batch2025ImportSeeder`)
- Created `database/seeders/Batch2025ImportSeeder.php` and registered it in `database/seeders/DatabaseSeeder.php`.
- Imported **613** course-wise enrollments across `BATCH-2025`:
  - **CC 2025 Batch (`CC`):** `226` enrollments (`115` Section A, `111` Section B), preserving explicit Student IDs (`20251001`–`20252111`), PwBD flags, addresses, 10th/12th/Graduation `student_educations`, optional subjects, prior `upsc_attempts`, and Google Drive document URLs (`student_documents`).
  - **PCC 2025 Batch (`PCC`):** `273` enrollments (`20253xxxx` IDs, `PCC2025xxx` in `application_no`), parent details, DOB, gender, occupation, addresses, 10th/12th/Graduation/PG `student_educations` with CGPA, prior `upsc_attempts`, and Google Drive document URLs.
  - **MGP 2025 Batch (`MGP`):** `86` enrollments (`20254xxxx` IDs), SFG/source section notes, optional subjects, UPSC roll numbers, and `upsc_attempts`.
  - **IGP 2025 Batch (`IGP`):** `28` enrollments (`20255xxxx` IDs), interview dates, multi-email matching (`rajdeepghosh10rg@gmail.com, rajghosh2609@gmail.com`), and `upsc_attempts` (`mains_cleared = true`).
- Wrapped per-row imports in `DB::transaction()` with `try/catch` error logging and summary audit logging via `AuditLogService::log()`.

## 4. Automated Verification
- Added `tests/Feature/Batch2025ImportSeederTest.php` covering multi-course enrollments, cross-course deduplication, and idempotency.
- Formatted modified PHP files with `vendor/bin/pint --dirty --format agent`.
