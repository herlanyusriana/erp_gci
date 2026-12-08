<?php

namespace App\Http\Controllers;

use App\Models\ForkliftChecklistItem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ForkliftChecklistItemController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ForkliftChecklistItem::class);

        $search = trim((string) $request->query('search', ''));
        $powerType = trim((string) $request->query('power_type', ''));
        $severity = trim((string) $request->query('severity', ''));
        $isActive = (string) $request->query('is_active', '');

        $items = ForkliftChecklistItem::query()
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%'.$search.'%';
                $query->where(function ($sub) use ($like): void {
                    $sub->where('code', 'ilike', $like)
                        ->orWhere('label_id', 'ilike', $like)
                        ->orWhere('label_en', 'ilike', $like)
                        ->orWhere('label_ko', 'ilike', $like);
                });
            })
            ->when(in_array($powerType, ForkliftChecklistItem::POWER_TYPES, true), fn ($q) => $q->where('power_type', $powerType))
            ->when(in_array($severity, ForkliftChecklistItem::SEVERITIES, true), fn ($q) => $q->where('severity', $severity))
            ->when(in_array($isActive, ['1', '0', 'true', 'false'], true), function ($q) use ($isActive): void {
                $q->where('is_active', in_array($isActive, ['1', 'true'], true));
            })
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate(30)
            ->withQueryString();

        return Inertia::render('Master/ForkliftChecklist/Index', [
            'items' => $items,
            'filters' => [
                'search' => $search,
                'power_type' => $powerType,
                'severity' => $severity,
                'is_active' => $isActive,
            ],
            'powerTypes' => ForkliftChecklistItem::POWER_TYPES,
            'severities' => ForkliftChecklistItem::SEVERITIES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', ForkliftChecklistItem::class);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:50', Rule::unique('forklift_checklist_items', 'code')],
            'label_id' => ['required', 'string', 'max:200'],
            'label_en' => ['required', 'string', 'max:200'],
            'label_ko' => ['required', 'string', 'max:200'],
            'power_type' => ['nullable', 'string', Rule::in(ForkliftChecklistItem::POWER_TYPES)],
            'severity' => ['required', 'string', Rule::in(ForkliftChecklistItem::SEVERITIES)],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['boolean'],
        ]);

        ForkliftChecklistItem::create([
            'code' => strtoupper(trim($validated['code'])),
            'label_id' => trim($validated['label_id']),
            'label_en' => trim($validated['label_en']),
            'label_ko' => trim($validated['label_ko']),
            'power_type' => $validated['power_type'] ?? ForkliftChecklistItem::POWER_ALL,
            'severity' => $validated['severity'],
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        return back()->with('success', __('Butir checklist P2H berhasil ditambahkan.'));
    }

    public function update(Request $request, ForkliftChecklistItem $forkliftChecklist): RedirectResponse
    {
        Gate::authorize('update', $forkliftChecklist);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:50', Rule::unique('forklift_checklist_items', 'code')->ignore($forkliftChecklist->id)],
            'label_id' => ['required', 'string', 'max:200'],
            'label_en' => ['required', 'string', 'max:200'],
            'label_ko' => ['required', 'string', 'max:200'],
            'power_type' => ['nullable', 'string', Rule::in(ForkliftChecklistItem::POWER_TYPES)],
            'severity' => ['required', 'string', Rule::in(ForkliftChecklistItem::SEVERITIES)],
            'sort_order' => ['required', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['required', 'boolean'],
        ]);

        $forkliftChecklist->update([
            'code' => strtoupper(trim($validated['code'])),
            'label_id' => trim($validated['label_id']),
            'label_en' => trim($validated['label_en']),
            'label_ko' => trim($validated['label_ko']),
            'power_type' => $validated['power_type'] ?? ForkliftChecklistItem::POWER_ALL,
            'severity' => $validated['severity'],
            'sort_order' => (int) $validated['sort_order'],
            'is_active' => (bool) $validated['is_active'],
        ]);

        return back()->with('success', __('Butir checklist P2H berhasil diperbarui.'));
    }

    public function destroy(ForkliftChecklistItem $forkliftChecklist): RedirectResponse
    {
        Gate::authorize('delete', $forkliftChecklist);

        if ($forkliftChecklist->inspectionResults()->exists()) {
            return back()->with('error', __('Butir checklist sudah dipakai pada riwayat P2H. Nonaktifkan saja agar histori terjaga.'));
        }

        $forkliftChecklist->delete();

        return back()->with('success', __('Butir checklist P2H berhasil dihapus.'));
    }
}
