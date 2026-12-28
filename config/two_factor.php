<?php

/*
 * Two-factor sign-in (OPS-11), the same design as pebl (TRANSCO-12): TOTP
 * with any authenticator app. See App\Services\TwoFactor and the admin help
 * page "Two-factor sign-in".
 */

return [

    // Users whose role holds any of these permissions must turn two-factor
    // sign-in on before they can use the admin pages; everyone else may turn
    // it on from the admin menu. TWO_FACTOR_REQUIRED_FOR_ADMINS=false switches
    // the requirement off (the Dusk stack does).
    'required_for_admins' => (bool) env('TWO_FACTOR_REQUIRED_FOR_ADMINS', true),
    'required_atoms' => ['manage_users', 'manage_roles'],

    // Every account sees children's details and medical notes, so the school
    // may want everyone on it: TWO_FACTOR_REQUIRED_FOR_EVERYONE=true.
    'required_for_everyone' => (bool) env('TWO_FACTOR_REQUIRED_FOR_EVERYONE', false),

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
