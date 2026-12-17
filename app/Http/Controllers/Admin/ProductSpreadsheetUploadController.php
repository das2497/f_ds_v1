<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\Spreadsheets\ProductSpreadsheetImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Backs the products list's "Upload Sheet" button: an .xlsx laid out like
 * the store's product sheet (Products + Variants tabs) is imported as
 * inactive draft products, straight away — unlike the Google Sheet import
 * there are no vendor API calls per row, so it fits in one request.
 */
class ProductSpreadsheetUploadController extends Controller
{
    public function store(Request $request, ProductSpreadsheetImporter $importer): RedirectResponse
    {
        $request->validate([
            'sheet_file' => ['required', 'file', 'max:20480', 'extensions:xlsx'],
        ], [
            'sheet_file.extensions' => 'Upload an Excel workbook (.xlsx).',
        ]);

        try {
            $summary = $importer->import($request->file('sheet_file')->getRealPath());
        } catch (RuntimeException $e) {
            return back()->withErrors(['sheet_file' => $e->getMessage()]);
        }

        $message = ProductSpreadsheetImporter::summaryMessage($summary);

        AuditLog::record('Products Imported from Uploaded Sheet', $request->file('sheet_file')->getClientOriginalName().': '.$message);

        return redirect()->route('admin.products')->with('status', $message);
    }
}
