<?php

namespace recranet\aitranslator\providers;

use recranet\aitranslator\errors\TranslationException;

class OpenAiProvider extends BaseLlmProvider
{
    public static function displayName(): string
    {
        return 'OpenAI (GPT)';
    }

    protected function complete(string $systemPrompt, string $userPayload): string
    {
        try {
            $response = $this->client->request('POST', 'https://api.openai.com/v1/chat/completions', [
                'headers' => [
                    'Authorization' => "Bearer {$this->apiKey}",
                    'content-type' => 'application/json',
                ],
                'json' => [
                    'model' => $this->model,
                    'messages' => [
                        ['role' => 'system', 'content' => $systemPrompt],
                        ['role' => 'user', 'content' => $userPayload],
                    ],
                    'response_format' => ['type' => 'json_object'],
                ],
            ]);
        } catch (\Throwable $e) {
            throw new TranslationException("OpenAI API request failed: {$e->getMessage()}", true, $e);
        }

        $body = json_decode((string)$response->getBody(), true);
        $text = $body['choices'][0]['message']['content'] ?? null;

        if (!is_string($text)) {
            throw new TranslationException('OpenAI API returned an unexpected response structure.');
        }

        return $text;
    }
}
