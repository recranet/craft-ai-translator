<?php

namespace recranet\aitranslator\providers;

use recranet\aitranslator\errors\TranslationException;
use recranet\aitranslator\helpers\PromptBuilder;

/**
 * Claude via the Messages API. The answer is forced through a tool call so
 * it always arrives as schema-valid JSON, and the system prompt (glossary,
 * tone, page context, examples — identical for every batch of one element)
 * is cached.
 */
class ClaudeProvider extends BaseLlmProvider
{
    private const TOOL_NAME = 'submit_translations';

    public static function displayName(): string
    {
        return 'Claude (Anthropic)';
    }

    protected function complete(string $systemPrompt, string $userPayload): mixed
    {
        try {
            $response = $this->client->request('POST', $this->endpoint('https://api.anthropic.com/v1/messages', 'anthropic/v1/messages'), [
                'headers' => array_filter([
                    // Omitted for BYOK: AI Gateway only injects its stored key when this header is absent
                    'x-api-key' => $this->apiKey,
                    'anthropic-version' => '2023-06-01',
                    'content-type' => 'application/json',
                ]) + $this->gatewayHeaders(),
                'json' => [
                    'model' => $this->model,
                    'max_tokens' => 32000,
                    'system' => [
                        [
                            'type' => 'text',
                            'text' => $systemPrompt,
                            'cache_control' => ['type' => 'ephemeral'],
                        ],
                    ],
                    'tools' => [
                        [
                            'name' => self::TOOL_NAME,
                            'description' => 'Submit the translated texts, one per input text, in input order.',
                            'input_schema' => PromptBuilder::responseSchema(),
                        ],
                    ],
                    'tool_choice' => ['type' => 'tool', 'name' => self::TOOL_NAME],
                    'messages' => [
                        ['role' => 'user', 'content' => $userPayload],
                    ],
                ],
            ]);
        } catch (\Throwable $e) {
            throw new TranslationException("Claude API request failed: {$e->getMessage()}", self::isRetryable($e), $e);
        }

        $body = json_decode((string)$response->getBody(), true);

        if (($body['stop_reason'] ?? null) === 'max_tokens') {
            throw new TranslationException('Claude response was cut off (max_tokens).', malformedResponse: true);
        }

        foreach ($body['content'] ?? [] as $block) {
            if (($block['type'] ?? null) === 'tool_use' && ($block['name'] ?? null) === self::TOOL_NAME) {
                return $block['input'] ?? null;
            }
        }

        // Fall back to a plain-text JSON answer
        foreach ($body['content'] ?? [] as $block) {
            if (($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $text = trim(preg_replace(['/^```[a-z]*\s*/i', '/\s*```$/'], '', trim($block['text'])));
                return json_decode($text, true);
            }
        }

        throw new TranslationException('Claude API returned an unexpected response structure.');
    }
}
