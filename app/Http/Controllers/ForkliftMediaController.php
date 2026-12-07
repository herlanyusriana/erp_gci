<?php

namespace App\Http\Controllers;

use App\Models\ForkliftBatteryCharging;
use App\Models\ForkliftInspectionResult;
use App\Models\ForkliftMaintenanceLog;
use App\Models\ForkliftUsageLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ForkliftMediaController extends Controller
{
    public function show(Request $request, string $type, int $id): BinaryFileResponse
    {
        $path = match ($type) {
            'inspection-result' => $this->resolveInspectionResultPath($id),
            'usage-start' => $this->resolveUsagePhotoPath($id, 'start_photo_path'),
            'usage-end' => $this->resolveUsagePhotoPath($id, 'end_photo_path'),
            'maintenance' => $this->resolveMaintenancePhotoPath($id, (int) $request->query('index', 0)),
            'maintenance-resolution' => $this->resolveMaintenanceResolutionPath($id),
            'charging-socket' => $this->resolveChargingSocketPhotoPath($id),
            default => abort(404),
        };

        if ($path === null || $path === '' || str_contains($path, '..') || ! str_starts_with($path, 'forklift/')) {
            abort(404);
        }

        $disk = Storage::disk('local');
        if (! $disk->exists($path)) {
            abort(404);
        }

        return response()->file($disk->path($path), [
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    private function resolveInspectionResultPath(int $id): ?string
    {
        $result = ForkliftInspectionResult::query()->with('inspection.operator')->findOrFail($id);
        Gate::authorize('viewMedia', $result->inspection);

        return $result->photo_path;
    }

    private function resolveUsagePhotoPath(int $id, string $column): ?string
    {
        $usageLog = ForkliftUsageLog::query()->with('operator')->findOrFail($id);
        Gate::authorize('viewMedia', $usageLog);

        return $usageLog->{$column};
    }

    private function resolveMaintenancePhotoPath(int $id, int $index): ?string
    {
        $ticket = ForkliftMaintenanceLog::query()->findOrFail($id);
        Gate::authorize('viewMedia', $ticket);

        $paths = is_array($ticket->photo_paths) ? array_values($ticket->photo_paths) : [];

        return isset($paths[$index]) && is_string($paths[$index]) ? $paths[$index] : null;
    }

    private function resolveMaintenanceResolutionPath(int $id): ?string
    {
        $ticket = ForkliftMaintenanceLog::query()->findOrFail($id);
        Gate::authorize('viewMedia', $ticket);

        return $ticket->resolution_photo_path;
    }

    private function resolveChargingSocketPhotoPath(int $id): ?string
    {
        $charging = ForkliftBatteryCharging::query()->findOrFail($id);
        Gate::authorize('viewMedia', $charging);

        return $charging->socket_photo_path;
    }
}
