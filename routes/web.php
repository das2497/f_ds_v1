<?php

use App\Http\Controllers\Account\DashboardController as AccountDashboardController;
use App\Http\Controllers\Account\OrderController as AccountOrderController;
use App\Http\Controllers\Admin\AiResearchController;
use App\Http\Controllers\Admin\AliExpressConnectionController;
use App\Http\Controllers\Admin\AliExpressPrefillController;
use App\Http\Controllers\Admin\AliExpressProductSyncController;
use App\Http\Controllers\Admin\AnalyticsDemandController;
use App\Http\Controllers\Admin\AnalyticsUtmController;
use App\Http\Controllers\Admin\AuditLogController as AdminAuditLogController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\ContactMessageController;
use App\Http\Controllers\Admin\CustomerController as AdminCustomerController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\Ga4DashboardController;
use App\Http\Controllers\Admin\HomepageHeroController;
use App\Http\Controllers\Admin\HomepageSectionController;
use App\Http\Controllers\Admin\ImageTemplateSettingsController;
use App\Http\Controllers\Admin\MaintenanceController as AdminMaintenanceController;
use App\Http\Controllers\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Admin\PolicyController as AdminPolicyController;
use App\Http\Controllers\Admin\PricingSettingsController;
use App\Http\Controllers\Admin\ProductAiListingController;
use App\Http\Controllers\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Admin\ProductDescriptionImageController;
use App\Http\Controllers\Admin\ProductDesignController;
use App\Http\Controllers\Admin\ProductMockupController;
use App\Http\Controllers\Admin\ProductSheetDeleteController;
use App\Http\Controllers\Admin\ProductSheetImportController;
use App\Http\Controllers\Admin\ProductSourceController;
use App\Http\Controllers\Admin\ProductSpreadsheetUploadController;
use App\Http\Controllers\Admin\ProductStockController;
use App\Http\Controllers\Admin\ProductStoryTemplateController;
use App\Http\Controllers\Admin\RefundController as AdminRefundController;
use App\Http\Controllers\Admin\ReviewController as AdminReviewController;
use App\Http\Controllers\Admin\SelectedProductController;
use App\Http\Controllers\Admin\SettingsController as AdminSettingsController;
use App\Http\Controllers\Admin\SocialLinksController;
use App\Http\Controllers\Admin\StaffController as AdminStaffController;
use App\Http\Controllers\Admin\SubcategoryController;
use App\Http\Controllers\Admin\TaxRateController as AdminTaxRateController;
use App\Http\Controllers\Admin\VendorResearchController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\ConsentController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\CustomerDesignController;
use App\Http\Controllers\CustomPrintController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\OrderCancelController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PolicyController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\RobotsController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\WishlistController;
use App\Services\Html\PolicyPage;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');

Route::get('/theme-check', function () {
    return view('theme-check');
});

Route::get('/products', [ProductController::class, 'index'])->name('products.index');
Route::get('/search/suggestions', [ProductController::class, 'suggestions'])->middleware('throttle:120,1')->name('search.suggestions');
Route::get('/products/{product}', [ProductController::class, 'show'])->name('products.show');

Route::get('/custom-prints', [CustomPrintController::class, 'index'])->name('custom-prints.index');
Route::get('/custom-prints/{product}', [CustomPrintController::class, 'show'])->name('custom-prints.show');
Route::post('/custom-prints/design-upload', [CustomerDesignController::class, 'uploadImage'])->name('custom-prints.design-upload');
Route::post('/custom-prints/{product}/design', [CustomerDesignController::class, 'saveDesign'])->name('custom-prints.design-save');

Route::get('/cart', [CartController::class, 'index'])->name('cart.index');
Route::post('/cart', [CartController::class, 'store'])->name('cart.store');
Route::put('/cart/{cartItem}', [CartController::class, 'update'])->name('cart.update');
Route::delete('/cart/{cartItem}', [CartController::class, 'destroy'])->name('cart.destroy');

Route::get('/checkout', [CheckoutController::class, 'show'])->name('checkout.show');
Route::post('/checkout', [CheckoutController::class, 'store'])->name('checkout.store');
Route::post('/checkout/shipping-quote', [CheckoutController::class, 'shippingQuote'])->middleware('throttle:30,1')->name('checkout.shipping-quote');
Route::get('/checkout/{order:order_number}/pay', [CheckoutController::class, 'pay'])->name('checkout.pay');
Route::get('/order-success/{order:order_number}', [OrderController::class, 'success'])->name('order-success');

Route::get('/account/orders/{order:order_number}/cancel', [OrderCancelController::class, 'show'])->name('orders.cancel.show');
Route::post('/account/orders/{order:order_number}/cancel', [OrderCancelController::class, 'destroy'])->name('orders.cancel.destroy');

Route::post('/stripe/webhook', [StripeWebhookController::class, 'handle'])->name('stripe.webhook');

Route::post('/consent', [ConsentController::class, 'store'])->name('consent.store');

Route::get('/contact', [ContactController::class, 'show'])->name('contact');
Route::post('/contact', [ContactController::class, 'store'])->middleware('throttle:5,1')->name('contact.store');

Route::get('/policies/privacy', PolicyController::class)->defaults('policy', 'privacy')->name('policies.privacy');
Route::get('/policies/terms', PolicyController::class)->defaults('policy', 'terms')->name('policies.terms');
Route::get('/policies/shipping-refund', PolicyController::class)->defaults('policy', 'shipping-refund')->name('policies.shipping-refund');

Route::get('/sitemap.xml', SitemapController::class)->name('sitemap');
Route::get('/robots.txt', RobotsController::class)->name('robots');

// Legacy Breeze scaffold URL — kept only so old bookmarks/links land on the
// visitor's real (themed) dashboard instead of the unstyled stub view.
Route::get('/dashboard', function () {
    return redirect()->route(auth()->user()->homeRouteName());
})->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('/account', [AccountDashboardController::class, 'index'])->name('account.dashboard');
    Route::get('/account/orders', [AccountOrderController::class, 'index'])->name('account.orders');
    Route::get('/account/orders/{order}', [AccountOrderController::class, 'show'])->name('account.orders.show');

    Route::get('/wishlist', [WishlistController::class, 'index'])->name('wishlist.index');
    Route::post('/wishlist', [WishlistController::class, 'store'])->name('wishlist.store');
    Route::delete('/wishlist/{product}', [WishlistController::class, 'destroy'])->name('wishlist.destroy');

    Route::post('/products/{product}/reviews', [ReviewController::class, 'store'])->name('reviews.store');
});

Route::prefix('admin')->name('admin.')->middleware(['auth', 'role:admin|super-admin|employee'])->group(function () {
    Route::get('/products', [AdminProductController::class, 'index'])->name('products');
    Route::get('/products/create-manual', [AdminProductController::class, 'createManual'])->name('products.create-manual');
    Route::post('/products/manual', [AdminProductController::class, 'storeManual'])->name('products.store-manual');
    Route::post('/products/aliexpress-prefill', AliExpressPrefillController::class)->name('products.aliexpress-prefill');
    Route::post('/products/ai-listing', [ProductAiListingController::class, 'draft'])->middleware('throttle:10,1')->name('products.ai-listing.draft');
    Route::post('/products/description-images', ProductDescriptionImageController::class)->name('products.description-images');
    Route::get('/products/create/{candidate}', [AdminProductController::class, 'create'])->name('products.create');
    Route::post('/products', [AdminProductController::class, 'store'])->name('products.store');
    Route::get('/products/{product}/edit', [AdminProductController::class, 'edit'])->name('products.edit');
    Route::put('/products/{product}', [AdminProductController::class, 'update'])->name('products.update');
    Route::post('/products/{product}/variants/bulk', [AdminProductController::class, 'bulkVariants'])->name('products.variants.bulk');
    Route::post('/products/{product}/aliexpress-sync', AliExpressProductSyncController::class)->name('products.aliexpress-sync');
    Route::post('/products/{product}/ai-listing', [ProductAiListingController::class, 'existing'])->middleware('throttle:10,1')->name('products.ai-listing');
    Route::post('/products/{product}/sources', [ProductSourceController::class, 'store'])->name('products.sources.store');
    Route::post('/product-sources/{source}/move-up', [ProductSourceController::class, 'moveUp'])->name('product-sources.move-up');
    Route::delete('/product-sources/{source}', [ProductSourceController::class, 'destroy'])->name('product-sources.destroy');
    Route::post('/products/{product}/check-stock', [ProductStockController::class, 'check'])->name('products.check-stock');
    Route::get('/products/{product}/images/download', [AdminProductController::class, 'downloadImage'])->name('products.images.download');

    Route::post('/product-designs/upload-image', [ProductDesignController::class, 'uploadImage'])->name('product-designs.upload-image');
    Route::put('/product-candidates/{candidate}/design', [ProductDesignController::class, 'updateCandidate'])->name('candidates.design.update');
    Route::put('/product-variants/{variant}/design', [ProductDesignController::class, 'updateVariant'])->name('product-variants.design.update');
    Route::post('/product-variants/{variant}/mockup', [ProductMockupController::class, 'variant'])->middleware('throttle:10,1')->name('product-variants.mockup');
    Route::post('/product-variants/{variant}/mockup-image', [ProductMockupController::class, 'addToProduct'])->name('product-variants.mockup-image');
    Route::post('/product-candidates/{candidate}/mockup', [ProductMockupController::class, 'candidate'])->middleware('throttle:10,1')->name('candidates.mockup');
    Route::get('/product-mockups/task', [ProductMockupController::class, 'status'])->name('product-mockups.status');
    Route::delete('/product-variants/{variant}', [AdminProductController::class, 'destroyVariant'])->name('product-variants.destroy');

    Route::get('/products-research-printful', [VendorResearchController::class, 'index'])
        ->defaults('vendor', 'printful')->name('products-research-printful');
    Route::get('/products-research-printful/scores', [VendorResearchController::class, 'scores'])
        ->defaults('vendor', 'printful')->name('products-research-printful.scores');
    Route::get('/products-research-printful/{externalId}', [VendorResearchController::class, 'show'])
        ->defaults('vendor', 'printful')->name('products-research-printful.show');
    Route::post('/products-research-printful/{externalId}/select', [VendorResearchController::class, 'select'])
        ->defaults('vendor', 'printful')->name('products-research-printful.select');
    Route::post('/products-research-printful/{externalId}/score', [VendorResearchController::class, 'score'])
        ->defaults('vendor', 'printful')->name('products-research-printful.score');
    Route::post('/products-research-printful/{externalId}/us-availability', [VendorResearchController::class, 'usAvailability'])
        ->name('products-research-printful.us-availability');

    Route::get('/products-research-cjd', [VendorResearchController::class, 'index'])
        ->defaults('vendor', 'cj')->name('products-research-cjd');
    Route::get('/products-research-cjd/scores', [VendorResearchController::class, 'scores'])
        ->defaults('vendor', 'cj')->name('products-research-cjd.scores');
    Route::get('/products-research-cjd/{externalId}', [VendorResearchController::class, 'show'])
        ->defaults('vendor', 'cj')->name('products-research-cjd.show');
    Route::post('/products-research-cjd/{externalId}/select', [VendorResearchController::class, 'select'])
        ->defaults('vendor', 'cj')->name('products-research-cjd.select');
    Route::post('/products-research-cjd/{externalId}/score', [VendorResearchController::class, 'score'])
        ->defaults('vendor', 'cj')->name('products-research-cjd.score');

    Route::get('/products-selected', [SelectedProductController::class, 'index'])->name('products-selected');
    Route::delete('/products-selected', [SelectedProductController::class, 'bulkDestroy'])->name('products-selected.bulk-destroy');
    Route::delete('/products-selected/{candidate}', [SelectedProductController::class, 'destroy'])->name('products-selected.destroy');
});

Route::prefix('admin')->name('admin.')->middleware(['auth', 'role:admin|super-admin'])->group(function () {
    Route::get('/dashboard', [AdminDashboardController::class, 'index'])->name('dashboard');

    Route::get('/analytics-utm', [AnalyticsUtmController::class, 'index'])->name('analytics-utm');
    Route::get('/analytics-demand', [AnalyticsDemandController::class, 'index'])->name('analytics-demand');
    Route::get('/analytics-ga4', [Ga4DashboardController::class, 'index'])->name('analytics-ga4');
    Route::get('/analytics-ga4/realtime', [Ga4DashboardController::class, 'realtime'])->name('analytics-ga4.realtime');
    Route::post('/analytics-ga4/refresh', [Ga4DashboardController::class, 'refresh'])->middleware('throttle:6,1')->name('analytics-ga4.refresh');
    Route::get('/analytics-ga4/channel-pages', [Ga4DashboardController::class, 'channelPages'])->middleware('throttle:30,1')->name('analytics-ga4.channel-pages');
    Route::get('/analytics-ga4/export', [Ga4DashboardController::class, 'export'])->middleware('throttle:10,1')->name('analytics-ga4.export');

    Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
    Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
    Route::put('/categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
    Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');

    Route::post('/subcategories', [SubcategoryController::class, 'store'])->name('subcategories.store');
    Route::put('/subcategories/{subcategory}', [SubcategoryController::class, 'update'])->name('subcategories.update');
    Route::delete('/subcategories/{subcategory}', [SubcategoryController::class, 'destroy'])->name('subcategories.destroy');

    Route::get('/product-page-sections', [ProductStoryTemplateController::class, 'edit'])->name('product-story.edit');
    Route::put('/product-page-sections', [ProductStoryTemplateController::class, 'update'])->name('product-story.update');
    Route::delete('/product-page-sections', [ProductStoryTemplateController::class, 'destroy'])->name('product-story.destroy');

    Route::get('/homepage-settings', [HomepageSectionController::class, 'index'])->name('homepage-settings.index');
    Route::put('/homepage-hero/{slot}', [HomepageHeroController::class, 'update'])->whereIn('slot', ['main', 'promo_top', 'promo_bottom'])->name('homepage-hero.update');

    Route::post('/homepage-sections', [HomepageSectionController::class, 'store'])->name('homepage-sections.store');
    Route::put('/homepage-sections/{homepageSection}', [HomepageSectionController::class, 'update'])->name('homepage-sections.update');
    Route::delete('/homepage-sections/{homepageSection}', [HomepageSectionController::class, 'destroy'])->name('homepage-sections.destroy');
    Route::post('/homepage-sections/{homepageSection}/move', [HomepageSectionController::class, 'move'])->name('homepage-sections.move');
    Route::post('/homepage-sections/{homepageSection}/items', [HomepageSectionController::class, 'storeItem'])->name('homepage-sections.items.store');
    Route::put('/homepage-section-items/{homepageSectionItem}', [HomepageSectionController::class, 'updateItem'])->name('homepage-section-items.update');
    Route::delete('/homepage-section-items/{homepageSectionItem}', [HomepageSectionController::class, 'destroyItem'])->name('homepage-section-items.destroy');
    Route::post('/homepage-section-items/{homepageSectionItem}/move', [HomepageSectionController::class, 'moveItem'])->name('homepage-section-items.move');

    Route::post('/products/import-sheet', [ProductSheetImportController::class, 'store'])->name('products.import-sheet');
    Route::post('/products/upload-sheet', [ProductSpreadsheetUploadController::class, 'store'])->name('products.upload-sheet');
    Route::delete('/products/import-sheet/status', [ProductSheetImportController::class, 'dismiss'])->name('products.import-sheet.dismiss');
    Route::post('/products/delete-sheet/preview', [ProductSheetDeleteController::class, 'preview'])->name('products.delete-sheet.preview');
    Route::delete('/products/delete-sheet', [ProductSheetDeleteController::class, 'destroy'])->name('products.delete-sheet');
    Route::delete('/products', [AdminProductController::class, 'bulkDestroy'])->name('products.bulk-destroy');
    Route::post('/products/bulk-activate', [AdminProductController::class, 'bulkActivate'])->name('products.bulk-activate');
    Route::post('/products/auto-deactivate', [ProductStockController::class, 'updateAutoDeactivate'])->name('products.auto-deactivate');
    Route::post('/products/low-stock-threshold', [ProductStockController::class, 'updateLowStockThreshold'])->name('products.low-stock-threshold');
    Route::put('/products/{product}/toggle-status', [AdminProductController::class, 'toggleStatus'])->name('products.toggle-status');
    Route::delete('/products/{product}', [AdminProductController::class, 'destroy'])->name('products.destroy');

    Route::get('/reviews', [AdminReviewController::class, 'index'])->name('reviews');
    Route::delete('/reviews/{review}', [AdminReviewController::class, 'destroy'])->name('reviews.destroy');

    Route::get('/ai-research', [AiResearchController::class, 'index'])->name('ai-research');
    Route::post('/ai-research/chat', [AiResearchController::class, 'chat'])
        ->middleware('throttle:20,1')->name('ai-research.chat');
    Route::get('/ai-research/balance', [AiResearchController::class, 'balance'])
        ->middleware('throttle:10,1')->name('ai-research.balance');
    Route::get('/ai-research/conversations', [AiResearchController::class, 'conversations'])->name('ai-research.conversations');
    Route::get('/ai-research/conversations/{conversation}', [AiResearchController::class, 'showConversation'])->name('ai-research.conversations.show');
    Route::delete('/ai-research/conversations/{conversation}', [AiResearchController::class, 'destroyConversation'])->name('ai-research.conversations.destroy');

    Route::get('/orders', [AdminOrderController::class, 'index'])->name('orders');
    Route::put('/orders/queue-preferences', [AdminOrderController::class, 'updateQueuePreferences'])->name('orders.queue-preferences');
    Route::get('/orders/{order}', [AdminOrderController::class, 'show'])->name('orders.show');
    Route::post('/orders/{order}/notes', [AdminOrderController::class, 'storeNote'])->name('orders.notes.store');
    Route::put('/orders/{order}/shipping', [AdminOrderController::class, 'updateShipping'])->name('orders.shipping.update');
    Route::post('/vendor-orders/{vendorOrder}/retry', [AdminOrderController::class, 'retryVendorOrder'])->name('vendor-orders.retry');
    Route::post('/vendor-orders/{vendorOrder}/shipments', [AdminOrderController::class, 'storeShipment'])->name('vendor-orders.shipments.store');
    Route::put('/vendor-shipments/{shipment}', [AdminOrderController::class, 'updateShipment'])->name('vendor-shipments.update');
    Route::delete('/vendor-shipments/{shipment}', [AdminOrderController::class, 'destroyShipment'])->name('vendor-shipments.destroy');
    Route::get('/order-retry', [AdminOrderController::class, 'retryQueue'])->name('order-retry');

    Route::get('/tax-rates', [AdminTaxRateController::class, 'index'])->name('tax-rates');
    Route::put('/tax-rates/{taxRate}', [AdminTaxRateController::class, 'update'])->name('tax-rates.update');

    Route::get('/refunds', [AdminRefundController::class, 'index'])->name('refunds');
    Route::post('/refunds', [AdminRefundController::class, 'store'])->name('refunds.store');

    Route::get('/messages', [ContactMessageController::class, 'index'])->name('messages');
    Route::get('/messages/{message}', [ContactMessageController::class, 'show'])->name('messages.show');
    Route::post('/messages/{message}/unread', [ContactMessageController::class, 'markUnread'])->name('messages.unread');
    Route::delete('/messages/{message}', [ContactMessageController::class, 'destroy'])->name('messages.destroy');

    Route::get('/customers', [AdminCustomerController::class, 'index'])->name('customers');
    Route::put('/customers/list-preferences', [AdminCustomerController::class, 'updateListPreferences'])->name('customers.list-preferences');
    Route::get('/customers/{customer}', [AdminCustomerController::class, 'show'])->name('customers.show');
    Route::post('/customers/{customer}/suspend', [AdminCustomerController::class, 'suspend'])->name('customers.suspend');
    Route::post('/customers/{customer}/reactivate', [AdminCustomerController::class, 'reactivate'])->name('customers.reactivate');
    Route::delete('/customers/{customer}', [AdminCustomerController::class, 'destroy'])->name('customers.destroy');
});

Route::prefix('admin')->name('admin.')->middleware(['auth', 'role:super-admin'])->group(function () {
    Route::post('/orders/{order}/release-now', [AdminOrderController::class, 'releaseNow'])->name('orders.release-now');
    Route::delete('/orders', [AdminOrderController::class, 'bulkDestroy'])->name('orders.bulk-destroy');
    Route::delete('/orders/{order}', [AdminOrderController::class, 'destroy'])->name('orders.destroy');

    Route::get('/staff', [AdminStaffController::class, 'index'])->name('staff');
    Route::post('/staff', [AdminStaffController::class, 'store'])->name('staff.store');
    Route::put('/staff/{user}', [AdminStaffController::class, 'update'])->name('staff.update');
    Route::delete('/staff/{user}', [AdminStaffController::class, 'destroy'])->name('staff.destroy');

    Route::get('/settings-gateways', [AdminSettingsController::class, 'index'])->name('settings-gateways');
    Route::put('/settings-gateways', [AdminSettingsController::class, 'update'])->name('settings-gateways.update');
    Route::post('/settings-gateways/telegram-test', [AdminSettingsController::class, 'testTelegram'])->name('settings-gateways.telegram-test');
    Route::post('/settings-gateways/stock-webhooks', [AdminSettingsController::class, 'registerStockWebhooks'])->name('settings-gateways.stock-webhooks');
    Route::post('/settings-gateways/payment-icons', [AdminSettingsController::class, 'refreshPaymentIcons'])->name('settings-gateways.payment-icons');
    Route::post('/settings-gateways/google-sheets-backfill', [AdminSettingsController::class, 'backfillGoogleSheets'])->name('settings-gateways.google-sheets-backfill');
    Route::get('/aliexpress/connect', [AliExpressConnectionController::class, 'connect'])->name('aliexpress.connect');
    Route::get('/aliexpress/callback', [AliExpressConnectionController::class, 'callback'])->name('aliexpress.callback');
    Route::delete('/aliexpress/connection', [AliExpressConnectionController::class, 'disconnect'])->name('aliexpress.disconnect');

    Route::get('/pricing-settings', [PricingSettingsController::class, 'index'])->name('pricing-settings');
    Route::put('/pricing-settings', [PricingSettingsController::class, 'update'])->name('pricing-settings.update');

    Route::get('/social-links', [SocialLinksController::class, 'index'])->name('social-links');
    Route::put('/social-links', [SocialLinksController::class, 'update'])->name('social-links.update');

    Route::get('/policies/{policy?}', [AdminPolicyController::class, 'edit'])->whereIn('policy', PolicyPage::slugs())->name('policies.edit');
    Route::put('/policies/{policy}', [AdminPolicyController::class, 'update'])->whereIn('policy', PolicyPage::slugs())->name('policies.update');
    Route::delete('/policies/{policy}', [AdminPolicyController::class, 'destroy'])->whereIn('policy', PolicyPage::slugs())->name('policies.destroy');

    Route::get('/image-template-settings', [ImageTemplateSettingsController::class, 'index'])->name('image-template-settings');
    Route::put('/image-template-settings', [ImageTemplateSettingsController::class, 'update'])->name('image-template-settings.update');
    Route::delete('/image-template-settings', [ImageTemplateSettingsController::class, 'destroy'])->name('image-template-settings.destroy');

    Route::get('/audit-logs', [AdminAuditLogController::class, 'index'])->name('audit-logs');

    Route::get('/maintenance', [AdminMaintenanceController::class, 'index'])->name('maintenance');
    Route::post('/maintenance/backup', [AdminMaintenanceController::class, 'backup'])->name('maintenance.backup');
    Route::get('/maintenance/backups/{filename}', [AdminMaintenanceController::class, 'downloadBackup'])->name('maintenance.backups.download');
    Route::post('/maintenance/failed-jobs/{uuid}/retry', [AdminMaintenanceController::class, 'retryFailedJob'])->name('maintenance.failed-jobs.retry');
});

require __DIR__.'/auth.php';

// routes
