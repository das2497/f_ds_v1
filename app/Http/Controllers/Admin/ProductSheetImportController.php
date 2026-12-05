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

        $message = "Imported {$result['created']} draft products (inactive)".self::vendorBreakdown($result['created_by_vendor'])
            ."; {$result['existing']} were already imported, {$result['skipped']} rows had no AliExpress or CJ link.";

        if ($result['cj_unfetched'] > 0) {
            $message .= " {$result['cj_unfetched']} CJ products have no photos or variants yet because "
                .($result['cj_configured'] ? 'CJ Dropshipping couldn\'t be reached' : 'CJ Dropshipping isn\'t connected under Super Admin > Gateway Settings')
                .' — import the same sheet again to retry them.';
        }

        if ($result['new_categories'] !== []) {
            $message .= ' New inactive categories: '.count($result['new_categories']).' — activate them under Categories when ready.';
        }

        AuditLog::record('Products Imported from Google Sheet', $message);

        // Lands on the vendor filter when the sheet held only one vendor.
        $vendors = array_keys(array_filter($result['created_by_vendor']));

        return redirect()->route('admin.products', count($vendors) === 1 ? ['origin' => $vendors[0]] : [])->with('status', $message);
    }

    /**
     * @param  array{aliexpress: int, cj: int}  $createdByVendor
     */
    private static function vendorBreakdown(array $createdByVendor): string
    {
        $parts = array_filter([
            $createdByVendor['aliexpress'] ? "{$createdByVendor['aliexpress']} AliExpress" : null,
            $createdByVendor['cj'] ? "{$createdByVendor['cj']} CJ" : null,
        ]);

        return $parts !== [] ? ' — '.implode(', ', $parts) : '';
    }
}
