# Changelog: Site Modes (Demo, Beta, Testing), Auth Toggles, Dynamic SEO Meta Image, Developer Metadata & EN/BN Translations

**Date:** 2026-12-03  
**Modules:** Site Modes & Access Control (`CheckSiteMode`, `SiteModeService`, `SiteModeManager`), Auth Controls (`FortifyServiceProvider`, `CreateNewUser`, `PasskeyVerify`), SEO & Developer Metadata (`partials/head`, `⚡seo`), System Settings (`⚡system`), Localization (`en`/`bn`), REST API v1 (`SiteModeApiController`)

---

## Summary
Implemented enterprise-grade **Site Modes (Production, Demo, Beta, Testing)** with non-production `APP_ENV` guardrails, admin-controlled **Registration** and **Passkey Sign-In** toggles, enhanced **Dynamic SEO Meta Images** (WhatsApp, Facebook, LinkedIn, X/Twitter) with absolute URL resolution and fallback chain, **Developer Name & GitHub Profile** metadata across all pages, and complete **English & Bengali** translations for authentication and site-mode views.

---

## Key Changes

### 1. Site Modes & Environment Access Control (Demo, Beta, Testing)
- **Enums:**
  - `app/Enums/SiteMode.php` (`production`, `demo`, `beta`, `testing`)
  - `app/Enums/SiteModeAccessLevel.php` (`public_with_warning`, `read_only_demo`, `authenticated_only`, `role_restricted`, `invite_or_token`, `ip_whitelist_only`)
- **Migrations & Seeders:**
  - `database/migrations/2026_12_03_000001_create_site_mode_tables.php`: Normalized `site_mode_policies`, `site_mode_access_rules`, and `site_mode_logs` tables with `uuid`, `softDeletes`, schedule windows, hashed bypass tokens, and telemetry.
  - `database/migrations/2026_12_03_000002_add_site_mode_permissions.php`: Added 11 granular `site-modes.*` permissions to `permissions` table and assigned to `Super Administrator` and `Administrator` roles.
  - `database/seeders/SiteModeSeeder.php`, `database/seeders/SettingsSeeder.php`, `database/seeders/DatabaseSeeder.php`, and `app/Services/RbacService.php` updated.
- **Models, Service & Middleware:**
  - `app/Models/SiteModePolicy.php`, `app/Models/SiteModeAccessRule.php` (both using `Auditable` & `SoftDeletes`), `app/Models/SiteModeLog.php`.
  - `app/Services/SiteModeService.php`: Evaluates active mode, scheduled policies, non-production `APP_ENV` guardrails, RBAC/admin bypass, IP/CIDR matching, invite-code/bypass-token verification inside `DB::transaction` with `lockForUpdate()`, Demo read-only write protection, and graceful missing-table fallback.
  - `app/Http/Middleware/CheckSiteMode.php`: Registered in `bootstrap/app.php` (`web` & `api` middleware groups); shares `$siteModeContext`, enforces `403` (`errors.restricted-mode` / JSON `SITE_MODE_RESTRICTED`) and Demo write-blocking (`DEMO_WRITE_BLOCKED`), and attaches `X-Site-Mode` and `X-App-Environment` headers.
- **Unlock Flow, UI & API v1:**
  - `app/Http/Controllers/SiteModeAccessController.php` (`POST /site-mode/unlock`, `POST /site-mode/lock`).
  - `app/Http/Controllers/Api/V1/SiteModeApiController.php` (`GET /api/v1/site-mode/status`, `POST /api/v1/site-mode/verify-token`, `GET/POST /api/v1/site-mode/policies`, `PUT/DELETE /api/v1/site-mode/policies/{id}`, `POST /api/v1/site-mode/policies/{id}/restore`, `POST /api/v1/site-mode/policies/{id}/bypass-token`, `GET/POST /api/v1/site-mode/rules`, `DELETE /api/v1/site-mode/rules/{id}`, `GET /api/v1/site-mode/logs`, `PUT /api/v1/site-mode/guardrails`, `POST /api/v1/site-mode/switch`, `GET /api/v1/site-mode/stats`).
  - `app/Http/Controllers/Api/V1/AppMetaApiController.php` (`GET /api/v1/app/meta`, `GET/PUT /api/v1/settings/auth-toggles`, `GET/PUT /api/v1/settings/seo-developer`).
  - `resources/views/components/site-mode-banner.blade.php` included in `layouts/app.blade.php`, `layouts/auth/simple.blade.php`, `layouts/public.blade.php`, and `welcome.blade.php`, plus live mode pill in `layouts/app/topbar.blade.php`.
  - `resources/views/errors/restricted-mode.blade.php` responsive light/dark access gate.
  - `resources/views/pages/admin/settings/⚡site-modes.blade.php` (`admin.settings.site-modes`) added to `x-settings-nav` with KPI cards, Quick Mode Switcher, Non-Production Guardrails, Policy CRUD (with Livewire `@entangle` soft-delete/restore/token modals), Access Rules CRUD, and Logs.

### 2. Registration & Passkey Sign-In Toggles
- Added `auth.registration_enabled` and `auth.passkey_login_enabled` settings in `SettingsSeeder.php` and `resources/views/pages/admin/settings/⚡system.blade.php` (with `Gate::authorize('settings.general')` & `DB::transaction`).
- Enforced `auth.registration_enabled` in `app/Providers/FortifyServiceProvider.php` (`registerView`), `app/Actions/Fortify/CreateNewUser.php` (`create()`), and `resources/views/pages/auth/login.blade.php`.
- Enforced `auth.passkey_login_enabled` in `resources/views/components/passkey-verify.blade.php`.

### 3. Dynamic SEO Meta Image, Developer Metadata & EN/BN Translations
- **`resources/views/partials/head.blade.php`:**
  - Added absolute URL resolution and fallback chain for `og:image` (`seo.og_image` → `general.site_logo` → `appearance.logo` → `public` fallback assets), plus `og:image:secure_url`, `og:image:width`, `og:image:height`, `og:image:alt`, `og:site_name`, `og:locale` (`en_IN`/`bn_IN`), `twitter:image:alt`, and `itemprop="image"`.
  - Wired `system.developed_by` and `system.developer_github` into `<meta name="author">`, `<meta name="developer">`, `<meta name="developer:github">`, and `<link rel="author">` across all layouts.
- **`resources/views/pages/admin/settings/⚡seo.blade.php`:**
  - Added interactive `@entangle` modal-confirmed `removeOgImage` action and live OG image management.
- **`lang/en.json` & `lang/bn.json`:**
  - Added missing English and Bengali translations for Site Mode, auth toggles, and restricted access views.

### 4. Verification
- Added `tests/Feature/SiteModeAndEnterpriseMetaTest.php` (8 tests, 42 assertions — all passing, including authenticated admin render of `admin.settings.site-modes`).
- Verified `tests/Feature/StudentIdConfigSettingsTest.php` & `tests/Feature/Auth` compatibility.
- Applied database migrations (`2026_12_03_000001`, `2026_12_03_000002`) and seeded `SiteModeSeeder` on MySQL.
- Formatted modified files with Laravel Pint (`vendor/bin/pint --dirty`).
