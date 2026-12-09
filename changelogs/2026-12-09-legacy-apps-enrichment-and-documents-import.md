# Changelog: Legacy Applications Data & Document Enrichment (2024 Portal, 2025 Admit Card, MGP/IGP 2025, 2026 OTR)

**Date:** 2026-12-09
**Application:** `sntcssc-mis`

---

## 1. Shared Legacy Document & Storage Helper (`ImportsLegacyDocuments`)
- Created `database/seeders/Concerns/ImportsLegacyDocuments.php` to:
  - Copy local legacy documents into `storage/app/public/student_documents/{user_id}/` and update `student_documents` (`file_path`, `file_name`, `file_hash`, `is_active`, `verified`, `uploaded_at`).
  - Automatically populate `users.avatar` (`storage/app/public/avatars/student_{user_id}.{ext}`) when a candidate `photo` is imported and the user has no avatar yet.
  - Download Google Drive documents (`https://drive.google.com/uc?export=download&id=...`) with MIME-type extension detection and idempotent local-cache skipping.
  - Strictly exclude payment screenshots, deposit slips, and fee receipts (`payment_ss`, `payment_screenshot`, `payment_slip`, `fee_deposit`, `payment_receipt`).

## 2. Legacy Enrichment Seeders (Registered in `DatabaseSeeder.php`)
- **`Legacy2024PortalEnrichmentSeeder` (`legacy_2024_portal`):**
  - Imported all `students WHERE is_updated = 1` (`167` matched, `0` failed) along with `student_profiles`, `student_addresses` (with PIN codes), `student_educations` (10th, 12th, UG, PG), `student_employments`, `upsc_attempts`, and `281` local documents from `2024 Batch Portal\uploads\student\`.
- **`Legacy2024CcApplicantsEnrichmentSeeder` (`batch_2024_cc_applicants.xlsx`):**
  - Copied `Application list 2024 batch composite course.xlsx` to `storage/app/private/imports/batch_2024_cc_applicants.xlsx` and added `LEGACY_2024_CC_APPLICANTS_EXCEL_PATH=` to `.env` / `.env.example`.
  - Matched `444` admitted/existing MIS students (`232/232` `CC 2024` Roll No. matches plus cross-batch email/phone/name+guardian matches, `0` failed), enriched guardian name, DOB, gender (`1`→`Male`, `2`→`Female`), category, address/district/state, and downloaded `444` Google Drive candidate photos into `storage/app/public/student_documents/{user_id}/` and `avatars/`.
- **`Legacy2025AdmitEnrichmentSeeder` (`legacy_2025_admit`):**
  - Matched `446` existing MIS students (`0` failed) against `applications` (`1,708` rows) and enriched profiles, addresses, 10th/12th/Graduation `student_educations`, `optional_subject`, `upsc_attempts`, and downloaded `508` candidate `photo` & `caste_certificate` files from Google Drive into local public storage (excluding `payment_screenshot`).
- **`LegacyMgp2025EnrichmentSeeder` (`legacy_mgp_2025`):**
  - Matched `61` MGP/ITP 2025 registrations (`0` failed), enriched profiles, addresses, Graduation/PG educations, employments, UPSC attempts, and copied `318` documents (`photo`, `id_proof`, `secondary_admit`, `upsc_prelims_admit`, `upsc_mains_admit`, `upsc_daf_mains`, `upsc_daf_1`, `upsc_daf_2`, `other_document`) from `MGP AND IGP 2025\storage\app\public\`.
- **`Legacy2026OtrEnrichmentSeeder` (`legacy_2026_otr`):**
  - Matched `420` OTR applications (`0` failed) prioritizing `enrollments.application_no` for `CC 2026 Batch` (`271+` direct `APP...` matches) plus email/phone/name+father fallback, importing full `student_profiles`, `application_addresses`, `application_academic_qualifications`, `employment_histories`, `current_enrollments`, `upsc_attempts`, and `1,032` non-payment documents (`photo`, `signature`, `caste_certificate`, `pwbd_certificate` — strictly excluding `payment_ss`) from `2026 Batch OTR\storage\app\public\`.
