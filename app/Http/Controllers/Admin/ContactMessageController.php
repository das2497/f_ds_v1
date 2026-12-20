<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ContactMessage;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ContactMessageController extends Controller
{
    public function index(Request $request): View
    {
        $messages = ContactMessage::query()
            ->when($request->query('status') === 'unread', fn (Builder $query) => $query->whereNull('read_at'))
            ->when($request->filled('q'), fn (Builder $query) => $query->whereAny(
                ['name', 'email', 'order_number', 'message'], 'like', '%'.$request->string('q').'%'
            ))
            ->latest()
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        return view('admin.messages.index', compact('messages'));
    }

    public function show(ContactMessage $message): View
    {
        if ($message->read_at === null) {
            $message->update(['read_at' => now()]);
        }

        return view('admin.messages.show', [
            'message' => $message,
            'order' => filled($message->order_number)
                ? Order::where('order_number', ltrim(trim($message->order_number), '#'))->first()
                : null,
        ]);
    }

    public function markUnread(ContactMessage $message): RedirectResponse
    {
        $message->update(['read_at' => null]);

        return redirect()->route('admin.messages')->with('status', 'Message marked as unread.');
    }

    public function destroy(ContactMessage $message): RedirectResponse
    {
        $message->delete();
        AuditLog::record('Contact Message Deleted', "From {$message->name} on {$message->created_at->format('M j, Y')}");

        return redirect()->route('admin.messages')->with('status', 'Message deleted.');
    }
}
