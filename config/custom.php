<?php

return [
    'school' => [
        'name' => env('SCHOOL_NAME', 'School Name'),
        'email' => env('SCHOOL_EMAIL'),
        'orientation_day' => env('ORIENTATION_DAY'),
        'minimum_child_age' => env('MINIMUM_CHILD_AGE'),
        // Fallback school year when none is stored by school:start-year. See App\Support\SchoolYear.
        'year' => env('SCHOOL_YEAR'),
    ],
    'pricing' => [
        'single_child' => env('SINGLE_CHILD_COST'),
        'multiple_children' => env('MULTIPLE_CHILDREN_COST'),
    ],
    'contacts' => [
        // Who families are pointed at for tea-roster swaps and queries.
        // Deployment config, not code: set these in .env. Left unset, the
        // guidelines name nobody and refer to "the tea roster coordinator"
        // instead, so a fresh clone carries no one's personal details.
        'tea_roster_name' => env('TEA_ROSTER_CONTACT_NAME'),
        'tea_roster_phone' => env('TEA_ROSTER_CONTACT_PHONE'),
    ],
    'socials' => [
        'whatsapp_join_url' => env('WHATSAPP_JOIN_URL'),
    ],
    'tracking' => [
        'google_analytics_id' => env('GOOGLE_ANALYTICS_ID'),
        // Allowlist of route names that may load analytics: public pages whose
        // URL carries no token and no personal data. Everything else (update
        // links, enrolment, success, admin, login, passwords) never loads it.
        'analytics_routes' => ['home', 'guidelines', 'help', 'registration.form', 'registration.retrieve'],
    ],
    // mysqldump binary used by school:start-year for the pre-roll-over SQL backup.
    'mysqldump_path' => env('MYSQLDUMP_PATH', 'mysqldump'),
];
