<?php

namespace App\Http\Controllers;

use App\Http\Requests\RegistrationRequest;
use App\Mail\UpdateRegistrationLink;
use App\Models\Child;
use App\Models\ParentModel;
use App\Services\CheckoutPayments;
use App\Services\EnrolmentRecorder;
use App\Services\RegistrationFee;
use App\Services\StudentNumbers;
use App\Support\SchoolYear;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\View\View;
use League\Csv\Reader;
use League\Csv\Statement;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiErrorException;

/**
 * Handles school registration logic: new signups, updates, CSV import, Stripe payments.
 */
class RegistrationController extends Controller
{
    /** Shown whether or not an email is on file, so neither form reveals who is registered. */
    private const LINK_SENT_MESSAGE = 'If that email address is registered, a link to update your details is on its way. '.
        'Nothing after a few minutes? Check your spam folder, or register as a new family.';

    /**
     * Retrieve the next student number from the tracker.
     *
     * @return int
     */
    private function assignStudentNumber()
    {
        return app(StudentNumbers::class)->next();
    }

    /**
     * Show the school registration form for a new parent/child record.
     *
     * @return View
     */
    public function showRegistrationForm()
    {
        return view('registration.form');
    }

    /**
     * Handle new registrations, saving the parent, children, and redirect to Stripe.
     *
     * @return RedirectResponse
     */
    public function handleRegistration(RegistrationRequest $request)
    {
        $validated = $request->validated();

        // If this email is already on file, don't create a duplicate family:
        // email the family their secure update link and show the retrieve
        // page's own neutral message, which never says who is registered.
        $existing = $this->findExistingParentByEmail($request->input('parent1_email'));
        if ($existing) {
            $this->emailUpdateLink($existing);

            return redirect()->route('registration.retrieve')
                ->with('status', self::LINK_SENT_MESSAGE);
        }

        $data = $request->only([
            'parent1_first_name', 'parent1_last_name', 'parent1_email', 'parent1_phone',
            'parent2_first_name', 'parent2_last_name', 'parent2_email', 'parent2_phone',
            'emergency_contact_name', 'emergency_contact_phone', 'relationship_to_family',
            'postcode', 'guidelines_accepted',
        ]);
        $data['registration_status'] = ParentModel::STATUS_PENDING;
        $parent = ParentModel::create($data);

        Log::info('New parent registered', ['id' => $parent->id]);

        foreach ($validated['children'] as $childData) {
            $childData['student_number'] = $this->assignStudentNumber();
            $childData['year_of_first_registration'] = SchoolYear::current();
            $childData['age_reference_year'] = SchoolYear::current();
            $childData['grade_confirmed_year'] = SchoolYear::current();
            $child = new Child($childData);
            $parent->children()->save($child);

            Log::info("Child created for parent_id={$parent->id}", ['id' => $child->id, 'student_number' => $child->student_number]);
        }

        // On to step 2 (tea-roster availability), then review and pay. The
        // steps run on the family's update link, so give them one now.
        return redirect()->route('enrol.tea_roster', $parent->issueUpdateToken());
    }

    /**
     * Find an existing parent record matching the given email in either the
     * parent1 or parent2 column. Returns null when no family is on file.
     */
    private function findExistingParentByEmail(?string $email): ?ParentModel
    {
        if (! $email) {
            return null;
        }

        return ParentModel::where('parent1_email', $email)
            ->orWhere('parent2_email', $email)
            ->first();
    }

    /**
     * Create Stripe checkout session.
     *
     * @param  int|float  $price
     * @return Session
     */
    public function createStripeSession(ParentModel $parent, $price)
    {
        return app(CheckoutPayments::class)->start($parent, (float) $price);
    }

    /**
     * Once Stripe payment is successful, record payment, send email, show success page.
     *
     * @param  int  $parentId
     * @return \Illuminate\Contracts\View\View
     */
    public function handleSuccess(Request $request, $parentId)
    {
        $parent = ParentModel::findOrFail($parentId);
        $sessionId = (string) $request->query('session_id', '');

        // Stripe is the proof of payment, not this URL: ask Stripe about the
        // session, and only for a session that belongs to this family.
        if (! str_starts_with($sessionId, 'cs_')) {
            return $this->paymentNotConfirmed($parent, 'no session');
        }

        $checkout = app(CheckoutPayments::class);

        try {
            $session = $checkout->retrieve($sessionId);
        } catch (ApiErrorException $e) {
            Log::warning('Could not retrieve Checkout session', ['parent_id' => $parent->id, 'error' => $e->getMessage()]);

            return $this->paymentNotConfirmed($parent, 'stripe error');
        }

        if ((string) $session->client_reference_id !== (string) $parent->id) {
            return $this->paymentNotConfirmed($parent, 'session belongs to another family');
        }

        // Records the payment, or does nothing if the webhook got there first.
        if ($checkout->record($session) === null) {
            return $this->paymentNotConfirmed($parent, 'not paid');
        }

        return view('registration.success', ['parent' => $parent->fresh()]);
    }

    private function paymentNotConfirmed(ParentModel $parent, string $reason): RedirectResponse
    {
        Log::warning('Success page without a confirmed payment', ['parent_id' => $parent->id, 'reason' => $reason]);

        return redirect()->route('registration.form')->withErrors(['msg' => 'We could not confirm your payment. '.
            'If you were charged, your registration will be confirmed by email shortly; otherwise please try again.']);
    }

    /**
     * Show the form for retrieving existing registration via parent email.
     *
     * @return View
     */
    public function showRetrieveDetailsForm()
    {
        return view('registration.retrieve');
    }

    /**
     * Send an update link to either parent's email for re-registration or updates.
     *
     * @return RedirectResponse
     */
    public function sendUpdateLink(Request $request)
    {
        $request->validate(['email' => 'required|email']);

        // The same answer whether or not the email is on file, so this page
        // can't be used to find out who is registered.
        $sent = back()->with('status', self::LINK_SENT_MESSAGE);

        $parent = ParentModel::where('parent1_email', $request->email)
            ->orWhere('parent2_email', $request->email)
            ->first();

        if ($parent === null) {
            Log::info('Update link requested for an email not on file');

            return $sent;
        }

        $this->emailUpdateLink($parent);

        return $sent;
    }

    /** Give the family a fresh update link and email it to both parents. */
    private function emailUpdateLink(ParentModel $parent): void
    {
        $token = Str::random(64);
        $expiration = now()->addHours(config('auth.registration_link_expiration', 4));

        $parent->update([
            'update_token' => $token,
            'token_expires_at' => $expiration,
        ]);

        $url = URL::temporarySignedRoute(
            'registration.update',
            $expiration,
            ['token' => $token]
        );

        // Do NOT log $url — it embeds the single-use update token.
        Log::info("Update link generated for parent_id={$parent->id}");

        Mail::to($parent->parent1_email)->send(new UpdateRegistrationLink($url));
        if ($parent->parent2_email) {
            Mail::to($parent->parent2_email)->send(new UpdateRegistrationLink($url));
        }
    }

    /**
     * Show the update form once the user clicks on the unique link.
     *
     * @param  string  $token
     * @return View
     */
    public function showUpdateForm($token)
    {
        try {
            $parent = ParentModel::where('update_token', $token)
                ->where('token_expires_at', '>', now())
                ->firstOrFail();
        } catch (ModelNotFoundException $e) {
            return redirect()->route('registration.retrieve')->withErrors(['msg' => 'That link has expired. Make sure you have clicked on the latest email or else enter your email and try again.']);
        }

        return view('registration.update', ['parent' => $parent]);
    }

    /**
     * Handle update of existing registration, possibly with new children, then pay again.
     *
     * @param  string  $token
     * @return RedirectResponse
     */
    public function handleUpdate(RegistrationRequest $request, $token)
    {
        try {
            $parent = ParentModel::where('update_token', $token)
                ->where('token_expires_at', '>', now())
                ->firstOrFail();
        } catch (ModelNotFoundException $e) {
            return redirect()->route('registration.retrieve')->withErrors(['msg' => 'That link has expired. Make sure you have clicked on the latest email or else enter your email and try again.']);
        }

        $validated = $request->validated();

        $parent->update($request->only([
            'parent1_first_name',
            'parent1_last_name',
            'parent1_email',
            'parent1_phone',
            'parent2_first_name',
            'parent2_last_name',
            'parent2_email',
            'parent2_phone',
            'emergency_contact_name',
            'emergency_contact_phone',
            'relationship_to_family',
            'postcode',
            'guidelines_accepted',
        ]));

        Log::info('Parent updated via update form', ['id' => $parent->id]);

        $existingChildren = $parent->children()->get();
        $existingChildIds = $existingChildren->pluck('id')->toArray();
        $updatedChildIds = collect($validated['children'])->pluck('id')->toArray();

        // Update or create children
        foreach ($validated['children'] as $childData) {
            if (isset($childData['id']) && in_array($childData['id'], $existingChildIds)) {
                $child = Child::find($childData['id']);

                // Ensure photography_allowed is set to false if not present
                if (! isset($childData['photography_allowed'])) {
                    $childData['photography_allowed'] = '';
                }

                // The first-registration year drives the years-attended history,
                // so a parent can't change it once the child is on file.
                unset($childData['year_of_first_registration']);

                // The age and grade entered are for this school year.
                $childData['age_reference_year'] = SchoolYear::current();
                $childData['grade_confirmed_year'] = SchoolYear::current();

                $child->update($childData);
                Log::info('Child updated', ['id' => $child->id]);
            } else {
                $childData['student_number'] = $this->assignStudentNumber();
                $childData['year_of_first_registration'] = SchoolYear::current();
                $childData['age_reference_year'] = SchoolYear::current();
                $childData['grade_confirmed_year'] = SchoolYear::current();
                $child = new Child($childData);
                $parent->children()->save($child);

                Log::info("New child added to parent_id={$parent->id}", ['id' => $child->id, 'student_number' => $child->student_number]);
            }
        }

        // Delete removed children. This is a soft delete (Child uses SoftDeletes),
        // so the child's enrolment history survives.
        foreach ($existingChildren as $child) {
            if (! in_array($child->id, $updatedChildIds)) {
                $child->delete();
            }
        }

        return $this->settleAfterUpdate($parent);
    }

    /**
     * After an update: a family that hasn't paid this year goes on to the
     * tea-roster step, then review, then Checkout for the full fee. A paid family that added children owes the difference
     * between the fee for the larger family and what it already paid this
     * year: when that is $0 (already on the family rate, or waived) the new
     * children are enrolled straight away, otherwise the family pays the
     * difference first. Until then the new children are not on the roster.
     */
    private function settleAfterUpdate(ParentModel $parent): RedirectResponse
    {
        $recorder = app(EnrolmentRecorder::class);
        $due = app(RegistrationFee::class)->dueFor($parent);

        // Not enrolled this year yet: on to step 2 (tea-roster), then review and pay.
        if ($parent->registration_status !== ParentModel::STATUS_COMPLETED) {
            return redirect()->route('enrol.tea_roster', $parent->update_token);
        }

        if ($recorder->unenrolledChildren($parent)->isEmpty()) {
            return back()->with('status', 'Your details have been updated.');
        }

        if ($due <= 0) {
            $enrolled = $recorder->enrolUnpaidChildren($parent);
            Log::info('Added children enrolled at no extra cost', ['parent_id' => $parent->id, 'children' => $enrolled->pluck('id')]);

            return back()->with('status', 'Your details have been updated, and the new '.
                str('child')->plural($enrolled->count()).' '.($enrolled->count() === 1 ? 'is' : 'are').
                ' enrolled at no extra cost.');
        }

        Log::info('Top-up payment started for added children', ['parent_id' => $parent->id, 'amount' => $due]);

        return redirect($this->createStripeSession($parent, $due)->url);
    }

    /**
     * Show CSV import form for admin.
     *
     * @return View
     */
    public function showImportCsvForm()
    {
        return view('registration.import');
    }

    /**
     * Handle CSV import of parent and up to 4 children columns.
     *
     * @return RedirectResponse
     */
    public function handleCsvImport(Request $request)
    {
        $request->validate([
            'csv_file' => 'required|file|mimes:csv,txt|max:5120',
            'default_registration_year' => 'required|integer|min:1900|max:'.SchoolYear::current(),
        ]);

        $path = $request->file('csv_file')->getRealPath();
        $csv = Reader::createFromPath($path, 'r');
        $csv->setHeaderOffset(0);

        $records = Statement::create()->process($csv);

        // All or nothing: a student number already in use (unique index) rolls
        // the whole file back instead of leaving half a family imported.
        try {
            DB::transaction(fn () => $this->importRecords($records, (int) $request->input('default_registration_year')));
        } catch (UniqueConstraintViolationException $e) {
            Log::warning('CSV import rolled back: duplicate student number');

            return back()->withErrors(['csv_file' => 'A student number in the file is already in use (or appears twice). Nothing was imported.']);
        }

        // Imported numbers must never be handed out again.
        app(StudentNumbers::class)->catchUp();

        return back()->with('status', 'CSV data has been successfully imported!');
    }

    /** @param  iterable<array<string,string>>  $records */
    private function importRecords(iterable $records, int $defaultRegistrationYear): void
    {
        foreach ($records as $record) {
            $parent = ParentModel::create([
                'parent1_first_name' => $record['Parent1FirstName'],
                'parent1_last_name' => $record['Parent1LastName'],
                'parent1_email' => $record['Parent1Email'],
                'parent1_phone' => $record['Parent1Phone'],
                'parent2_first_name' => $record['Parent2FirstName'],
                'parent2_last_name' => $record['Parent2LastName'],
                'parent2_email' => $record['Parent2Email'],
                'parent2_phone' => $record['Parent2Phone'],
                'emergency_contact_name' => $record['EmergencyContactName'],
                'emergency_contact_phone' => $record['EmergencyContactPhone'],
                'relationship_to_family' => $record['RelationshipToFamily'],
                'postcode' => $record['Postcode'],
                'guidelines_accepted' => false,
            ]);

            Log::info('CSV Import: Parent created', ['id' => $parent->id]);

            for ($i = 1; $i <= 4; $i++) {
                if (! empty($record["Child{$i}FirstName"])) {
                    $childData = [
                        'first_name' => $record["Child{$i}FirstName"],
                        'last_name' => $record["Child{$i}LastName"],
                        'gender' => $record["Child{$i}Gender"],
                        // Age on 30 April of the current school year.
                        'age_at_april' => filled($record["Child{$i}AgeAtApril"] ?? null) ? (int) $record["Child{$i}AgeAtApril"] : null,
                        'age_reference_year' => SchoolYear::current(),
                        'residency_status' => $record["Child{$i}ResidencyStatus"],
                        'day_school_name' => $record["Child{$i}DaySchoolName"],
                        'day_school_year' => $record["Child{$i}DaySchoolYear"],
                        'allergies' => $record["Child{$i}Allergies"],
                        'special_needs' => $record["Child{$i}SpecialNeeds"],
                        // A blank number gets the next one.
                        'student_number' => filled($record["Child{$i}StudentNumber"] ?? null)
                            ? (int) $record["Child{$i}StudentNumber"]
                            : app(StudentNumbers::class)->next(),
                        'year_of_first_registration' => $defaultRegistrationYear,
                        'photography_allowed' => filter_var($record["Child{$i}PhotographyAllowed"], FILTER_VALIDATE_BOOLEAN),
                    ];
                    $child = $parent->children()->create($childData);

                    Log::info('CSV Import: Child created', ['id' => $child->id, 'student_number' => $child->student_number]);
                }
            }
        }
    }
}
