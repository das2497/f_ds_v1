<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Policy;
use App\Services\Html\DescriptionSanitizer;
use App\Services\Html\PolicyPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PolicyController extends Controller
{
    public function edit(string $policy = 'privacy'): View
    {
        return view('admin.policies.edit', [
            'policy' => PolicyPage::find($policy),
            'names' => PolicyPage::names(),
            'placeholders' => PolicyPage::placeholders(),
        ]);
    }

    public function update(Request $request, string $policy): RedirectResponse
    {
        $validated = $request->validate([
            'heading' => ['required', 'string', 'max:120', PolicyPage::knownPlaceholders(...)],
            'description' => ['required', 'string', 'max:300', PolicyPage::knownPlaceholders(...)],
            'content' => ['required', 'string', 'max:100000', PolicyPage::knownPlaceholders(...), function (string $attribute, mixed $value, \Closure $fail): void {
                if (DescriptionSanitizer::toPlainText(DescriptionSanitizer::sanitizeRich($value)) === '') {
                    $fail('Write the policy before saving it.');
                }
            }],
        ]);

        $validated['content'] = DescriptionSanitizer::sanitizeRich($validated['content']);

        Policy::updateOrCreate(['slug' => $policy], $validated);
        AuditLog::record('Policy Updated', PolicyPage::names()[$policy]);

        return back()->with('status', 'Policy saved. Customers see the new version now.');
    }

    public function destroy(string $policy): RedirectResponse
    {
        Policy::where('slug', $policy)->delete();
        AuditLog::record('Policy Reset', PolicyPage::names()[$policy].' shows its original text again.');

        return back()->with('status', 'The original text is back.');
    }
}
