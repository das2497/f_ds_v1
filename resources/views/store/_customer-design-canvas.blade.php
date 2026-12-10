{{--
    Customer-facing twin of admin/products/_design-canvas.blade.php — the
    same full-screen design studio (resources/js/design-studio.js, in
    'customer' mode), opened from a summary card on the product page.
    "Done" only closes the studio; "Add to Cart" is what exports and
    uploads every placement — see resources/js/customer-design-canvas.js.
    Callers pass:
      $placements      array    ['front' => ['width'=>.., 'height'=>.., 'dpi'=>..], ...]
      $referenceImage  ?string  product photo shown behind the print area for reference only (never printed);
                                 the page's variant-picker script swaps every .js-design-reference image and the
                                 studio's data-reference-image as the shopper changes color/size.
--}}
<div class="card-surface p-3 mb-4 js-customer-design-app"
     data-save-url="{{ route('custom-prints.design-save', $product) }}">
    <h2 class="h6 mb-1"><i class="bi bi-brush me-1" aria-hidden="true"></i> Design your own</h2>
    <p class="small text-muted-slate mb-3">Upload artwork, add text and arrange it in our design studio — this exact design is what gets printed.</p>

    <div class="ds-summary__previews mb-3 js-design-previews" style="display:none"></div>

    <button type="button" class="btn btn-accent w-100 js-design-open" data-bs-toggle="modal" data-bs-target="#customerDesignStudio">
        <i class="bi bi-palette me-1" aria-hidden="true"></i> <span class="js-design-open-label">Start designing</span>
    </button>

    <p class="small mt-2 mb-0 js-customer-design-status text-muted-slate"></p>
</div>

<div class="modal fade" id="customerDesignStudio" tabindex="-1" aria-label="Design studio" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-fullscreen">
        <div class="modal-content ds-root">
            <div class="js-design-studio h-100"
                 data-title="{{ $product->title }}"
                 data-upload-url="{{ route('custom-prints.design-upload') }}"
                 data-reference-image="{{ $referenceImage }}">
                <div class="d-flex h-100 align-items-center justify-content-center text-muted-slate">Loading design studio…</div>
            </div>
            <script type="application/json" class="js-design-config">{!! json_encode(['placements' => $placements, 'existingDesign' => [], 'mockup' => $mockup ?? ['templates' => [], 'variants' => []]], JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
        </div>
    </div>
</div>

@once
    @vite(['resources/js/customer-design-canvas.js'])
@endonce
