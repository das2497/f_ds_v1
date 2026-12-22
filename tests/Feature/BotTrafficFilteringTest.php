<?php

namespace Tests\Feature;

use App\Models\AnalyticsDemandLog;
use App\Models\AnalyticsEvent;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BotTrafficFilteringTest extends TestCase
{
    use RefreshDatabase;

    private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    /**
     * @return array<string, array{0: string}>
     */
    public static function botUserAgents(): array
    {
        return [
            'googlebot' => ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'],
            'bingbot' => ['Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)'],
            'ahrefs' => ['Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)'],
            'facebook preview' => ['facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)'],
            'headless chrome' => ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/120.0 Safari/537.36'],
            'curl' => ['curl/8.4.0'],
            'python' => ['python-requests/2.31'],
            'empty' => [''],
        ];
    }

    #[DataProvider('botUserAgents')]
    public function test_bot_visits_are_not_recorded(string $userAgent): void
    {
        $this->withHeader('User-Agent', $userAgent)->get('/')->assertOk();

        $this->assertSame(0, AnalyticsEvent::count());
    }

    public function test_a_shopper_visit_is_recorded(): void
    {
        $this->withHeader('User-Agent', self::BROWSER)->get('/')->assertOk();

        $this->assertSame(1, AnalyticsEvent::where('event_name', 'page_view')->count());
    }

    public function test_bot_product_views_stay_out_of_events_and_demand_logs(): void
    {
        $category = Category::create(['slug' => 'kitchen', 'name' => 'Kitchen']);
        Product::create(['category_id' => $category->id, 'title' => 'Kettle', 'slug' => 'kettle', 'price' => 30, 'images' => [], 'is_active' => true]);

        $this->withHeader('User-Agent', 'Mozilla/5.0 (compatible; Googlebot/2.1)')->get(route('products.show', 'kettle'))->assertOk();

        $this->assertSame(0, AnalyticsEvent::count());
        $this->assertSame(0, AnalyticsDemandLog::count());
    }

    public function test_a_first_visit_uses_the_same_session_id_for_its_cookie_and_its_events(): void
    {
        $response = $this->withHeader('User-Agent', self::BROWSER)->get('/');

        $this->assertSame($response->getCookie('analytics_sid')->getValue(), AnalyticsEvent::sole()->session_id);
    }

    private function event(string $session, string $name, string $at): void
    {
        $event = AnalyticsEvent::create(['session_id' => $session, 'event_name' => $name]);
        $event->forceFill(['created_at' => $at])->save();
    }

    public function test_prune_removes_old_one_event_sessions_only_with_force(): void
    {
        $this->event('bot-1', 'page_view', '2026-12-01 10:00:00');
        $this->event('bot-2', 'view_item', '2026-12-01 10:00:00');
        $this->event('shopper', 'page_view', '2026-12-01 10:00:00');
        $this->event('shopper', 'view_item', '2026-12-01 10:01:00');
        $this->event('buyer', 'purchase', '2026-12-01 10:00:00');
        $this->event('today', 'page_view', now()->toDateTimeString());
        AnalyticsDemandLog::create(['event_type' => 'view_item', 'session_id' => 'bot-2']);

        $this->artisan('analytics:prune-bot-events')->assertSuccessful();
        $this->assertSame(6, AnalyticsEvent::count());

        $this->artisan('analytics:prune-bot-events', ['--force' => true])->assertSuccessful();

        $this->assertEqualsCanonicalizing(['shopper', 'shopper', 'buyer', 'today'], AnalyticsEvent::pluck('session_id')->all());
        $this->assertSame(0, AnalyticsDemandLog::count());
    }
}
