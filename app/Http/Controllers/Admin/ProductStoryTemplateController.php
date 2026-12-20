<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Product;
use App\Services\Html\ProductStory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The one template behind the sections under every product's details.
 */
class ProductStoryTemplateController extends Controller
{
    public function edit(): View
    {
        return view('admin.product-story.edit', [
            'template' => ProductStory::template(),
            'example' => Product::where('is_active', true)->where('is_customizable', false)->whereNotNull('story_sections')->latest('updated_at')->first(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'html' => ['present', 'nullable', 'string', 'max:20000'],
            'css' => ['present', 'nullable', 'string', 'max:20000'],
            'js' => ['present', 'nullable', 'string', 'max:20000'],
        ]);

        ProductStory::saveTemplate(array_map(strval(...), $validated));
        AuditLog::record('Product Section Template Updated', 'The template shown under every product\'s details was changed.');

        return back()->with('status', 'Template saved. Every product page uses it now.');
    }

    public function destroy(): RedirectResponse
    {
        ProductStory::saveTemplate(null);
        AuditLog::record('Product Section Template Reset', 'The original template is used again.');

        return back()->with('status', 'The original template is back.');
    }
}
