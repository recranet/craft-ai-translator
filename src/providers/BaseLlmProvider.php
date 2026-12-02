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
        protected ?string $gatewayUrl = null,
        protected string $gatewayToken = '',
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

        // With an authenticated AI Gateway the provider key may be stored in
        // Cloudflare (BYOK); the gateway adds it when the request has none
        if ($this->apiKey === '' && !$this->usesStoredKey()) {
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
        $translations = PromptBuilder::validateTranslations($decoded, count($items));

        foreach (array_values($items) as $i => $item) {
            if (PromptBuilder::lostText($item->text, $translations[$i])) {
                throw new TranslationException(
                    sprintf('Translation of “%s” lost most of its text.', mb_substr(trim(strip_tags($item->text)), 0, 40)),
                    malformedResponse: true,
                );
            }
        }

        return $translations;
    }

    /**
     * The provider URL, or the same path routed through Cloudflare AI Gateway.
     *
     * @param string $directUrl e.g. https://api.anthropic.com/v1/messages
     * @param string $gatewayPath path under the gateway, e.g. anthropic/v1/messages
     */
    protected function endpoint(string $directUrl, string $gatewayPath): string
    {
        return $this->gatewayUrl ? rtrim($this->gatewayUrl, '/') . '/' . $gatewayPath : $directUrl;
    }

    /**
     * Whether the provider key comes from AI Gateway's stored keys (BYOK).
     */
    protected function usesStoredKey(): bool
    {
        return $this->apiKey === '' && $this->gatewayUrl && $this->gatewayToken !== '';
    }

    /**
     * Extra headers for an authenticated AI Gateway.
     *
     * @return array<string, string>
     */
    protected function gatewayHeaders(): array
    {
        return $this->gatewayUrl && $this->gatewayToken !== ''
            ? ['cf-aig-authorization' => "Bearer {$this->gatewayToken}"]
            : [];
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
