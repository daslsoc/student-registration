<?php

use App\Http\Controllers\Api\ChangesController;
use App\Http\Controllers\Api\ParentsController;
use App\Http\Middleware\VerifyApiToken;
use Illuminate\Support\Facades\Route;

/*
| Integration API. Every route here is behind VerifyApiToken (a per-consumer
| Bearer token) and lightly throttled. Each route names the one consumer whose
| token may call it. It exposes family PII, so nothing here may be public.
*/

Route::middleware('throttle:60,1')->group(function () {
    // Paid students + their class allocations — consumed by student-attendance.
    Route::get('/integration/changes', [ChangesController::class, 'index'])
        ->middleware(VerifyApiToken::class.':attendance')
        ->name('api.integration.changes');

    // Parent/guardian contacts — consumed by tea-roster for the tea roster.
    Route::get('/integration/parents', [ParentsController::class, 'index'])
        ->middleware(VerifyApiToken::class.':tea-roster')
        ->name('api.integration.parents');
});
