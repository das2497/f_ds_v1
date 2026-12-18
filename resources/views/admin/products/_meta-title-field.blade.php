{{-- Expects $value (the saved meta title, if any) and $fallback (the text used when it's left blank). --}}
@php $metaTitleSuffix = ' — '.config('store.name'); @endphp
<div class="col-12">
    <label class="form-label small" for="metaTitle">Meta Title <span class="text-muted-slate">(optional)</span></label>
    <input type="text" name="meta_title" id="metaTitle" class="form-control @error('meta_title') is-invalid @enderror" maxlength="255" placeholder="{{ $fallback ?? '' }}" value="{{ old('meta_title', $value ?? null) }}">
    @error('meta_title')
        <div class="invalid-feedback">{{ $message }}</div>
    @enderror
    <div class="form-text"><span id="metaTitleCount">0</span> characters including "{{ $metaTitleSuffix }}", which is added automatically — Google shows about 60. Leave blank to use the shop title.</div>
    <script>
        (function () {
            var field = document.getElementById('metaTitle');
            var count = document.getElementById('metaTitleCount');
            var suffixLength = {{ mb_strlen($metaTitleSuffix) }};
            var update = function () { count.textContent = field.value.length ? field.value.length + suffixLength : 0; };
            field.addEventListener('input', update);
            update();
        })();
    </script>
</div>
