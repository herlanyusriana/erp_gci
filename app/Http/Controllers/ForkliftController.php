<?php

namespace App\Http\Controllers;

use App\Models\Forklift;
use App\Support\QrSvg;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;

class ForkliftController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Forklift::class);

        $search = trim((string) $request->query('search', ''));
        $powerType = trim((string) $request->query('power_type', ''));
        $status = trim((string) $request->query('status', ''));
        $ownership = trim((string) $request->query('ownership', ''));

        $forklifts = Forklift::query()
            ->with(['activeUsageLog.operator.user:id,name'])
            ->withCount('openMaintenanceLogs')
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%'.$search.'%';
                $query->where(function ($sub) use ($like): void {
                    $sub->where('code', 'ilike', $like)
                        ->orWhere('name', 'ilike', $like)
                        ->orWhere('serial_number', 'ilike', $like)
                        ->orWhere('vendor_name', 'ilike', $like);
                });
            })
            ->when(in_array($powerType, Forklift::POWER_TYPES, true), fn ($q) => $q->where('power_type', $powerType))
            ->when(in_array($status, Forklift::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->when(in_array($ownership, Forklift::OWNERSHIPS, true), fn ($q) => $q->where('ownership', $ownership))
            ->orderBy('code')
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('Master/Forklift/Index', [
            'forklifts' => $forklifts,
            'filters' => [
                'search' => $search,
                'power_type' => $powerType,
                'status' => $status,
                'ownership' => $ownership,
            ],
            'powerTypes' => Forklift::POWER_TYPES,
            'statuses' => Forklift::STATUSES,
            'ownerships' => Forklift::OWNERSHIPS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Forklift::class);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:50', Rule::unique('forklifts', 'code')->whereNull('deleted_at')],
            'name' => ['required', 'string', 'max:120'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'power_type' => ['required', 'string', Rule::in(Forklift::POWER_TYPES)],
            'capacity_ton' => ['required', 'numeric', 'min:0.1', 'max:999.99'],
            'ownership' => ['required', 'string', Rule::in(Forklift::OWNERSHIPS)],
            'vendor_name' => [
                Rule::requiredIf(fn () => $request->input('ownership') === Forklift::OWNERSHIP_RENTED),
                'nullable',
                'string',
                'max:150',
            ],
            'rental_end_date' => ['nullable', 'date'],
            'current_hour_meter' => ['nullable', 'numeric', 'min:0'],
            'status' => ['nullable', 'string', Rule::in([
                Forklift::STATUS_AVAILABLE,
                Forklift::STATUS_MAINTENANCE,
                Forklift::STATUS_INACTIVE,
            ])],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        Forklift::create([
            'code' => strtoupper(trim($validated['code'])),
            'name' => trim($validated['name']),
            'serial_number' => isset($validated['serial_number']) ? trim((string) $validated['serial_number']) ?: null : null,
            'power_type' => $validated['power_type'],
            'capacity_ton' => round((float) $validated['capacity_ton'], 2),
            'ownership' => $validated['ownership'],
            'vendor_name' => $validated['ownership'] === Forklift::OWNERSHIP_RENTED
                ? (trim((string) ($validated['vendor_name'] ?? '')) ?: null)
                : null,
            'rental_end_date' => $validated['ownership'] === Forklift::OWNERSHIP_RENTED
                ? ($validated['rental_end_date'] ?? null)
                : null,
            'current_hour_meter' => round((float) ($validated['current_hour_meter'] ?? 0), 1),
            'status' => $validated['status'] ?? Forklift::STATUS_AVAILABLE,
            'notes' => isset($validated['notes']) ? trim((string) $validated['notes']) ?: null : null,
            'created_by' => $request->user()?->id,
            'updated_by' => $request->user()?->id,
        ]);

        return back()->with('success', __('Unit forklift berhasil ditambahkan.'));
    }

    public function update(Request $request, Forklift $forklift): RedirectResponse
    {
        Gate::authorize('update', $forklift);

        $validated = $request->validate([
            'code' => [
                'required',
                'string',
                'max:50',
                Rule::unique('forklifts', 'code')->ignore($forklift->id)->whereNull('deleted_at'),
            ],
            'name' => ['required', 'string', 'max:120'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'power_type' => ['required', 'string', Rule::in(Forklift::POWER_TYPES)],
            'capacity_ton' => ['required', 'numeric', 'min:0.1', 'max:999.99'],
            'ownership' => ['required', 'string', Rule::in(Forklift::OWNERSHIPS)],
            'vendor_name' => [
                Rule::requiredIf(fn () => $request->input('ownership') === Forklift::OWNERSHIP_RENTED),
                'nullable',
                'string',
                'max:150',
            ],
            'rental_end_date' => ['nullable', 'date'],
            'current_hour_meter' => ['required', 'numeric', 'min:0'],
            'status' => ['required', 'string', Rule::in(Forklift::STATUSES)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if (in_array($forklift->status, [Forklift::STATUS_IN_USE, Forklift::STATUS_CHARGING], true) && $validated['power_type'] !== $forklift->power_type) {
            return back()->with('error', __('Tipe tenaga unit tidak dapat diubah saat sedang digunakan atau mengisi daya.'));
        }

        if ($forklift->status === Forklift::STATUS_IN_USE && $validated['status'] !== Forklift::STATUS_IN_USE) {
            return back()->with('error', __('Unit sedang memiliki sesi aktif. Gunakan Force Check-out terlebih dahulu.'));
        }

        if ($forklift->status === Forklift::STATUS_CHARGING && $validated['status'] !== Forklift::STATUS_CHARGING) {
            return back()->with('error', __('Unit sedang dalam pengisian daya aki. Gunakan Selesai Paksa Charging terlebih dahulu.'));
        }

        if ($validated['status'] !== Forklift::STATUS_IN_USE && $forklift->activeUsageLog()->exists()) {
            return back()->with('error', __('Unit masih memiliki sesi aktif.'));
        }

        if ($validated['status'] !== Forklift::STATUS_CHARGING && $forklift->activeChargingLog()->exists()) {
            return back()->with('error', __('Unit masih memiliki sesi pengisian daya aktif.'));
        }

        if (
            $validated['status'] === Forklift::STATUS_AVAILABLE
            && $forklift->openMaintenanceLogs()->where('severity', 'critical')->exists()
        ) {
            return back()->with('error', __('Selesaikan tiket kerusakan kritis terlebih dahulu sebelum mengaktifkan unit.'));
        }

        $forklift->update([
            'code' => strtoupper(trim($validated['code'])),
            'name' => trim($validated['name']),
            'serial_number' => isset($validated['serial_number']) ? trim((string) $validated['serial_number']) ?: null : null,
            'power_type' => $validated['power_type'],
            'capacity_ton' => round((float) $validated['capacity_ton'], 2),
            'ownership' => $validated['ownership'],
            'vendor_name' => $validated['ownership'] === Forklift::OWNERSHIP_RENTED
                ? (trim((string) ($validated['vendor_name'] ?? '')) ?: null)
                : null,
            'rental_end_date' => $validated['ownership'] === Forklift::OWNERSHIP_RENTED
                ? ($validated['rental_end_date'] ?? null)
                : null,
            'current_hour_meter' => round((float) $validated['current_hour_meter'], 1),
            'status' => $validated['status'],
            'notes' => isset($validated['notes']) ? trim((string) $validated['notes']) ?: null : null,
            'updated_by' => $request->user()?->id,
        ]);

        return back()->with('success', __('Data unit forklift berhasil diperbarui.'));
    }

    public function destroy(Forklift $forklift): RedirectResponse
    {
        Gate::authorize('delete', $forklift);

        if (
            in_array($forklift->status, [Forklift::STATUS_IN_USE, Forklift::STATUS_CHARGING], true)
            || $forklift->activeUsageLog()->exists()
            || $forklift->activeChargingLog()->exists()
        ) {
            return back()->with('error', __('Unit sedang digunakan atau mengisi daya dan tidak dapat dihapus.'));
        }

        $forklift->delete();

        return back()->with('success', __('Unit forklift berhasil dihapus.'));
    }

    public function printLabel(Forklift $forklift): View
    {
        Gate::authorize('printLabel', $forklift);

        $qrSvg = QrSvg::make(
            json_encode($forklift->qrPayload(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            156,
            0,
        );

        return view('forklifts.label', [
            'forklift' => $forklift,
            'qrSvg' => $qrSvg,
        ]);
    }
}
