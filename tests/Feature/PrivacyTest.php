<?php

namespace Tests\Feature;

use App\Mail\UpdateRegistrationLink;
use App\Models\ParentModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_api_token_reads_only_its_own_apps_endpoint(): void
    {
        config(['integration.api_tokens' => ['attendance' => 'att-token', 'tea-roster' => 'tr-token']]);

        $as = fn (string $token) => ['Authorization' => 'Bearer '.$token];

        $this->getJson('/api/integration/changes', $as('att-token'))->assertOk();
        $this->getJson('/api/integration/parents', $as('tr-token'))->assertOk();

        // The attendance token can't read parent contacts, and vice versa.
        $this->getJson('/api/integration/parents', $as('att-token'))->assertForbidden();
        $this->getJson('/api/integration/changes', $as('tr-token'))->assertForbidden();

        $this->getJson('/api/integration/parents', $as('nope'))->assertUnauthorized();
    }

    public function test_the_retrieve_page_answers_the_same_whether_or_not_the_email_is_registered(): void
    {
        Mail::fake();
        ParentModel::factory()->create(['parent1_email' => 'known@example.com']);

        $known = $this->from('/registration/retrieve')->post('/registration/retrieve', ['email' => 'known@example.com']);
        $unknown = $this->from('/registration/retrieve')->post('/registration/retrieve', ['email' => 'stranger@example.com']);

        $known->assertSessionHasNoErrors();
        $unknown->assertSessionHasNoErrors();
        $this->assertSame(session('status'), $known->getSession()->get('status'));
        $this->assertSame($known->getSession()->get('status'), $unknown->getSession()->get('status'));

        Mail::assertQueued(UpdateRegistrationLink::class, fn ($m) => $m->hasTo('known@example.com'));
        Mail::assertNotQueued(UpdateRegistrationLink::class, fn ($m) => $m->hasTo('stranger@example.com'));
    }
}
