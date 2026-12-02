<?php

namespace recranet\aitranslator\providers;

use Craft;
use GuzzleHttp\ClientInterface;
use recranet\aitranslator\errors\TranslationException;
use recranet\aitranslator\helpers\LocaleHelper;
use recranet\aitranslator\models\TranslationContext;
use recranet\aitranslator\models\TranslationItem;

/**
 * DeepL provider. Glossary, tone and example translations do not apply here
 * (no prompt support); the page context is passed via DeepL's `context`
 * parameter. DeepL handles HTML natively via tag_handling.
 */
class DeepLProvider implements TranslationProviderInterface
{
    private ClientInterface $client;

    public function __construct(
        private string $apiKey,
        private bool $useFreeApi = false,
        ?ClientInterface $client = null,
    ) {
        $this->client = $client ?? Craft::createGuzzleClient([
            'timeout' => 120,
        ]);
    }

    public static function displayName(): string
    {
        return 'DeepL';
    }

    public function translateBatch(array $items, string $sourceLanguage, string $targetLanguage, ?TranslationContext $context = null): array
    {
        if ($items === []) {
            return [];
        }

        if ($this->apiKey === '') {
            throw new TranslationException('DeepL API key is not configured.', retryable: false);
        }

        // DeepL applies tag_handling per request, so split text and HTML items
        $results = [];
        foreach ([TranslationItem::FORMAT_TEXT, TranslationItem::FORMAT_HTML] as $format) {
            $indexes = [];
            $texts = [];
            foreach ($items as $i => $item) {
                if ($item->format === $format) {
                    $indexes[] = $i;
                    $texts[] = $item->text;
                }
            }

            if ($texts === []) {
                continue;
            }

            $translations = $this->request($texts, $sourceLanguage, $targetLanguage, $format, $context);

            foreach ($indexes as $pos => $index) {
                $results[$index] = $translations[$pos];
            }
        }

        ksort($results);

        return array_values($results);
    }

    /**
     * @param string[] $texts
     * @return string[]
     */
    private function request(array $texts, string $sourceLanguage, string $targetLanguage, string $format, ?TranslationContext $context = null): array
    {
        $host = $this->useFreeApi ? 'api-free.deepl.com' : 'api.deepl.com';

        $payload = [
            'text' => $texts,
            'source_lang' => LocaleHelper::toDeepLSource($sourceLanguage),
            'target_lang' => LocaleHelper::toDeepLTarget($targetLanguage),
            'preserve_formatting' => true,
        ];

        $contextText = trim(implode('. ', array_filter([$context?->siteName, $context?->pageType, $context?->pageTitle])));
        if ($contextText !== '') {
            // Not translated or billed; steers word choice
            $payload['context'] = $contextText;
        }

        if ($format === TranslationItem::FORMAT_HTML) {
            $payload['tag_handling'] = 'html';
        }

        try {
            $response = $this->client->request('POST', "https://{$host}/v2/translate", [
                'headers' => [
                    'Authorization' => "DeepL-Auth-Key {$this->apiKey}",
                    'content-type' => 'application/json',
                ],
                'json' => $payload,
            ]);
        } catch (\Throwable $e) {
            throw new TranslationException("DeepL API request failed: {$e->getMessage()}", true, $e);
        }

        $body = json_decode((string)$response->getBody(), true);
        $translations = $body['translations'] ?? null;

        if (!is_array($translations) || count($translations) !== count($texts)) {
            throw new TranslationException('DeepL API returned an unexpected response structure.');
        }

        return array_map(static fn(array $t) => (string)($t['text'] ?? ''), $translations);
    }
}
