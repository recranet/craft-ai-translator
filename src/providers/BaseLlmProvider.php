<?php

namespace recranet\aitranslator\providers;

use Craft;
use GuzzleHttp\ClientInterface;
use recranet\aitranslator\errors\TranslationException;
use recranet\aitranslator\helpers\PromptBuilder;

/**
 * Shared logic for LLM-based providers (Claude, OpenAI): prompt building
 * and JSON response parsing.
 */
abstract class BaseLlmProvider implements TranslationProviderInterface
{
    protected ClientInterface $client;

    /**
     * @param string[] $glossaryTerms
     */
    public function __construct(
        protected string $apiKey,
        protected string $model,
        protected array $glossaryTerms = [],
        protected string $toneInstructions = '',
        ?ClientInterface $client = null,
    ) {
        $this->client = $client ?? Craft::createGuzzleClient([
            'timeout' => 120,
        ]);
    }

    /**
     * Sends the prompt to the provider API and returns the raw model output.
     *
     * @throws TranslationException
     */
    abstract protected function complete(string $systemPrompt, string $userPayload): string;

    public function translateBatch(array $items, string $sourceLanguage, string $targetLanguage): array
    {
        if ($items === []) {
            return [];
        }

        if ($this->apiKey === '') {
            throw new TranslationException(static::displayName() . ' API key is not configured.', retryable: false);
        }

        $systemPrompt = PromptBuilder::buildSystemPrompt(
            $sourceLanguage,
            $targetLanguage,
            $this->glossaryTerms,
            $this->toneInstructions,
        );

        $response = $this->complete($systemPrompt, PromptBuilder::buildUserPayload($items));

        return PromptBuilder::parseResponse($response, count($items));
    }
}
