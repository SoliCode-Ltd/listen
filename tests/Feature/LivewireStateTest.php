<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Each test starts as a request of the site does (TestCase::setUp): a page an earlier test drew
 * with a Livewire component (an admin page) leaves nothing behind, so a later test that reads a
 * page without one never finds Livewire's script added to it. The two tests run in this order.
 */
class LivewireStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_admin_page_draws_a_livewire_component(): void
    {
        $this->get('/admin/login')->assertOk()->assertSee('data-update-uri', false);
    }

    public function test_a_page_read_after_it_gets_none_of_livewires_script(): void
    {
        $this->getLocalizedRoute('login')->assertOk()->assertDontSee('data-update-uri', false);
    }
}
