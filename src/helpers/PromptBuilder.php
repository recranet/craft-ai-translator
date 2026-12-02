<?php

namespace recranet\aitranslator\helpers;

use recranet\aitranslator\errors\TranslationException;
use recranet\aitranslator\models\TranslationContext;
use recranet\aitranslator\models\TranslationItem;

/**
 * Builds prompts for LLM providers and parses their JSON responses.
 */
class PromptBuilder
{
    /**
     * Max characters of one example text; longer ones are cut so the
     * examples stay a style reference and don't crowd out the real work.
     */
    private const EXAMPLE_MAX_CHARS = 600;

    /**
     * @param string[] $doNotTranslate
     */
    public static function buildSystemPrompt(
        string $sourceLanguage,
        string $targetLanguage,
        array $doNotTranslate = [],
        string $toneInstructions = '',
        ?TranslationContext $context = null,
    ): string {
        $lines = [
            "You are a professional native-speaker translator and copywriter for website content.",
            "Translate every text from {$sourceLanguage} to {$targetLanguage}, written the way a native {$targetLanguage} copywriter would write it for this website.",
            "",
            "Rules:",
            "- Texts marked as HTML: preserve all tags, attributes and structure exactly; translate only human-readable text content (including alt/title attribute values).",
            "- Never translate or alter: URLs, email addresses, phone numbers, template placeholders such as {name} or {{ variable }}, and code.",
            "- Translate naturally and idiomatically; do not translate word-for-word. Use the conventions of the target locale (spelling variant, date and number formats, quotation marks).",
            "- Keep the register and formatting (capitalization of headings, trailing punctuation) consistent with the source and the target language's conventions.",
            "- Each text has a field label: use it to judge what the text is (a heading, a button, a meta description, body copy) and translate accordingly.",
            "- When a text has a maxLength, the translation must not exceed that many characters; shorten the wording rather than cut it off.",
            "- Translate every text completely; never leave sentences out or add content that is not in the source.",
        ];

        if ($doNotTranslate !== []) {
            $lines[] = "- Never translate these terms; keep them exactly as written: " . implode(', ', $doNotTranslate) . ".";
        }

        $glossary = $context?->glossary ?? [];
        if ($glossary !== []) {
            $lines[] = "- Always use these fixed translations for the following terms (adapt only inflection where grammar requires it):";
            foreach ($glossary as $pair) {
                $lines[] = "  - \"{$pair['source']}\" → \"{$pair['target']}\"";
            }
        }

        $tone = trim(implode("\n", array_filter([trim($toneInstructions), trim($context?->tone ?? '')])));
        if ($tone !== '') {
            $lines[] = "";
            $lines[] = "Style instructions:";
            $lines[] = $tone;
        }

        if ($context && ($context->siteName !== '' || $context->pageTitle !== '' || $context->pageType !== '')) {
            $lines[] = "";
            $lines[] = "Context — all texts come from one page:";
            if ($context->siteName !== '') {
                $lines[] = "- Website: {$context->siteName}";
            }
            if ($context->pageType !== '') {
                $lines[] = "- Page type: {$context->pageType}";
            }
            if ($context->pageTitle !== '') {
                $lines[] = "- Page title (source language): {$context->pageTitle}";
            }
        }

        $examples = $context?->examples ?? [];
        if ($examples !== []) {
            $lines[] = "";
            $lines[] = "Existing translations on this website, reviewed by native speakers. Follow their terminology, tone, form of address and style closely:";
            foreach ($examples as $example) {
                $lines[] = json_encode([
                    'source' => self::truncate($example['source']),
                    'translation' => self::truncate($example['target']),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        $lines[] = "";
        $lines[] = 'Respond with only valid JSON in the form {"translations": ["..."]}, containing exactly one translated string per input text, in the same order. No explanations, no markdown fences.';

        return implode("\n", $lines);
    }

    /**
     * @param TranslationItem[] $items
     */
    public static function buildUserPayload(array $items): string
    {
        $texts = [];
        foreach (array_values($items) as $i => $item) {
            $text = [
                'index' => $i,
                'format' => $item->format,
            ];

            if ($item->label !== '') {
                $text['field'] = $item->label;
            }

            if ($item->maxLength !== null) {
                $text['maxLength'] = $item->maxLength;
            }

            $text['text'] = $item->text;
            $texts[] = $text;
        }

        return json_encode(['texts' => $texts], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * JSON schema for the structured response (tool input / response_format).
     */
    public static function responseSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'translations' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'One translated string per input text, in input order.',
                ],
            ],
            'required' => ['translations'],
            'additionalProperties' => false,
        ];
    }

    /**
     * Validates an already-decoded {"translations": [...]} structure.
     *
     * @return string[]
     * @throws TranslationException
     */
    public static function validateTranslations(mixed $decoded, int $expectedCount): array
    {
        if (is_array($decoded) && isset($decoded['translations']) && is_array($decoded['translations'])) {
            $translations = array_values($decoded['translations']);
        } elseif (is_array($decoded) && array_is_list($decoded)) {
            $translations = $decoded;
        } else {
            throw new TranslationException('Could not parse translation response as JSON.', malformedResponse: true);
        }

        if (count($translations) !== $expectedCount) {
            throw new TranslationException(sprintf(
                'Translation response contained %d items, expected %d.',
                count($translations),
                $expectedCount,
            ), malformedResponse: true);
        }

        foreach ($translations as $translation) {
            if (!is_string($translation)) {
                throw new TranslationException('Translation response contained a non-string item.', malformedResponse: true);
            }
        }

        return $translations;
    }

    /**
     * Parses a {"translations": [...]} response (tolerating markdown fences and bare arrays).
     *
     * @return string[]
     * @throws TranslationException
     */
    public static function parseResponse(string $response, int $expectedCount): array
    {
        $response = trim($response);

        // Strip markdown code fences if the model added them anyway
        if (str_starts_with($response, '```')) {
            $response = preg_replace('/^```[a-z]*\s*/i', '', $response);
            $response = preg_replace('/\s*```$/', '', $response);
        }

        return self::validateTranslations(json_decode($response, true), $expectedCount);
    }

    /**
     * Whether a translation dropped most of the source's text, e.g. an empty
     * paragraph or a missing sentence. Languages differ in length, so only a
     * translation shorter than a third of the source counts.
     */
    public static function lostText(string $source, string $translation): bool
    {
        $plain = static fn(string $html) => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)));
        $sourceLength = mb_strlen($plain($source));

        return $sourceLength >= 20 && mb_strlen($plain($translation)) < $sourceLength / 3;
    }

    private static function truncate(string $text): string
    {
        $text = trim($text);

        return mb_strlen($text) > self::EXAMPLE_MAX_CHARS
            ? mb_substr($text, 0, self::EXAMPLE_MAX_CHARS) . '…'
            : $text;
    }
}
