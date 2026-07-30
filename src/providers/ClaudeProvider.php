<?php

namespace recranet\aitranslator\providers;

use recranet\aitranslator\errors\TranslationException;

class ClaudeProvider extends BaseLlmProvider
{
    public static function displayName(): string
    {
        return 'Claude (Anthropic)';
    }

    protected function complete(string $systemPrompt, string $userPayload): string
    {
        try {
            $response = $this->client->request('POST', 'https://api.anthropic.com/v1/messages', [
                'headers' => [
                    'x-api-key' => $this->apiKey,
                    'anthropic-version' => '2023-06-01',
                    'content-type' => 'application/json',
                ],
                'json' => [
                    'model' => $this->model,
                    'max_tokens' => 16000,
                    'system' => $systemPrompt,
                    'messages' => [
                        ['role' => 'user', 'content' => $userPayload],
                    ],
                ],
            ]);
        } catch (\Throwable $e) {
            throw new TranslationException("Claude API request failed: {$e->getMessage()}", true, $e);
        }

        $body = json_decode((string)$response->getBody(), true);
        $text = $body['content'][0]['text'] ?? null;

        if (!is_string($text)) {
            throw new TranslationException('Claude API returned an unexpected response structure.');
        }

        return $text;
    }
}
