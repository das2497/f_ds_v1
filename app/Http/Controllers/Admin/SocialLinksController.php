<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\SocialLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SocialLinksController extends Controller
{
    public function index(): View
    {
        return view('admin.social-links.index', [
            'networks' => SocialLinks::NETWORKS,
            'links' => SocialLinks::all(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $rules = collect(SocialLinks::NETWORKS)
            ->mapWithKeys(fn ($meta, string $network) => [$network => ['nullable', 'url:http,https', 'max:255']])
            ->all();

        $validated = $request->validate($rules, [
            '*.url' => 'Enter the full link, starting with https://',
        ]);

        $old = SocialLinks::all();
        SocialLinks::save($validated);
        $new = SocialLinks::all();

        $changed = collect($new)
            ->filter(fn (string $url, string $network) => $url !== ($old[$network] ?? ''))
            ->map(fn (string $url, string $network) => SocialLinks::NETWORKS[$network]['label'].': '.($url ?: '(hidden)'));

        if ($changed->isNotEmpty()) {
            AuditLog::record('Social Links Updated', $changed->implode(', '));
        }

        return back()->with('status', $changed->isNotEmpty() ? 'Social media links updated.' : 'No changes submitted.');
    }
}
