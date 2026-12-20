<?php

namespace App\Services\Alerts;

use App\Models\AppSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Minimal Telegram Bot API client. The bot token is part of every request
 * URL, so connection errors (which quote the URL) are never passed on —
 * they would end up in the log and the failed_jobs table.
 */
class TelegramClient
{
    public function hasToken(): bool
    {
        return filled($this->botToken());
    }

    public function configured(): bool
    {
        return $this->hasToken() && filled($this->chatId());
    }

    private function botToken(): ?string
    {
        return AppSetting::get('telegram.bot_token') ?: config('services.telegram.bot_token');
    }

    private function chatId(): ?string
    {
        return AppSetting::get('telegram.chat_id') ?: config('services.telegram.chat_id');
    }

    /**
     * @param  string  $html  Telegram's HTML subset, with all other text escaped
     */
    public function sendMessage(string $html, bool $silent = false): void
    {
        $this->call('sendMessage', [
            'chat_id' => $this->chatId(),
            'text' => $html,
            'parse_mode' => 'HTML',
            'disable_notification' => $silent,
            'link_preview_options' => ['is_disabled' => true],
        ]);
    }

    public function sendTest(): void
    {
        $this->sendMessage('✅ <b>'.e(config('store.name')).'</b> admin alerts are working.');
    }

    /**
     * Chats that recently messaged the bot, for finding the chat ID.
     *
     * @return array<string, string> chat ID => name
     */
    public function recentChats(): array
    {
        return collect($this->call('getUpdates')->json('result'))
            ->map(fn (array $update) => $update['message']['chat'] ?? $update['my_chat_member']['chat'] ?? $update['channel_post']['chat'] ?? null)
            ->filter()
            ->mapWithKeys(fn (array $chat) => [(string) $chat['id'] => $chat['title'] ?? $chat['first_name'] ?? $chat['username'] ?? ''])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function call(string $method, array $payload = []): Response
    {
        try {
            $response = Http::timeout(10)->post('https://api.telegram.org/bot'.$this->botToken()."/{$method}", $payload);
        } catch (ConnectionException) {
            throw new RuntimeException('Could not reach Telegram.');
        }

        if (! $response->successful()) {
            throw new RuntimeException("Telegram answered {$response->status()}: ".$response->json('description', 'no details'));
        }

        return $response;
    }
}
