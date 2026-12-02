<?php

namespace App\Http\Controllers;

use App\Services\SiteModeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class SiteModeAccessController extends Controller
{
    public function unlock(Request $request, SiteModeService $siteModeService): RedirectResponse
    {
        $validated = $request->validate([
            'access_code' => ['required', 'string', 'max:120'],
        ]);

        if ($siteModeService->verifyAccessCode($validated['access_code'])) {
            return redirect()->intended('/')->with('status', __('Access granted for the current session.'));
        }

        return back()->withErrors([
            'access_code' => __('Invalid or expired invite code / bypass token.'),
        ]);
    }

    public function lock(SiteModeService $siteModeService): RedirectResponse
    {
        $siteModeService->revokeBypassSession();

        return redirect('/')->with('status', __('Preview access session locked.'));
    }
}
