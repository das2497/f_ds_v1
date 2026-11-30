<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\GoogleSheets\ProductCatalogSheetImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Backs the "Import from Google Sheet" form on the products list — the
 * same import as `php artisan products:import-sheet`, for admins without
 * terminal access on the host.
 */
class ProductSheetImportController extends Controller
{
    public function __invoke(Request $request, ProductCatalogSheetImporter $importer): RedirectResponse
    {
        $validated = $request->validate([
            'sheet_url' => ['required', 'string', 'max:2048'],
        ]);

        // A few thousand rows is a few thousand inserts — fine for one
        // request, but past PHP's usual 30s default on shared hosting.
        set_time_limit(600);

        try {
            $result = $importer->import($validated['sheet_url']);
        } catch (RuntimeException $e) {
            return back()->withErrors(['sheet_url' => $e->getMessage()])->withInput();
        }

        $message = "Imported {$result['created']} draft AliExpress products (inactive); {$result['existing']} were already imported, {$result['skipped']} rows had no AliExpress link.";

        if ($result['new_categories'] !== []) {
            $message .= ' New inactive categories: '.count($result['new_categories']).' — activate them under Categories when ready.';
        }

        AuditLog::record('Products Imported from Google Sheet', $message);

        return redirect()->route('admin.products', ['origin' => 'aliexpress'])->with('status', $message);
    }
}
