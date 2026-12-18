<?php

namespace App\Services\AI;

use App\Exceptions\VendorApiException;
use App\Models\AppSetting;
use Illuminate\Support\Facades\Http;

/**
 * One-shot "data in, JSON object out" requests to Ollama Cloud, through its
 * OpenAI-compatible chat completions API
 * (https://docs.ollama.com/api/openai-compatibility).
 */
class OllamaJsonClient
{
    private const BASE_URL = 'https://ollama.com/v1';

    public function configured(): bool
    {
        return filled($this->apiKey());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|null null when the reply isn't a JSON object
     */
    public function ask(string $systemPrompt, array $input, int $timeout): ?array
    {
        if (! $this->configured()) {
            throw VendorApiException::notConfigured('Ollama Cloud');
        }

        $response = Http::withToken($this->apiKey())
            ->baseUrl(self::BASE_URL)
            ->timeout($timeout)
            ->throw()
            ->post('/chat/completions', [
                'model' => AppSetting::get('ollama.model') ?: config('services.ollama.model'),
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => json_encode($input)],
                ],
            ]);

        $parsed = json_decode($this->stripMarkdownFence((string) $response->json('choices.0.message.content')), true);

        return is_array($parsed) ? $parsed : null;
    }

    private function apiKey(): ?string
    {
        return AppSetting::get('ollama.api_key') ?: config('services.ollama.api_key');
    }

    /**
     * `response_format: json_object` isn't strictly enforced by every
     * Ollama Cloud model — gemma4:31b, despite being told to reply with
     * only JSON, still wraps it in a ```json ... ``` markdown fence. Strip
     * that before decoding rather than failing the whole request.
     */
    private function stripMarkdownFence(string $content): string
    {
        $content = trim($content);

        if (str_starts_with($content, '```')) {
            $content = preg_replace('/^```[a-zA-Z]*\s*/', '', $content);
            $content = preg_replace('/```\s*$/', '', (string) $content);
        }

        return trim((string) $content);
    }
}
