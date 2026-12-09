# Changelog: 2022 Batch Multi-Course Import Seeder, Enrollment Uniqueness & Pre-Production Audit

**Date:** 2026-12-08
**Application:** `sntcssc-mis`
**Source Data:** `d:\SNTCSSC\STUDENTS DATABASE\1. 2022 Batch.xlsx` -> `storage/app/private/imports/batch_2022_students.xlsx`

---

## 1. Private Storage & Environment Configuration
- Copied `1. 2022 Batch.xlsx` into private storage at `storage/app/private/imports/batch_2022_students.xlsx`.
- Added `BATCH_2022_EXCEL_PATH=` to `.env` and `.env.example` (defaulting to `storage_path('app/private/imports/batch_2022_students.xlsx')`).

## 2. Database Uniqueness Migration
- Created and ran `database/migrations/2026_12_08_215807_add_unique_user_batch_course_to_enrollments_table.php` adding the composite unique index `enrollments_user_batch_course_unique` on `enrollments(user_id, batch_id, course_id)` to guarantee student uniqueness per batch & course at the database level while supporting multiple course-wise and batch-wise enrollments per student.

## 3. 2022 Batch Multi-Course Seeder (`Batch2022ImportSeeder`)
- Created `database/seeders/Batch2022ImportSeeder.php` and registered it in `database/seeders/DatabaseSeeder.php`.
- **Idempotent Student Deduplication:** Matches existing students by normalized `email`, 10-digit `phone`, UPSC roll number (`upsc_attempts`), or normalized `name` (`first_name` + `last_name` / `name`) + `guardian`/`father_name` (stripping honorifics like `Mr.`, `Mrs.`, `Dr.`, `Late`, `Shri`, `Smt.`, etc.) so each student exists **once** in `users` while receiving separate course-wise `enrollments` and course-specific `student_id`s:
  - **CC 2022 Batch (`CC`):** Imported **245** students (`128` Section A, `117` Section B), `student_profiles` (normalized category `UR`/`SC`/`ST`/`OBCA`/`OBCB`, guardian name, highest qualification), `student_addresses`, `student_educations`, `student_other_details` (guardian mobile), and `enrollments` (`20221xxxx` / `20222xxxx` IDs, `EN-2022-CC-xxxx`).
  - **PCC 2022 Batch (`PCC`):** Dynamically supported (0 data rows in the 2022 workbook).
  - **MGP 2022 Batch (`MGP`):** Imported **15** enrollments (`20224xxxx` IDs, `EN-2022-MGP-xxxx`), optional subjects, UPSC roll numbers, and `upsc_attempts` (`prelims_cleared = true`). Linked existing CC student **Paramita Malakar** without duplicating her `users` record.
  - **IGP 2022 Batch (`IGP`):** Imported **15** enrollments (`20225xxxx` IDs, `EN-2022-IGP-xxxx`), UPSC interview dates, and `upsc_attempts` (`mains_cleared = true`).
  - **Success UPSC CSE 2022:** Synced all **7** UPSC CSE 2022 qualifiers (`AIR 158, 234, 294, 371, 768, 802, 815`) into `alumni`, `alumni_examinations`, `alumni_course_batches`, detailed `student_addresses` (with Post Office & Pincode), and `upsc_attempts` (`interview_cleared = true`).
- **2022-Prefixed Identifiers:** Generated 14-digit URNs prefixed with `2022` (`20220101xxxxxx`) and 9-digit course/section Student IDs prefixed with `2022` via `StudentIdGeneratorService::generateForEnrollment()`.
- **Audit & Transactions:** Wrapped per-student and per-row operations in `DB::transaction()` with `try/catch` error logging and summary logging via `AuditLogService::log()`.

## 4. Pre-Production Audit, Translations & Automated Verification
- **RBAC, Icons & UI Audit:** Verified `0` missing route permissions (`78` route permissions across `259` DB permissions), `0` missing `<x-icon>` definitions (`261` unique icons), and `0` browser `alert()`/`confirm()`/`prompt()` calls.
- **Translations (`lang/en.json`, `lang/hi.json`, `lang/bn.json`):** Added **51** missing static translation keys across English (`12,218` total), Hindi (`12,250` total), and Bengali (`12,250` total).
- **Code Style & Build:** Formatted PHP files with `vendor/bin/pint --dirty --format agent` and verified production Vite bundle (`npm.cmd run build`, built in `2.32s`).
- **Tests:** Added `tests/Feature/Batch2022ImportSeederTest.php` and ran `Batch2022ImportSeederTest`, `PreProductionAuditTest`, and `DatabaseSeederTest` — **7 passed, 0 failed (117 assertions)**.
