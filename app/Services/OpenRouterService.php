<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OpenRouterService
{
    private string $apiKey;
    private string $baseUrl;

    public function __construct()
    {
        $this->apiKey  = config('services.openrouter.api_key', '');
        $this->baseUrl = config('services.openrouter.base_url', 'https://openrouter.ai/api/v1');
    }

    /**
     * Send a chat completion request to OpenRouter.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array{content: string, usage: array<string, int>}
     *
     * @throws \RuntimeException
     */
    public function chatCompletion(array $messages, string $model, int $maxTokens = 1024): array
    {
        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type'  => 'application/json',
            'HTTP-Referer'  => config('app.url'),
            'X-Title'       => 'HalalShield',
        ])->timeout(45)->post($this->baseUrl . '/chat/completions', [
            'model'      => $model,
            'max_tokens' => $maxTokens,
            'messages'   => $messages,
        ]);

        if (! $response->successful()) {
            Log::error('OpenRouter API error', [
                'status' => $response->status(),
                'body'   => $response->body(),
                'model'  => $model,
            ]);
            throw new \RuntimeException('AI service returned status ' . $response->status());
        }

        $data    = $response->json();
        $content = $data['choices'][0]['message']['content'] ?? null;

        if ($content === null) {
            throw new \RuntimeException('AI returned empty response');
        }

        return [
            'content' => $content,
            'usage'   => $data['usage'] ?? [],
        ];
    }

    /**
     * Extract a JSON object from model response text.
     * Strips markdown code fences if present.
     *
     * @return array<string, mixed>
     *
     * @throws \RuntimeException
     */
    public function extractJson(string $content): array
    {
        $cleaned = preg_replace('/```(?:json)?\s*([\s\S]+?)\s*```/', '$1', trim($content));
        $cleaned = $cleaned ?? trim($content);

        $decoded = json_decode($cleaned, true);

        if (! is_array($decoded)) {
            throw new \RuntimeException('AI response was not valid JSON: ' . substr($cleaned, 0, 200));
        }

        return $decoded;
    }
}
