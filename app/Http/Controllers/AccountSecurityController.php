<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

class AccountSecurityController extends Controller
{
    public function __invoke(Request $request): View
    {
        $user = $request->user();
        $recoveryCodes = [];

        if ($user->two_factor_secret && $user->two_factor_confirmed_at) {
            try {
                $recoveryCodes = $user->recoveryCodes();
            } catch (Throwable) {
                $recoveryCodes = [];
            }
        }

        return view('auth.account-security', [
            'user' => $user,
            'recoveryCodes' => $recoveryCodes,
        ]);
    }
}
