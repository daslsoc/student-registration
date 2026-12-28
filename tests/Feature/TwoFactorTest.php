<?php

namespace Tests\Feature;

use App\Models\ActivityLogEntry;
use App\Models\User;
use App\Services\TwoFactor;
use App\Support\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Two-factor sign-in (OPS-11), the same design as pebl's TRANSCO-12.
 */
class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // phpunit.xml switches the requirement off for every other test. Most
        // tests here use the admins-only setting so they can also cover a
        // user who may turn it off; the everyone default has its own test.
        config(['two_factor.required_for_admins' => true, 'two_factor.required_for_everyone' => false]);
    }

    /** A user with two-factor on; returns [user, secret, recovery codes]. */
    private function enrolled(array $atoms = []): array
    {
        $user = $atoms ? User::factory()->withAtoms($atoms)->create() : User::factory()->create();
        $secret = TwoFactor::begin($user);
        $codes = TwoFactor::confirm($user, Totp::code($secret, $this->step()));

        return [$user->fresh(), $secret, $codes];
    }

    private function step(int $offset = 0): int
    {
        return intdiv(time(), 30) + $offset;
    }

    /** Sign in with the password; the factory password is "password". */
    private function signIn(User $user, bool $remember = false)
    {
        return $this->post(route('login.submit'), array_filter([
            'email' => $user->email,
            'password' => 'password',
            'remember' => $remember ? 'on' : null,
        ]));
    }

    public function test_an_administrator_without_it_must_set_it_up_before_any_admin_page(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->get(route('admin.parent_student_list'))
            ->assertRedirect(route('two-factor.settings'));
        $this->actingAs($admin)->get(route('two-factor.settings'))
            ->assertOk()->assertSee('Your role needs it');
    }

    public function test_by_default_every_staff_account_must_have_it(): void
    {
        // phpunit.xml sets the variable, so read the file's own default.
        $this->assertStringContainsString("env('TWO_FACTOR_REQUIRED_FOR_EVERYONE', true)", file_get_contents(base_path('config/two_factor.php')));

        config(['two_factor.required_for_everyone' => true]);
        $viewer = User::factory()->withAtoms(['view_registrations'])->create();
        $this->actingAs($viewer)->get(route('admin.parent_student_list'))
            ->assertRedirect(route('two-factor.settings'));
    }

    public function test_with_the_admins_only_setting_other_roles_are_not_forced(): void
    {
        $viewer = User::factory()->withAtoms(['view_registrations'])->create();

        $this->actingAs($viewer)->get(route('admin.parent_student_list'))->assertOk();

        config(['two_factor.required_for_everyone' => true]);
        $this->actingAs($viewer)->get(route('admin.parent_student_list'))
            ->assertRedirect(route('two-factor.settings'));
    }

    public function test_setting_it_up_stores_an_encrypted_secret_and_shows_recovery_codes_once(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->post(route('two-factor.settings.setup'))->assertRedirect(route('two-factor.settings'));
        $admin->refresh();
        $secret = TwoFactor::secret($admin);
        $this->assertNotNull($secret);
        $this->assertStringNotContainsString($secret, (string) $admin->getRawOriginal('two_factor_secret'));
        $this->assertNull($admin->two_factor_confirmed_at);

        // The set-up page draws the QR code in the page, from the otpauth URI.
        $this->actingAs($admin)->get(route('two-factor.settings'))
            ->assertOk()->assertSee('data-qr="otpauth://totp/', false);

        $this->actingAs($admin)->post(route('two-factor.settings.confirm'), ['code' => '000000'])
            ->assertSessionHasErrors('code');

        $response = $this->actingAs($admin)->post(route('two-factor.settings.confirm'), ['code' => Totp::code($secret, $this->step())]);
        $response->assertRedirect(route('two-factor.settings'));
        $response->assertSessionHas('two_factor_recovery_codes', fn ($codes) => count($codes) === 8);
        $this->assertTrue(TwoFactor::isEnabled($admin->fresh()));
        $this->assertTrue(ActivityLogEntry::where('action', 'auth.2fa.enabled')->exists());

        // Now the admin pages open.
        $this->actingAs($admin->fresh())->get(route('admin.parent_student_list'))->assertOk();
    }

    public function test_sign_in_waits_for_the_code_and_a_code_works_only_once(): void
    {
        [$user, $secret] = $this->enrolled();

        $this->signIn($user)->assertRedirect(route('two-factor.challenge'));
        $this->get(route('admin.parent_student_list'))->assertRedirect(route('two-factor.challenge'));
        $this->get(route('two-factor.challenge'))->assertOk()->assertDontSee('Parents &amp; Child List', false);

        // The enrolment code's step is spent; the next one works.
        $this->post(route('two-factor.challenge.verify'), ['code' => Totp::code($secret, $this->step())])
            ->assertSessionHasErrors('code');
        $this->post(route('two-factor.challenge.verify'), ['code' => Totp::code($secret, $this->step(1))])
            ->assertRedirect(route('admin.parent_student_list'));
        $this->get(route('admin.parent_student_list'))->assertOk();

        // Signing in again with the same code is refused (replay).
        $this->post(route('logout'));
        $this->signIn($user);
        $this->post(route('two-factor.challenge.verify'), ['code' => Totp::code($secret, $this->step(1))])
            ->assertSessionHasErrors('code');
    }

    public function test_too_many_wrong_codes_end_the_sign_in(): void
    {
        [$user] = $this->enrolled();
        $this->signIn($user);

        for ($i = 1; $i < 5; $i++) {
            $this->post(route('two-factor.challenge.verify'), ['code' => '000000'])->assertSessionHasErrors('code');
        }
        $this->post(route('two-factor.challenge.verify'), ['code' => '000000'])->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertSame(5, ActivityLogEntry::where('action', 'auth.2fa.failure')->count());
    }

    public function test_signing_in_again_does_not_reset_the_account_lockout(): void
    {
        config(['two_factor.account_max_failures' => 6]);
        [$user, $secret] = $this->enrolled();

        // Five wrong codes end the first session; one more in a fresh session
        // reaches the account limit.
        $this->signIn($user);
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('two-factor.challenge.verify'), ['code' => '000000']);
        }
        $this->signIn($user);
        $this->post(route('two-factor.challenge.verify'), ['code' => '000000']);

        // Even the right code is refused until the lockout ends.
        $this->post(route('two-factor.challenge.verify'), ['code' => Totp::code($secret, $this->step(1))])
            ->assertSessionHasErrors(['code' => 'Too many wrong codes for this account. Try again in 15 minutes.']);
        $this->get(route('admin.parent_student_list'))->assertRedirect(route('two-factor.challenge'));

        $this->travel(16)->minutes();
        $this->post(route('two-factor.challenge.verify'), ['code' => Totp::code($secret, intdiv(time(), 30))])
            ->assertRedirect(route('admin.parent_student_list'));
    }

    public function test_a_reset_while_waiting_for_the_code_sends_them_to_set_it_up_again(): void
    {
        [$user] = $this->enrolled();
        $this->signIn($user);

        TwoFactor::disable($user);
        // Each real request loads the user afresh; the test app keeps it.
        $this->app['auth']->forgetGuards();

        $this->get(route('two-factor.challenge'))->assertRedirect(route('admin.parent_student_list'));
        $this->get(route('admin.parent_student_list'))->assertRedirect(route('two-factor.settings'));
    }

    public function test_the_settings_page_is_never_cached(): void
    {
        $this->actingAs(User::factory()->create())->get(route('two-factor.settings'))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_a_recovery_code_signs_in_once(): void
    {
        [$user, , $codes] = $this->enrolled();

        $this->signIn($user);
        $this->post(route('two-factor.challenge.verify'), ['code' => strtoupper($codes[0])])
            ->assertRedirect(route('admin.parent_student_list'))
            ->assertSessionHas('status', fn ($s) => str_contains($s, '7 left'));

        $this->post(route('logout'));
        $this->signIn($user);
        $this->post(route('two-factor.challenge.verify'), ['code' => $codes[0]])->assertSessionHasErrors('code');
    }

    public function test_remember_me_is_set_only_after_the_code(): void
    {
        [$user, $secret] = $this->enrolled();
        $recaller = Auth::guard()->getRecallerName();

        $this->signIn($user, remember: true)->assertCookieMissing($recaller);

        $this->post(route('two-factor.challenge.verify'), ['code' => Totp::code($secret, $this->step(1))])
            ->assertCookie($recaller);
    }

    public function test_remember_me_still_works_without_two_factor(): void
    {
        $user = User::factory()->withAtoms(['view_registrations'])->create();

        $this->signIn($user, remember: true)
            ->assertRedirect(route('admin.parent_student_list'))
            ->assertCookie(Auth::guard()->getRecallerName());
    }

    public function test_turning_it_on_signs_out_old_remember_me_cookies(): void
    {
        $user = User::factory()->create();
        $before = $user->remember_token;

        $secret = TwoFactor::begin($user);
        TwoFactor::confirm($user, Totp::code($secret, $this->step()));

        // The remember cookie carries the token, so a new token voids old cookies.
        $this->assertNotSame($before, $user->fresh()->remember_token);
    }

    public function test_a_user_whose_role_does_not_need_it_can_turn_it_off_with_a_code(): void
    {
        [$user, $secret] = $this->enrolled(['view_registrations']);

        $this->actingAs($user)->post(route('two-factor.settings.disable'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->actingAs($user)->post(route('two-factor.settings.disable'), ['code' => Totp::code($secret, $this->step(1))])
            ->assertRedirect(route('two-factor.settings'));

        $this->assertFalse(TwoFactor::isEnabled($user->fresh()));
    }

    public function test_an_administrator_cannot_turn_it_off(): void
    {
        [$admin, $secret] = $this->enrolled();

        $this->actingAs($admin)->post(route('two-factor.settings.disable'), ['code' => Totp::code($secret, $this->step(1))])
            ->assertSessionHasErrors('code');

        $this->assertTrue(TwoFactor::isEnabled($admin->fresh()));
    }

    public function test_another_administrator_can_reset_it_but_not_their_own(): void
    {
        [$admin] = $this->enrolled();
        [$colleague] = $this->enrolled();

        $this->actingAs($admin)->post(route('admin.users.two-factor.reset', $admin))->assertSessionHasErrors('user');
        $this->assertTrue(TwoFactor::isEnabled($admin->fresh()));

        $this->actingAs($admin)->post(route('admin.users.two-factor.reset', $colleague))->assertSessionHas('status');
        $this->assertFalse(TwoFactor::isEnabled($colleague->fresh()));
        $this->assertTrue(ActivityLogEntry::where('action', 'auth.2fa.admin_reset')->where('subject_id', $colleague->id)->exists());

        // Without manage_users, no reset.
        [$viewer] = $this->enrolled(['view_registrations']);
        $this->actingAs($viewer)->post(route('admin.users.two-factor.reset', $colleague))->assertForbidden();
    }

    public function test_the_secret_and_recovery_codes_never_serialise(): void
    {
        [$user] = $this->enrolled();

        $this->assertArrayNotHasKey('two_factor_secret', $user->toArray());
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $user->toArray());
    }
}
