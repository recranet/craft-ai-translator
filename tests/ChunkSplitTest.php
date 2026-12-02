<?php

namespace recranet\aitranslator\tests;

use PHPUnit\Framework\TestCase;
use recranet\aitranslator\errors\TranslationException;
use recranet\aitranslator\models\TranslationContext;
use recranet\aitranslator\models\TranslationItem;
use recranet\aitranslator\providers\TranslationProviderInterface;
use recranet\aitranslator\services\TranslationsService;

require_once __DIR__ . '/CraftStub.php';

class ChunkSplitTest extends TestCase
{
    public function testMalformedAnswerSplitsTheChunk(): void
    {
        // A provider that only copes with batches of up to 2 texts
        $provider = new class implements TranslationProviderInterface {
            public array $batchSizes = [];

            public static function displayName(): string
            {
                return 'Fake';
            }

            public function translateBatch(array $items, string $sourceLanguage, string $targetLanguage, ?TranslationContext $context = null): array
            {
                $this->batchSizes[] = count($items);

                if (count($items) > 2) {
                    throw new TranslationException('Translation response contained 1 items, expected ' . count($items) . '.', malformedResponse: true);
                }

                return array_map(static fn(TranslationItem $item) => strtoupper($item->text), $items);
            }
        };

        $service = (new \ReflectionClass(TranslationsService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($service, 'translateChunkWithRetry');
        $items = array_map(static fn($t) => new TranslationItem($t), ['a', 'b', 'c', 'd', 'e']);

        $this->assertSame(['A', 'B', 'C', 'D', 'E'], $method->invoke($service, $provider, $items, 'nl', 'de'));
        $this->assertSame([5, 2, 3, 1, 2], $provider->batchSizes);
    }

    public function testNonRetryableErrorIsNotSplit(): void
    {
        $provider = new class implements TranslationProviderInterface {
            public static function displayName(): string
            {
                return 'Fake';
            }

            public function translateBatch(array $items, string $sourceLanguage, string $targetLanguage, ?TranslationContext $context = null): array
            {
                throw new TranslationException('API key is not configured.', retryable: false);
            }
        };

        $service = (new \ReflectionClass(TranslationsService::class))->newInstanceWithoutConstructor();
        $this->expectExceptionMessage('API key is not configured.');
        (new \ReflectionMethod($service, 'translateChunkWithRetry'))->invoke($service, $provider, [new TranslationItem('a'), new TranslationItem('b')], 'nl', 'de');
    }
}
