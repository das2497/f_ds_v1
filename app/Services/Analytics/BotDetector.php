<?php

namespace App\Services\Analytics;

use Illuminate\Http\Request;

/**
 * Tells crawlers, uptime monitors, link previewers and scripted clients
 * apart from shoppers, so they stay out of the store's own analytics
 * (analytics_events, demand logs). Bots don't keep cookies, so before this
 * every bot hit counted as a brand-new session and swamped the funnel.
 *
 * Deliberately conservative: a missing User-Agent or a well-known bot
 * signature. Real browsers always send a User-Agent.
 */
class BotDetector
{
    private const SIGNATURES = '/bot\b|bot[\/;]|crawl|spider|slurp|scrap|fetch|archiver|monitor|uptime|pingdom|headless|phantomjs|puppeteer|playwright|selenium|lighthouse|pagespeed|gtmetrix|facebookexternalhit|meta-externalagent|whatsapp|telegrambot|slackbot|discordbot|preview|python-requests|python-urllib|aiohttp|httpx|go-http-client|okhttp|java\/|libwww|wget|curl\/|guzzle|axios|node-fetch|postman|insomnia|httpclient|feedparser|^mozilla\/5\.0$|^-$/i';

    public function isBot(Request $request): bool
    {
        $userAgent = trim((string) $request->userAgent());

        return $userAgent === '' || preg_match(self::SIGNATURES, $userAgent) === 1;
    }
}
