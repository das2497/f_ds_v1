<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ImportProductCatalogSheetJob;
use App\Services\GoogleSheets\ProductCatalogSheetImporter;
use App\Services\GoogleSheets\ProductSheetImportStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Backs the "Import from Google Sheet" form on the products list — the
 * same import as `php artisan products:import-sheet`, for admins without
 * terminal access on the host. The sheet is read once here, so a bad link
 * or an unshared sheet is reported straight away; the import itself runs
 * in the background (ImportProductCatalogSheetJob) and the products page
 * shows its progress.
 */
class ProductSheetImportController extends Controller
{
    public function __construct(private readonly ProductSheetImportStatus $status) {}

    public function store(Request $request, ProductCatalogSheetImporter $importer): RedirectResponse
    {
        $validated = $request->validate([
            'sheet_url' => ['required', 'string', 'max:2048'],
        ]);

        if ($this->status->isRunning()) {
            return back()->withErrors(['sheet_url' => 'A Google Sheet import is already running — its progress is shown at the top of this page. Start another once it finishes.'])->withInput();
        }

        try {
            $totalRows = $importer->productRowCount($validated['sheet_url']);
        } catch (RuntimeException $e) {
            return back()->withErrors(['sheet_url' => $e->getMessage()])->withInput();
        }

        $runId = $this->status->start($validated['sheet_url'], $totalRows, $request->user()->id);
        ImportProductCatalogSheetJob::dispatch($runId, $validated['sheet_url']);

        return redirect()->route('admin.products')
            ->with('status', "Import started for {$totalRows} rows. It runs in the background — you can leave this page and come back.");
    }

    public function dismiss(): RedirectResponse
    {
        $this->status->dismiss();

        return redirect()->route('admin.products');
    }
}
