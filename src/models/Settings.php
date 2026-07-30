<?php

namespace recranet\aitranslator\models;

use craft\base\Model;

class Settings extends Model
{
    public const PROVIDER_ANTHROPIC = 'anthropic';
    public const PROVIDER_OPENAI = 'openai';
    public const PROVIDER_DEEPL = 'deepl';

    public const MODE_DRAFT = 'draft';
    public const MODE_SAVE = 'save';

    /**
     * Active translation provider.
     */
    public string $provider = self::PROVIDER_ANTHROPIC;

    /**
     * API keys (support env var syntax, e.g. $ANTHROPIC_API_KEY).
     */
    public string $anthropicApiKey = '';
    public string $openaiApiKey = '';
    public string $deeplApiKey = '';

    /**
     * Model identifiers for the LLM providers.
     */
    public string $anthropicModel = 'claude-sonnet-5';
    public string $openaiModel = 'gpt-4o-mini';

    /**
     * Whether the DeepL key belongs to the free API plan.
     */
    public bool $deeplUseFreeApi = false;

    /**
     * Terms that must never be translated, one per line.
     * Applies to LLM providers (Claude/OpenAI) only.
     */
    public string $glossary = '';

    /**
     * Free-form tone-of-voice instructions appended to the AI prompt,
     * e.g. "Gebruik informele aanspreekvorm (je/jij)".
     * Applies to LLM providers (Claude/OpenAI) only.
     */
    public string $toneInstructions = '';

    /**
     * Default behavior for translate actions (editors can override per action).
     */
    public string $defaultMode = self::MODE_DRAFT;
    public bool $defaultOverwrite = false;

    /**
     * Regenerate the slug from the translated title (when the target slug
     * is still the untranslated copy of the source slug).
     */
    public bool $updateSlugs = true;

    /**
     * Max number of texts per API request.
     */
    public int $batchSize = 20;

    protected function defineRules(): array
    {
        return [
            ['provider', 'in', 'range' => [self::PROVIDER_ANTHROPIC, self::PROVIDER_OPENAI, self::PROVIDER_DEEPL]],
            ['defaultMode', 'in', 'range' => [self::MODE_DRAFT, self::MODE_SAVE]],
            [['anthropicApiKey', 'openaiApiKey', 'deeplApiKey', 'anthropicModel', 'openaiModel', 'glossary', 'toneInstructions'], 'string'],
            [['deeplUseFreeApi', 'defaultOverwrite', 'updateSlugs'], 'boolean'],
            ['batchSize', 'integer', 'min' => 1, 'max' => 100],
        ];
    }

    /**
     * Glossary as a clean array of terms.
     *
     * @return string[]
     */
    public function getGlossaryTerms(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', $this->glossary))));
    }
}
