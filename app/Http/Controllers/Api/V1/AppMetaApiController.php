<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\AuditLogService;
use App\Services\FileUploadService;
use App\Services\SiteModeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class AppMetaApiController extends Controller
{
    public function meta(SiteModeService $siteModeService): JsonResponse
    {
        $ogImage = Setting::get('seo.og_image');
        $ogImageUrl = $ogImage ? FileUploadService::url((string) $ogImage) : Setting::logoUrl();
        if ($ogImageUrl && ! str_starts_with($ogImageUrl, 'http://') && ! str_starts_with($ogImageUrl, 'https://')) {
            $ogImageUrl = url($ogImageUrl);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'app_name' => Setting::appName(),
                'site_name' => Setting::siteName(),
                'locale' => app()->getLocale(),
                'site_mode' => $siteModeService->getCurrentMode()->value,
                'auth' => [
                    'registration_enabled' => (bool) Setting::get('auth.registration_enabled', true),
                    'passkey_login_enabled' => (bool) Setting::get('auth.passkey_login_enabled', true),
                ],
                'seo' => [
                    'meta_title' => Setting::get('seo.meta_title', Setting::appName()),
                    'meta_description' => Setting::get('seo.meta_description', Setting::get('general.site_description', '')),
                    'meta_keywords' => Setting::get('seo.meta_keywords', ''),
                    'canonical_url' => Setting::get('seo.canonical_url', url('/')),
                    'og_image_url' => $ogImageUrl,
                    'twitter_handle' => Setting::get('seo.twitter_handle', '@sntcssc'),
                ],
                'developer' => [
                    'developed_by' => (string) Setting::get('system.developed_by', 'SNT CSSC IT Team'),
                    'developer_github' => (string) Setting::get('system.developer_github', ''),
                ],
            ],
        ]);
    }

    public function authToggles(): JsonResponse
    {
        Gate::authorize('settings.general');

        return response()->json([
            'success' => true,
            'data' => [
                'registration_enabled' => (bool) Setting::get('auth.registration_enabled', true),
                'passkey_login_enabled' => (bool) Setting::get('auth.passkey_login_enabled', true),
            ],
        ]);
    }

    public function updateAuthToggles(Request $request): JsonResponse
    {
        Gate::authorize('settings.general');

        $validated = $request->validate([
            'registration_enabled' => ['sometimes', 'boolean'],
            'passkey_login_enabled' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($validated, $request): void {
            $userId = $request->user()?->id;

            if (array_key_exists('registration_enabled', $validated)) {
                Setting::set('auth.registration_enabled', (bool) $validated['registration_enabled'], $userId);
            }
            if (array_key_exists('passkey_login_enabled', $validated)) {
                Setting::set('auth.passkey_login_enabled', (bool) $validated['passkey_login_enabled'], $userId);
            }

            AuditLogService::log(
                event: 'auth_toggles_updated',
                description: 'Updated registration/passkey toggles via API.',
                newValues: $validated,
                userId: $userId,
            );
        });

        return response()->json([
            'success' => true,
            'message' => __('Authentication settings updated.'),
            'data' => [
                'registration_enabled' => (bool) Setting::get('auth.registration_enabled', true),
                'passkey_login_enabled' => (bool) Setting::get('auth.passkey_login_enabled', true),
            ],
        ]);
    }

    public function seoDeveloper(): JsonResponse
    {
        Gate::authorize('settings.general');

        return response()->json([
            'success' => true,
            'data' => [
                'meta_title' => Setting::get('seo.meta_title', ''),
                'meta_description' => Setting::get('seo.meta_description', ''),
                'meta_keywords' => Setting::get('seo.meta_keywords', ''),
                'canonical_url' => Setting::get('seo.canonical_url', ''),
                'og_image' => Setting::get('seo.og_image', ''),
                'twitter_handle' => Setting::get('seo.twitter_handle', ''),
                'developed_by' => Setting::get('system.developed_by', ''),
                'developer_github' => Setting::get('system.developer_github', ''),
            ],
        ]);
    }

    public function updateSeoDeveloper(Request $request): JsonResponse
    {
        Gate::authorize('settings.general');

        $validated = $request->validate([
            'meta_title' => ['nullable', 'string', 'max:255'],
            'meta_description' => ['nullable', 'string', 'max:500'],
            'meta_keywords' => ['nullable', 'string', 'max:500'],
            'canonical_url' => ['nullable', 'url', 'max:255'],
            'twitter_handle' => ['nullable', 'string', 'max:50'],
            'developed_by' => ['nullable', 'string', 'max:255'],
            'developer_github' => ['nullable', 'url', 'max:255'],
        ]);

        DB::transaction(function () use ($validated, $request): void {
            $userId = $request->user()?->id;

            foreach (['meta_title', 'meta_description', 'meta_keywords', 'canonical_url', 'twitter_handle'] as $key) {
                if (array_key_exists($key, $validated)) {
                    Setting::set("seo.{$key}", (string) ($validated[$key] ?? ''), $userId);
                }
            }
            foreach (['developed_by', 'developer_github'] as $key) {
                if (array_key_exists($key, $validated)) {
                    Setting::set("system.{$key}", (string) ($validated[$key] ?? ''), $userId);
                }
            }

            AuditLogService::log(
                event: 'seo_developer_updated',
                description: 'Updated SEO and developer metadata via API.',
                newValues: $validated,
                userId: $userId,
            );
        });

        return response()->json([
            'success' => true,
            'message' => __('SEO and developer metadata updated.'),
        ]);
    }
}
