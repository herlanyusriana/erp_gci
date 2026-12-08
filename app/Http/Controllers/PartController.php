<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePartRequest;
use App\Models\Part;
use App\Models\PartType;
use App\Models\Uom;
use App\Support\UomCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class PartController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Part::class);

        $listQuery = array_filter(
            $request->only(['search', 'type', 'page']),
            static fn (mixed $value): bool => $value !== null && $value !== '',
        );
        $request->session()->put('parts.index.query', $listQuery);

        $query = Part::query()
            ->with(['partType', 'uom'])
            ->when($request->input('type'), fn ($q, $type) => $q->whereHas('partType', fn ($t) => $t->where('code', $type)))
            ->when($request->input('search'), function ($q, $search) {
                $q->where(fn ($w) => $w
                    ->where('part_number', 'ilike', "%{$search}%")
                    ->orWhere('part_name', 'ilike', "%{$search}%")
                    ->orWhere('hs_code', 'ilike', "%{$search}%")
                    ->orWhere('model', 'ilike', "%{$search}%"));
            });

        $parts = $query->orderBy('part_number')->paginate(10)->withQueryString();

        return Inertia::render('Master/Part/Index', [
            'parts' => $parts,
            'filters' => $request->only('search', 'type'),
            'partTypes' => PartType::orderBy('code')->get(),
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('create', Part::class);

        return Inertia::render('Master/Part/Form', [
            'part' => null,
            'partTypes' => PartType::orderBy('code')->get(),
            'uoms' => Uom::where('is_active', true)->orderBy('code')->get(),
            'defaultUomId' => Uom::where('code', UomCatalog::defaultCode())->value('id'),
            'defaultType' => $request->input('type'),
            'backUrl' => route('parts.index', $this->indexRouteParams($request)),
        ]);
    }

    public function store(StorePartRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $data['created_by'] = $request->user()?->id;

        Part::create($data);

        return redirect()
            ->route('parts.index', $this->indexRouteParams($request))
            ->with('success', __('Part created.'));
    }

    public function edit(Request $request, Part $part): Response
    {
        Gate::authorize('update', $part);

        return Inertia::render('Master/Part/Form', [
            'part' => $part->load(['partType', 'uom']),
            'partTypes' => PartType::orderBy('code')->get(),
            'uoms' => Uom::where('is_active', true)->orderBy('code')->get(),
            'defaultType' => $part->partType?->code,
            'backUrl' => route('parts.index', $this->indexRouteParams($request)),
        ]);
    }

    public function update(StorePartRequest $request, Part $part): RedirectResponse
    {
        $data = $request->validated();
        $data['updated_by'] = $request->user()?->id;

        $part->update($data);

        return redirect()
            ->route('parts.index', $this->indexRouteParams($request))
            ->with('success', __('Part updated.'));
    }

    public function destroy(Request $request, Part $part): RedirectResponse
    {
        Gate::authorize('delete', $part);

        $part->delete();

        return redirect()
            ->route('parts.index', $this->indexRouteParams($request))
            ->with('success', __('Part deleted.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function indexRouteParams(Request $request): array
    {
        $stored = $request->session()->get('parts.index.query', []);

        if (! is_array($stored)) {
            return [];
        }

        return array_filter(
            array_intersect_key($stored, array_flip(['search', 'type', 'page'])),
            static fn (mixed $value): bool => $value !== null && $value !== '',
        );
    }
}
