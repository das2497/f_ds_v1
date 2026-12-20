<x-admin-layout title="Product Page Sections">
    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="alert alert-danger">{{ $errors->first() }}</div>
    @endif

    <div class="card-surface p-3 mb-3 small text-muted-slate">
        <p class="mb-2">One design for the sections under every product's details, above "You May Also Like". The words come from each product's <strong>Page Sections</strong> editor, which "Write with AI" also fills in. Products without any show nothing here.</p>
        <p class="mb-2">The HTML is repeated for each section. These are replaced with the product's own content:
            @foreach (['heading', 'text', 'icon', 'image', 'image_alt', 'product', 'number'] as $placeholder)
                <code>{{ '{'.'{'.$placeholder.'}'.'}' }}</code>
            @endforeach
        </p>
        <p class="mb-0">This code runs on every product page that has sections, so only paste code you trust. Leave the HTML empty to hide the sections everywhere.
            @if ($example)
                <a href="{{ route('products.show', $example) }}" target="_blank" rel="noopener">See it on a product</a>
            @endif
        </p>
    </div>

    <form action="{{ route('admin.product-story.update') }}" method="POST" class="card-surface p-3 mb-3">
        @csrf @method('PUT')
        @foreach (['html' => 'HTML (one section)', 'css' => 'CSS', 'js' => 'JavaScript'] as $part => $label)
            <div class="mb-3">
                <label class="form-label small" for="story-{{ $part }}">{{ $label }}</label>
                <textarea name="{{ $part }}" id="story-{{ $part }}" class="form-control font-monospace small" rows="14" maxlength="20000" spellcheck="false" wrap="off">{{ old($part, $template[$part]) }}</textarea>
            </div>
        @endforeach
        <button type="submit" class="btn btn-accent">Save Template</button>
    </form>

    <form action="{{ route('admin.product-story.destroy') }}" method="POST" onsubmit="return confirm('Replace your template with the original one?');">
        @csrf @method('DELETE')
        <button type="submit" class="btn btn-outline-secondary btn-sm">Use the original template</button>
    </form>
</x-admin-layout>
