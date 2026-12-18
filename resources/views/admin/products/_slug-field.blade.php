{{-- Expects $product when editing; omit it on the create pages. --}}
@php $slugProduct = $product ?? null; @endphp
<div class="col-12">
    <label class="form-label small" for="productSlug">URL Slug @unless ($slugProduct)<span class="text-muted-slate">(optional)</span>@endunless</label>
    <div class="input-group">
        <span class="input-group-text small">{{ url($slugProduct?->is_customizable ? '/custom-prints' : '/products') }}/</span>
        <input type="text" name="slug" id="productSlug" class="form-control @error('slug') is-invalid @enderror" maxlength="255" autocomplete="off" spellcheck="false" value="{{ old('slug', $slugProduct?->slug) }}">
    </div>
    @error('slug')
        <div class="invalid-feedback d-block">{{ $message }}</div>
    @enderror
    <div class="form-text">
        Lowercase letters, numbers and hyphens; spaces become hyphens when you save.
        @if ($slugProduct)
            If you change it, the old URL redirects to the new one.
        @else
            Leave blank to make it from the shop title.
        @endif
    </div>
</div>
