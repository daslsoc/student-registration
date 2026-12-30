<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\ParentModel;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * OPS-12: analytics only on token-free public pages; admin tables bundled, not CDN.
 */
class Ops12AnalyticsAndBundleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['custom.tracking.google_analytics_id' => 'G-TESTID123']);
    }

    public function test_allowlisted_public_pages_carry_analytics(): void
    {
        foreach (['/guidelines', '/registration', '/registration/retrieve'] as $url) {
            $this->get($url)->assertOk()->assertSee('googletagmanager', false);
        }
    }

    public function test_update_link_page_has_no_analytics(): void
    {
        $parent = ParentModel::factory()->create([
            'update_token' => 'sometoken',
            'token_expires_at' => Carbon::now()->addHours(2),
        ]);
        Child::factory()->create(['parent_id' => $parent->id]);

        $this->get('/registration/update/sometoken')
            ->assertOk()
            ->assertDontSee('googletagmanager', false);
    }

    public function test_login_and_admin_pages_have_no_analytics(): void
    {
        $this->get('/login')->assertOk()->assertDontSee('googletagmanager', false);

        $this->actingAs(User::factory()->create());
        $this->get(route('admin.allergies'))->assertOk()->assertDontSee('googletagmanager', false);
    }

    public function test_admin_table_pages_render_without_cdn_libraries(): void
    {
        $this->actingAs(User::factory()->create());
        // The allergies page only loads the table scripts when there is a row to show.
        Child::factory()->create([
            'parent_id' => ParentModel::factory()->create()->id,
            'allergies' => 'Peanuts',
        ]);

        foreach ([route('admin.allergies'), route('admin.parent_student_list'), route('admin.payment_override')] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertDontSee('cdn.datatables.net', false)
                ->assertDontSee('code.jquery.com', false)
                ->assertSee('admin-tables', false);
        }
    }

    public function test_admin_tables_entry_is_in_the_vite_inputs(): void
    {
        $this->assertStringContainsString('resources/js/admin-tables.js', file_get_contents(base_path('vite.config.js')));
        $this->assertFileExists(base_path('resources/js/admin-tables.js'));
    }
}
