<?php

namespace recranet\aitranslator\tests;

use PHPUnit\Framework\TestCase;
use recranet\aitranslator\errors\TranslationException;
use recranet\aitranslator\helpers\PromptBuilder;
use recranet\aitranslator\models\TranslationItem;

class PromptBuilderTest extends TestCase
{
    public function testSystemPromptIncludesLanguagesGlossaryAndTone(): void
    {
        $prompt = PromptBuilder::buildSystemPrompt('nl-NL', 'de-DE', ['Recranet', 'Craft CMS'], 'Use informal address.');

        $this->assertStringContainsString('nl-NL', $prompt);
        $this->assertStringContainsString('de-DE', $prompt);
        $this->assertStringContainsString('Recranet, Craft CMS', $prompt);
        $this->assertStringContainsString('Use informal address.', $prompt);
    }

    public function testSystemPromptOmitsEmptyGlossaryAndTone(): void
    {
        $prompt = PromptBuilder::buildSystemPrompt('nl-NL', 'en-US');

        $this->assertStringNotContainsString('Never translate these terms', $prompt);
        $this->assertStringNotContainsString('Additional style instructions', $prompt);
    }

    public function testUserPayloadIsValidJsonWithIndexes(): void
    {
        $payload = PromptBuilder::buildUserPayload([
            new TranslationItem('Hallo wereld'),
            new TranslationItem('<p>Tekst</p>', TranslationItem::FORMAT_HTML),
        ]);

        $decoded = json_decode($payload, true);

        $this->assertCount(2, $decoded['texts']);
        $this->assertSame(0, $decoded['texts'][0]['index']);
        $this->assertSame('html', $decoded['texts'][1]['format']);
        $this->assertSame('<p>Tekst</p>', $decoded['texts'][1]['text']);
    }

    public function testParseResponseAcceptsTranslationsObject(): void
    {
        $result = PromptBuilder::parseResponse('{"translations": ["Hello world", "Bye"]}', 2);

        $this->assertSame(['Hello world', 'Bye'], $result);
    }

    public function testParseResponseAcceptsBareArray(): void
    {
        $result = PromptBuilder::parseResponse('["Hello"]', 1);

        $this->assertSame(['Hello'], $result);
    }

    public function testParseResponseStripsMarkdownFences(): void
    {
        $result = PromptBuilder::parseResponse("```json\n{\"translations\": [\"Hallo\"]}\n```", 1);

        $this->assertSame(['Hallo'], $result);
    }

    public function testParseResponseRejectsCountMismatch(): void
    {
        $this->expectException(TranslationException::class);

        PromptBuilder::parseResponse('{"translations": ["one"]}', 2);
    }

    public function testParseResponseRejectsInvalidJson(): void
    {
        $this->expectException(TranslationException::class);

        PromptBuilder::parseResponse('Sorry, I cannot translate that.', 1);
    }

    public function testParseResponseRejectsNonStringItems(): void
    {
        $this->expectException(TranslationException::class);

        PromptBuilder::parseResponse('{"translations": [42]}', 1);
    }
}
