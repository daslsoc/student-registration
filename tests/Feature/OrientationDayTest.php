<?php

namespace Tests\Feature;

use App\Support\Orientation;
use Tests\TestCase;

class OrientationDayTest extends TestCase
{
    public function test_tbd_or_blank_means_to_be_confirmed(): void
    {
        foreach (['TBD', 'tbd', '', null] as $value) {
            config(['custom.school.orientation_day' => $value]);
            $this->assertNull(Orientation::day());
        }

        config(['custom.school.orientation_day' => '6 February 2027']);
        $this->assertSame('6 February 2027', Orientation::day());
    }

    public function test_the_home_page_says_the_date_is_to_be_confirmed(): void
    {
        config(['custom.school.orientation_day' => 'TBD']);

        $this->get('/')->assertOk()->assertSee('to be confirmed', false)->assertDontSee('session on <b>TBD', false);
    }
}
