<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\View\View;

class SecurityController extends Controller
{
    public function __invoke(Request $request): View
    {
        $user = $request->user();
        $status = session('status');

        // Recovery codes are shown once: right after 2FA is confirmed or the codes are regenerated.
        $showCodes = in_array($status, ['two-factor-authentication-confirmed', 'recovery-codes-generated'], true);

        return view('security', [
            'user' => $user,
            'pendingSetup' => $user->two_factor_secret !== null && $user->two_factor_confirmed_at === null,
            'recoveryCodes' => $showCodes && $user->two_factor_recovery_codes ? $user->recoveryCodes() : [],
        ]);
    }
}
