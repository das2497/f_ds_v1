<?php

namespace App\Console\Commands;

use App\Models\AnalyticsDemandLog;
use App\Models\AnalyticsEvent;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Removes the bot traffic recorded before BotDetector existed. No user
 * agent was stored, so bots are recognised by what they leave behind:
 * a session with exactly one browsing event (a page view, product view
 * or search) and nothing else. Bots never keep the session cookie, so
 * every hit looked like a new one-event session.
 *
 * A real visitor who saw one page and left looks the same and is removed
 * too; the first page view of every real visitor was also logged under a
 * throwaway session id (fixed in AttributionService::sessionId), so those
 * rows go as well. Sessions that added to cart, checked out or bought are
 * never touched. Dry run unless --force is given.
 */
#[Signature('analytics:prune-bot-events {--before= : Only sessions whose event is older than this date (Y-m-d); default: yesterday} {--force : Delete instead of only counting}')]
#[Description('Remove one-event bot sessions from the store analytics tables')]
class PruneBotAnalyticsEvents extends Command
{
    private const BROWSING_EVENTS = ['page_view', 'view_item', 'search'];

    public function handle(): int
    {
        $before = $this->option('before') ?: now()->subDay()->toDateString();

        $sessions = AnalyticsEvent::query()
            ->select('session_id')
            ->groupBy('session_id')
            ->havingRaw('COUNT(*) = 1')
            ->havingRaw('SUM(CASE WHEN event_name IN (?, ?, ?) THEN 1 ELSE 0 END) = 1', self::BROWSING_EVENTS)
            ->havingRaw('MAX(created_at) < ?', [$before]);

        $events = fn (): Builder => AnalyticsEvent::query()->whereIn('session_id', (clone $sessions)->toBase());
        $demandLogs = fn (): Builder => AnalyticsDemandLog::query()->whereIn('session_id', (clone $sessions)->toBase());

        $eventCount = $events()->count();
        $demandCount = $demandLogs()->count();
        $remaining = AnalyticsEvent::count() - $eventCount;

        $this->components->info("One-event sessions before {$before}: {$eventCount} events, {$demandCount} demand log rows.");
        $this->components->info("Events left afterwards: {$remaining}.");

        if (! $this->option('force')) {
            $this->components->warn('Dry run: nothing deleted. Run again with --force to delete them (this cannot be undone; back up first).');

            return self::SUCCESS;
        }

        $deletedLogs = $demandLogs()->delete();
        $deletedEvents = $events()->delete();

        $this->components->info("Deleted {$deletedEvents} events and {$deletedLogs} demand log rows.");

        return self::SUCCESS;
    }
}
