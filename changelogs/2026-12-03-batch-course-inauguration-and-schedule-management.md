# Changelog: Batch-Specific Course Inauguration, Class Schedule & Milestone Management (2021–2027)

**Date:** 2026-12-03  
**Modules:** Academic Schema (`batch_courses`), Models (`BatchCourse`, `Batch`, `Course`), Service (`AcademicService`), Seeder (`AcademicSeeder`), Admin UI (`pages::admin.batches`), REST API v1 (`AcademicApiController`), Tests (`BatchCourseScheduleTest`)

---

## Summary
Extended the academic batch-course architecture to dynamically store, manage, audit, and expose per-batch course inauguration/orientation dates, class start and end dates, tentative/expected end-date indicators, delivery modes (`offline`, `online`, `hybrid`), human-readable schedule labels, and structured milestone arrays (e.g. 1st/2nd Mock Interview dates). Seeded all 2021–2027 batches and their programme schedules, and added an interactive admin modal for full CRUD management.

---

## Key Changes

### 1. Database & Models
- **Migration (`database/migrations/2026_12_03_100000_enhance_batch_courses_schedule_fields.php`):**
  - Added `inauguration_date`, `inauguration_type` (`inauguration`, `orientation`, `session`), `mode` (`offline`, `online`, `hybrid`), `is_end_date_expected`, `schedule_label`, `milestones` (JSON), and `created_by` / `updated_by` / `deleted_by` foreign keys to `batch_courses`.
- **Models (`app/Models/BatchCourse.php`, `app/Models/Batch.php`, `app/Models/Course.php`):**
  - Added casts, `created_by` / `updated_by` / `deleted_by` lifecycle hooks, `creator()` / `updater()` relations, `schedulePhase()` helper, and updated `withPivot([...])` on `Batch::courses()` and `Course::batches()`.

### 2. Seeder (`database/seeders/AcademicSeeder.php`)
- Seeded all 7 annual batches (`BATCH-2021` through `BATCH-2027`) idempotently with accurate status (`completed`, `active`, `upcoming`), batch dates, and per-course schedules (`CC`, `PCC`, `MGP`, `ITP`/IGP) including:
  - **2021 Batch:** Online PCC (`10/07/2021`) and Mock Interview (`26/03/2022` – `10/06/2022`).
  - **2022–2025 Batches:** Historical inauguration/orientation, class start/end dates, and 2023 IGP mock interview board milestones.
  - **2026 Batch:** CC (`11.07.2025` / `12.07.2025` – `25.04.2026`), PCC (`12.12.2025` – `17.05.2026`), MGP (`23.06.2026` – `15.08.2026`), and IGP (`20.11.2026`, 1st & 2nd Mock Interviews on `12.12.2026` & `19.12.2026`, expected end February 2027).
  - **2027 Batch:** CC (`03.08.2026` / `04.08.2026`, expected April 2027) and upcoming/expected schedules for PCC (December 2026), MGP (June 2027), and IGP (October 2027).

### 3. Service, Admin UI & API v1
- **`app/Services/Academic/AcademicService.php`:** Updated `createBatch()`, `updateBatch()`, and `attachCourseToBatch()` to preserve existing schedule metadata when syncing courses and to persist/audit-log all new `BatchCourse` fields inside `DB::transaction`.
- **`resources/views/pages/admin/⚡batches.blade.php`:**
  - Fixed `save()` to preserve existing `batch_courses` schedule fields when updating a batch's course list.
  - Added explicit `$this->authorize(...)` checks across all Livewire actions (`create`, `edit`, `save`, `manageSections`, `saveSection`, `editSection`, `deleteSection`, `selectForDelete`, `deleteSelected`, `export`, `manageCourseSchedules`, `editCourseOffering`, `saveCourseOffering`) and wrapped `deleteSelected()` in `DB::transaction`.
  - Added the **Batch Course Schedules Modal** (`manageCourseSchedules`, `editCourseOffering`, `addMilestone`, `removeMilestone`, `saveCourseOffering`) with full validation, `batches.manage` authorization, and interactive milestone management.
  - Upgraded the **Batch Dossier Modal** to display inauguration/orientation dates, class start/end dates, expected indicators, delivery mode badges, milestone chips, and quick-edit triggers.
- **`app/Http/Controllers/Api/AcademicApiController.php`:** Updated `showBatch`, `batchCourses`, `attachBatchCourse`, and `updateBatchCourse` to validate and expose all schedule fields and milestones.
- **`app/Http/Controllers/Api/AcademicApiController.php`:** Updated `batches`, `showBatch`, `batchCourses`, `attachBatchCourse`, `updateBatchCourse`, `publicCatalog`, and `publicCourseDetail` to validate and expose all schedule fields and milestones, and return `404` when an invalid course ID is passed to `updateBatchCourse`.
- **`lang/en.json` & `lang/bn.json`:** Added English and Bengali translations for all new welcome navigation, batch schedule, and milestone UI strings.

---

## Verification
- Applied migration `2026_12_03_100000_enhance_batch_courses_schedule_fields` and seeded `AcademicSeeder`.
- Added and ran `tests/Feature/BatchCourseScheduleTest.php` — **4 passed** (35 assertions).
- Formatted PHP files with `vendor/bin/pint --dirty --format agent`.
- Built frontend assets via `npm.cmd run build`.
