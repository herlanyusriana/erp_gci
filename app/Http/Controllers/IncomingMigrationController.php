<?php

namespace App\Http\Controllers;

use App\Exports\IncomingMigrationTemplateExport;
use App\Models\IncomingArrival;
use App\Models\IncomingReceive;
use App\Models\PurchaseOrder;
use App\Services\IncomingMigrationImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class IncomingMigrationController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizeAll();

        return Inertia::render('Incoming/Migration/Index', [
            'lastSummary' => $request->session()->get('migration_summary'),
        ]);
    }

    public function template(): BinaryFileResponse
    {
        $this->authorizeAll();

        $filename = 'template-migrasi-po-arrival-receive-'.now()->format('Y-m-d').'.xlsx';

        return Excel::download(new IncomingMigrationTemplateExport, $filename);
    }

    public function import(Request $request, IncomingMigrationImportService $service): RedirectResponse
    {
        $this->authorizeAll();

        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'max:10240'],
        ]);

        $summary = $service->import($request->file('file'), (int) $request->user()->id);

        return redirect()
            ->route('incoming-migrations.index')
            ->with('migration_summary', $summary)
            ->with('success', __('Migrasi Excel berhasil: :po PO (:po_items item), :arrival Arrival, :receive Receive.', [
                'po' => $summary['po_count'],
                'po_items' => $summary['po_items_count'],
                'arrival' => $summary['arrival_count'],
                'receive' => $summary['receive_count'],
            ]));
    }

    private function authorizeAll(): void
    {
        Gate::authorize('create', PurchaseOrder::class);
        Gate::authorize('create', IncomingArrival::class);
        Gate::authorize('create', IncomingReceive::class);
    }
}
