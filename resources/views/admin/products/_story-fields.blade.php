{{-- Optional $product: the product being edited, if any. --}}
@php
    use App\Services\Html\ProductStory;

    $sampleSection = ProductStory::sampleSection();
    $pageSections = old('page_sections', $product->page_sections ?? null) ?: str_repeat($sampleSection, ProductStory::SECTION_COUNT);
@endphp
<div class="col-12">
    <label class="form-label small">Page Sections <span class="text-muted-slate">(optional)</span></label>
    <x-rich-text-editor name="page_sections" :rows="10" :icons="ProductStory::ICONS" :section="$sampleSection">{{ $pageSections }}</x-rich-text-editor>
    <div class="form-text">
        Full-width sections under the product details. Each Heading starts a new section; click one to pick its icon.
        The first image you add to a section becomes its photo, otherwise one of the product's photos is used.
        Sample sections you don't change aren't shown.
    </div>
</div>
