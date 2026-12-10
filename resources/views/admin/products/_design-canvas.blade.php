{{--
    Printful print-on-demand design studio, opened from a "Design" button on
    one variant row. Included once per variant from both
    admin/products/create.blade.php (pre-publish draft, saved against the
    VendorProductCandidate keyed by the row's vendor SKU — no real
    ProductVariant row exists yet) and admin/products/edit.blade.php (saved
    directly against that ProductVariant). Only where it saves differs.

    The markup here is deliberately tiny: a product can have dozens of
    variants, so the full editor UI (side panels, toolbars, layers) is built
    by resources/js/design-studio.js the first time a modal is opened,
    instead of being rendered upfront once per row.

    Callers pass:
      $modalId         string   unique DOM id for this row's modal
      $variantLabel    string   shown in the editor title
      $saveUrl         string   endpoint each placement's save posts to
      $placements      array    ['front' => ['width'=>..,'height'=>..,'dpi'=>..], ...]
      $existingDesign  array    previously saved design_data, keyed by placement
      $referenceImage  ?string  product photo shown behind the print area (never exported)
      $extraFields     array    extra key => value fields posted alongside the save (e.g. vendor_sku)
      $mockupUrl       ?string  endpoint that starts a Printful mockup from the saved design (enables the Mockup panel)
      $mockupImageUrl  ?string  endpoint that adds a finished mockup to the product's photos (published products only)
--}}
<div class="modal fade js-design-canvas-modal" id="{{ $modalId }}" tabindex="-1" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-fullscreen">
        <div class="modal-content ds-root">
            <div class="js-design-studio h-100"
                 data-title="{{ $variantLabel }}"
                 data-save-url="{{ $saveUrl }}"
                 data-upload-url="{{ route('admin.product-designs.upload-image') }}"
                 data-reference-image="{{ $referenceImage }}"
                 data-extra-fields="{{ json_encode($extraFields ?? []) }}"
                 data-mockup-url="{{ $mockupUrl ?? '' }}"
                 data-mockup-status-url="{{ route('admin.product-mockups.status') }}"
                 data-mockup-image-url="{{ $mockupImageUrl ?? '' }}">
                <div class="d-flex h-100 align-items-center justify-content-center text-muted-slate">Loading design studio…</div>
            </div>
            <script type="application/json" class="js-design-config">{!! json_encode(['placements' => $placements, 'existingDesign' => $existingDesign]) !!}</script>
        </div>
    </div>
</div>

@once
    @vite(['resources/js/admin-design-canvas.js'])
@endonce
