{{-- Optional $product: the product being edited, if any. --}}
@php
    use App\Services\Html\ProductStory;
@endphp
<div class="col-12">
    <fieldset>
        <legend class="form-label small fw-normal">Page Sections <span class="text-muted-slate">(optional)</span></legend>
        @for ($i = 0; $i < ProductStory::MAX_SECTIONS; $i++)
            @php
                $icon = old("story_sections.$i.icon", $product->story_sections[$i]['icon'] ?? ProductStory::ICONS[0]);
            @endphp
            <div class="border rounded p-2 mb-2">
                <div class="d-flex gap-2 mb-2">
                    <select name="story_sections[{{ $i }}][icon]" class="form-select" style="width:170px" aria-label="Section {{ $i + 1 }} icon">
                        @foreach (ProductStory::ICONS as $option)
                            <option value="{{ $option }}" @selected($icon === $option)>{{ Str::headline($option) }}</option>
                        @endforeach
                    </select>
                    <input type="text" name="story_sections[{{ $i }}][heading]" class="form-control @error("story_sections.$i.heading") is-invalid @enderror" maxlength="{{ ProductStory::MAX_HEADING_LENGTH }}"
                           aria-label="Section {{ $i + 1 }} heading" placeholder="Section {{ $i + 1 }} heading"
                           value="{{ old("story_sections.$i.heading", $product->story_sections[$i]['heading'] ?? null) }}">
                </div>
                <textarea name="story_sections[{{ $i }}][text]" class="form-control @error("story_sections.$i.text") is-invalid @enderror" rows="2" maxlength="{{ ProductStory::MAX_TEXT_LENGTH }}"
                          aria-label="Section {{ $i + 1 }} text" placeholder="Two or three sentences">{{ old("story_sections.$i.text", $product->story_sections[$i]['text'] ?? null) }}</textarea>
                @if ($errors->has("story_sections.$i.heading") || $errors->has("story_sections.$i.text"))
                    <div class="text-danger small mt-1">A section needs both a heading (up to {{ ProductStory::MAX_HEADING_LENGTH }} characters) and a text (up to {{ ProductStory::MAX_TEXT_LENGTH }}).</div>
                @endif
            </div>
        @endfor
        <div class="form-text">Full-width sections under the product details, each with one of the product's photos. Leave all empty to show none.</div>
    </fieldset>
</div>
