<?php

namespace App\Http\Middleware;

use App\Services\TwoFactor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Two-factor gate for every admin page (OPS-11). Runs after `auth` and
 * EnsureUserIsActive on the whole admin group, so no admin route can miss it.
 *
 *  - Password accepted but no code yet: only the code page (outside this
 *    group) and logout work, so send them there.
 *  - The role needs 2FA and it isn't on: only the two-factor settings page
 *    works until it is. Checked on every request, not only at sign-in, so
 *    a "remember me" session or a role change is caught too.
 */
class EnsureTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        if ($user === null) {
            return $next($request);
        }

        if ($request->session()->get(TwoFactor::SESSION_PENDING)) {
            return redirect()->route('two-factor.challenge');
        }

        if (! TwoFactor::isEnabled($user) && TwoFactor::isRequired($user) && ! $request->routeIs('two-factor.settings*')) {
            return redirect()->route('two-factor.settings')
                ->with('status', 'Your role needs two-factor sign-in. Set it up to continue.');
        }

        return $next($request);
    }
}
