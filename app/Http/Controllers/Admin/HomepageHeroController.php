<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\HomepageHeroPanel;
use App\Services\Images\ImageOptimizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class HomepageHeroController extends Controller
{
    public function __construct(private readonly ImageOptimizer $imageOptimizer) {}

    public function update(Request $request, string $slot): RedirectResponse
    {
        abort_unless(array_key_exists($slot, HomepageHeroPanel::DEFAULTS), 404);

        $validated = $request->validate([
            'eyebrow' => ['nullable', 'string', 'max:60'],
            'title' => ['required', 'string', 'max:120'],
            'body' => [Rule::excludeIf($slot !== HomepageHeroPanel::SLOT_MAIN), 'nullable', 'string', 'max:300'],
            'link_label' => ['nullable', 'string', 'max:40'],
            'link_url' => ['nullable', 'string', 'max:255'],
            'image' => ['nullable', 'file', 'image', 'max:3072', 'mimes:jpg,jpeg,png,webp'],
            'remove_image' => ['nullable', 'boolean'],
            'background_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'text_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ]);

        $panel = HomepageHeroPanel::firstWhere('slot', $slot) ?? HomepageHeroPanel::defaultFor($slot);

        if ($request->hasFile('image') || $request->boolean('remove_image')) {
            if ($panel->image_path) {
                Storage::disk('public')->delete($panel->image_path);
            }
            $panel->image_path = $request->hasFile('image')
                ? $this->imageOptimizer->store($request->file('image'), 'homepage-hero')
                : null;
        }

        unset($validated['image'], $validated['remove_image']);

        $panel->fill($validated)->save();

        return back()->with('status', $panel->label().' updated.');
    }
}
