<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Support\Guide;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class GuideTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_guide_lists_every_topic_the_month_end_and_the_words(): void
    {
        $this->actingAs($this->userWithRole(Role::Accountant))->get(route('guide'))
            ->assertOk()
            ->assertSee('The month end, in order')
            ->assertSee('Match review')
            ->assertSee('What it does in the books')
            ->assertSee('Suspense');
    }

    public function test_main_pages_carry_their_help_panel(): void
    {
        $user = $this->userWithRole(Role::Accountant);

        foreach (['bank.index', 'bank.review', 'payouts.index', 'expenses.index', 'expenses.recurring', 'owner-expenses.index', 'vat.index', 'statements.index', 'property-statements.index'] as $route) {
            $this->actingAs($user)->get(route($route))->assertOk()
                ->assertSee('How this page works')
                ->assertSee(Guide::forRoute($route)['title']);
        }

        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertDontSee('id="help-panel"', false);
    }

    public function test_every_topic_links_to_a_real_page(): void
    {
        foreach (Guide::topics() as $topic) {
            $this->assertTrue(Route::has($topic['link']), $topic['link']);
        }
        foreach (Guide::monthEnd() as [, $key]) {
            $this->assertArrayHasKey($key, Guide::topics());
        }
    }

    public function test_what_to_do_now_counts_the_waiting_work(): void
    {
        $this->actingAs($this->userWithRole(Role::Accountant))->get(route('today'))
            ->assertOk()
            ->assertSee('Upload bank statements')
            ->assertSee('Finalise owner statements')
            ->assertSee('File VAT returns');
    }
}
