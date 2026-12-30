<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\ParentModel;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** OPS-67: values printed inside inline <script> must be JS-encoded, not HTML-escaped. */
class Ops67JsSafeTest extends TestCase
{
    use RefreshDatabase;

    public function test_analytics_id_is_json_encoded_in_inline_script(): void
    {
        config(['custom.tracking.google_analytics_id' => "G-X');alert(1);//"]);

        $html = $this->get('/registration')->assertOk()->getContent();

        $this->assertStringContainsString('gtag(\'config\', "G-X\u0027);alert(1);', $html);
        $this->assertStringNotContainsString("');alert(1)", $html);
    }

    public function test_plain_analytics_id_renders_as_a_json_string(): void
    {
        config(['custom.tracking.google_analytics_id' => 'G-TESTID123']);

        $this->get('/registration')->assertOk()->assertSee('gtag(\'config\', "G-TESTID123");', false);
    }

    public function test_child_index_renders_as_a_bare_integer(): void
    {
        $parent = ParentModel::factory()->create([
            'update_token' => 'sometoken',
            'token_expires_at' => Carbon::now()->addHours(2),
        ]);
        Child::factory()->create(['parent_id' => $parent->id]);

        $this->get('/registration/update/sometoken')
            ->assertOk()
            ->assertSeeText('let childIndex = 0 + 1;', false);
    }
}
