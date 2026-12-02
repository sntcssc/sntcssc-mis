# SNTCSSC MIS Integration & Cross-System Telemetry Changelog

**Date:** 2026-11-19  
**Version:** Enterprise Release 3.1.0  
**Target Application:** SNTCSSC Management Information System (`sntcssc-mis`) & Website Ecosystem  
**Stack:** Laravel 13, Livewire 4, REST API V1, Spatie Permission, Tailwind CSS

---

## Executive Summary
This changelog documents the interoperability, security alignment, and cross-system telemetry enhancements coordinated between the **SNTCSSC Public Website Portal (`sntcssc-website`)** and the **SNTCSSC Central Management Information System (`sntcssc-mis`)**. With the release of Enterprise Release 2.5.0 for the website application, both platforms are synchronized in terms of API schemas, audit compliance standards, role-based security boundaries, UI/UX design tokens, and telemetry ingestion.

---

## 1. Cross-System API Integration
- **Website V1 REST API Surface:**
  - Standardized unified API endpoints on the website portal under `/api/v1/*` accessible to MIS for automated content dissemination and synchronization:
    - `/api/v1/news`: Facilitates cross-posting of circulars and administrative notifications.
    - `/api/v1/events`: Synchronizes academic seminars, workshops, and coaching events between MIS calendar and public portal.
    - `/api/v1/courses`: Exposes active syllabus and course offerings for student admission pipeline.
    - `/api/v1/contact`: Ingests public candidate inquiries into the MIS helpdesk routing system.
    - `/api/v1/highlights`: Centralizes center milestones and UPSC success metrics.
    - `/api/v1/settings/public`: Synchronizes brand guidelines, helpline numbers, and official communication channels.
- **Security & Rate Limiting:**
  - Rate limiting enforced on all cross-system ingress points (`throttle:60,1` on reads, `throttle:15,1` on submissions) with structured JSON responses.

---

## 2. Audit Trail & Compliance Synchronization
- **Standardized Audit Schema:**
  - Aligned audit trail parameters with MIS standards:
    - Actor ID, User Agent, IP Address, Model Type, Primary Key.
    - Full payload diffing (`oldValues` and `newValues`) stored as JSON.
    - Sensitive parameter sanitization: Automatically redacts credentials, passwords, recovery tokens, and encryption keys from JSON diffs.
    - Automated lifecycle hooks on create, update, soft delete, and restore.
  - CSV export format normalized to enable centralized ingestion into MIS data warehouse or audit reporting pipelines.

---

## 3. RBAC & Administrative Governance Alignment
- **Role Hierarchy Synchronization:**
  - Aligned role definitions between systems:
    - `super_admin`: Superuser access with global bypass.
    - `admin`: Departmental administrative authority.
    - `editor`: Content publisher and media management.
    - `support_agent`: Dedicated helpdesk, live chat, and inquiry handling.
    - `user`: Authenticated candidate/student portal user.
- **Non-Destructive Deletions:**
  - Enforced soft-delete conventions across content models to prevent orphaned records in cross-system references.

---

## 4. UI/UX Consistency, Pre-defined Theme Palettes & Refresh Persistence
- **Shared Design Tokens & Dynamic Settings:**
  - Dynamic branding wired directly to database settings, eliminating hardcoded strings across all public and management views.
  - Full mobile responsiveness with adaptive layouts across navigation, metrics cards, and table grids.
  - High-contrast typography pairing (`Cormorant Garamond` serif headings with `DM Sans` geometric body text and `JetBrains Mono` code/numeric representations).
  - Modern interactive modal dialogs replacing standard browser alert/confirm dialogues across both applications.
- **Enterprise Theme Color Palettes (Presets):**
  - Standardized enterprise color presets (`Royal Navy & Imperial Gold`, `Emerald Executive & Slate`, `Oxford Sapphire & Sky`, `Imperial Crimson & Champagne`, `Slate Minimalist & Indigo`, `Royal Amethyst & Teal`) providing one-click theme application across portal and administrative interfaces.
- **Anti-FOUC & Refresh Consistency:**
  - Integrated early-execution `<head>` scripts reading `localStorage` (`theme` and `admin-theme`) and `window.matchMedia('(prefers-color-scheme: dark)')` to prevent theme flashing on reload or route navigation, guaranteeing identical dark/light rendering and typography scaling across refresh cycles.
- **Enterprise Split Authentication Architecture:**
  - Modernized authentication viewports (Login, Register, Password Recovery, 2FA, OTP verification) with high-contrast institutional split layouts, responsive mobile headers, on-screen language/theme toggles, and compliance with modern form accessibility standards.

---

## 5. Subsystem Key Harmonization & Multilingual Verification
- **Flux UI & System Theme Key Synchronization:**
  - Synchronized `localStorage` persistence across `theme`, `admin-theme`, and `flux.appearance`, preventing Flux UI from reverting active theme preferences to `'system'` on page refreshes.
  - Added live theme broadcasting via `theme-updated` custom events for real-time `:root` CSS variables reloading.
- **Bengali & English Translation Synchronization:**
  - 100% key parity verified across `lang/en/` and `lang/bn/`. All missing partner keys translated and legacy placeholders replaced with SNTCSSC brand tokens.

---

## 6. Mobile Responsiveness, Password Eye Position & Enterprise Toastr Synchronization (Release 3.1.1)
- **Password Input Precision Alignment:**
  - Resolved Tailwind v4 vendor compilation isolation by indexing Flux stubs in `app.css` and enforcing explicit right alignment (`right: 0.5rem; inset-inline-end: 0.5rem;`) for eye toggle buttons, preventing collision with text inputs across auth views.
- **Passkey Verification High Contrast in Dark Mode:**
  - Modernized Passkey authentication button tokens (`bg-white dark:bg-slate-800 text-slate-800 dark:text-white border-slate-300 dark:border-slate-700`) to guarantee WCAG AAA contrast in dark mode across all auth entry points.
- **Enterprise Mobile Navigation Slide-Over Drawer:**
  - Redesigned the frontend navigation drawer into a full slide-over sheet with backdrop blur overlay, candidate authentication banner, category accordions with count badges, and quick utility controls (Dark/Light toggle, Font-scaler, and Bilingual selector).
- **Modern Enterprise Toastr / Flash System:**
  - Glassmorphism notifications with vertical color-coded accent lines (emerald, rose, amber, sky), icon halos, countdown progress bars with pause-on-hover capability, and automated capture of Laravel session flash messages and Livewire toast/notify events.

---

## 7. Knowledge Hub & Saffron / Azure Palette Telemetry Synchronization (Release 3.1.2)
- **New Cross-System Theme Presets:**
  - **Kesariya Saffron & Vibrant Orange (`saffron_orange`):** Saffron (`#c2410c`), radiant orange (`#f97316`), and light saffron cream accents (`#fed7aa`) with warm dark mode surfaces (`#431407`).
  - **Royal Blue & Pure White (`royal_blue_white`):** High-contrast royal blue (`#1d4ed8`), azure blue (`#0284c7`), ice-blue headers (`#eff6ff`), and pure white backgrounds (`#ffffff`).
- **Academic Blog & Knowledge Base Synchronization:**
  - Fully theme-adaptive blog architecture dynamically adapting to active admin color palettes without hardcoded color variables.
  - Interactive reading progress telemetry and social sharing suite for UPSC academic publications.

---

## 8. Pure Saffron Tonal Palette Synchronization (Release 3.1.3)
- **Monochromatic Saffron Theme Palette (`pure_saffron`):**
  - Standardized the monochromatic saffron preset across the portal ecosystem using only authentic saffron shades:
    - Deep Saffron Ochre (`#b43a06`), Rich Indian Kesar (`#d9531e`), Light Saffron Cream (`#fed7aa`), and Saffron Night dark mode (`#340e03`, `#1f0701`).
  - Unified color swatches and synchronized CSS custom variables across telemetry dashboards and public portals.

---

## 9. Frontend Header & Section Parity Across Web Ecosystem (Release 3.1.4)
- **Standardized Page Header Specifications:**
  - Aligned all public portal pages with the authoritative header paradigm established in About Us and Notice boards.
  - Eliminated legacy hardcoded dark navy background utilities across News, Archive, Blog, Reviews, Contact, and Dynamic Pages.
  - Full propagation of dynamic theme colors: All portal page headers now synchronously adapt to active theme presets configured within the central Admin Settings (Pure Saffron, Kesariya Saffron & Orange, Royal Blue Azure, Emerald, etc.) in both light and dark display modes.
- **Content Section Background Harmonization:**
  - Unified all content sections across both platforms to `bg-white dark:bg-gray-950` with standardized padding (`py-16 sm:py-20`), eliminating mismatched cream or custom grey container transitions.
