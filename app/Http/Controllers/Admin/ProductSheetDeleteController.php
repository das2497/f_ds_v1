<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\GoogleSheets\ProductCatalogSheetDeleter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * "Delete from Google Sheet" on the products list, in two steps: preview
 * shows how many products the sheet matches, and only the confirm step
 * deletes. Confirm re-reads the sheet and refuses (showing a fresh
 * preview instead) if the count no longer matches what the admin saw.
 */
class ProductSheetDeleteController extends Controller
{
    public function __construct(private readonly ProductCatalogSheetDeleter $deleter) {}

    public function preview(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'sheet_url' => ['required', 'string', 'max:2048'],
            'include_active' => ['nullable', 'boolean'],
        ]);

        try {
            $matches = $this->deleter->matches($validated['sheet_url']);
        } catch (RuntimeException $e) {
            return back()->withErrors(['sheet_url' => $e->getMessage()])->withInput();
        }

        return $this->showPreview($validated['sheet_url'], $request->boolean('include_active'), $matches);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'sheet_url' => ['required', 'string', 'max:2048'],
            'include_active' => ['nullable', 'boolean'],
            'expected_count' => ['required', 'integer', 'min:1'],
        ]);

        $includeActive = $request->boolean('include_active');

        set_time_limit(600);

        try {
            $matches = $this->deleter->matches($validated['sheet_url']);
        } catch (RuntimeException $e) {
            return back()->withErrors(['sheet_url' => $e->getMessage()]);
        }

        $productIds = $includeActive ? [...$matches['inactive'], ...$matches['active']] : $matches['inactive'];

        if (count($productIds) !== (int) $validated['expected_count']) {
            return $this->showPreview($validated['sheet_url'], $includeActive, $matches, changed: true);
        }

        $deleted = $this->deleter->delete($productIds);

        AuditLog::record('Products Deleted via Google Sheet', "{$deleted} products imported from {$validated['sheet_url']}".($includeActive ? ' (including active ones)' : ' (inactive only)'));

        return redirect()->route('admin.products', ['origin' => 'aliexpress'])
            ->with('status', "Deleted {$deleted} products imported from the Google Sheet. Importing the same sheet again will bring them back as drafts.");
    }

    /**
     * @param  array{inactive: array<int, int>, active: array<int, int>}  $matches
     */
    private function showPreview(string $sheetUrl, bool $includeActive, array $matches, bool $changed = false): RedirectResponse
    {
        return redirect()->route('admin.products', ['origin' => 'aliexpress'])->with('sheetDeletePreview', [
            'sheet_url' => $sheetUrl,
            'include_active' => $includeActive,
            'inactive' => count($matches['inactive']),
            'active' => count($matches['active']),
            'changed' => $changed,
        ]);
    }
}
