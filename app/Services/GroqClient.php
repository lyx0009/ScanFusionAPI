<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

class GroqClient
{
    /**
     * Send a prompt to Groq and return the raw text content of the reply.
     */
    public function chat(
        string $prompt,
        float $temperature = 0.3,
        int $maxTokens = 2000,
    ): ?string {
        $apiKey = config('services.groq.key');
        if (! is_string($apiKey) || $apiKey === '') {
            return null;
        }

        try {
            $response = Http::withToken($apiKey)
                ->acceptJson()
                ->timeout(60)
                ->post(config('services.groq.url'), [
                    'model' => config('services.groq.model'),
                    'messages' => [
                        ['role' => 'user', 'content' => $prompt],
                    ],
                    'temperature' => $temperature,
                    'max_tokens' => $maxTokens,
                ]);
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $content = $response->json('choices.0.message.content');

        return is_string($content) ? $content : null;
    }

    /**
     * Extract the first JSON array or object from an LLM reply, stripping code fences and reasoning blocks.
     *
     * @return array<int|string, mixed>|null
     */
    public function decodeJson(string $content): ?array
    {
        $content = preg_replace('/<think>.*?<\/think>/si', '', $content) ?? $content;
        $content = trim($content);
        $content = preg_replace('/^```(?:json)?\s*/i', '', $content) ?? $content;
        $content = preg_replace('/```$/', '', $content) ?? $content;
        $content = trim($content);

        $decoded = json_decode($content, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        if (preg_match('/(\{.*\}|\[.*\])/s', $content, $matches)) {
            $decoded = json_decode($matches[1], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }
}
