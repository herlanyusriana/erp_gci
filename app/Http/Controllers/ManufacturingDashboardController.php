<?php

namespace App\Http\Controllers;

use App\Services\ManufacturingDashboardService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ManufacturingDashboardController extends Controller
{
    private const VIEW_PERMISSIONS = [
        'production.view',
        'production_plan.view',
        'work_order.view',
    ];

    public function index(Request $request, ManufacturingDashboardService $service): Response
    {
        $user = $request->user();
        $allowed = $user !== null && collect(self::VIEW_PERMISSIONS)->contains(
            static fn (string $perm): bool => $user->hasPermission($perm)
        );

        abort_unless($allowed, 403);

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'shift' => ['nullable', 'in:1,2,3,all'],
        ]);

        return Inertia::render('Production/ManufacturingDashboard', [
            'dashboard' => $service->build(
                $validated['date'] ?? null,
                $validated['shift'] ?? null,
            ),
        ]);
    }
}
