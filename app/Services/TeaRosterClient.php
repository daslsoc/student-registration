<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Reads the Term 1–2 roster dates from tea-roster while a family enrols
 * (GET /api/enrolment/roster-dates). The only class here that talks to it.
 *
 * Enrolment must never depend on tea-roster being up: a good answer is cached
 * for an hour and also kept as the last good copy. When tea-roster can't be
 * reached, the last good copy is used; with none at all, dates() returns null
 * and the wizard lets the parent continue without the tea-roster step.
 */
class TeaRosterClient
{
    private const FRESH_SECONDS = 3600;

    /**
     * @return array{min_available: int, dates: array<int, array{date: string, term: ?int, required_families: int, allocated: int, open: bool}>}|null
     */
    public function dates(int $schoolYear): ?array
    {
        $url = (string) config('services.tea_roster.url');
        $token = (string) config('services.tea_roster.enrolment_token');

        if ($url === '' || $token === '') {
            return null; // not set up: enrolment works without the step
        }

        $fresh = "tea-roster:dates:{$schoolYear}";
        $lastGood = "tea-roster:dates:{$schoolYear}:last-good";

        $cached = Cache::get($fresh);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::baseUrl(rtrim($url, '/'))
                ->withToken($token)
                ->acceptJson()
                ->connectTimeout(2)
                ->timeout(5)
                ->get('/api/enrolment/roster-dates', [
                    'year' => $schoolYear,
                    'terms' => (string) config('services.tea_roster.terms', '1,2'),
                ]);

            $dates = $response->successful() ? $response->json('dates') : null;

            if (is_array($dates)) {
                $data = ['min_available' => max(1, (int) $response->json('min_available', 1)), 'dates' => $dates];
                Cache::put($fresh, $data, self::FRESH_SECONDS);
                Cache::forever($lastGood, $data);

                return $data;
            }

            Log::warning('tea-roster dates: unexpected response', ['status' => $response->status()]);
        } catch (ConnectionException $e) {
            Log::warning('tea-roster dates: unreachable', ['error' => $e->getMessage()]);
        }

        $fallback = Cache::get($lastGood);

        return is_array($fallback) ? $fallback : null;
    }
}
