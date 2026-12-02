<?php

namespace recranet\aitranslator\tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use recranet\aitranslator\errors\TranslationException;
use recranet\aitranslator\helpers\LocaleHelper;
use recranet\aitranslator\helpers\PromptBuilder;
use recranet\aitranslator\models\Settings;
use recranet\aitranslator\models\TranslationContext;
use recranet\aitranslator\models\TranslationItem;
use recranet\aitranslator\providers\ClaudeProvider;
use recranet\aitranslator\providers\OpenAiProvider;
use recranet\aitranslator\providers\WorkersAiProvider;

class ContextPromptTest extends TestCase
{
    private function context(): TranslationContext
    {
        return new TranslationContext(
            siteName: 'Camping De Zee',
            pageTitle: 'Stacaravans',
            pageType: 'Accommodaties › Accommodatie',
            glossary: [['source' => 'stacaravan', 'target' => 'Mobilheim']],
            tone: 'Siezen (Sie).',
            examples: [['source' => 'Welkom op onze camping aan zee', 'target' => 'Willkommen auf unserem Campingplatz am Meer']],
        );
    }

    public function testSystemPromptContainsContextGlossaryToneAndExamples(): void
    {
        $prompt = PromptBuilder::buildSystemPrompt('nl-NL', 'de-DE', ['Recranet'], 'Kort en krachtig.', $this->context());

        $this->assertStringContainsString('"stacaravan" → "Mobilheim"', $prompt);
        $this->assertStringContainsString('Kort en krachtig.', $prompt);
        $this->assertStringContainsString('Siezen (Sie).', $prompt);
        $this->assertStringContainsString('Website: Camping De Zee', $prompt);
        $this->assertStringContainsString('Page type: Accommodaties › Accommodatie', $prompt);
        $this->assertStringContainsString('Page title (source language): Stacaravans', $prompt);
        $this->assertStringContainsString('reviewed by native speakers', $prompt);
        $this->assertStringContainsString('Willkommen auf unserem Campingplatz am Meer', $prompt);
        $this->assertStringContainsString('Never translate these terms; keep them exactly as written: Recranet.', $prompt);
    }

    public function testLongExamplesAreTruncated(): void
    {
        $context = new TranslationContext(examples: [['source' => str_repeat('a', 2000), 'target' => 'b']]);
        $prompt = PromptBuilder::buildSystemPrompt('nl', 'en', context: $context);

        $this->assertStringContainsString(str_repeat('a', 600) . '…', $prompt);
        $this->assertStringNotContainsString(str_repeat('a', 601), $prompt);
    }

    public function testPayloadCarriesLabelAndMaxLength(): void
    {
        $payload = json_decode(PromptBuilder::buildUserPayload([
            new TranslationItem('Mooie stacaravan', label: 'SEO meta title', maxLength: 60),
            new TranslationItem('Tekst'),
        ]), true);

        $this->assertSame('SEO meta title', $payload['texts'][0]['field']);
        $this->assertSame(60, $payload['texts'][0]['maxLength']);
        $this->assertArrayNotHasKey('field', $payload['texts'][1]);
        $this->assertArrayNotHasKey('maxLength', $payload['texts'][1]);
    }

    public function testLanguageRuleMatching(): void
    {
        $this->assertTrue(LocaleHelper::matchesRule('de', 'de-DE'));
        $this->assertTrue(LocaleHelper::matchesRule('de', 'de-CH'));
        $this->assertTrue(LocaleHelper::matchesRule('de-CH', 'de_CH'));
        $this->assertFalse(LocaleHelper::matchesRule('de-CH', 'de-DE'));
        $this->assertTrue(LocaleHelper::matchesRule('*', 'fr-FR'));
        $this->assertTrue(LocaleHelper::matchesRule('', 'fr-FR'));
        $this->assertFalse(LocaleHelper::matchesRule('d', 'de-DE'));
    }

    public function testSettingsFilterTermsAndToneByLanguage(): void
    {
        $settings = new Settings();
        $settings->termTranslations = [
            ['language' => 'de', 'source' => 'stacaravan', 'target' => 'Mobilheim'],
            ['language' => 'en', 'source' => 'stacaravan', 'target' => 'mobile home'],
            ['language' => '*', 'source' => 'Recranet', 'target' => 'Recranet'],
            ['language' => 'de', 'source' => '', 'target' => 'leer'],
        ];
        $settings->languageTone = [
            ['language' => 'de', 'instructions' => 'Siezen (Sie).'],
            ['language' => 'en-GB', 'instructions' => 'British spelling.'],
        ];

        $this->assertSame([
            ['source' => 'stacaravan', 'target' => 'Mobilheim'],
            ['source' => 'Recranet', 'target' => 'Recranet'],
        ], $settings->getTermTranslationsFor('de-DE'));
        $this->assertSame('Siezen (Sie).', $settings->getToneFor('de-AT'));
        $this->assertSame('British spelling.', $settings->getToneFor('en-GB'));
        $this->assertSame('', $settings->getToneFor('en-US'));
    }

    public function testClaudeForcesToolCallCachesSystemPromptAndReadsToolInput(): void
    {
        $history = [];
        $client = $this->client([
            new Response(200, [], json_encode([
                'stop_reason' => 'tool_use',
                'content' => [[
                    'type' => 'tool_use',
                    'name' => 'submit_translations',
                    'input' => ['translations' => ['Mobilheim mit Meerblick']],
                ]],
            ])),
        ], $history);

        $provider = new ClaudeProvider('key', 'claude-sonnet-5-5', client: $client);
        $result = $provider->translateBatch([new TranslationItem('Stacaravan met zeezicht')], 'nl-NL', 'de-DE', $this->context());

        $this->assertSame(['Mobilheim mit Meerblick'], $result);

        $body = json_decode((string)$history[0]['request']->getBody(), true);
        $this->assertSame(['type' => 'tool', 'name' => 'submit_translations'], $body['tool_choice']);
        $this->assertSame(['type' => 'ephemeral'], $body['system'][0]['cache_control']);
        $this->assertStringContainsString('Mobilheim', $body['system'][0]['text']);
    }

    public function testClaudeCutOffResponseIsRetryableError(): void
    {
        $history = [];
        $client = $this->client([new Response(200, [], json_encode(['stop_reason' => 'max_tokens', 'content' => []]))], $history);

        try {
            (new ClaudeProvider('key', 'm', client: $client))->translateBatch([new TranslationItem('x')], 'nl', 'en');
            $this->fail('Expected exception');
        } catch (TranslationException $e) {
            $this->assertTrue($e->retryable);
        }
    }

    public function testClaudeAuthErrorIsNotRetryable(): void
    {
        $history = [];
        $client = $this->client([new Response(401, [], '{"error":{}}')], $history);

        try {
            (new ClaudeProvider('key', 'm', client: $client))->translateBatch([new TranslationItem('x')], 'nl', 'en');
            $this->fail('Expected exception');
        } catch (TranslationException $e) {
            $this->assertFalse($e->retryable);
        }
    }

    public function testOpenAiUsesStrictJsonSchema(): void
    {
        $history = [];
        $client = $this->client([
            new Response(200, [], json_encode([
                'choices' => [['finish_reason' => 'stop', 'message' => ['content' => '{"translations":["Hello"]}']]],
            ])),
        ], $history);

        $result = (new OpenAiProvider('key', 'gpt-5-mini', client: $client))->translateBatch([new TranslationItem('Hallo')], 'nl', 'en');

        $this->assertSame(['Hello'], $result);
        $body = json_decode((string)$history[0]['request']->getBody(), true);
        $this->assertSame('json_schema', $body['response_format']['type']);
        $this->assertTrue($body['response_format']['json_schema']['strict']);
    }

    public function testRequestsGoThroughAiGatewayWhenConfigured(): void
    {
        $history = [];
        $client = $this->client([
            new Response(200, [], json_encode(['content' => [['type' => 'tool_use', 'name' => 'submit_translations', 'input' => ['translations' => ['Hi']]]]])),
            new Response(200, [], json_encode(['choices' => [['message' => ['content' => '{"translations":["Hi"]}']]]])),
        ], $history);
        $gateway = 'https://gateway.ai.cloudflare.com/v1/acc/translations';

        (new ClaudeProvider('key', 'm', client: $client, gatewayUrl: $gateway, gatewayToken: 'tok'))->translateBatch([new TranslationItem('Hoi')], 'nl', 'en');
        (new OpenAiProvider('key', 'm', client: $client, gatewayUrl: $gateway))->translateBatch([new TranslationItem('Hoi')], 'nl', 'en');

        $this->assertSame($gateway . '/anthropic/v1/messages', (string)$history[0]['request']->getUri());
        $this->assertSame('Bearer tok', $history[0]['request']->getHeaderLine('cf-aig-authorization'));
        $this->assertSame('key', $history[0]['request']->getHeaderLine('x-api-key'));
        $this->assertSame($gateway . '/openai/chat/completions', (string)$history[1]['request']->getUri());
        $this->assertFalse($history[1]['request']->hasHeader('cf-aig-authorization'));
    }

    public function testDirectRequestsWithoutGateway(): void
    {
        $history = [];
        $client = $this->client([
            new Response(200, [], json_encode(['content' => [['type' => 'tool_use', 'name' => 'submit_translations', 'input' => ['translations' => ['Hi']]]]])),
        ], $history);

        (new ClaudeProvider('key', 'm', client: $client))->translateBatch([new TranslationItem('Hoi')], 'nl', 'en');

        $this->assertSame('https://api.anthropic.com/v1/messages', (string)$history[0]['request']->getUri());
        $this->assertFalse($history[0]['request']->hasHeader('cf-aig-authorization'));
    }

    public function testByokOmitsProviderKeyHeaders(): void
    {
        $history = [];
        $client = $this->client([
            new Response(200, [], json_encode(['content' => [['type' => 'tool_use', 'name' => 'submit_translations', 'input' => ['translations' => ['Hi']]]]])),
            new Response(200, [], json_encode(['choices' => [['message' => ['content' => '{"translations":["Hi"]}']]]])),
        ], $history);
        $gateway = 'https://gateway.ai.cloudflare.com/v1/acc/translations';

        (new ClaudeProvider('', 'm', client: $client, gatewayUrl: $gateway, gatewayToken: 'tok'))->translateBatch([new TranslationItem('Hoi')], 'nl', 'en');
        (new OpenAiProvider('', 'm', client: $client, gatewayUrl: $gateway, gatewayToken: 'tok'))->translateBatch([new TranslationItem('Hoi')], 'nl', 'en');

        $this->assertFalse($history[0]['request']->hasHeader('x-api-key'));
        $this->assertSame('2023-06-01', $history[0]['request']->getHeaderLine('anthropic-version'));
        $this->assertFalse($history[1]['request']->hasHeader('Authorization'));
        $this->assertSame('Bearer tok', $history[1]['request']->getHeaderLine('cf-aig-authorization'));
    }

    public function testMissingKeyWithoutGatewayTokenFails(): void
    {
        $history = [];
        $this->expectException(TranslationException::class);
        (new ClaudeProvider('', 'm', client: $this->client([], $history), gatewayUrl: 'https://gateway.ai.cloudflare.com/v1/a/b'))
            ->translateBatch([new TranslationItem('Hoi')], 'nl', 'en');
    }

    public function testWorkersAiGoesThroughGatewayWithJsonMode(): void
    {
        $history = [];
        $client = $this->client([
            new Response(200, [], json_encode(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => "```json\n{\"translations\":[\"Hallo\"]}\n```"]]]])),
        ], $history);
        $gateway = 'https://gateway.ai.cloudflare.com/v1/acc/craft-translator';

        $result = (new WorkersAiProvider('', '@cf/meta/llama', client: $client, gatewayUrl: $gateway, gatewayToken: 'tok'))
            ->translateBatch([new TranslationItem('Hoi')], 'nl', 'de');

        $this->assertSame(['Hallo'], $result);
        $request = $history[0]['request'];
        $this->assertSame($gateway . '/workers-ai/v1/chat/completions', (string)$request->getUri());
        $this->assertSame('Bearer tok', $request->getHeaderLine('cf-aig-authorization'));
        $this->assertFalse($request->hasHeader('Authorization'));
        $this->assertSame(['type' => 'json_object'], json_decode((string)$request->getBody(), true)['response_format']);
    }

    public function testWorkersAiWithoutGatewayFails(): void
    {
        $history = [];
        $this->expectException(TranslationException::class);
        (new WorkersAiProvider('token', 'm', client: $this->client([], $history)))->translateBatch([new TranslationItem('Hoi')], 'nl', 'de');
    }

    public function testLostTextIsDetected(): void
    {
        $source = '<h2>Genieten aan zee</h2><p>Onze stacaravan ligt op een rustig veld, vlak bij de speeltuin.</p>';

        $this->assertTrue(PromptBuilder::lostText($source, '<h2>Profiter de la mer</h2><p></p>'));
        $this->assertFalse(PromptBuilder::lostText($source, '<h2>Profiter de la mer</h2><p>Notre mobil-home se trouve sur un terrain calme, près de l’aire de jeux.</p>'));
        $this->assertFalse(PromptBuilder::lostText('Boek nu', 'Buchen'));
    }

    private function client(array $responses, array &$history): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        return new Client(['handler' => $stack]);
    }
}
