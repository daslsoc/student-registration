<?php

/*
 * Two-factor sign-in (OPS-11), the same design as pebl (TRANSCO-12): TOTP
 * with any authenticator app. See App\Services\TwoFactor and the admin help
 * page "Two-factor sign-in".
 */

return [

    // Every staff account sees children's details and medical notes, so
    // every account must turn two-factor sign-in on before it can use the
    // admin pages (decided 28 Dec 2026). TWO_FACTOR_REQUIRED_FOR_EVERYONE=false
    // narrows that to roles holding required_atoms.
    'required_for_everyone' => (bool) env('TWO_FACTOR_REQUIRED_FOR_EVERYONE', true),

    // With the above off: roles holding any of these must have it on; others
    // may turn it on from the admin menu. TWO_FACTOR_REQUIRED_FOR_ADMINS=false
    // also drops this (the Dusk stack switches both off).
    'required_for_admins' => (bool) env('TWO_FACTOR_REQUIRED_FOR_ADMINS', true),
    'required_atoms' => ['manage_users', 'manage_roles'],

    // Wrong codes in a row before the half-signed-in session is ended.
    'max_attempts' => 5,

    // Wrong codes per account, across sessions, before the code page refuses
    // that account for lockout_minutes. Signing in again doesn't reset it, so
    // someone holding the password can't keep guessing.
    'account_max_failures' => 10,
    'lockout_minutes' => 15,

    // One-use backup codes shown once at enrolment.
    'recovery_codes' => 8,
];
