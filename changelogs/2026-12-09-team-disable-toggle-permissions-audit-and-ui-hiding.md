# Changelog: Admin Toggle to Disable/Hide Teams, Granular RBAC Permissions, Audit Logging & Pre-Production Verification

**Date:** 2026-12-09  
**Type:** Feature / Security & RBAC Hardening / UI-UX Upgrade  
**Status:** Completed & Verified  

---

## Summary of Changes

### 1. Global Teams & Workspace Switching Toggle (`system.teams_enabled`)
- **Admin System Settings UI ([`resources/views/pages/admin/settings/⚡system.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/admin/settings/⚡system.blade.php)):**
  - Added the **Enable Teams & Workspace Switching** (`form.teams_enabled`) toggle switch with live status badge (**Teams Enabled** / **Teams Disabled**), responsive layout, and full light/dark mode support.
  - Persists `system.teams_enabled` as `Setting::TYPE_BOOLEAN` inside `DB::transaction` and records a dedicated `teams_feature_toggled` audit log entry whenever the flag changes.
  - Replaced the browser `wire:confirm` dialog on **Reset Defaults** (Student ID Configuration) with an interactive `<x-ui.modal>` confirmation dialog (`confirm-reset-student-id`).
- **Setting Helper & Seeder:**
  - Added `Setting::teamsEnabled(): bool` in [`app/Models/Setting.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/app/Models/Setting.php).
  - Seeded `system.teams_enabled` (`true`) in [`database/seeders/SettingsSeeder.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/database/seeders/SettingsSeeder.php).

---

### 2. Granular RBAC Permissions & Audit Columns Migration
- **RBAC Permissions ([`app/Services/RbacService.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/app/Services/RbacService.php)):**
  - Added the **`Teams & Workspaces`** permission module with 5 granular keys:
    - `teams.view` — View teams list, workspace switcher, and team details
    - `teams.create` — Create new teams and collaborative workspaces
    - `teams.edit` — Update team settings, roles, and manage team members or invitations
    - `teams.delete` — Soft-delete and archive non-personal teams
    - `teams.manage_settings` — Enable or disable global team functionality in system settings
  - Synced to `Super Administrator` and `Administrator` roles in `RbacService::seedDefaults()`.
- **Database Migration ([`database/migrations/2026_12_09_000001_add_teams_permissions_and_audit_columns.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/database/migrations/2026_12_09_000001_add_teams_permissions_and_audit_columns.php)):**
  - Added `created_by`, `updated_by`, and `deleted_by` nullable foreign keys to `teams` for enterprise soft-delete and user attribution.
  - Automatically seeds `teams.*` permissions and `system.teams_enabled` if missing.
- **Model Attribution ([`app/Models/Team.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/app/Models/Team.php)):**
  - Automatically populates `created_by`, `updated_by`, and `deleted_by` on model lifecycle events.

---

### 3. Strict Backend Authorization, Soft Deletes, Transactions & Audit Logs
- **Global Gate & Policy Enforcement:**
  - [`app/Providers/AppServiceProvider.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/app/Providers/AppServiceProvider.php): Updated `Gate::before` so that when `Setting::teamsEnabled()` is `false`, all team abilities (`teams.view`, `teams.create`, `teams.edit`, `teams.delete`) and `Team` policy checks return `false` even for `Super Administrator`.
  - [`app/Policies/TeamPolicy.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/app/Policies/TeamPolicy.php): Enforced `Setting::teamsEnabled()` in `before()` and granular `teams.*` permission checks across `viewAny`, `view`, `create`, `update`, `addMember`, `updateMember`, `removeMember`, `inviteMember`, `cancelInvitation`, and `delete`.
- **Middleware & Route Guards:**
  - Created [`app/Http/Middleware/EnsureTeamsEnabled.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/app/Http/Middleware/EnsureTeamsEnabled.php) and applied it alongside `can:teams.view` on `/settings/teams` and `/settings/teams/{team}` in [`routes/settings.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/routes/settings.php).
- **Action & Registration Flow:**
  - [`app/Actions/Teams/CreateTeam.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/app/Actions/Teams/CreateTeam.php): Blocks all non-personal team creation with `403` when disabled, falls back to existing default team for personal team requests when disabled, wraps creation in `try/catch` + `DB::transaction`, and logs `team_created`.
  - [`app/Actions/Fortify/CreateNewUser.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/app/Actions/Fortify/CreateNewUser.php): Assigns new users to the existing default team via `ensureCurrentTeam()` when teams are disabled so `{current_team}` routing continues to work seamlessly without creating new teams.
- **Enterprise Error Handling & Audit Logging in Team Components:**
  - Added `Setting::teamsEnabled()` guards, `try/catch`, `DB::transaction`, `Log::error`, and `AuditLogService::log()` across:
    - [`resources/views/pages/teams/⚡index.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/teams/⚡index.blade.php) (`team_left`)
    - [`resources/views/pages/teams/⚡edit.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/teams/⚡edit.blade.php) (`team_updated`, `team_member_role_updated`)
    - [`resources/views/pages/teams/⚡delete-team-modal.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/teams/⚡delete-team-modal.blade.php) (`team_soft_deleted` with `deleted_by`)
    - [`resources/views/pages/teams/⚡invite-member-modal.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/teams/⚡invite-member-modal.blade.php) (`team_invitation_sent`)
    - [`resources/views/pages/teams/⚡remove-member-modal.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/teams/⚡remove-member-modal.blade.php) (`team_member_removed`)
    - [`resources/views/pages/teams/⚡cancel-invitation-modal.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/teams/⚡cancel-invitation-modal.blade.php) (`team_invitation_cancelled`)
    - [`resources/views/components/⚡team-switcher.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/components/⚡team-switcher.blade.php) (`team_switched`)
    - [`resources/views/components/⚡create-team-modal.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/components/⚡create-team-modal.blade.php)
    - [`resources/views/pages/teams/⚡pending-invitations-modal.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/teams/⚡pending-invitations-modal.blade.php)

---

### 4. Global UI Hiding Across Pages & Localization (EN / HI / BN)
- Hid Team Switcher in [`resources/views/layouts/app/topbar.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/layouts/app/topbar.blade.php).
- Hid Create Team Modal in [`resources/views/layouts/app.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/layouts/app.blade.php).
- Hid Teams link in [`resources/views/layouts/app/sidebar.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/layouts/app/sidebar.blade.php) (gated by `Setting::teamsEnabled()` and `teams.view`).
- Hid Teams tab in [`resources/views/pages/settings/layout.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/settings/layout.blade.php).
- Excluded `nav_teams` from [`app/Services/GlobalSearchService.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/app/Services/GlobalSearchService.php) (`Ctrl+K`) when disabled.
- Synchronized all new UI, error, and modal translation strings across `lang/en.json`, `lang/hi.json`, and `lang/bn.json`.

---

### 5. Verification & Test Results
- **Database Migration:** Applied `2026_12_09_000001_add_teams_permissions_and_audit_columns` cleanly.
- **Laravel Pint:** `vendor/bin/pint --dirty --format agent` — Passed.
- **Pest Feature Tests:**
  - `tests/Feature/Teams` (including new [`tests/Feature/Teams/TeamFeatureToggleTest.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/tests/Feature/Teams/TeamFeatureToggleTest.php)) & `tests/Feature/SettingsPagesTest.php`: **76 passed (234 assertions)**.
