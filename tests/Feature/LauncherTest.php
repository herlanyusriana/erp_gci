<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LauncherTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

    private function admin(): User
    {
        return User::where('email', 'admin@geumcheon.local')->firstOrFail();
    }

    public function test_launcher_renders(): void
    {
        $this->actingAs($this->admin())
            ->get(route('launcher'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Launcher'));
    }

    /**
     * Tile Inventory pernah memakai href '#' sehingga tidak bisa diklik walau
     * halaman stok sudah ada. Repo ini tidak punya test runner JS, jadi guard
     * ini memeriksa sumber komponen secara langsung.
     */
    public function test_inventory_tile_links_to_the_existing_stock_page(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Launcher.vue'));

        $this->assertStringContainsString(
            "href: '/stocks', title: t('account.inventory')",
            $source,
            'Tile Inventory harus menuju halaman stok yang sudah ada.',
        );

        $this->assertStringNotContainsString(
            "href: '#', title: t('account.inventory')",
            $source,
            'Tile Inventory tidak boleh memakai placeholder href.',
        );

        $this->assertTrue(
            Route::has('stocks.index'),
            'Route stok yang dituju tile Inventory harus terdaftar.',
        );
    }

    public function test_stock_page_is_reachable_from_the_launcher_route(): void
    {
        $this->actingAs($this->admin())
            ->get(route('stocks.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Incoming/Stock/Index'));
    }

    public function test_print_label_wip_fg_shortcuts_exist_in_launcher_outgoing_and_wip_inventory(): void
    {
        $launcher = file_get_contents(resource_path('js/Pages/Launcher.vue'));
        $outgoingLauncher = file_get_contents(resource_path('js/Pages/Outgoing/ModuleLauncher.vue'));
        $wipInventory = file_get_contents(resource_path('js/Pages/Production/Receipt/Index.vue'));

        $this->assertStringContainsString("href: '/production-labels'", $launcher);
        $this->assertStringContainsString("route('production-labels.index')", $outgoingLauncher);
        $this->assertStringContainsString("route('production-labels.index')", $wipInventory);
        $this->assertTrue(Route::has('production-labels.index'));

        $this->actingAs($this->admin())
            ->get(route('production-labels.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Production/Label/Index'));
    }
}
