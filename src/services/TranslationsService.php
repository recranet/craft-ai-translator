<?php

namespace recranet\aitranslator\services;

use craft\helpers\App;
use recranet\aitranslator\AiTranslator;
use recranet\aitranslator\errors\TranslationException;
use recranet\aitranslator\models\Settings;
use recranet\aitranslator\models\TranslationItem;
use recranet\aitranslator\providers\ClaudeProvider;
use recranet\aitranslator\providers\DeepLProvider;
use recranet\aitranslator\providers\OpenAiProvider;
use recranet\aitranslator\providers\TranslationProviderInterface;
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
     * @return string[]
     * @throws TranslationException
     */
    public function translateItems(array $items, string $sourceLanguage, string $targetLanguage): array
    {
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
        $batchSize = AiTranslator::getInstance()->getSettings()->batchSize;

        $chunk = [];
        $chunkChars = 0;

        $flush = function () use (&$chunk, &$chunkChars, &$results, $provider, $sourceLanguage, $targetLanguage): void {
            if ($chunk === []) {
                return;
            }

            $translations = $provider->translateBatch(array_values($chunk), $sourceLanguage, $targetLanguage);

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

        $this->provider = match ($settings->provider) {
            Settings::PROVIDER_ANTHROPIC => new ClaudeProvider(
                (string)App::parseEnv($settings->anthropicApiKey),
                $settings->anthropicModel,
                $settings->getGlossaryTerms(),
                $settings->toneInstructions,
            ),
            Settings::PROVIDER_OPENAI => new OpenAiProvider(
                (string)App::parseEnv($settings->openaiApiKey),
                $settings->openaiModel,
                $settings->getGlossaryTerms(),
                $settings->toneInstructions,
            ),
            Settings::PROVIDER_DEEPL => new DeepLProvider(
                (string)App::parseEnv($settings->deeplApiKey),
                $settings->deeplUseFreeApi,
            ),
            default => throw new TranslationException("Unknown translation provider: {$settings->provider}"),
        };

        return $this->provider;
    }
}
