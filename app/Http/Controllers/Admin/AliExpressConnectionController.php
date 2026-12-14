<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\Vendor\AliExpressService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The AliExpress OAuth round trip: Connect sends the admin to AliExpress
 * to sign in with the dropshipper account, and AliExpress sends them back
 * to callback() with a one-time code that's swapped for API tokens.
 */
class AliExpressConnectionController extends Controller
{
    public function __construct(private readonly AliExpressService $aliExpress) {}

    public function connect(Request $request): RedirectResponse
    {
        if (! $this->aliExpress->credentialsConfigured()) {
            return redirect()->route('admin.settings-gateways')
                ->withErrors(['aliexpress' => 'Save the AliExpress App Key and App Secret first, then click Connect.']);
        }

        $state = Str::random(40);
        $request->session()->put('aliexpress_oauth_state', $state);

        return redirect()->away($this->aliExpress->authorizeUrl(route('admin.aliexpress.callback'), $state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $expectedState = $request->session()->pull('aliexpress_oauth_state');

        // AliExpress may not echo `state` back; when it does, it must match
        // the one this admin's own Connect click started.
        if ($request->filled('state') && ! hash_equals((string) $expectedState, (string) $request->query('state'))) {
            return redirect()->route('admin.settings-gateways')
                ->withErrors(['aliexpress' => 'That AliExpress sign-in didn\'t come from this page — click Connect AliExpress again.']);
        }

        if (blank($request->query('code'))) {
            return redirect()->route('admin.settings-gateways')
                ->withErrors(['aliexpress' => 'AliExpress didn\'t authorize the connection'.($request->filled('error_description') ? ': '.$request->query('error_description') : '.')]);
        }

        try {
            $token = $this->aliExpress->connectWithCode((string) $request->query('code'));
        } catch (\Throwable $e) {
            return redirect()->route('admin.settings-gateways')
                ->withErrors(['aliexpress' => 'Couldn\'t finish connecting AliExpress: '.$e->getMessage()]);
        }

        $account = $token['user_nick'] ?? $token['account'] ?? 'account';
        AuditLog::record('AliExpress Connected', "Connected AliExpress account {$account}.");

        return redirect()->route('admin.settings-gateways')->with('status', "AliExpress connected ({$account}).");
    }

    public function disconnect(): RedirectResponse
    {
        $this->aliExpress->disconnect();
        AuditLog::record('AliExpress Disconnected', 'Removed the stored AliExpress API tokens.');

        return redirect()->route('admin.settings-gateways')->with('status', 'AliExpress disconnected.');
    }
}
