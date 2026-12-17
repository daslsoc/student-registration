<?php

namespace App\Http\Controllers;

use App\Http\Requests\RegistrationRequest;
use App\Mail\JoinWhatsAppGroup;
use App\Mail\RegistrationConfirmation;
use App\Mail\UpdateRegistrationLink;
use App\Models\Child;
use App\Models\ParentModel;
use App\Models\Payment;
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
use Stripe\Stripe;

/**
 * Handles school registration logic: new signups, updates, CSV import, Stripe payments.
 */
class RegistrationController extends Controller
{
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

        // If this email is already on file, don't create a duplicate family.
        // Send them to the "retrieve" flow, which emails a secure link to
        // update their existing registration.
        if ($this->findExistingParentByEmail($request->input('parent1_email'))) {
            return redirect()->route('registration.retrieve')
                ->withInput(['email' => $request->input('parent1_email')])
                ->with('status', 'It looks like you have already registered with this email address. '.
                    'Enter your email below and we will send you a secure link to view or update your details.');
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
            $child = new Child($childData);
            $parent->children()->save($child);

            Log::info("Child created for parent_id={$parent->id}", ['id' => $child->id, 'student_number' => $child->student_number]);
        }

        $price = app(RegistrationFee::class)->dueFor($parent);

        $stripeSession = $this->createStripeSession($parent, $price);

        return redirect($stripeSession->url);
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
        // 1) Generate a random token (length is up to you)
        $paymentToken = Str::random(32);

        // 2) Store it on the parent record, with the amount this session charges,
        // so the success callback records exactly what Stripe was told to take.
        $parent->update(['payment_token' => $paymentToken, 'payment_amount' => $price]);

        // 3) Build the success URL with the single-use token. The amount is
        // intentionally NOT in the URL — handleSuccess recomputes it
        // server-side so it can't be tampered with on the way back.
        $successUrl = route('registration.success', ['parent' => $parent->id]).'?token='.$paymentToken;

        // 4) Set your Stripe API key
        Stripe::setApiKey(config('services.stripe.secret'));

        // 5) Create the session
        $session = Session::create([
            'allowed_payment_method_types' => ['card'],
            'line_items' => [[
                'price_data' => [
                    'currency' => 'aud',
                    'product_data' => [
                        'name' => 'School Registration Payment',
                    ],
                    'unit_amount' => (int) round($price * 100), // cents; Stripe requires an integer
                ],
                'quantity' => 1,
            ]],
            'mode' => 'payment',
            'success_url' => $successUrl,
            'cancel_url' => route('registration.form'),
        ]);

        Log::info("Stripe session created for parent_id={$parent->id} price={$price}");

        return $session;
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

        // 1) Retrieve the token from query string
        $providedToken = $request->query('token');

        // 2) Check if it matches parent->payment_token (constant-time compare)
        if (! $providedToken || ! $parent->payment_token
            || ! hash_equals($parent->payment_token, $providedToken)) {
            // Token is invalid or empty => skip payment creation
            Log::warning('Tried to access the successful payment URL again');

            return redirect()->route('registration.form')
                ->withErrors(['msg' => 'Payment already recorded or not valid.']);
        }

        // 3) If token is valid, create the Payment for the amount stored when
        // the Checkout session was created (never the user-controllable query
        // string). A session opened before that column existed falls back to
        // what the family owes now.
        $payment = Payment::create([
            'parent_id' => $parent->id,
            'amount_paid' => $parent->payment_amount ?? app(RegistrationFee::class)->dueFor($parent),
            'paid_date' => now(),
            'method' => 'online',
            'school_year' => SchoolYear::current(),
        ]);

        // 4) Mark as completed
        $parent->update(['registration_status' => ParentModel::STATUS_COMPLETED]);
        Log::info('Payment recorded', ['id' => $payment->id, 'parent_id' => $payment->parent_id]);

        // 4b) Allocate and enrol every child not yet enrolled this year (all of
        // them on a first payment; only the added ones on a top-up). Admin
        // class overrides on already-enrolled children are kept.
        app(EnrolmentRecorder::class)->enrolUnpaidChildren($parent);

        // 5) Clear the token so it’s single-use
        $parent->update(['payment_token' => null, 'payment_amount' => null]);

        // 6) Send confirmation mail, show success page, etc.
        Mail::to($parent->parent1_email)->send(new RegistrationConfirmation($parent));
        Mail::to($parent->parent1_email)->send(new JoinWhatsAppGroup($parent));

        if ($parent->parent2_email) {
            Mail::to($parent->parent2_email)->send(new RegistrationConfirmation($parent));
            Mail::to($parent->parent2_email)->send(new JoinWhatsAppGroup($parent));
        }

        return view('registration.success', ['parent' => $parent]);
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

        try {
            $parent = ParentModel::where('parent1_email', $request->email)
                ->orWhere('parent2_email', $request->email)
                ->firstOrFail();
        } catch (ModelNotFoundException $e) {
            return back()->withErrors(['msg' => 'Your email address was not found. Please proceed to register by going to the registration page.']);
        }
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

        return back()->with('status', 'A link to update your registration details has been sent to your email.');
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

                // The age entered is the age on 30 April of this school year.
                $childData['age_reference_year'] = SchoolYear::current();

                $child->update($childData);
                Log::info('Child updated', ['id' => $child->id]);
            } else {
                $childData['student_number'] = $this->assignStudentNumber();
                $childData['year_of_first_registration'] = SchoolYear::current();
                $childData['age_reference_year'] = SchoolYear::current();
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
     * After an update: a family that hasn't paid this year goes to Checkout
     * for the full fee. A paid family that added children owes the difference
     * between the fee for the larger family and what it already paid this
     * year: when that is $0 (already on the family rate, or waived) the new
     * children are enrolled straight away, otherwise the family pays the
     * difference first. Until then the new children are not on the roster.
     */
    private function settleAfterUpdate(ParentModel $parent): RedirectResponse
    {
        $recorder = app(EnrolmentRecorder::class);
        $due = app(RegistrationFee::class)->dueFor($parent);

        if ($parent->registration_status !== ParentModel::STATUS_COMPLETED) {
            return redirect($this->createStripeSession($parent, $due)->url);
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
