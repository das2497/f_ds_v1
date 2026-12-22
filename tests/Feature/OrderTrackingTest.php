<?php

namespace Tests\Feature;

use App\Mail\OrderTrackingMail;
use App\Models\Order;
use App\Models\User;
use App\Models\VendorOrder;
use App\Services\Fulfillment\FulfillmentEngine;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class OrderTrackingTest extends TestCase
{
    use RefreshDatabase;

    private function submittedVendorOrder(?User $customer = null, array $overrides = []): VendorOrder
    {
        $order = Order::create([
            'order_number' => 'SHB-21269',
            'user_id' => $customer?->id,
            'email' => 'customer@example.com',
            'shipping_name' => 'Jane Doe',
            'shipping_address_line1' => '500 Market Street',
            'shipping_city' => 'San Francisco',
            'shipping_state' => 'CA',
            'shipping_zip' => '94105',
            'shipping_country' => 'US',
            'shipping_method' => 'standard',
            'subtotal' => 7.84,
            'shipping_total' => 15.33,
            'tax_total' => 0.57,
            'total' => 23.74,
            'currency' => 'USD',
            'status' => 'paid',
            'release_at' => now()->subHour(),
        ]);

        return VendorOrder::create([
            'order_id' => $order->id,
            'vendor' => 'cj',
            'internal_reference' => 'SHB-21269-cj',
            'status' => 'submitted',
            'submitted_at' => now()->subDay(),
            ...$overrides,
        ]);
    }

    private function fakeCjOrderDetail(array $data): void
    {
        config(['services.cj.api_key' => 'test-key']);

        Http::fake([
            '*/authentication/getAccessToken' => Http::response(['data' => ['accessToken' => 'test-token']]),
            '*/shopping/order/getOrderDetail*' => Http::response(['result' => true, 'data' => $data]),
        ]);
    }

    public function test_sync_saves_cj_tracking_and_emails_the_customer_once(): void
    {
        Mail::fake();
        $vendorOrder = $this->submittedVendorOrder();
        $this->fakeCjOrderDetail([
            'orderNum' => 'SHB-21269-cj',
            'orderStatus' => 'SHIPPED',
            'trackNumber' => 'YT2412345678901234',
            'logisticName' => 'CJPacket Ordinary',
        ]);

        $engine = app(FulfillmentEngine::class);
        $this->assertSame(1, $engine->syncTracking());

        $vendorOrder->refresh();
        $this->assertSame('SHIPPED', $vendorOrder->vendor_status);
        $this->assertSame('YT2412345678901234', $vendorOrder->tracking_number);
        $this->assertSame('CJPacket Ordinary', $vendorOrder->shipments->sole()->carrier);
        $this->assertNotNull($vendorOrder->shipped_at);

        // Orders submitted before CJ's ID was stored are looked up by our own order number.
        Http::assertSent(fn ($request) => str_contains($request->url(), 'getOrderDetail')
            && str_contains($request->url(), 'orderId=SHB-21269-cj'));

        // A later sync (after the hourly cool-down) must not email again.
        $vendorOrder->update(['tracking_synced_at' => now()->subHours(2)]);
        $engine->syncTracking();

        Mail::assertQueued(OrderTrackingMail::class, 1);
    }

    public function test_sync_without_a_tracking_number_only_records_status(): void
    {
        Mail::fake();
        $vendorOrder = $this->submittedVendorOrder();
        $this->fakeCjOrderDetail(['orderStatus' => 'UNPAID', 'trackNumber' => null]);

        app(FulfillmentEngine::class)->syncTracking();

        $vendorOrder->refresh();
        $this->assertSame('UNPAID', $vendorOrder->vendor_status);
        $this->assertNull($vendorOrder->tracking_number);
        Mail::assertNothingQueued();
    }

    public function test_delivered_orders_are_no_longer_polled(): void
    {
        $this->submittedVendorOrder(overrides: ['vendor_status' => 'DELIVERED']);
        $this->fakeCjOrderDetail(['orderStatus' => 'DELIVERED']);

        app(FulfillmentEngine::class)->syncTracking();

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'getOrderDetail'));
    }

    public function test_an_admin_can_enter_tracking_manually(): void
    {
        Mail::fake();
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $vendorOrder = $this->submittedVendorOrder();

        $this->actingAs($admin)
            ->post(route('admin.vendor-orders.shipments.store', $vendorOrder), [
                'tracking_number' => '9400111899223456789012',
                'carrier' => 'USPS',
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'Tracking saved.');

        $this->assertSame('9400111899223456789012', $vendorOrder->refresh()->tracking_number);
        Mail::assertQueued(OrderTrackingMail::class, 1);
    }

    public function test_the_customer_sees_a_working_track_package_link(): void
    {
        $customer = User::factory()->create();
        $vendorOrder = $this->submittedVendorOrder($customer);
        $vendorOrder->shipments()->create([
            'tracking_number' => 'YT2412345678901234',
            'carrier' => 'CJPacket Ordinary',
            'shipped_at' => now(),
        ]);

        $this->actingAs($customer)
            ->get(route('account.orders.show', $vendorOrder->order))
            ->assertOk()
            ->assertSee('YT2412345678901234')
            ->assertSee('https://t.17track.net/en#nums=YT2412345678901234', false);
    }

    /**
     * @return array{external_order_id: string, tracking_number: string, carrier: string, tracking_url: null}
     */
    private function package(string $externalOrderId, string $trackingNumber): array
    {
        return ['external_order_id' => $externalOrderId, 'tracking_number' => $trackingNumber, 'carrier' => 'Cainiao', 'tracking_url' => null];
    }

    private function splitAliExpressOrder(?User $customer = null): VendorOrder
    {
        return $this->submittedVendorOrder($customer, ['vendor' => 'aliexpress', 'vendor_external_order_id' => '111,222']);
    }

    private function admin(): User
    {
        $this->seed(RoleSeeder::class);

        return User::factory()->create()->assignRole('admin');
    }

    public function test_each_package_of_a_split_order_emails_the_customer_when_it_ships(): void
    {
        Mail::fake();
        $vendorOrder = $this->splitAliExpressOrder();
        $engine = app(FulfillmentEngine::class);

        $engine->recordTracking($vendorOrder, ['packages' => [$this->package('111', 'LP1')]]);
        $engine->recordTracking($vendorOrder, ['packages' => [$this->package('111', 'LP1'), $this->package('222', 'LP2')]]);
        $this->assertFalse($engine->recordTracking($vendorOrder, ['packages' => [$this->package('111', 'LP1'), $this->package('222', 'LP2')]]));

        $this->assertSame('LP1,LP2', $vendorOrder->refresh()->tracking_number);
        Mail::assertQueued(OrderTrackingMail::class, 2);
        Mail::assertQueued(fn (OrderTrackingMail $mail) => $mail->shipment->tracking_number === 'LP2'
            && str_contains($mail->render(), 'nums=LP2') && str_contains($mail->render(), 'more than one package'));
    }

    public function test_the_sync_keeps_packages_an_admin_added_or_corrected(): void
    {
        Mail::fake();
        $vendorOrder = $this->splitAliExpressOrder();
        $engine = app(FulfillmentEngine::class);

        $engine->recordTracking($vendorOrder, ['packages' => [$this->package('111', 'WRONG')]]);
        $engine->saveManualShipment($vendorOrder, ['tracking_number' => 'RIGHT'], $vendorOrder->shipments()->sole());
        $engine->saveManualShipment($vendorOrder, ['tracking_number' => 'LP2']);

        $engine->recordTracking($vendorOrder, ['packages' => [$this->package('111', 'WRONG')]]);
        $engine->recordTracking($vendorOrder, ['packages' => [$this->package('111', 'WRONG'), $this->package('222', 'LP2')]]);

        $this->assertSame(['RIGHT', 'LP2'], $vendorOrder->shipments()->orderBy('id')->pluck('tracking_number')->all());
        Mail::assertQueued(OrderTrackingMail::class, 2);
    }

    public function test_a_number_the_vendor_changes_replaces_the_old_one(): void
    {
        Mail::fake();
        $vendorOrder = $this->splitAliExpressOrder();
        $engine = app(FulfillmentEngine::class);

        $engine->recordTracking($vendorOrder, ['packages' => [$this->package('111', 'OLD'), $this->package('222', 'LP2')]]);
        $engine->recordTracking($vendorOrder, ['packages' => [$this->package('111', 'NEW'), $this->package('222', 'LP2')]]);

        $this->assertSame(['NEW', 'LP2'], $vendorOrder->shipments()->orderBy('id')->pluck('tracking_number')->all());
    }

    public function test_two_numbers_in_one_field_are_refused(): void
    {
        Mail::fake();
        $vendorOrder = $this->splitAliExpressOrder();

        $this->actingAs($this->admin())
            ->post(route('admin.vendor-orders.shipments.store', $vendorOrder), ['tracking_number' => 'LP1,LP2'])
            ->assertSessionHasErrorsIn('tracking', 'tracking_number');

        $this->assertSame(0, $vendorOrder->shipments()->count());
        Mail::assertNothingQueued();
    }

    public function test_only_a_package_the_vendor_did_not_report_can_be_removed(): void
    {
        Mail::fake();
        $vendorOrder = $this->splitAliExpressOrder();
        $engine = app(FulfillmentEngine::class);
        $engine->recordTracking($vendorOrder, ['packages' => [$this->package('111', 'LP1')]]);
        $engine->saveManualShipment($vendorOrder, ['tracking_number' => 'TYPO']);
        $admin = $this->admin();

        foreach ($vendorOrder->shipments()->get() as $shipment) {
            $this->actingAs($admin)->delete(route('admin.vendor-shipments.destroy', $shipment))->assertRedirect();
        }

        $this->assertSame('LP1', $vendorOrder->refresh()->tracking_number);
        $this->assertSame(['LP1'], $vendorOrder->shipments()->pluck('tracking_number')->all());
    }

    public function test_the_customer_sees_each_package_with_its_items(): void
    {
        $customer = User::factory()->create();
        $vendorOrder = $this->splitAliExpressOrder($customer);

        foreach (['Hand Warmer' => 'LP1', 'Cat Fountain' => 'LP2'] as $title => $number) {
            $item = $vendorOrder->order->items()->create([
                'product_title' => $title, 'sku' => $number, 'source_vendor' => 'aliexpress',
                'quantity' => 1, 'unit_price' => 10, 'unit_cost' => 5, 'line_total' => 10,
            ]);
            $vendorOrder->items()->create(['order_item_id' => $item->id, 'quantity' => 1]);
            $vendorOrder->shipments()->create(['tracking_number' => $number, 'order_item_ids' => [$item->id], 'shipped_at' => now()]);
        }

        $this->actingAs($customer)
            ->get(route('account.orders.show', $vendorOrder->order))
            ->assertOk()
            ->assertSeeInOrder(['Package 1:', 'LP1', 'Hand Warmer', 'nums=LP1', 'Package 2:', 'LP2', 'Cat Fountain', 'nums=LP2'], false);
    }

    public function test_the_button_stays_disabled_until_tracking_exists(): void
    {
        $customer = User::factory()->create();
        $vendorOrder = $this->submittedVendorOrder($customer);

        $this->actingAs($customer)
            ->get(route('account.orders.show', $vendorOrder->order))
            ->assertOk()
            ->assertSee('Tracking will appear here once your order ships.')
            ->assertDontSee('17track');
    }
}
