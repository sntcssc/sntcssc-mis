# Changelog: Fix Public Storage Symlink, Public Disk URL Configuration & File URL Resolution

**Date:** 2026-12-07  
**Type:** Bug Fix / Storage & Public File Access  
**Status:** Completed & Verified  

---

## Issue Description

Public files and uploaded images (such as user avatars and uploaded documents) were failing to load in the browser:
1. Requests to `/storage/...` returned `404 Not Found` even though the files existed in `storage/app/public`.
2. `php artisan storage:link` (and `--force`) failed with `The [public\storage] link already exists.` without repairing the broken link.
3. Several Blade views used `Storage::url(...)` directly while `FILESYSTEM_DISK=local` in `.env`, which resolved against the `local` disk (`storage/app/private`) instead of `public`/`s3` and broke external `https://` URLs (such as Google Drive payment proof links).
4. `config/filesystems.php` `disks.public.url` ignored `ASSET_URL`, causing `Storage::disk('public')->url(...)` to omit `/public/storage` in environments where `ASSET_URL` is configured (e.g., `https://portal.sntcssc.in/public`).

---

## Root Cause Analysis

1. **Stale Windows Directory Junction (`public/storage`):**
   After the workspace moved to `c:\Users\nilan\Downloads\Antigravity Workspace\sntcssc-mis`, `public\storage` remained a Windows Junction pointing to the non-existent path `C:\Users\nilan\Downloads\sntcssc-mis\storage\app\public`. On Windows, Laravel's `storage:link --force` did not remove a dangling junction.
2. **Silent Failure in System Settings (`linkStorage()`):**
   [`resources/views/pages/admin/settings/⚡system.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/admin/settings/⚡system.blade.php#L489-L508) called `Artisan::call('storage:link')` without `--force`, target verification, or dangling-junction cleanup, so it dispatched a success toast even when the link remained broken.
3. **Public Disk URL Config (`config/filesystems.php`):**
   `disks.public.url` only read `APP_URL`, ignoring `ASSET_URL`.
4. **Default-Disk `Storage::url()` Calls in Blade Views:**
   Calling `Storage::url($path)` with `FILESYSTEM_DISK=local` bypassed `FileUploadService::url($path)`, failing to respect `public`/`s3` disk resolution and external `http://`/`https://` URLs.

---

## Solution & Implementation

1. **Repaired `public/storage` Junction:**
   Removed the broken junction at `public\storage` and ran `php artisan storage:link` so it now points to `C:\Users\nilan\Downloads\Antigravity Workspace\sntcssc-mis\storage\app\public`.
2. **Hardened `linkStorage()` in [`resources/views/pages/admin/settings/⚡system.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/admin/settings/⚡system.blade.php#L489-L508):**
   - Cleans up dangling/mismatched Windows junctions (`@lstat($link) !== false && realpath($link) !== realpath($target)`) before running `Artisan::call('storage:link', ['--force' => true])`.
   - Verifies `$exitCode === 0` and `realpath($link) === realpath($target)` before dispatching the success toast.
3. **Updated [`config/filesystems.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/config/filesystems.php#L41-L49):**
   Updated `disks.public.url` to `rtrim((string) (env('ASSET_URL') ?: env('APP_URL', 'http://localhost')), '/').'/storage'` so both local (`APP_URL`) and `/public`-prefixed (`ASSET_URL`) deployments resolve public storage URLs consistently.
4. **Standardized File URLs Across Blade Views to `FileUploadService::url()`:**
   Replaced `Storage::url(...)` calls with `\App\Services\FileUploadService::url(...)` in:
   - [`resources/views/pages/admin/leaves/⚡index.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/admin/leaves/⚡index.blade.php#L540)
   - [`resources/views/pages/admin/payments/⚡library.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/admin/payments/⚡library.blade.php#L634)
   - [`resources/views/pages/admin/payments/⚡verifications.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/admin/payments/⚡verifications.blade.php#L241)
   - [`resources/views/pages/admin/⚡course-withdrawals.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/admin/⚡course-withdrawals.blade.php#L720)
   - [`resources/views/pages/admin/⚡profile-requests.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/admin/⚡profile-requests.blade.php#L632)
   - [`resources/views/pages/admin/⚡students.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/admin/⚡students.blade.php#L4224)
   - [`resources/views/pages/student/⚡dashboard.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/student/⚡dashboard.blade.php#L2573)
5. **Improved Test File Upload UI & Stored Filename Formatting:**
   - Replaced the raw browser `<input type="file">` display in [`resources/views/pages/admin/settings/⚡storage.blade.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/resources/views/pages/admin/settings/⚡storage.blade.php#L874-L917) with a styled **Choose File / Change File** button, a `Preparing...` loading state, and a clean selected-file pill showing the truncated original filename with a clear (`×`) button next to **Upload Now**.
   - Updated [`app/Services/FileUploadService.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/app/Services/FileUploadService.php#L76-L83) to trim trailing hyphens after `Str::limit` and filter empty slug parts so generated filenames never contain double underscores (e.g. `upload__20261207_...`) or trailing dashes.

---

## Verification & Automated Testing

1. **Added Tests in [`tests/Feature/StorageSettingsTest.php`](file:///c:/Users/nilan/Downloads/Antigravity%20Workspace/sntcssc-mis/tests/Feature/StorageSettingsTest.php#L310-L339):**
   - `test_public_storage_link_points_to_storage_app_public`
   - `test_file_upload_service_url_preserves_external_urls_and_resolves_public_disk`
   - `test_system_settings_link_storage_verifies_symlink`
2. **Code Formatting (`vendor/bin/pint --dirty --format agent`):** Passed.
3. **Pest Execution (`php artisan test --compact tests/Feature/StorageSettingsTest.php`):** `18 passed, 0 failed (74 assertions)`.
