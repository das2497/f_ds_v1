<x-admin-layout title="Social Media">
    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif

    <div class="card-surface p-3 mb-4 d-flex flex-row align-items-start gap-2" style="background:#EFF6FF;border-color:#BFDBFE">
        <i class="bi bi-info-circle text-primary"></i>
        <div class="small" style="color:#1E40AF">These links appear as icons in the store footer and tell search engines which profiles belong to the store. Leave a field blank to hide that network.</div>
    </div>

    <form action="{{ route('admin.social-links.update') }}" method="POST">
        @csrf
        @method('PUT')

        <div class="table-admin p-4 mb-3">
            <h6 class="mb-3"><i class="bi bi-share me-2 text-accent"></i>Social Media Profiles</h6>
            <div class="row g-3">
                @foreach ($networks as $network => $meta)
                    <div class="col-md-6">
                        <label for="social-{{ $network }}" class="form-label small">{{ $meta['label'] }}</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi {{ $meta['icon'] }}" aria-hidden="true"></i></span>
                            <input type="url" name="{{ $network }}" id="social-{{ $network }}" class="form-control" maxlength="255"
                                   placeholder="{{ $meta['placeholder'] }}" value="{{ old($network, $links[$network] ?? '') }}">
                            @if (filled($links[$network] ?? null))
                                <a href="{{ $links[$network] }}" target="_blank" rel="noopener noreferrer" class="btn btn-outline-secondary" title="Open link"><i class="bi bi-box-arrow-up-right"></i></a>
                            @endif
                        </div>
                        @error($network)
                            <div class="text-danger small mt-1">{{ $message }}</div>
                        @enderror
                    </div>
                @endforeach
            </div>
        </div>

        <button type="submit" class="btn btn-accent">Save Changes</button>
    </form>
</x-admin-layout>
