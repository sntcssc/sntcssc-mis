<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\SiteMode;
use App\Enums\SiteModeAccessLevel;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\SiteModeAccessRule;
use App\Models\SiteModeLog;
use App\Models\SiteModePolicy;
use App\Services\AuditLogService;
use App\Services\SiteModeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SiteModeApiController extends Controller
{
    public function status(Request $request, SiteModeService $siteModeService): JsonResponse
    {
        $evaluation = $siteModeService->evaluate($request);

        return response()->json([
            'success' => true,
            'data' => [
                'mode' => $evaluation['mode']->value,
                'mode_label' => $evaluation['mode']->label(),
                'is_live' => $evaluation['is_live'],
                'is_non_production' => $evaluation['is_non_production'],
                'app_env' => $evaluation['app_env'],
                'show_banner' => $evaluation['show_banner'],
                'banner' => $evaluation['banner'],
                'allowed' => $evaluation['allowed'],
                'write_blocked' => $evaluation['write_blocked'],
                'restriction_reason' => $evaluation['restriction_reason'],
                'policy' => $evaluation['policy'] ? [
                    'id' => $evaluation['policy']->id,
                    'uuid' => $evaluation['policy']->uuid,
                    'name' => $evaluation['policy']->name,
                    'access_level' => $evaluation['policy']->access_level->value,
                    'block_writes_in_demo' => $evaluation['policy']->block_writes_in_demo,
                ] : null,
            ],
        ]);
    }

    public function verifyToken(Request $request, SiteModeService $siteModeService): JsonResponse
    {
        $validated = $request->validate([
            'access_code' => ['required', 'string', 'max:120'],
        ]);

        $valid = $siteModeService->verifyAccessCode($validated['access_code']);

        return response()->json([
            'success' => $valid,
            'message' => $valid ? __('Access code verified.') : __('Invalid or expired access code.'),
        ], $valid ? 200 : 403);
    }

    public function policies(Request $request): JsonResponse
    {
        Gate::authorize('site-modes.view');

        $policies = SiteModePolicy::query()
            ->when($request->boolean('with_trashed'), fn ($q) => $q->withTrashed())
            ->withCount('accessRules')
            ->orderBy('mode')
            ->orderByDesc('is_active')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $policies,
        ]);
    }

    public function storePolicy(Request $request, SiteModeService $siteModeService): JsonResponse
    {
        Gate::authorize('site-modes.policies.create');

        $validated = $request->validate([
            'mode' => ['required', Rule::in(array_column(SiteMode::cases(), 'value'))],
            'name' => ['required', 'string', 'max:150'],
            'access_level' => ['required', Rule::in(array_column(SiteModeAccessLevel::cases(), 'value'))],
            'warning_title' => ['nullable', 'string', 'max:200'],
            'warning_message' => ['required', 'string', 'max:2000'],
            'warning_severity' => ['nullable', Rule::in(['info', 'warning', 'danger', 'amber'])],
            'banner_position' => ['nullable', Rule::in(['top', 'bottom', 'floating'])],
            'is_active' => ['boolean'],
            'is_dismissible' => ['boolean'],
            'show_environment_badge' => ['boolean'],
            'block_writes_in_demo' => ['boolean'],
            'restrict_api' => ['boolean'],
            'allowed_roles' => ['nullable', 'array'],
            'allowed_ips' => ['nullable', 'array'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
        ]);

        try {
            $policy = DB::transaction(function () use ($validated, $request): SiteModePolicy {
                $validated['slug'] = Str::slug($validated['name']).'-'.Str::lower(Str::random(5));
                $validated['created_by'] = $request->user()?->id;
                $validated['updated_by'] = $request->user()?->id;

                return SiteModePolicy::create($validated);
            });

            $siteModeService->clearCache();

            return response()->json([
                'success' => true,
                'message' => __('Site mode policy created.'),
                'data' => $policy,
            ], 201);
        } catch (\Throwable $e) {
            Log::error('API storePolicy failed: '.$e->getMessage(), ['exception' => $e]);

            return response()->json(['success' => false, 'message' => __('Failed to create policy.')], 500);
        }
    }

    public function updatePolicy(Request $request, int $id, SiteModeService $siteModeService): JsonResponse
    {
        Gate::authorize('site-modes.policies.update');

        $policy = SiteModePolicy::withTrashed()->findOrFail($id);

        $validated = $request->validate([
            'mode' => ['sometimes', Rule::in(array_column(SiteMode::cases(), 'value'))],
            'name' => ['sometimes', 'string', 'max:150'],
            'access_level' => ['sometimes', Rule::in(array_column(SiteModeAccessLevel::cases(), 'value'))],
            'warning_title' => ['nullable', 'string', 'max:200'],
            'warning_message' => ['sometimes', 'string', 'max:2000'],
            'warning_severity' => ['nullable', Rule::in(['info', 'warning', 'danger', 'amber'])],
            'banner_position' => ['nullable', Rule::in(['top', 'bottom', 'floating'])],
            'is_active' => ['boolean'],
            'is_dismissible' => ['boolean'],
            'show_environment_badge' => ['boolean'],
            'block_writes_in_demo' => ['boolean'],
            'restrict_api' => ['boolean'],
            'allowed_roles' => ['nullable', 'array'],
            'allowed_ips' => ['nullable', 'array'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
        ]);

        try {
            DB::transaction(function () use ($policy, $validated, $request): void {
                $validated['updated_by'] = $request->user()?->id;
                $policy->update($validated);
            });

            $siteModeService->clearCache();

            return response()->json([
                'success' => true,
                'message' => __('Site mode policy updated.'),
                'data' => $policy->fresh(),
            ]);
        } catch (\Throwable $e) {
            Log::error('API updatePolicy failed: '.$e->getMessage(), ['exception' => $e]);

            return response()->json(['success' => false, 'message' => __('Failed to update policy.')], 500);
        }
    }

    public function destroyPolicy(Request $request, int $id, SiteModeService $siteModeService): JsonResponse
    {
        Gate::authorize('site-modes.policies.delete');

        $policy = SiteModePolicy::withTrashed()->findOrFail($id);

        try {
            DB::transaction(function () use ($policy, $request): void {
                if ($request->boolean('force') && $policy->trashed()) {
                    $policy->forceDelete();
                } else {
                    $policy->delete();
                }
            });

            $siteModeService->clearCache();

            return response()->json([
                'success' => true,
                'message' => __('Site mode policy deleted.'),
            ]);
        } catch (\Throwable $e) {
            Log::error('API destroyPolicy failed: '.$e->getMessage(), ['exception' => $e]);

            return response()->json(['success' => false, 'message' => __('Failed to delete policy.')], 500);
        }
    }

    public function restorePolicy(int $id, SiteModeService $siteModeService): JsonResponse
    {
        Gate::authorize('site-modes.policies.restore');

        $policy = SiteModePolicy::onlyTrashed()->findOrFail($id);

        DB::transaction(fn () => $policy->restore());
        $siteModeService->clearCache();

        return response()->json([
            'success' => true,
            'message' => __('Site mode policy restored.'),
            'data' => $policy->fresh(),
        ]);
    }

    public function generateBypassToken(Request $request, int $id, SiteModeService $siteModeService): JsonResponse
    {
        Gate::authorize('site-modes.tokens.generate');

        $policy = SiteModePolicy::findOrFail($id);
        $token = $siteModeService->generateBypassToken($policy, $request->user()?->id);

        return response()->json([
            'success' => true,
            'message' => __('Bypass token generated.'),
            'data' => [
                'policy_id' => $policy->id,
                'token' => $token,
                'hint' => $policy->fresh()?->bypass_token_hint,
            ],
        ]);
    }

    public function rules(Request $request): JsonResponse
    {
        Gate::authorize('site-modes.view');

        $rules = SiteModeAccessRule::query()
            ->with('policy:id,name,mode')
            ->when($request->filled('policy_id'), fn ($q) => $q->where('policy_id', $request->integer('policy_id')))
            ->latest('id')
            ->get();

        return response()->json(['success' => true, 'data' => $rules]);
    }

    public function storeRule(Request $request, SiteModeService $siteModeService): JsonResponse
    {
        Gate::authorize('site-modes.rules.manage');

        $validated = $request->validate([
            'policy_id' => ['required', 'exists:site_mode_policies,id'],
            'rule_type' => ['required', Rule::in(['ip', 'email', 'domain', 'invite_code', 'user'])],
            'rule_value' => ['required', 'string', 'max:255'],
            'user_id' => ['nullable', 'exists:users,id'],
            'label' => ['nullable', 'string', 'max:150'],
            'max_uses' => ['nullable', 'integer', 'min:1'],
            'expires_at' => ['nullable', 'date'],
        ]);

        $rule = DB::transaction(function () use ($validated, $request): SiteModeAccessRule {
            $validated['is_active'] = true;
            $validated['created_by'] = $request->user()?->id;

            return SiteModeAccessRule::create($validated);
        });

        $siteModeService->clearCache();

        return response()->json(['success' => true, 'data' => $rule], 201);
    }

    public function destroyRule(int $id, SiteModeService $siteModeService): JsonResponse
    {
        Gate::authorize('site-modes.rules.manage');

        $rule = SiteModeAccessRule::findOrFail($id);
        DB::transaction(fn () => $rule->delete());
        $siteModeService->clearCache();

        return response()->json(['success' => true, 'message' => __('Access rule deleted.')]);
    }

    public function logs(Request $request): JsonResponse
    {
        Gate::authorize('site-modes.logs.view');

        $logs = SiteModeLog::query()
            ->with(['user:id,name,email', 'policy:id,name'])
            ->when($request->filled('event_type'), fn ($q) => $q->where('event_type', $request->string('event_type')))
            ->latest('created_at')
            ->paginate($request->integer('per_page', 25));

        return response()->json(['success' => true, 'data' => $logs]);
    }

    public function updateGuardrails(Request $request): JsonResponse
    {
        Gate::authorize('site-modes.manage');

        $validated = $request->validate([
            'warn_non_production' => ['required', 'boolean'],
            'restrict_non_production' => ['required', 'boolean'],
        ]);

        DB::transaction(function () use ($validated, $request): void {
            Setting::set('site_mode.warn_non_production', $validated['warn_non_production'], $request->user()?->id);
            Setting::set('site_mode.restrict_non_production', $validated['restrict_non_production'], $request->user()?->id);

            AuditLogService::log(
                event: 'site_mode_guardrails_updated',
                description: 'Updated non-production guardrails via API.',
                newValues: $validated,
                userId: $request->user()?->id,
            );
        });

        return response()->json([
            'success' => true,
            'message' => __('Non-production guardrails updated.'),
            'data' => $validated,
        ]);
    }

    public function switchMode(Request $request, SiteModeService $siteModeService): JsonResponse
    {
        Gate::authorize('site-modes.switch');

        $validated = $request->validate([
            'mode' => ['required', Rule::in(array_column(SiteMode::cases(), 'value'))],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $mode = SiteMode::from($validated['mode']);
        $siteModeService->switchMode($mode, $request->user()?->id, $validated['reason'] ?? null);

        return response()->json([
            'success' => true,
            'message' => __('Site mode switched to :mode.', ['mode' => $mode->label()]),
            'data' => [
                'mode' => $mode->value,
                'label' => $mode->label(),
            ],
        ]);
    }

    public function stats(SiteModeService $siteModeService): JsonResponse
    {
        Gate::authorize('site-modes.view');

        return response()->json([
            'success' => true,
            'data' => [
                'current_mode' => $siteModeService->getCurrentMode()->value,
                'app_env' => app()->environment(),
                'total_policies' => SiteModePolicy::count(),
                'active_policies' => SiteModePolicy::where('is_active', true)->count(),
                'denied_last_24h' => SiteModeLog::where('event_type', 'access_denied')->where('created_at', '>=', now()->subDay())->count(),
                'writes_blocked_last_24h' => SiteModeLog::where('event_type', 'write_blocked')->where('created_at', '>=', now()->subDay())->count(),
            ],
        ]);
    }
}
