<?php

namespace recranet\aitranslator\providers;

use Craft;
use GuzzleHttp\ClientInterface;
use recranet\aitranslator\errors\TranslationException;
use recranet\aitranslator\helpers\PromptBuilder;
use recranet\aitranslator\models\TranslationContext;

/**
 * Shared logic for LLM-based providers (Claude, OpenAI): prompt building
 * and response validation.
 */
abstract class BaseLlmProvider implements TranslationProviderInterface
{
    protected ClientInterface $client;

    /**
     * @param string[] $glossaryTerms Terms that must never be translated
     */
    public function __construct(
        protected string $apiKey,
        protected string $model,
        protected array $glossaryTerms = [],
        protected string $toneInstructions = '',
        ?ClientInterface $client = null,
    ) {
        $this->client = $client ?? Craft::createGuzzleClient([
            'timeout' => 180,
        ]);
    }

    /**
     * Sends the prompt to the provider API and returns the decoded
     * {"translations": [...]} structure.
     *
     * @throws TranslationException
     */
    abstract protected function complete(string $systemPrompt, string $userPayload): mixed;

    public function translateBatch(array $items, string $sourceLanguage, string $targetLanguage, ?TranslationContext $context = null): array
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
            $context,
        );

        $decoded = $this->complete($systemPrompt, PromptBuilder::buildUserPayload($items));

        return PromptBuilder::validateTranslations($decoded, count($items));
    }

    /**
     * Rate limits, overload and server errors are worth retrying; bad
     * requests and auth errors are not.
     */
    protected static function isRetryable(\Throwable $e): bool
    {
        if ($e instanceof \GuzzleHttp\Exception\RequestException && $e->getResponse()) {
            $status = $e->getResponse()->getStatusCode();

            return $status === 408 || $status === 409 || $status === 429 || $status >= 500;
        }

        return true;
    }
}
