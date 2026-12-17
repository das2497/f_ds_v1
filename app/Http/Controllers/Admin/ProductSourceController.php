<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductSource;
use App\Models\ProductVariantSourceSku;
use App\Services\Vendor\AliExpressService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * An AliExpress product's listings: the primary it is bought from and the
 * backups each variant falls back to, in order, when the ones before can't
 * supply it. Variants are only matched to a new listing by the next sync.
 */
class ProductSourceController extends Controller
{
    public function store(Request $request, Product $product, AliExpressService $aliExpress): RedirectResponse
    {
        $validated = $request->validate([
            'source_url' => ['required', 'string', 'max:2048'],
        ], ['source_url.required' => 'Paste an AliExpress product link first.']);

        $externalId = AliExpressService::externalIdFromUrl($validated['source_url']);

        if ($externalId === null) {
            return back()->withErrors(['source_url' => 'That isn\'t an AliExpress product link — it should contain /item/{number}.html.'])->withInput();
        }

        $sources = $aliExpress->sourcesFor($product);

        if ($sources->contains('external_id', $externalId)) {
            return back()->withErrors(['source_url' => 'That AliExpress listing is already one of this product\'s links.'])->withInput();
        }

        $source = $product->sources()->create([
            'url' => $validated['source_url'],
            'external_id' => $externalId,
            'priority' => ($sources->max('priority') ?? 0) + 1,
        ]);

        $this->renumber($product);

        AuditLog::record('Product Source Added', "\"{$product->title}\" (#{$product->id}): {$source->fresh()->label()} {$source->url}");

        return back()->with('status', "Added as {$source->fresh()->label()}. Click \"Sync from AliExpress API\" to match its variants.");
    }

    public function moveUp(ProductSource $source): RedirectResponse
    {
        $product = $source->product;
        $ordered = $product->sources()->get()->values();
        $position = $ordered->search(fn (ProductSource $candidate) => $candidate->is($source));

        if ($position > 0) {
            $ordered->splice($position - 1, 2, [$source, $ordered[$position - 1]]);
            $this->renumber($product, $ordered);
        }

        AuditLog::record('Product Source Reordered', "\"{$product->title}\" (#{$product->id}): {$source->url} is now {$source->fresh()->label()}");

        return back()->with('status', "That listing is now {$source->fresh()->label()}. The next sync or stock check orders each variant from the first listing that has it.");
    }

    /**
     * Variants that were ordered from it move to their SKU on the next
     * listing that has one, until the next sync re-checks cost and stock.
     */
    public function destroy(ProductSource $source): RedirectResponse
    {
        $product = $source->product;

        if ($product->sources()->count() <= 1) {
            return back()->withErrors(['source_url' => 'Can\'t remove the only AliExpress link — add another one first.']);
        }

        $label = $source->label();
        $moved = 0;

        DB::transaction(function () use ($product, $source, &$moved) {
            $affected = $product->variants()->where('product_source_id', $source->id)->get();
            $source->delete();

            foreach ($affected as $variant) {
                $next = ProductVariantSourceSku::where('product_variant_id', $variant->id)
                    ->join('product_sources', 'product_sources.id', '=', 'product_variant_source_skus.product_source_id')
                    ->orderBy('product_sources.priority')
                    ->orderBy('product_sources.id')
                    ->first(['product_variant_source_skus.*']);

                $variant->update([
                    'product_source_id' => $next?->product_source_id,
                    'vendor_sku' => $next?->vendor_sku,
                ]);
                $moved++;
            }

            $this->renumber($product);
        });

        AuditLog::record('Product Source Removed', "\"{$product->title}\" (#{$product->id}): {$label} {$source->url}");

        $message = "{$label} link removed.";

        if ($moved > 0) {
            $message .= " {$moved} variant(s) were ordered from it — click \"Sync from AliExpress API\" to refresh their cost and stock from the remaining links.";
        }

        return back()->with('status', $message);
    }

    /**
     * Priorities 1..n in the given order (default: the current one), with
     * the product's source link kept pointing at its primary.
     *
     * @param  Collection<int, ProductSource>|null  $ordered
     */
    private function renumber(Product $product, ?Collection $ordered = null): void
    {
        $ordered ??= $product->sources()->get();

        foreach ($ordered->values() as $index => $source) {
            $source->update(['priority' => $index + 1]);
        }

        $product->unsetRelation('sources');

        if ($ordered->isNotEmpty() && $product->source_url !== $ordered->first()->url) {
            $product->update(['source_url' => $ordered->first()->url]);
        }
    }
}
