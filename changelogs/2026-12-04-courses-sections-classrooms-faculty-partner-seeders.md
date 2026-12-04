# Changelog: Official Courses, Composite Sections, Classrooms, Optional Paper Faculty & Partner Institutes Seeders

**Date:** 2026-12-04  
**Modules:** Seeders (`AcademicSeeder`, `ClassroomSeeder`, `FacultySeeder`, `PartnerInstituteSeeder`, `DatabaseSeeder`), Tests (`BatchCourseScheduleTest`)

---

## Summary
Replaced legacy sample courses in `AcademicSeeder` with the 5 official programmes (`CC`, `MGP`, `IGP`, `PCC`, `SFG`) and their exact category fee structures, restricted section seeding (`Section A` & `Section B`) exclusively to `Composite Course (CC)`, and added dedicated idempotent seeders for the 5 NSATI campus classrooms, 32 optional paper faculty members, and 4 partner institutes with their batch associations.

---

## Key Changes

### 1. Courses & Sections (`database/seeders/AcademicSeeder.php`)
- **Official Courses:** Removed legacy `ITP`, `WTS`, and `FOS` seed entries and configured:
  - `Composite Course (CC)`: Monthly tuition fee `₹1000` (Unreserved) / `₹500` (SC, ST, OBC, EWS), `has_sections: true`.
  - `Prelims Crash Course (PCC)`: One-time fee `₹1500` (Unreserved) / `₹750` (Reserved).
  - `Mains Guidance Programme (MGP)`, `Interview Guidance Programme (IGP)`, and `Special Focus Group (SFG)`: Free of cost (`fee_type: free`, `₹0.00`).
- **Sections:** Seeded `Section A` (`Common Study Room (Ganga Hostel)`) and `Section B` (`Seminar Hall 3 (Annexe Building)`) exclusively for `Composite Course (CC)`.

### 2. Classrooms Seeder (`database/seeders/ClassroomSeeder.php`)
- Seeded the 5 official campus classrooms (`CR-001` through `CR-005`):
  1. `Common Study Room, Ground Floor, Ganga Hostel, NSATI Campus` (linked to Section A & CC)
  2. `Seminar Hall 3, Second Floor, Annexe Building, NSATI Campus` (linked to Section B & CC)
  3. `Audio-Visual (AV) Room, First Floor, Annexe Building, NSATI Campus`
  4. `Uttaran, First Floor, Annexe Building, NSATI Campus`
  5. `Rishi Arabindo Kakshya, Ground Floor, Annexe Building, NSATI Campus`

### 3. Faculty Seeder (`database/seeders/FacultySeeder.php`)
- Seeded all 32 visiting/optional-paper faculty members across 14 optional paper subjects (`Anthropology`, `Bengali Literature`, `Botany`, `Economics`, `English Literature`, `Geography`, `History`, `Internal Security & Disaster Management`, `Law`, `Political Science and International Relations`, `Psychology`, `Public Administration`, `Sociology`, `Zoology`) with exact names and qualifications.

### 4. Partner Institutes Seeder (`database/seeders/PartnerInstituteSeeder.php`)
- Seeded and mapped all 4 partner institutes to their respective batches:
  1. `Shankar IAS Academy (SIA)` → `BATCH-2021` to `BATCH-2024`
  2. `Khan Study Group (KSG)` → `BATCH-2021` to `BATCH-2024`
  3. `Dhyeya IAS` → `BATCH-2025` to `BATCH-2026`
  4. `Shubhra Ranjan IAS Study Pvt. Ltd` → `BATCH-2025`, `BATCH-2027`

---

## Verification
- Executed `AcademicSeeder`, `ClassroomSeeder`, `FacultySeeder`, and `PartnerInstituteSeeder` against MySQL.
- Updated and ran `tests/Feature/BatchCourseScheduleTest.php` + `vendor/bin/pint --dirty --format agent`.
