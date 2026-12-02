<?php

namespace recranet\aitranslator\services;

use craft\helpers\App;
use recranet\aitranslator\AiTranslator;
use recranet\aitranslator\errors\TranslationException;
use recranet\aitranslator\models\Settings;
use recranet\aitranslator\models\TranslationContext;
use recranet\aitranslator\models\TranslationItem;
use recranet\aitranslator\providers\ClaudeProvider;
use recranet\aitranslator\providers\DeepLProvider;
use recranet\aitranslator\providers\OpenAiProvider;
use recranet\aitranslator\providers\TranslationProviderInterface;
use recranet\aitranslator\providers\WorkersAiProvider;
use yii\base\Component;

class TranslationsService extends Component
{
    /**
     * Max total characters per API request.
     */
    private const MAX_CHARS_PER_BATCH = 15000;

    private ?TranslationProviderInterface $provider = null;

    /**
     * Translates items in chunks, returning translated strings in input order.
     * Empty/whitespace-only texts are passed through untouched without an API call.
     *
     * @param TranslationItem[] $items
     * @param TranslationContext|null $context Page context; per-language glossary and tone are filled in from the settings when missing
     * @return string[]
     * @throws TranslationException
     */
    public function translateItems(array $items, string $sourceLanguage, string $targetLanguage, ?TranslationContext $context = null): array
    {
        $settings = AiTranslator::getInstance()->getSettings();
        $vocabulary = AiTranslator::getInstance()->vocabulary->get();
        $context ??= new TranslationContext();

        if ($context->glossary === []) {
            $context->glossary = $vocabulary->getTermTranslationsFor($targetLanguage);
        }

        if ($context->tone === '') {
            $context->tone = $vocabulary->getToneFor($targetLanguage);
        }

        $results = [];
        $pending = [];

        foreach ($items as $i => $item) {
            if (trim($item->text) === '') {
                $results[$i] = $item->text;
            } else {
                $pending[$i] = $item;
            }
        }

        $provider = $this->getProvider();
        $batchSize = $settings->batchSize;

        $chunk = [];
        $chunkChars = 0;

        $flush = function () use (&$chunk, &$chunkChars, &$results, $provider, $sourceLanguage, $targetLanguage, $context): void {
            if ($chunk === []) {
                return;
            }

            $translations = $this->translateChunkWithRetry($provider, array_values($chunk), $sourceLanguage, $targetLanguage, $context);

            foreach (array_keys($chunk) as $pos => $index) {
                $results[$index] = $translations[$pos];
            }

            $chunk = [];
            $chunkChars = 0;
        };

        foreach ($pending as $i => $item) {
            $length = mb_strlen($item->text);

            if ($chunk !== [] && (count($chunk) >= $batchSize || $chunkChars + $length > self::MAX_CHARS_PER_BATCH)) {
                $flush();
            }

            $chunk[$i] = $item;
            $chunkChars += $length;
        }

        $flush();

        ksort($results);

        return array_values($results);
    }

    /**
     * Translates one chunk, retrying transient failures (rate limits,
     * timeouts) with backoff. When the model's answer doesn't fit the chunk
     * (wrong number of texts, broken JSON) the chunk is split in half and
     * each half translated on its own: smaller models in particular lose
     * track in larger batches.
     *
     * @param TranslationItem[] $items
     * @return string[]
     * @throws TranslationException
     */
    private function translateChunkWithRetry(
        TranslationProviderInterface $provider,
        array $items,
        string $sourceLanguage,
        string $targetLanguage,
        ?TranslationContext $context = null,
    ): array {
        $maxAttempts = 3;

        for ($attempt = 1; ; $attempt++) {
            try {
                return $provider->translateBatch($items, $sourceLanguage, $targetLanguage, $context);
            } catch (TranslationException $e) {
                if (!$e->retryable) {
                    throw $e;
                }

                if (count($items) > 1 && $e->malformedResponse) {
                    \Craft::warning("Translation chunk of " . count($items) . " came back malformed, splitting it: {$e->getMessage()}", __METHOD__);
                    $half = intdiv(count($items), 2);

                    return array_merge(
                        $this->translateChunkWithRetry($provider, array_slice($items, 0, $half), $sourceLanguage, $targetLanguage, $context),
                        $this->translateChunkWithRetry($provider, array_slice($items, $half), $sourceLanguage, $targetLanguage, $context),
                    );
                }

                if ($attempt >= $maxAttempts) {
                    throw $e;
                }

                \Craft::warning("Translation chunk failed (attempt {$attempt}/{$maxAttempts}), retrying: {$e->getMessage()}", __METHOD__);
                sleep($attempt === 1 ? 2 : 8);
            }
        }
    }

    /**
     * Convenience wrapper for a single text.
     *
     * @throws TranslationException
     */
    public function translateText(string $text, string $format, string $sourceLanguage, string $targetLanguage): string
    {
        $results = $this->translateItems([new TranslationItem($text, $format)], $sourceLanguage, $targetLanguage);

        return $results[0];
    }

    /**
     * @throws TranslationException
     */
    public function getProvider(): TranslationProviderInterface
    {
        if ($this->provider !== null) {
            return $this->provider;
        }

        $settings = AiTranslator::getInstance()->getSettings();
        $vocabulary = AiTranslator::getInstance()->vocabulary->get();

        $this->provider = match ($settings->provider) {
            Settings::PROVIDER_ANTHROPIC => new ClaudeProvider(
                (string)App::parseEnv($settings->anthropicApiKey),
                $settings->anthropicModel,
                $vocabulary->getGlossaryTerms(),
                $vocabulary->toneInstructions,
                gatewayUrl: $settings->getAiGatewayUrl(),
                gatewayToken: (string)App::parseEnv($settings->aiGatewayToken),
            ),
            Settings::PROVIDER_OPENAI => new OpenAiProvider(
                (string)App::parseEnv($settings->openaiApiKey),
                $settings->openaiModel,
                $vocabulary->getGlossaryTerms(),
                $vocabulary->toneInstructions,
                gatewayUrl: $settings->getAiGatewayUrl(),
                gatewayToken: (string)App::parseEnv($settings->aiGatewayToken),
            ),
            Settings::PROVIDER_WORKERS_AI => new WorkersAiProvider(
                (string)App::parseEnv($settings->workersAiApiToken),
                $settings->workersAiModel,
                $vocabulary->getGlossaryTerms(),
                $vocabulary->toneInstructions,
                gatewayUrl: $settings->getAiGatewayUrl(),
                gatewayToken: (string)App::parseEnv($settings->aiGatewayToken),
            ),
            Settings::PROVIDER_DEEPL => new DeepLProvider(
                (string)App::parseEnv($settings->deeplApiKey),
                $settings->deeplUseFreeApi,
            ),
            default => throw new TranslationException("Unknown translation provider: {$settings->provider}", retryable: false),
        };

        return $this->provider;
    }
}
