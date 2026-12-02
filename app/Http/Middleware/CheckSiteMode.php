<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use App\Models\SiteModeLog;
use App\Services\SiteModeService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckSiteMode
{
    public function __construct(
        protected SiteModeService $siteModeService
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $evaluation = $this->siteModeService->evaluate($request);

        view()->share('siteModeContext', $evaluation);
        $request->attributes->set('site_mode_context', $evaluation);

        if (! $evaluation['allowed']) {
            SiteModeLog::record(
                eventType: 'access_denied',
                mode: $evaluation['mode']->value,
                policyId: $evaluation['policy']?->id,
                description: $evaluation['restriction_reason'] ?? 'Access restricted by active site mode policy.'
            );

            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'SITE_MODE_RESTRICTED',
                    'mode' => $evaluation['mode']->value,
                    'app_env' => $evaluation['app_env'],
                    'message' => $evaluation['restriction_reason'] ?? __('Access is restricted in the current site mode.'),
                ], 403);
            }

            return response()
                ->view('errors.restricted-mode', [
                    'context' => $evaluation,
                    'appName' => Setting::get('general.site_name') ?: Setting::appName(),
                ], 403)
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate')
                ->header('X-Site-Mode', $evaluation['mode']->value)
                ->header('X-App-Environment', $evaluation['app_env']);
        }

        if ($evaluation['write_blocked']) {
            SiteModeLog::record(
                eventType: 'write_blocked',
                mode: $evaluation['mode']->value,
                policyId: $evaluation['policy']?->id,
                description: "Write operation ({$request->method()}) blocked in Demo mode."
            );

            $message = __('Demo Mode is read-only. Modifications are disabled.');

            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'DEMO_WRITE_BLOCKED',
                    'mode' => $evaluation['mode']->value,
                    'message' => $message,
                ], 403);
            }

            return back()->with('error', $message);
        }

        $response = $next($request);

        $response->headers->set('X-Site-Mode', $evaluation['mode']->value);
        $response->headers->set('X-App-Environment', $evaluation['app_env']);

        return $response;
    }
}
