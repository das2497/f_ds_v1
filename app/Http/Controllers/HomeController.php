<?php

namespace App\Http\Controllers;

use App\Models\HomepageHeroPanel;
use App\Models\HomepageSection;
use App\Models\Product;
use Illuminate\View\View;

class HomeController extends Controller
{
    public function index(): View
    {
        $featuredProducts = Product::with('variants')
            ->where('is_active', true)
            ->where('is_customizable', false)
            ->latest()
            ->limit(7)
            ->get();

        $homepageSections = HomepageSection::where('is_active', true)
            ->whereHas('items', fn ($q) => $q->where('is_active', true))
            ->with(['items' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order')])
            ->orderBy('sort_order')
            ->get();

        $heroPanels = HomepageHeroPanel::allSlots();

        return view('store.home', compact('heroPanels', 'featuredProducts', 'homepageSections'));
    }
}
