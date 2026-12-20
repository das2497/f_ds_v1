<?php

namespace App\Http\Controllers;

use App\Mail\ContactMessageMail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ContactController extends Controller
{
    /** @var array<string, string> */
    public const TOPICS = [
        'order' => 'Order or delivery',
        'return' => 'Return or refund',
        'product' => 'Product question',
        'account' => 'My account',
        'other' => 'Something else',
    ];

    private const RECENT_ORDERS = 10;

    public function show(Request $request): View
    {
        return view('store.contact', [
            'topics' => self::TOPICS,
            'recentOrders' => $request->user()?->orders()->latest()->limit(self::RECENT_ORDERS)->get(['order_number', 'created_at']) ?? collect(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'topic' => ['required', Rule::in(array_keys(self::TOPICS))],
            'order_number' => ['nullable', 'string', 'max:50'],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
        ]);

        // People never see the "website" field, so only a bot fills it in.
        if (blank($request->input('website'))) {
            Mail::to(config('store.contact.email'))->queue(new ContactMessageMail(
                $validated['name'],
                $validated['email'],
                self::TOPICS[$validated['topic']],
                $validated['order_number'] ?? null,
                $validated['message'],
            ));
        }

        return redirect()->route('contact')->with('status', 'Thank you! We\'ll reply to '.$validated['email'].'.');
    }
}
