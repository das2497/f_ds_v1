<?php

namespace App\Jobs;

use App\Services\Alerts\TelegramClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendTelegramAlert implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900];

    public function __construct(public string $html, public bool $silent = false) {}

    public function handle(TelegramClient $telegram): void
    {
        if ($telegram->configured()) {
            $telegram->sendMessage($this->html, $this->silent);
        }
    }
}
