<?php

namespace Tests\Feature;

use App\Mail\UpdateRegistrationLink;
use App\Models\Role;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\TeaRosterClient;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * OPS-12: logs carry no secrets or personal data, outbound calls have a
 * connect timeout, free text is length-limited, and production boot is strict.
 */
class Ops12LogsValidationBootTest extends TestCase
{
    use RefreshDatabase;

    private function childPayload(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Kid',
            'last_name' => 'Doe',
            'gender' => 'Female',
            'age_at_april' => 10,
            'residency_status' => 'Citizen',
            'day_school_name' => 'ABC School',
            'day_school_year' => 'Grade 5',
        ], $overrides);
    }

    private function registrationPayload(array $children): array
    {
        return [
            'parent1_first_name' => 'Jane',
            'parent1_last_name' => 'Doe',
            'parent1_email' => 'jane@example.com',
            'parent1_phone' => '5551234687',
            'emergency_contact_name' => 'Alice',
            'emergency_contact_phone' => '5555678541',
            'relationship_to_family' => 'Aunt',
            'postcode' => '5678',
            'guidelines_accepted' => true,
            'children' => $children,
        ];
    }

    public function test_update_link_mail_does_not_log_the_url_or_token(): void
    {
        Log::spy();

        new UpdateRegistrationLink('https://example.test/registration/update/SECRETTOKEN123?signature=abc');

        Log::shouldNotHaveReceived('info', fn (...$args) => str_contains(json_encode($args), 'SECRETTOKEN123'));
        Log::shouldHaveReceived('info')->once();
    }

    public function test_forgot_password_failure_does_not_log_the_typed_email(): void
    {
        Log::spy();

        $this->post(route('password.email'), ['email' => 'nobody-here@example.test'])->assertRedirect();

        Log::shouldNotHaveReceived('info', fn (...$args) => str_contains(json_encode($args), 'nobody-here@example.test'));
        Log::shouldHaveReceived('info')->withArgs(fn ($message) => $message === 'Password reset link not sent')->once();
    }

    public function test_tea_roster_client_sets_a_connect_timeout(): void
    {
        Cache::flush();
        config(['services.tea_roster.url' => 'http://tea-roster.test', 'services.tea_roster.enrolment_token' => 'tok']);
        $seen = null;
        Http::fake(function ($request, $options) use (&$seen) {
            $seen = $options;

            return Http::response(['dates' => []]);
        });

        app(TeaRosterClient::class)->dates(2027);

        $this->assertNotNull($seen);
        $this->assertSame(2, (int) $seen['connect_timeout']);
        $this->assertSame(5, (int) $seen['timeout']);
    }

    public function test_allergies_text_is_length_limited(): void
    {
        $this->post('/registration', $this->registrationPayload([
            $this->childPayload(['allergies' => str_repeat('a', 1001)]),
        ]))->assertSessionHasErrors('children.0.allergies');
    }

    public function test_special_needs_text_is_length_limited(): void
    {
        $this->post('/registration', $this->registrationPayload([
            $this->childPayload(['special_needs' => str_repeat('a', 1001)]),
        ]))->assertSessionHasErrors('children.0.special_needs');
    }

    public function test_at_most_ten_children_per_registration(): void
    {
        $children = array_fill(0, 11, $this->childPayload());

        $this->post('/registration', $this->registrationPayload($children))->assertSessionHasErrors('children');
    }

    public function test_production_boot_forces_https_urls(): void
    {
        $this->app['env'] = 'production';
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);

        (new AppServiceProvider($this->app))->boot();

        $this->assertStringStartsWith('https://', URL::to('/anything'));
    }

    public function test_production_boot_refuses_an_empty_app_key(): void
    {
        $this->app['env'] = 'production';
        config(['app.key' => '']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('APP_KEY');

        (new AppServiceProvider($this->app))->boot();
    }

    public function test_seeder_refuses_to_run_in_production(): void
    {
        $this->app['env'] = 'production';

        try {
            (new DatabaseSeeder)->run();
            $this->fail('The seeder should have refused to run in production.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('production', $e->getMessage());
        }

        $this->assertDatabaseMissing('users', ['email' => 'test@example.com']);
    }

    public function test_passwords_need_twelve_characters(): void
    {
        $admin = User::factory()->create();
        $role = Role::where('name', 'Registrar')->firstOrFail();

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Eleven Chars',
            'email' => 'eleven@example.test',
            'password' => 'abcdefghi12', // 11 characters
            'role_id' => $role->id,
        ])->assertSessionHasErrors('password');

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Twelve Chars',
            'email' => 'twelve@example.test',
            'password' => 'abcdefghij12', // 12 characters
            'role_id' => $role->id,
        ])->assertSessionDoesntHaveErrors('password');
    }
}
