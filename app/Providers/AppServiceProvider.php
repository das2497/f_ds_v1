<?php

namespace App\Providers;

use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Subcategory;
use App\Observers\CategorySheetObserver;
use App\Observers\ProductDescriptionImageObserver;
use App\Observers\ProductSheetObserver;
use App\Observers\ProductVariantSheetObserver;
use App\Services\Alerts\SheetSyncErrors;
use App\Services\Analytics\Ga4BrowserEvents;
use App\Services\Cart\CartResolver;
use App\Services\SiteAddress;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(Ga4BrowserEvents::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::useBootstrapFive();

        if ($this->app->runningInConsole()) {
            SiteAddress::useForConsoleLinks();
        }

        Event::listen(MessageLogged::class, SheetSyncErrors::class);

        Product::observe(ProductSheetObserver::class);
        Product::observe(ProductDescriptionImageObserver::class);
        ProductVariant::observe(ProductVariantSheetObserver::class);
        Category::observe(CategorySheetObserver::class);
        Subcategory::observe(CategorySheetObserver::class);

        View::composer(['partials.store-header', 'partials.store-mega-nav', 'partials.store-footer', 'store.home'], function ($view) {
            $view->with(
                'navCategories',
                Category::with(['subcategories' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order')])
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->get()
            );
        });

        View::composer('partials.store-header', function ($view) {
            $view->with('cartItemCount', app(CartResolver::class)->currentCount(request()));
            $view->with('wishlistItemCount', auth()->user()?->wishlists()->count() ?? 0);
        });

        View::composer('partials.admin-sidebar', function ($view) {
            $view->with('unreadMessageCount', ContactMessage::whereNull('read_at')->count());
        });

        View::composer('components.product-card', function ($view) {
            $view->with('wishlistedIds', auth()->user()?->wishlists()->pluck('product_id') ?? collect());
        });
    }
}
