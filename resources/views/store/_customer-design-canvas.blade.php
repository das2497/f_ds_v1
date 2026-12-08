{{--
    Customer-facing twin of admin/products/_design-canvas.blade.php — same
    Fabric.js canvas (shared via resources/js/design-canvas-core.js), but
    shown inline on the product page instead of inside an admin modal, and
    "Add to Cart" (not a per-placement "Save Design") is what exports and
    uploads every placement — see resources/js/customer-design-canvas.js.
    Callers pass:
      $placements      array    ['front' => ['width'=>.., 'height'=>.., 'dpi'=>..], ...]
      $referenceImage  ?string  faint backdrop shown behind the canvas for visual reference only; swapped by the
                                 page's own variant-picker script (via .js-design-reference) as the shopper changes
                                 color/size, same as the admin canvas's $referenceImage.
--}}
<div class="card-surface p-3 mb-4 js-customer-design-app"
     data-save-url="{{ route('custom-prints.design-save', $product) }}"
     data-upload-url="{{ route('custom-prints.design-upload') }}">
    <h2 class="h6 mb-1"><i class="bi bi-brush me-1" aria-hidden="true"></i> Design your own</h2>
    <p class="small text-muted-slate mb-3">Add your own text or artwork below — this exact design is what gets printed.</p>

    <ul class="nav nav-pills mb-3">
        @foreach ($placements as $placement => $spec)
            <li class="nav-item">
                <button type="button" class="nav-link js-design-tab {{ $loop->first ? 'active' : '' }}" data-placement="{{ $placement }}">{{ ucfirst($placement) }}</button>
            </li>
        @endforeach
    </ul>

    @foreach ($placements as $placement => $spec)
        <div class="js-design-panel" data-placement="{{ $placement }}" @if (! $loop->first) style="display:none" @endif>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                <button type="button" class="btn btn-sm btn-outline-secondary js-design-add-text"><i class="bi bi-type"></i> Add Text</button>
                <label class="btn btn-sm btn-outline-secondary mb-0">
                    <i class="bi bi-image"></i> Add Image
                    <input type="file" accept="image/png,image/jpeg,image/webp" class="d-none js-design-add-image">
                </label>
                <button type="button" class="btn btn-sm btn-outline-secondary js-design-delete"><i class="bi bi-trash"></i> Delete Selected</button>
                <button type="button" class="btn btn-sm btn-outline-secondary js-design-clear">Clear</button>
                <span class="vr mx-1"></span>
                <input type="color" class="form-control form-control-sm js-design-color" style="width:42px;padding:2px" value="#111827" title="Text color">
                <select class="form-select form-select-sm js-design-font" style="width:140px" title="Font">
                    <option value="Arial">Arial</option>
                    <option value="Georgia">Georgia</option>
                    <option value="Courier New">Courier New</option>
                    <option value="Impact">Impact</option>
                    <option value="Verdana">Verdana</option>
                </select>
                <input type="number" class="form-control form-control-sm js-design-font-size" style="width:70px" value="48" min="8" title="Font size">
            </div>

            <div class="design-canvas-wrap" style="position:relative;width:420px;max-width:100%;background:#F8FAFC;border:1px solid var(--color-border);border-radius:8px;overflow:hidden">
                @if ($referenceImage ?? null)
                    <img src="{{ $referenceImage }}" alt="" class="js-design-reference" style="position:absolute;inset:0;width:100%;height:100%;object-fit:contain;opacity:.9;pointer-events:none">
                @endif
                <canvas class="js-design-canvas"></canvas>
            </div>

            <div class="form-text">Print area: {{ number_format($spec['width']) }}×{{ number_format($spec['height']) }}px{{ isset($spec['dpi']) ? ' @ '.$spec['dpi'].' DPI' : '' }}.</div>
        </div>
    @endforeach

    <p class="small mt-2 js-customer-design-status text-muted-slate"></p>

    <script type="application/json" class="js-design-config">{!! json_encode(['placements' => $placements, 'existingDesign' => []]) !!}</script>
</div>

@once
    @vite(['resources/js/customer-design-canvas.js'])
@endonce
