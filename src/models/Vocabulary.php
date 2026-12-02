<?php

namespace recranet\aitranslator\models;

use craft\base\Model;

/**
 * The editorial part of the configuration — what editors tune per site —
 * stored in the database instead of project config, so it can be changed
 * on production where allowAdminChanges is off.
 */
class Vocabulary extends Model
{
    use VocabularyTrait;

    /** Terms that must never be translated, one per line. */
    public string $glossary = '';

    /** Tone of voice for every language. */
    public string $toneInstructions = '';

    /** @var array<array{language: string, source: string, target: string}> */
    public array $termTranslations = [];

    /** @var array<array{language: string, instructions: string}> */
    public array $languageTone = [];

    protected function defineRules(): array
    {
        return [
            [['glossary', 'toneInstructions'], 'string'],
            [['termTranslations', 'languageTone'], 'safe'],
        ];
    }

    public function setAttributes($values, $safeOnly = true): void
    {
        // Editable tables post '' when empty, and rows keyed 'new1', 'new2', …
        foreach (['termTranslations', 'languageTone'] as $attribute) {
            if (array_key_exists($attribute, (array)$values)) {
                $rows = is_array($values[$attribute]) ? $values[$attribute] : [];
                $values[$attribute] = array_values(array_filter($rows, static fn($row) => is_array($row)
                    && implode('', array_map('trim', array_map('strval', array_diff_key($row, ['language' => 1])))) !== ''));
            }
        }

        parent::setAttributes($values, $safeOnly);
    }

    /**
     * @return array{glossary: string, toneInstructions: string, termTranslations: array, languageTone: array}
     */
    public function toStorage(): array
    {
        return [
            'glossary' => $this->glossary,
            'toneInstructions' => $this->toneInstructions,
            'termTranslations' => $this->termTranslations,
            'languageTone' => $this->languageTone,
        ];
    }
}
