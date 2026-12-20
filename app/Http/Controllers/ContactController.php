<?php

namespace App\Http\Controllers;

use App\Mail\ContactMessageMail;
use App\Models\ContactMessage;
use App\Services\Alerts\AdminAlerts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ContactController extends Controller
{
    private const RECENT_ORDERS = 10;

    public function show(Request $request): View
    {
        return view('store.contact', [
            'topics' => ContactMessage::TOPICS,
            'recentOrders' => $request->user()?->orders()->latest()->limit(self::RECENT_ORDERS)->get(['order_number', 'created_at']) ?? collect(),
        ]);
    }

    public function store(Request $request, AdminAlerts $alerts): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'topic' => ['required', Rule::in(array_keys(ContactMessage::TOPICS))],
            'order_number' => ['nullable', 'string', 'max:50'],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
        ]);

        // People never see the "website" field, so only a bot fills it in.
        if (blank($request->input('website'))) {
            $message = ContactMessage::create($validated);

            Mail::to(config('store.contact.email'))->queue(new ContactMessageMail(
                $message->name,
                $message->email,
                $message->topicLabel(),
                $message->order_number,
                $message->message,
            ));
            $alerts->contactMessageReceived($message);
        }

        return redirect()->route('contact')->with('status', 'Thank you! We\'ll reply to '.$validated['email'].'.');
    }
}
