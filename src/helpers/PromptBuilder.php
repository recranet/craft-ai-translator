<?php

namespace recranet\aitranslator\helpers;

use recranet\aitranslator\errors\TranslationException;
use recranet\aitranslator\models\TranslationItem;

/**
 * Builds prompts for LLM providers and parses their JSON responses.
 */
class PromptBuilder
{
    /**
     * @param string[] $glossaryTerms
     */
    public static function buildSystemPrompt(
        string $sourceLanguage,
        string $targetLanguage,
        array $glossaryTerms = [],
        string $toneInstructions = '',
    ): string {
        $lines = [
            "You are a professional translator for website content.",
            "Translate every text from {$sourceLanguage} to {$targetLanguage}.",
            "Rules:",
            "- Texts marked as HTML: preserve all tags, attributes and structure exactly; translate only human-readable text content (including alt/title attribute values).",
            "- Never translate or alter: URLs, email addresses, template placeholders such as {name} or {{ variable }}, and code.",
            "- Translate naturally and idiomatically; do not translate word-for-word.",
            "- Keep the register and formatting (capitalization of headings, trailing punctuation) consistent with the source.",
        ];

        if ($glossaryTerms !== []) {
            $lines[] = "- Never translate these terms; keep them exactly as written: " . implode(', ', $glossaryTerms) . ".";
        }

        if (trim($toneInstructions) !== '') {
            $lines[] = "Additional style instructions: " . trim($toneInstructions);
        }

        $lines[] = 'Respond with only valid JSON in the form {"translations": ["..."]}, containing exactly one translated string per input text, in the same order. No explanations, no markdown fences.';

        return implode("\n", $lines);
    }

    /**
     * @param TranslationItem[] $items
     */
    public static function buildUserPayload(array $items): string
    {
        $texts = [];
        foreach ($items as $i => $item) {
            $texts[] = [
                'index' => $i,
                'format' => $item->format,
                'text' => $item->text,
            ];
        }

        return json_encode(['texts' => $texts], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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

        $decoded = json_decode($response, true);

        if (is_array($decoded) && isset($decoded['translations']) && is_array($decoded['translations'])) {
            $translations = array_values($decoded['translations']);
        } elseif (is_array($decoded) && array_is_list($decoded)) {
            $translations = $decoded;
        } else {
            throw new TranslationException('Could not parse translation response as JSON.');
        }

        if (count($translations) !== $expectedCount) {
            throw new TranslationException(sprintf(
                'Translation response contained %d items, expected %d.',
                count($translations),
                $expectedCount,
            ));
        }

        foreach ($translations as $translation) {
            if (!is_string($translation)) {
                throw new TranslationException('Translation response contained a non-string item.');
            }
        }

        return $translations;
    }
}
