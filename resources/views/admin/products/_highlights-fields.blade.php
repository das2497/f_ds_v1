{{-- Optional $product: the product being edited, if any. --}}
<div class="col-12">
    <label class="form-label small" for="shortDescription">Short Description <span class="text-muted-slate">(optional)</span></label>
    <textarea name="short_description" id="shortDescription" class="form-control @error('short_description') is-invalid @enderror" rows="2" maxlength="200" placeholder="One or two sentences on why a shopper would want this">{{ old('short_description', $product->short_description ?? null) }}</textarea>
    @error('short_description')
        <div class="invalid-feedback">{{ $message }}</div>
    @enderror
    <div class="form-text">Shown under the title on the product page. Up to 200 characters.</div>
</div>
<div class="col-12">
    <fieldset>
        <legend class="form-label small fw-normal">Key Benefits <span class="text-muted-slate">(optional)</span></legend>
        @for ($i = 0; $i < 3; $i++)
            <input type="text" name="highlights[{{ $i }}]" class="form-control mb-2 @error("highlights.$i") is-invalid @enderror" maxlength="80"
                   aria-label="Key benefit {{ $i + 1 }}" placeholder="Benefit {{ $i + 1 }}"
                   value="{{ old("highlights.$i", $product->highlights[$i] ?? null) }}">
            @error("highlights.$i")
                <div class="invalid-feedback mb-2">{{ $message }}</div>
            @enderror
        @endfor
        <div class="form-text">Shown with check marks under the price. Up to 80 characters each — only claims the product really meets.</div>
    </fieldset>
</div>
