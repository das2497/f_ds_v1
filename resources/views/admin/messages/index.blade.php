<x-admin-layout title="Messages">
    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif

    <form method="GET" class="d-flex flex-wrap gap-2 mb-3">
        <input type="search" name="q" value="{{ request('q') }}" class="form-control form-control-sm" placeholder="Name, email, order or text..." aria-label="Search messages" style="width:240px">
        <select name="status" class="form-select form-select-sm" style="width:auto" aria-label="Status" onchange="this.form.submit()">
            <option value="">All messages</option>
            <option value="unread" @selected(request('status') === 'unread')>Unread only</option>
        </select>
        <button class="btn btn-sm btn-outline-secondary" type="submit" aria-label="Search"><i class="bi bi-search"></i></button>
    </form>

    <div class="table-admin p-3 table-responsive">
        <table class="table table-admin align-middle mb-0">
            <thead>
                <tr><th>From</th><th>About</th><th>Message</th><th>Received</th><th></th></tr>
            </thead>
            <tbody>
                @forelse ($messages as $message)
                    <tr class="{{ $message->read_at ? '' : 'fw-semibold' }}">
                        <td>
                            {{ $message->name }}
                            @unless ($message->read_at)
                                <span class="badge rounded-pill bg-danger">New</span>
                            @endunless
                            <div class="small text-muted-slate fw-normal">{{ $message->email }}</div>
                        </td>
                        <td class="small">
                            {{ $message->topicLabel() }}
                            @if ($message->order_number)
                                <div class="text-muted-slate fw-normal">{{ $message->order_number }}</div>
                            @endif
                        </td>
                        <td class="small" style="max-width:320px">{{ Str::limit($message->message, 90) }}</td>
                        <td class="small text-muted-slate fw-normal text-nowrap">{{ $message->created_at->format('M j, Y g:i A') }}</td>
                        <td class="text-end"><a href="{{ route('admin.messages.show', $message) }}" class="btn btn-sm btn-outline-secondary">Open</a></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center text-muted-slate py-4">{{ request()->hasAny(['q', 'status']) ? 'No messages match.' : 'No messages yet.' }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-3">{{ $messages->links() }}</div>
</x-admin-layout>
