<x-admin-layout title="Policies">
    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="alert alert-danger">{{ $errors->first() }}</div>
    @endif

    <div class="d-flex flex-wrap gap-2 mb-3">
        @foreach ($names as $slug => $name)
            <a href="{{ route('admin.policies.edit', $slug) }}" class="btn btn-sm {{ $slug === $policy->slug ? 'btn-accent' : 'btn-outline-secondary' }}" @if ($slug === $policy->slug) aria-current="page" @endif>{{ $name }}</a>
        @endforeach
    </div>

    <div class="card-surface p-3 mb-3 small text-muted-slate">
        <p class="mb-2">Saving changes the live page right away. Every <strong>Heading</strong> becomes a section listed under "On this page", and the "Last updated" date becomes the day you save a change.</p>
        <p class="mb-2">These are replaced with the store's own details:
            @foreach ($placeholders as $placeholder => $value)
                <code>{{ $placeholder }}</code> ({{ $value }}){{ $loop->last ? '' : ',' }}
            @endforeach
        </p>
        <p class="mb-0">{{ $policy->isOriginal ? 'Showing the original text.' : 'Last changed '.$policy->updatedAt->format('F j, Y').'.' }}
            <a href="{{ route('policies.'.$policy->slug) }}" target="_blank" rel="noopener">See the page</a>
        </p>
    </div>

    <form action="{{ route('admin.policies.update', $policy->slug) }}" method="POST" class="card-surface p-3 mb-3">
        @csrf @method('PUT')
        <div class="mb-3">
            <label class="form-label small" for="policy-heading">Page title</label>
            <input type="text" name="heading" id="policy-heading" class="form-control" maxlength="120" value="{{ old('heading', $policy->heading) }}" required>
        </div>
        <div class="mb-3">
            <label class="form-label small" for="policy-description">Description for search engines</label>
            <textarea name="description" id="policy-description" class="form-control" rows="2" maxlength="300" required>{{ old('description', $policy->description) }}</textarea>
        </div>
        <div class="mb-3">
            <label class="form-label small">Policy text</label>
            <x-rich-text-editor name="content" :rows="20">{{ old('content', $policy->content) }}</x-rich-text-editor>
        </div>
        <button type="submit" class="btn btn-accent">Save Policy</button>
    </form>

    @unless ($policy->isOriginal)
        <form action="{{ route('admin.policies.destroy', $policy->slug) }}" method="POST" onsubmit="return confirm('Replace your version with the original text? Your version will be lost.');">
            @csrf @method('DELETE')
            <button type="submit" class="btn btn-outline-secondary btn-sm">Use the original text</button>
        </form>
    @endunless
</x-admin-layout>
