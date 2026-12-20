<?php

namespace App\Console\Commands;

use App\Services\Alerts\TelegramClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:test-telegram')]
#[Description('Send a test alert to Telegram, or list chat IDs to choose from when TELEGRAM_CHAT_ID is not set yet.')]
class TestTelegramAlerts extends Command
{
    public function handle(TelegramClient $telegram): int
    {
        if (! $telegram->hasToken()) {
            $this->error('TELEGRAM_BOT_TOKEN is not set in .env.');

            return self::FAILURE;
        }

        try {
            if ($telegram->configured()) {
                $telegram->sendMessage('✅ <b>'.e(config('store.name')).'</b> admin alerts are working.');
                $this->info('Test alert sent.');

                return self::SUCCESS;
            }

            $chats = $telegram->recentChats();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($chats === []) {
            $this->warn('No chats found. Send the bot a message (in a group: /start@your_bot), then run this again.');

            return self::FAILURE;
        }

        $this->info('Put one of these in .env as TELEGRAM_CHAT_ID:');

        foreach ($chats as $id => $name) {
            $this->line("{$id}  {$name}");
        }

        return self::SUCCESS;
    }
}
