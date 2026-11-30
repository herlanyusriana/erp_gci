<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RouteAndNavigationAuditTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::where('email', 'admin@geumcheon.local')->firstOrFail();
        $this->actingAs($this->admin);
    }

    public function test_every_registered_controller_route_points_to_an_existing_action(): void
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            /** @var LaravelRoute $route */
            $uses = $route->getAction('uses');
            if (! is_string($uses) || ! str_contains($uses, '@')) {
                continue;
            }

            [$controller, $method] = explode('@', $uses, 2);
            $this->assertTrue(
                method_exists($controller, $method),
                "Route [{$route->uri()}] ({$route->getName()}) points to missing {$controller}@{$method}.",
            );
        }
    }

    public function test_modal_only_master_resources_do_not_expose_dead_create_or_edit_routes(): void
    {
        foreach ([
            '/suppliers/create',
            '/suppliers/1/edit',
            '/trucking-companies/create',
            '/trucking-companies/1/edit',
            '/machines/create',
            '/machines/1/edit',
            '/processes/create',
            '/processes/1/edit',
            '/uoms/create',
            '/uoms/1/edit',
            '/substitutes/create',
            '/substitutes/1/edit',
            '/cycle-times/create',
            '/cycle-times/1/edit',
            '/prices/create',
            '/prices/1/edit',
        ] as $path) {
            $status = $this->get($path)->getStatusCode();
            $this->assertContains($status, [404, 405], "Expected 404/405 for {$path}, got {$status}.");
        }
    }

    public function test_non_numeric_route_parameters_return_404_instead_of_500(): void
    {
        foreach ([
            '/work-orders/not-a-number',
            '/boms/not-a-number',
            '/deliveries/not-a-number',
            '/picking-lists/not-a-number',
            '/material-issues/not-a-number',
            '/material-issues/work-order/not-a-number',
            '/material-issues/work-order/not-a-number/row',
            '/incoming-arrivals/not-a-number',
            '/purchase-orders/not-a-number',
            '/local-pos/not-a-number',
            '/incoming-quality/not-a-number',
            '/receive/not-a-number',
            '/production-results/not-a-number',
            '/production-labels/not-a-number/good/print',
            '/production-labels/1/invalid/print',
        ] as $path) {
            $this->get($path)->assertNotFound();
        }
    }

    public function test_route_aliases_redirect_cleanly(): void
    {
        $this->get('/outgoing-data')->assertRedirect('/outgoing');
        $this->get('/locations/setup')->assertRedirect('/locations-setup');
    }

    public function test_filtered_index_routes_preserve_filters_prop_for_back_navigation(): void
    {
        $this->get(route('boms.index', ['search' => 'AHF']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Bom/Index')
                ->where('filters.search', 'AHF'));

        $this->get(route('parts.index', ['search' => 'AAN', 'type' => 'FG']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Part/Index')
                ->where('filters.search', 'AAN')
                ->where('filters.type', 'FG'));

        $this->get(route('work-orders.index', ['search' => 'WO-', 'status' => 'planned']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Production/WorkOrder/Index')
                ->where('filters.search', 'WO-')
                ->where('filters.status', 'planned'));

        $this->get(route('incoming-quality.index', ['search' => 'ARV', 'status' => 'passed']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Quality/Incoming/Index')
                ->where('filters.search', 'ARV')
                ->where('filters.status', 'passed'));
    }
}
