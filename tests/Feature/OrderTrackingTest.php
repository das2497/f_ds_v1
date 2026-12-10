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
        $this->assertSame('CJPacket Ordinary', $vendorOrder->carrier);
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
            ->put(route('admin.vendor-orders.tracking', $vendorOrder), [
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
        $vendorOrder = $this->submittedVendorOrder($customer, [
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
