<?php

namespace App\Services;

use App\Enums\SiteMode;
use App\Enums\SiteModeAccessLevel;
use App\Models\Setting;
use App\Models\SiteModeAccessRule;
use App\Models\SiteModeLog;
use App\Models\SiteModePolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;

class SiteModeService
{
    public const CACHE_TTL_SECONDS = 300;

    public function getCurrentMode(): SiteMode
    {
        $raw = (string) Setting::get('site_mode.current', SiteMode::Production->value);

        return SiteMode::tryFrom($raw) ?? SiteMode::Production;
    }

    public function getActivePolicy(?SiteMode $mode = null): ?SiteModePolicy
    {
        try {
            $mode ??= $this->getCurrentMode();
            $cacheKey = "site_mode.policy_id.{$mode->value}";

            $cachedId = Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, function () use ($mode) {
                $policies = SiteModePolicy::query()
                    ->where('mode', $mode->value)
                    ->where('is_active', true)
                    ->orderByDesc('id')
                    ->get();

                foreach ($policies as $policy) {
                    if ($policy->isWithinSchedule()) {
                        return $policy->id;
                    }
                }

                return 'none';
            });

            if (! is_int($cachedId)) {
                if ($cachedId !== 'none') {
                    Cache::forget($cacheKey);
                }

                return null;
            }

            $policy = SiteModePolicy::query()
                ->with(['accessRules' => fn ($q) => $q->where('is_active', true)])
                ->where('is_active', true)
                ->find($cachedId);

            if (! $policy || ! $policy->isWithinSchedule()) {
                Cache::forget($cacheKey);

                return null;
            }

            return $policy;
        } catch (\Throwable) {
            return null;
        }
    }

    public function clearCache(): void
    {
        foreach (SiteMode::cases() as $mode) {
            Cache::forget("site_mode.policy.{$mode->value}");
            Cache::forget("site_mode.policy_id.{$mode->value}");
        }
    }

    /**
     * Evaluate the current request against the active site mode and policy.
     *
     * @return array{
     *   mode: SiteMode,
     *   policy: ?SiteModePolicy,
     *   is_live: bool,
     *   is_non_production: bool,
     *   app_env: string,
     *   show_banner: bool,
     *   banner: array<string, mixed>,
     *   allowed: bool,
     *   write_blocked: bool,
     *   restriction_reason: ?string
     * }
     */
    public function evaluate(Request $request): array
    {
        $mode = $this->getCurrentMode();
        $policy = $this->getActivePolicy($mode);
        $appEnv = (string) app()->environment();
        $isNonProduction = ! app()->isProduction();
        $warnNonProd = (bool) Setting::get('site_mode.warn_non_production', true);
        $restrictNonProd = (bool) Setting::get('site_mode.restrict_non_production', false);

        $isLive = $mode->isLive() && ! $isNonProduction;

        $banner = $this->buildBanner($mode, $policy, $appEnv, $isNonProduction);
        $showBanner = ! $mode->isLive() || ($isNonProduction && $warnNonProd);

        // Always allow system/auth/admin/unlock routes
        if ($this->isExemptPath($request, $policy)) {
            return [
                'mode' => $mode,
                'policy' => $policy,
                'is_live' => $isLive,
                'is_non_production' => $isNonProduction,
                'app_env' => $appEnv,
                'show_banner' => $showBanner,
                'banner' => $banner,
                'allowed' => true,
                'write_blocked' => false,
                'restriction_reason' => null,
            ];
        }

        // If Production mode AND (either production env OR non-prod restriction is disabled)
        if ($mode->isLive() && (! $isNonProduction || ! $restrictNonProd)) {
            return [
                'mode' => $mode,
                'policy' => $policy,
                'is_live' => $isLive,
                'is_non_production' => $isNonProduction,
                'app_env' => $appEnv,
                'show_banner' => $showBanner,
                'banner' => $banner,
                'allowed' => true,
                'write_blocked' => false,
                'restriction_reason' => null,
            ];
        }

        // Check query bypass token if provided
        $queryToken = $request->query('access_code') ?? $request->query('bypass');
        if (is_string($queryToken) && $queryToken !== '' && $this->verifyAccessCode($queryToken, $policy)) {
            return [
                'mode' => $mode,
                'policy' => $policy,
                'is_live' => $isLive,
                'is_non_production' => $isNonProduction,
                'app_env' => $appEnv,
                'show_banner' => $showBanner,
                'banner' => $banner,
                'allowed' => true,
                'write_blocked' => false,
                'restriction_reason' => null,
            ];
        }

        $user = $request->user();

        // Admin / bypass permission check
        if ($user && ($user->isAdmin() || $user->can('site-modes.bypass'))) {
            return [
                'mode' => $mode,
                'policy' => $policy,
                'is_live' => $isLive,
                'is_non_production' => $isNonProduction,
                'app_env' => $appEnv,
                'show_banner' => $showBanner,
                'banner' => $banner,
                'allowed' => true,
                'write_blocked' => false,
                'restriction_reason' => null,
            ];
        }

        // Check demo write-blocking
        $writeBlocked = false;
        if (
            $mode === SiteMode::Demo
            && $policy?->block_writes_in_demo
            && ! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)
        ) {
            $writeBlocked = true;
        }

        // Check valid bypass session
        if ($this->hasValidBypassSession($mode)) {
            return [
                'mode' => $mode,
                'policy' => $policy,
                'is_live' => $isLive,
                'is_non_production' => $isNonProduction,
                'app_env' => $appEnv,
                'show_banner' => $showBanner,
                'banner' => $banner,
                'allowed' => true,
                'write_blocked' => $writeBlocked,
                'restriction_reason' => $writeBlocked ? __('Demo Mode is read-only. Modifications are disabled.') : null,
            ];
        }

        // Non-production restriction when mode is production
        if ($mode->isLive() && $isNonProduction && $restrictNonProd) {
            if ($user) {
                return [
                    'mode' => $mode,
                    'policy' => $policy,
                    'is_live' => $isLive,
                    'is_non_production' => $isNonProduction,
                    'app_env' => $appEnv,
                    'show_banner' => $showBanner,
                    'banner' => $banner,
                    'allowed' => true,
                    'write_blocked' => false,
                    'restriction_reason' => null,
                ];
            }

            return [
                'mode' => $mode,
                'policy' => $policy,
                'is_live' => $isLive,
                'is_non_production' => $isNonProduction,
                'app_env' => $appEnv,
                'show_banner' => $showBanner,
                'banner' => $banner,
                'allowed' => false,
                'write_blocked' => false,
                'restriction_reason' => __('Non-production environment (:env) requires authentication or an access code.', ['env' => strtoupper($appEnv)]),
            ];
        }

        // Evaluate active policy access level
        $accessLevel = $policy?->access_level ?? SiteModeAccessLevel::PublicWithWarning;
        $allowed = true;
        $reason = null;

        switch ($accessLevel) {
            case SiteModeAccessLevel::PublicWithWarning:
                $allowed = true;
                break;

            case SiteModeAccessLevel::ReadOnlyDemo:
                $allowed = true;
                if (! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
                    $writeBlocked = true;
                    $reason = __('Demo Mode is read-only. Modifications are disabled.');
                }
                break;

            case SiteModeAccessLevel::AuthenticatedOnly:
                if (! $user) {
                    $allowed = false;
                    $reason = __('This site is currently in :mode. Please sign in to continue.', ['mode' => $mode->label()]);
                }
                break;

            case SiteModeAccessLevel::RoleRestricted:
                if (! $user) {
                    $allowed = false;
                    $reason = __('Access is restricted to authorized roles during :mode.', ['mode' => $mode->label()]);
                } elseif (! $this->userMatchesAllowedRoles($user, $policy) && ! $this->userMatchesAccessRules($user, $policy)) {
                    $allowed = false;
                    $reason = __('Your account does not have an authorized role for :mode.', ['mode' => $mode->label()]);
                }
                break;

            case SiteModeAccessLevel::InviteOrToken:
                if (! $user || ! $this->userMatchesAccessRules($user, $policy)) {
                    $allowed = false;
                    $reason = __('An invite code or bypass token is required to access :mode.', ['mode' => $mode->label()]);
                }
                break;

            case SiteModeAccessLevel::IpWhitelistOnly:
                if (! $this->ipMatchesPolicy((string) $request->ip(), $policy)) {
                    $allowed = false;
                    $reason = __('Access is restricted to whitelisted IP addresses during :mode.', ['mode' => $mode->label()]);
                }
                break;
        }

        return [
            'mode' => $mode,
            'policy' => $policy,
            'is_live' => $isLive,
            'is_non_production' => $isNonProduction,
            'app_env' => $appEnv,
            'show_banner' => $showBanner,
            'banner' => $banner,
            'allowed' => $allowed,
            'write_blocked' => $writeBlocked,
            'restriction_reason' => $reason,
        ];
    }

    /**
     * Switch the active site mode with audit logging and transaction safety.
     */
    public function switchMode(SiteMode $mode, ?int $actorId = null, ?string $reason = null): void
    {
        try {
            DB::transaction(function () use ($mode, $actorId, $reason): void {
                $previous = $this->getCurrentMode();

                Setting::set('site_mode.current', $mode->value, $actorId);

                $policy = SiteModePolicy::query()
                    ->where('mode', $mode->value)
                    ->where('is_active', true)
                    ->first();

                SiteModeLog::record(
                    eventType: 'mode_switched',
                    mode: $mode->value,
                    policyId: $policy?->id,
                    description: $reason ?: "Site mode switched from {$previous->label()} to {$mode->label()}.",
                    metadata: [
                        'previous_mode' => $previous->value,
                        'new_mode' => $mode->value,
                    ],
                    userId: $actorId,
                );

                AuditLogService::log(
                    event: 'site_mode_switched',
                    description: "Switched site mode from {$previous->value} to {$mode->value}",
                    oldValues: ['site_mode' => $previous->value],
                    newValues: ['site_mode' => $mode->value, 'reason' => $reason],
                    userId: $actorId,
                );
            });

            $this->clearCache();
        } catch (\Throwable $e) {
            Log::error('Failed to switch site mode: '.$e->getMessage(), ['exception' => $e]);
            throw $e;
        }
    }

    /**
     * Verify an invite code or bypass token against the active policy and access rules.
     */
    public function verifyAccessCode(string $code, ?SiteModePolicy $policy = null): bool
    {
        $code = trim($code);
        if ($code === '') {
            return false;
        }

        $mode = $this->getCurrentMode();
        $policy ??= $this->getActivePolicy($mode);

        // 1. Check policy-level hashed bypass token
        if ($policy && $policy->bypass_token_hash && Hash::check($code, $policy->bypass_token_hash)) {
            $this->grantBypassSession($mode);
            SiteModeLog::record('bypass_unlocked', $mode->value, $policy->id, 'Unlocked access via policy bypass token.');

            return true;
        }

        // 2. Check active invite_code rules inside a transaction with row lock
        if ($policy) {
            $matched = DB::transaction(function () use ($policy, $code, $mode): bool {
                $rules = SiteModeAccessRule::query()
                    ->where('policy_id', $policy->id)
                    ->where('rule_type', 'invite_code')
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->get();

                foreach ($rules as $rule) {
                    if ($rule->isUsable() && hash_equals((string) $rule->rule_value, $code)) {
                        $rule->increment('uses_count');
                        SiteModeLog::record(
                            'invite_code_used',
                            $mode->value,
                            $policy->id,
                            "Access unlocked using invite code rule #{$rule->id}.",
                            ['rule_id' => $rule->id, 'label' => $rule->label]
                        );

                        return true;
                    }
                }

                return false;
            });

            if ($matched) {
                $this->grantBypassSession($mode);

                return true;
            }
        }

        SiteModeLog::record('bypass_failed', $mode->value, $policy?->id, 'Invalid access code / bypass token attempt.');

        return false;
    }

    public function grantBypassSession(SiteMode $mode): void
    {
        if (request()->hasSession()) {
            request()->session()->put('site_mode_bypass', [
                'mode' => $mode->value,
                'granted_at' => now()->timestamp,
                'expires_at' => now()->addHours(12)->timestamp,
            ]);
        }
    }

    public function revokeBypassSession(): void
    {
        if (request()->hasSession()) {
            request()->session()->forget('site_mode_bypass');
        }
    }

    public function hasValidBypassSession(SiteMode $mode): bool
    {
        if (! request()->hasSession()) {
            return false;
        }

        $bypass = request()->session()->get('site_mode_bypass');
        if (! is_array($bypass)) {
            return false;
        }

        if (($bypass['mode'] ?? null) !== $mode->value) {
            return false;
        }

        if (($bypass['expires_at'] ?? 0) < now()->timestamp) {
            request()->session()->forget('site_mode_bypass');

            return false;
        }

        return true;
    }

    /**
     * Generate a new random bypass token for a policy and store its hash.
     */
    public function generateBypassToken(SiteModePolicy $policy, ?int $actorId = null): string
    {
        $plain = 'SNT-'.strtoupper(Str::random(4)).'-'.strtoupper(Str::random(4)).'-'.strtoupper(Str::random(4));

        DB::transaction(function () use ($policy, $plain, $actorId): void {
            $policy->update([
                'bypass_token_hash' => Hash::make($plain),
                'bypass_token_hint' => substr($plain, 0, 8).'••••'.substr($plain, -3),
                'updated_by' => $actorId,
            ]);

            SiteModeLog::record(
                eventType: 'bypass_token_rotated',
                mode: $policy->mode->value,
                policyId: $policy->id,
                description: "Generated new bypass token for policy '{$policy->name}'.",
                userId: $actorId,
            );
        });

        $this->clearCache();

        return $plain;
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildBanner(SiteMode $mode, ?SiteModePolicy $policy, string $appEnv, bool $isNonProduction): array
    {
        if ($mode->isLive() && $isNonProduction) {
            return [
                'title' => __('Non-Production Environment (:env)', ['env' => strtoupper($appEnv)]),
                'message' => __('You are currently viewing a non-production (:env) instance. Data and transactions may be reset or simulated.', ['env' => $appEnv]),
                'severity' => 'amber',
                'position' => 'top',
                'is_dismissible' => true,
                'show_environment_badge' => true,
                'block_writes_in_demo' => false,
                'short_label' => strtoupper($appEnv),
            ];
        }

        return [
            'title' => $policy?->warning_title ?: $mode->label(),
            'message' => $policy?->warning_message ?: $mode->description(),
            'severity' => $policy?->warning_severity ?: ($mode === SiteMode::Testing ? 'danger' : ($mode === SiteMode::Beta ? 'info' : 'warning')),
            'position' => $policy?->banner_position ?: 'top',
            'is_dismissible' => (bool) ($policy?->is_dismissible ?? false),
            'show_environment_badge' => (bool) ($policy?->show_environment_badge ?? true),
            'block_writes_in_demo' => (bool) ($policy?->block_writes_in_demo ?? false),
            'short_label' => $mode->shortLabel(),
        ];
    }

    protected function isExemptPath(Request $request, ?SiteModePolicy $policy): bool
    {
        $exempt = [
            'up',
            'site-mode/*',
            'login',
            'login/*',
            'logout',
            'register',
            'register/*',
            'forgot-password',
            'reset-password',
            'reset-password/*',
            'password/*',
            'verify-otp',
            'verify-otp/*',
            'two-factor-challenge',
            'passkeys/*',
            'livewire/*',
            'admin/*',
            'system/*',
            'api/v1/site-mode/*',
            'lang/*',
        ];

        if ($policy && is_array($policy->allowed_routes)) {
            $exempt = array_merge($exempt, $policy->allowed_routes);
        }

        foreach ($exempt as $pattern) {
            if ($request->is(ltrim((string) $pattern, '/'))) {
                return true;
            }
        }

        return false;
    }

    protected function userMatchesAllowedRoles(mixed $user, ?SiteModePolicy $policy): bool
    {
        $allowedRoles = $policy?->allowed_roles;
        if (! is_array($allowedRoles) || empty($allowedRoles)) {
            return false;
        }

        if (method_exists($user, 'hasAnyRole')) {
            return $user->hasAnyRole($allowedRoles);
        }

        return false;
    }

    protected function userMatchesAccessRules(mixed $user, ?SiteModePolicy $policy): bool
    {
        if (! $policy) {
            return false;
        }

        $rules = $policy->accessRules->filter(fn (SiteModeAccessRule $r) => $r->isUsable());

        foreach ($rules as $rule) {
            if ($rule->rule_type === 'user' && (int) $rule->user_id === (int) $user->id) {
                return true;
            }
            if ($rule->rule_type === 'email' && strcasecmp((string) $rule->rule_value, (string) $user->email) === 0) {
                return true;
            }
            if ($rule->rule_type === 'domain' && str_ends_with(strtolower((string) $user->email), '@'.ltrim(strtolower((string) $rule->rule_value), '@'))) {
                return true;
            }
        }

        return false;
    }

    protected function ipMatchesPolicy(string $ip, ?SiteModePolicy $policy): bool
    {
        $ips = is_array($policy?->allowed_ips) ? $policy->allowed_ips : [];

        if ($policy) {
            foreach ($policy->accessRules->where('rule_type', 'ip') as $rule) {
                if ($rule->isUsable()) {
                    $ips[] = $rule->rule_value;
                }
            }
        }

        foreach ($ips as $allowedIp) {
            $allowedIp = trim((string) $allowedIp);
            if ($allowedIp !== '' && IpUtils::checkIp($ip, $allowedIp)) {
                return true;
            }
        }

        return false;
    }
}
