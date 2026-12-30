<?php

namespace App\Http\Controllers;

use App\Models\ParentModel;
use App\Models\RosterAvailability;
use App\Services\RegistrationFee;
use App\Services\TeaRosterClient;
use App\Support\SchoolYear;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Steps 2 and 3 of enrolling (2027 proposal): tea-roster availability, then
 * review and pay. Step 1 is the details form (RegistrationController). Every
 * step is reached through the family's update link token, so a new family is
 * given one when it registers.
 *
 * Only a family that hasn't paid this year goes through these steps; a paid
 * family changing details stays on step 1 (adding a child there may still
 * cost the difference, see RegistrationController::settleAfterUpdate).
 */
class EnrolmentWizardController extends Controller
{
    public function __construct(private TeaRosterClient $teaRoster) {}

    public function showTeaRoster(string $token): View|RedirectResponse
    {
        $parent = ParentModel::forUpdateToken($token);
        if ($redirect = $this->guard($parent)) {
            return $redirect;
        }

        $offer = $this->offer();

        // tea-roster not set up, unreachable with nothing cached, or no dates
        // yet: enrolment carries on without this step.
        if ($offer === null || $offer['dates'] === []) {
            return redirect()->route('enrol.review', $token);
        }

        $year = SchoolYear::current();

        return view('registration.tea_roster', [
            'parent' => $parent,
            'token' => $token,
            'dates' => $offer['dates'],
            'minimum' => $this->minimumFor($offer),
            'answers' => $parent->rosterAvailability()->where('school_year', $year)->get()
                ->mapWithKeys(fn (RosterAvailability $a) => [$a->roster_date->toDateString() => $a->response]),
            'note' => $parent->roster_note_year === $year ? $parent->roster_note : null,
        ]);
    }

    public function saveTeaRoster(Request $request, string $token): RedirectResponse
    {
        $parent = ParentModel::forUpdateToken($token);
        if ($redirect = $this->guard($parent)) {
            return $redirect;
        }

        $offer = $this->offer();
        if ($offer === null || $offer['dates'] === []) {
            return redirect()->route('enrol.review', $token);
        }

        $data = $request->validate([
            'answers' => ['array'],
            'answers.*' => ['nullable', 'in:yes,no'],
            'none_work' => ['nullable', 'boolean'],
            'note' => ['nullable', 'required_if:none_work,1', 'string', 'min:5', 'max:500'],
        ], [
            'note.required_if' => 'Please tell us why none of the dates work, so the tea-roster team can help.',
        ]);

        $answers = collect($data['answers'] ?? [])->filter();
        $openDates = collect($offer['dates'])->where('open', true)->pluck('date');
        $noneWork = (bool) ($data['none_work'] ?? false);

        if (! $noneWork) {
            $unanswered = $openDates->reject(fn ($date) => $answers->has($date));
            if ($unanswered->isNotEmpty()) {
                throw ValidationException::withMessages(['answers' => 'Please answer every date: Yes or No.']);
            }

            $needed = min($this->minimumFor($offer), $openDates->count());
            $yes = $openDates->filter(fn ($date) => $answers->get($date) === RosterAvailability::YES)->count();
            if ($yes < $needed) {
                throw ValidationException::withMessages(['answers' => $needed === 1
                    ? 'Please choose at least one date you can help on. You will only be rostered on one.'
                    : "Please choose at least {$needed} dates you can help on. You will only be rostered on one of them."]);
            }
        }

        $year = SchoolYear::current();
        $offered = collect($offer['dates'])->pluck('date');

        DB::transaction(function () use ($parent, $year, $answers, $offered, $noneWork, $data) {
            foreach ($answers->only($offered->all()) as $date => $response) {
                RosterAvailability::query()->updateOrCreate(
                    ['parent_id' => $parent->id, 'school_year' => $year, 'roster_date' => $date],
                    ['response' => $response, 'responded_at' => now()],
                );
            }

            $parent->update($noneWork
                ? ['roster_note' => trim($data['note']), 'roster_note_year' => $year]
                : ['roster_note' => null, 'roster_note_year' => null]);
        });

        Log::info('Tea-roster availability saved at enrolment', ['parent_id' => $parent->id, 'answers' => $answers->count(), 'none_work' => $noneWork]);

        return redirect()->route('enrol.review', $token);
    }

    public function showReview(string $token): View|RedirectResponse
    {
        $parent = ParentModel::forUpdateToken($token);
        if ($redirect = $this->guard($parent)) {
            return $redirect;
        }

        $year = SchoolYear::current();
        $offer = $this->offer();

        return view('registration.review', [
            'parent' => $parent->load('children'),
            'token' => $token,
            'amount' => app(RegistrationFee::class)->dueFor($parent),
            'rosterStep' => $offer !== null && $offer['dates'] !== [],
            'yesDates' => $parent->rosterAvailability()->where('school_year', $year)
                ->where('response', RosterAvailability::YES)->orderBy('roster_date')->get(),
            'note' => $parent->roster_note_year === $year ? $parent->roster_note : null,
        ]);
    }

    public function pay(string $token): RedirectResponse
    {
        $parent = ParentModel::forUpdateToken($token);
        if ($redirect = $this->guard($parent)) {
            return $redirect;
        }

        $amount = app(RegistrationFee::class)->dueFor($parent);

        return redirect(app(RegistrationController::class)->createStripeSession($parent, $amount)->url);
    }

    /** An expired link, or a family that has already paid this year, leaves the wizard. */
    private function guard(?ParentModel $parent): ?RedirectResponse
    {
        if ($parent === null) {
            return redirect()->route('registration.retrieve')->withErrors(['msg' => 'That link has expired. Enter your email and we will send you a new one.']);
        }

        if ($parent->isPaidThisYear()) {
            return redirect()->route('registration.update', $parent->update_token)
                ->with('status', 'You are already enrolled for '.SchoolYear::current().'.');
        }

        return null;
    }

    private function offer(): ?array
    {
        return $this->teaRoster->dates(SchoolYear::current());
    }

    private function minimumFor(array $offer): int
    {
        return max(1, (int) ($offer['min_available'] ?? 1));
    }
}
