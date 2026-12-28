<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\AuthController;
use App\Http\Controllers\Controller;
use App\Services\TwoFactor;
use App\Support\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * The second step of sign-in (OPS-11). AuthController marks the session
 * two_factor.pending for a user with 2FA on; EnsureTwoFactor then keeps that
 * session off every admin page until a code from the user's authenticator
 * app (or a recovery code) is accepted here.
 */
class TwoFactorChallengeController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        if (! $request->session()->get(TwoFactor::SESSION_PENDING)) {
            return redirect()->to(AuthController::landingPath(Auth::user()));
        }

        return view('auth.two-factor-challenge');
    }

    public function verify(Request $request): RedirectResponse
    {
        if (! $request->session()->get(TwoFactor::SESSION_PENDING)) {
            return redirect()->to(AuthController::landingPath(Auth::user()));
        }

        $user = Auth::user();
        $method = TwoFactor::verify($user, (string) $request->input('code', ''));

        if ($method === null) {
            $attempts = (int) $request->session()->get(TwoFactor::SESSION_ATTEMPTS, 0) + 1;
            $request->session()->put(TwoFactor::SESSION_ATTEMPTS, $attempts);
            ActivityLogger::adminAction('auth.2fa.failure', "Wrong two-factor code ({$attempts})", $user);
            Log::warning('two-factor code failed', ['user_id' => $user->id, 'ip' => $request->ip()]);

            if ($attempts >= (int) config('two_factor.max_attempts', 5)) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')->with('status', 'Too many wrong codes. Sign in again.');
            }

            return back()->withErrors(['code' => 'That code is not right. Type the newest code from your authenticator app.']);
        }

        $remember = (bool) $request->session()->get(TwoFactor::SESSION_REMEMBER);
        $request->session()->forget([TwoFactor::SESSION_PENDING, TwoFactor::SESSION_ATTEMPTS, TwoFactor::SESSION_REMEMBER]);
        // A fresh session id now that sign-in is complete.
        $request->session()->migrate(true);
        if ($remember) {
            // Held back at the password step so the cookie can't skip the code.
            Auth::login($user, true);
        }
        ActivityLogger::adminAction('auth.2fa.success', 'Signed in with two-factor ('.$method.')', $user);

        $redirect = redirect()->intended(AuthController::landingPath($user));
        if ($method === 'recovery') {
            $left = TwoFactor::recoveryCodesLeft($user);
            $redirect->with('status', "You signed in with a recovery code. {$left} left. Set up two-factor sign-in again if you lost your phone.");
        }

        return $redirect;
    }
}
