<x-admin-layout title="Message">
    <div class="d-flex justify-content-between align-items-start mb-3 flex-wrap gap-2">
        <div>
            <h4 class="mb-1">{{ $message->topicLabel() }}</h4>
            <div class="text-muted-slate small">{{ $message->name }} &middot; {{ $message->email }}</div>
            <div class="text-muted-slate small">{{ $message->created_at->format('M j, Y g:i A') }}</div>
        </div>
        <a href="{{ route('admin.messages') }}" class="small text-accent text-decoration-none"><i class="bi bi-arrow-left"></i> Back to Messages</a>
    </div>

    @if ($message->order_number)
        <div class="card-surface p-3 mb-3 small">
            Order:
            @if ($order)
                <a href="{{ route('admin.orders.show', $order) }}" class="text-accent">{{ $order->order_number }}</a>
                @if (strcasecmp($order->email, $message->email) !== 0)
                    <div class="text-danger mt-1"><i class="bi bi-exclamation-triangle"></i> This order was placed with a different email address. Make sure the sender is the customer before sharing its details.</div>
                @endif
            @else
                {{ $message->order_number }} <span class="text-muted-slate">(no order has this number)</span>
            @endif
        </div>
    @endif

    <div class="card-surface p-4 mb-3" style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $message->message }}</div>

    <div class="d-flex flex-wrap gap-2">
        <a href="mailto:{{ $message->email }}?subject={{ rawurlencode('Re: '.$message->topicLabel().($message->order_number ? " (order {$message->order_number})" : '')) }}" class="btn btn-sm btn-accent"><i class="bi bi-reply"></i> Reply by email</a>
        <form action="{{ route('admin.messages.unread', $message) }}" method="POST">
            @csrf
            <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="bi bi-envelope"></i> Mark as unread</button>
        </form>
        <form action="{{ route('admin.messages.destroy', $message) }}" method="POST" onsubmit="return confirm('Delete this message? This cannot be undone.');">
            @csrf
            @method('DELETE')
            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i> Delete</button>
        </form>
    </div>
</x-admin-layout>
