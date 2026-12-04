# Changelog — Saffron Light Theme, UI Uniformity, Real-Time Dashboard, Performance & Pre-Production Audit

**Date:** 2026-12-03  
**Scope:** Theme & Appearance Engine, UI/UX Uniformity, Real-Time Dashboard & Performance, RBAC Permissions, Icons, Translations, and Pre-Production Verification.

---

## 1. Default Light Theme & Pure Saffron Color System
- **New `pure_saffron` Default Preset (`app/Support/ThemePresets.php`):**
  - Added `pure_saffron` (*Pure Saffron Light*) as the default system preset (`ThemePresets::DEFAULT = 'pure_saffron'`), alongside `saffron` (*Saffron Classic*).
  - Configured the Light-First Pure Saffron spectrum: `#C2410C` primary, `#EA580C` secondary, `#FDBA74` accent, `#FFFFFF` / `#FFFBF5` / `#FFF7ED` surfaces, `#FED7AA` borders, and `#2D160B` text, with warm saffron dark-mode tokens (`#FB923C` primary).
  - Updated `ThemePresets::generateCss()` to output surface variables (`--background`, `--foreground`, `--card`, `--secondary`, `--muted`, `--accent`, `--border`, `--input`) and all 5 dark-mode chart tokens (`--chart-1` through `--chart-5`) from the active preset.
- **Design Tokens (`resources/css/app.css`):**
  - Updated `:root` and `.dark` CSS custom properties (`--background`, `--foreground`, `--card`, `--primary`, `--secondary`, `--accent`, `--border`, `--ring`, `--sidebar-*`, `--chart-1`..`--chart-5`) to use the Pure Saffron Light palette by default.
- **Light Mode Default Everywhere:**
  - Updated `database/seeders/SettingsSeeder.php` (`appearance.theme_preset = 'pure_saffron'`, `appearance.primary_color = '#c2410c'`, `appearance.primary_dark_color = '#fb923c'`, `appearance.dark_mode = 'light'`).
  - Updated `resources/js/theme.js`, `resources/js/app.js`, `resources/views/partials/head.blade.php`, `resources/views/layouts/app.blade.php`, `resources/views/layouts/auth/simple.blade.php`, and `resources/views/layouts/public.blade.php` to default to `'light'` when no user override is stored, while preserving full user toggling between Light, Dark, and System modes.
- **Live Admin Appearance Sync (`resources/views/pages/admin/settings/⚡appearance.blade.php` & `resources/views/partials/theme-styles.blade.php`):**
  - Updated form defaults to `saffron`, `#ea580c`, `#fb923c`, `light`, and `Geist`.
  - Dispatched `theme-css-updated` on save so `#app-dynamic-theme` and `window.APP_DEFAULT_THEME` update immediately in the browser without requiring a hard reload.

---

## 2. UI/UX Uniformity & Interactive Dialogs
- **Auth Pages Unified (`resources/views/pages/auth/*.blade.php`):**
  - Replaced hardcoded `emerald-500` / `emerald-600` link, icon, and accent classes across `login.blade.php`, `register.blade.php`, `forgot-password.blade.php`, `reset-password.blade.php`, `two-factor-challenge.blade.php`, `verify-email.blade.php`, and `verify-otp.blade.php` with `text-primary` and `bg-primary/15`.
- **Shared UI Components (`resources/views/components/`):**
  - Updated `components/ui/stat-card.blade.php` to fall back to `primary` instead of `emerald`, added `saffron` / `orange` color keys, and improved light/dark text contrast.
  - Updated `components/ui/badge.blade.php` to improve light-mode contrast (`text-*-700 dark:text-*-400`) and added `saffron` / `orange` variants.
  - Updated `components/site-mode-banner.blade.php` `info` banner variant to use `bg-primary text-primary-foreground` instead of `bg-indigo-600`.
- **Browser `alert()` Removal:**
  - Replaced `alert('Link copied to clipboard!')` in `resources/views/pages/admin/study-materials/⚡index.blade.php` with an interactive toast dispatch (`$dispatch('toast', ...)`).
  - Replaced `alert(...)` in `resources/views/payments/ccavenue-redirect.blade.php` with an accessible inline offline error banner (`#ccavenue-offline-banner`).

---

## 3. Real-Time Dynamic Dashboard & Performance Optimization
- **New `App\Services\DashboardStatsService` (`app/Services/DashboardStatsService.php`):**
  - Extracted database aggregation queries out of `dashboard.blade.php` and `layouts/app/sidebar.blade.php` into cached service methods:
    - `DashboardStatsService::sidebarBadges(?User $user)` (30s per-user cache, eliminating 10+ uncached `COUNT(*)` queries on every page load).
    - `DashboardStatsService::adminOverview()` (60s cache) computing 100% real-time metrics from `PaymentTransaction`, `Enrollment`, `StudentFeeInvoice`, `Course`, `Batch`, `Section`, `ProfileUpdateRequest`, `AuditLog`, and `User`.
- **Removed All Hardcoded Dashboard Fallback Data (`resources/views/dashboard.blade.php`):**
  - Removed hardcoded arrays for `$topCourses`, `$lowFillBatches`, `$courseMix`, `$performanceData` (`Aug 07`..`Aug 20`), `$activities`, `$recentLogins`, and `$heatmapData`.
  - Replaced `$performanceData` with a real 14-day vs prior 14-day `Enrollment` comparison query, `$heatmapData` with a real 7-day x 24-hour `AuditLog` density matrix, and `$courseMix` colors with theme CSS variables (`var(--chart-1)`..`var(--chart-5)`).
  - Added clean empty-state messages (`@forelse ... @empty`) and fixed `:prefix="''"` on `<x-chart.bar>`.

---

## 4. Permissions, Icons & Translations
- **RBAC Permissions (`app/Services/RbacService.php`):**
  - Added missing `classes.manage` permission under `'Class Routine & Faculty'` so all permission checks across the codebase are backed by `RbacService::defaultPermissions()`.
- **Lucide Icons (`app/Support/LucideIcons.php`):**
  - Added missing `wifi-off` SVG path definition (used in student library deposit and payment status views).
- **Translations (`lang/en.json`, `lang/hi.json`, `lang/bn.json`):**
  - Added all missing translation keys (205+ keys in `en.json` and `bn.json`, 221+ keys in `hi.json`) covering Payment Gateway, CCAvenue, Site Modes, Student Information Sheets, User Activity Logs, and Dashboard empty states.

---

## 5. Verification & Build
- `npm.cmd run build` — Vite production bundle compiled cleanly in `2.33s` (`public/build/assets/app-B1O1WO_-.css`, `app-BCA-f8Rq.js`).
- `vendor/bin/pint --dirty --format agent` — Passed.
- `php artisan test --compact tests/Feature/ThemeSettingsTest.php tests/Feature/DashboardTest.php tests/Feature/Auth/AuthenticationTest.php` — Passed (`21` tests, `95` assertions).
