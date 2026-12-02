<?php

namespace recranet\aitranslator\providers;

use recranet\aitranslator\errors\TranslationException;

/**
 * Cloudflare Workers AI through AI Gateway's OpenAI-compatible endpoint.
 * Billed to the Cloudflare account; no provider key needed when the gateway
 * is authenticated (the gateway token is enough).
 *
 * Uses JSON mode rather than a strict schema: with a strict schema the
 * Workers AI models tend to return an empty list.
 */
class WorkersAiProvider extends OpenAiProvider
{
    public static function displayName(): string
    {
        return 'Cloudflare Workers AI';
    }

    protected function complete(string $systemPrompt, string $userPayload): mixed
    {
        if (!$this->gatewayUrl) {
            throw new TranslationException('Workers AI requires Cloudflare AI Gateway; enable it in the plugin settings.', retryable: false);
        }

        return parent::complete($systemPrompt, $userPayload);
    }

    protected function chatCompletionsUrl(): string
    {
        return rtrim((string)$this->gatewayUrl, '/') . '/workers-ai/v1/chat/completions';
    }

    protected function extraRequestOptions(): array
    {
        // Workers AI's default output limit is a few hundred tokens: too
        // little for a long rich-text field
        return ['max_tokens' => 4096];
    }

    protected function responseFormat(): array
    {
        return ['type' => 'json_object'];
    }
}
