<?php

namespace recranet\aitranslator\providers;

use recranet\aitranslator\errors\TranslationException;
use recranet\aitranslator\helpers\PromptBuilder;

/**
 * OpenAI chat completions with a strict JSON schema response format.
 * OpenAI caches long, repeated prompt prefixes automatically.
 */
class OpenAiProvider extends BaseLlmProvider
{
    public static function displayName(): string
    {
        return 'OpenAI (GPT)';
    }

    protected function complete(string $systemPrompt, string $userPayload): mixed
    {
        try {
            $response = $this->client->request('POST', $this->endpoint('https://api.openai.com/v1/chat/completions', 'openai/chat/completions'), [
                'headers' => array_filter([
                    // Omitted for BYOK: AI Gateway only injects its stored key when this header is absent
                    'Authorization' => $this->apiKey !== '' ? "Bearer {$this->apiKey}" : '',
                    'content-type' => 'application/json',
                ]) + $this->gatewayHeaders(),
                'json' => [
                    'model' => $this->model,
                    'messages' => [
                        ['role' => 'system', 'content' => $systemPrompt],
                        ['role' => 'user', 'content' => $userPayload],
                    ],
                    'response_format' => [
                        'type' => 'json_schema',
                        'json_schema' => [
                            'name' => 'translations',
                            'strict' => true,
                            'schema' => PromptBuilder::responseSchema(),
                        ],
                    ],
                ],
            ]);
        } catch (\Throwable $e) {
            throw new TranslationException("OpenAI API request failed: {$e->getMessage()}", self::isRetryable($e), $e);
        }

        $body = json_decode((string)$response->getBody(), true);
        $choice = $body['choices'][0] ?? [];

        if (($choice['finish_reason'] ?? null) === 'length') {
            throw new TranslationException('OpenAI response was cut off (length); lower the batch size.');
        }

        $text = $choice['message']['content'] ?? null;

        if (!is_string($text)) {
            throw new TranslationException('OpenAI API returned an unexpected response structure.');
        }

        return json_decode($text, true);
    }
}
