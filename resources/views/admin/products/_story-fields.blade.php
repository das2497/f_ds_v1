{{-- Optional $product: the product being edited, if any. --}}
@php
    use App\Services\Html\ProductStory;

    $pageSections = old('page_sections', $product->page_sections ?? null) ?: ProductStory::sampleTemplate();
@endphp
<div class="col-12">
    <label class="form-label small">Page Sections <span class="text-muted-slate">(optional)</span></label>
    <x-rich-text-editor name="page_sections" :rows="10" :icons="ProductStory::ICONS" :section="ProductStory::sampleSection()">{{ $pageSections }}</x-rich-text-editor>
    <div class="form-text">
        Full-width sections under the product details. Each Heading starts a new section; click one to pick its icon.
        The first image you add to a section becomes its photo, otherwise one of the product's photos is used.
        Write over the sample text in [brackets] and delete what you don't need. Sections left as samples aren't shown.
    </div>
</div>
