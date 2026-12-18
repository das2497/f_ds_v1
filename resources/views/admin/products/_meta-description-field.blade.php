{{-- Expects $value (the saved meta description, if any) and $fallback (the text used when it's left blank). --}}
<div class="col-12">
    <label class="form-label small" for="metaDescription">Meta Description <span class="text-muted-slate">(optional)</span></label>
    <textarea name="meta_description" id="metaDescription" class="form-control @error('meta_description') is-invalid @enderror" rows="2" maxlength="320" placeholder="{{ $fallback ?? '' }}">{{ old('meta_description', $value ?? null) }}</textarea>
    @error('meta_description')
        <div class="invalid-feedback">{{ $message }}</div>
    @enderror
    <div class="form-text"><span id="metaDescriptionCount">0</span> characters — Google shows about 150–160. Leave blank to use the start of the shop description.</div>
    <script>
        (function () {
            var field = document.getElementById('metaDescription');
            var count = document.getElementById('metaDescriptionCount');
            var update = function () { count.textContent = field.value.length; };
            field.addEventListener('input', update);
            update();
        })();
    </script>
</div>
