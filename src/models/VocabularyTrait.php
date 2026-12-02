<?php

namespace recranet\aitranslator\models;

use recranet\aitranslator\helpers\LocaleHelper;

/**
 * Lookups on the editorial vocabulary: do-not-translate terms, fixed term
 * translations and tone of voice. Shared by Settings (project-config
 * fallback) and Vocabulary (database, editable on production).
 *
 * Expects: string $glossary, string $toneInstructions,
 * array $termTranslations, array $languageTone.
 */
trait VocabularyTrait
{
    /**
     * Glossary as a clean array of terms.
     *
     * @return string[]
     */
    public function getGlossaryTerms(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', $this->glossary))));
    }

    /**
     * Fixed term translations that apply to a target language.
     *
     * @return array<array{source: string, target: string}>
     */
    public function getTermTranslationsFor(string $language): array
    {
        $pairs = [];

        foreach ($this->termTranslations as $row) {
            $source = trim((string)($row['source'] ?? ''));
            $target = trim((string)($row['target'] ?? ''));

            if ($source !== '' && $target !== '' && LocaleHelper::matchesRule((string)($row['language'] ?? ''), $language)) {
                $pairs[] = ['source' => $source, 'target' => $target];
            }
        }

        return $pairs;
    }

    /**
     * Tone-of-voice instructions for a target language.
     */
    public function getToneFor(string $language): string
    {
        $lines = [];

        foreach ($this->languageTone as $row) {
            $instructions = trim((string)($row['instructions'] ?? ''));

            if ($instructions !== '' && LocaleHelper::matchesRule((string)($row['language'] ?? ''), $language)) {
                $lines[] = $instructions;
            }
        }

        return implode("\n", $lines);
    }
}
