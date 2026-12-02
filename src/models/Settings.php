<?php

namespace recranet\aitranslator\models;

use craft\base\Model;
use recranet\aitranslator\helpers\LocaleHelper;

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
    public string $anthropicModel = 'claude-sonnet-5-5';
    public string $openaiModel = 'gpt-5-mini';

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
     * Fixed term translations: rows of ['language' => 'de', 'source' => 'stacaravan', 'target' => 'Mobilheim'].
     * Language "de" covers all German variants, "*" or empty covers every language.
     * Applies to LLM providers (Claude/OpenAI) only.
     *
     * @var array<array{language: string, source: string, target: string}>
     */
    public array $termTranslations = [];

    /**
     * Tone of voice per target language: rows of ['language' => 'de', 'instructions' => 'Siezen (Sie).'].
     * Added on top of the general tone of voice. Applies to LLM providers only.
     *
     * @var array<array{language: string, instructions: string}>
     */
    public array $languageTone = [];

    /**
     * Send existing (non-AI) translations from the same site along as style
     * and terminology examples. Applies to LLM providers only.
     */
    public bool $useExamples = true;

    /**
     * Max number of example translations per element.
     */
    public int $exampleCount = 8;

    /**
     * Route Claude/OpenAI requests through Cloudflare AI Gateway
     * (logging, analytics, caching, rate limits, spend limits).
     * Account id, gateway id and token support env vars.
     */
    public bool $useAiGateway = false;
    public string $aiGatewayAccountId = '';
    public string $aiGatewayId = '';

    /**
     * Only needed when the gateway is authenticated (cf-aig-authorization).
     */
    public string $aiGatewayToken = '';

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
            [['deeplUseFreeApi', 'defaultOverwrite', 'updateSlugs', 'useExamples', 'useAiGateway'], 'boolean'],
            [['aiGatewayAccountId', 'aiGatewayId', 'aiGatewayToken'], 'string'],
            [['aiGatewayAccountId', 'aiGatewayId'], 'required', 'when' => fn(self $model) => $model->useAiGateway],
            ['exampleCount', 'integer', 'min' => 0, 'max' => 30],
            [['termTranslations', 'languageTone'], 'safe'],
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

    /**
     * Base URL of the configured AI Gateway, or null when not in use.
     */
    public function getAiGatewayUrl(): ?string
    {
        if (!$this->useAiGateway) {
            return null;
        }

        $account = trim((string)\craft\helpers\App::parseEnv($this->aiGatewayAccountId));
        $gateway = trim((string)\craft\helpers\App::parseEnv($this->aiGatewayId));

        if ($account === '' || $gateway === '') {
            return null;
        }

        return 'https://gateway.ai.cloudflare.com/v1/' . rawurlencode($account) . '/' . rawurlencode($gateway);
    }

    public function setAttributes($values, $safeOnly = true): void
    {
        // Editable tables post '' when empty
        foreach (['termTranslations', 'languageTone'] as $attribute) {
            if (array_key_exists($attribute, (array)$values) && !is_array($values[$attribute])) {
                $values[$attribute] = [];
            }
            if (isset($values[$attribute]) && is_array($values[$attribute])) {
                $values[$attribute] = array_values($values[$attribute]);
            }
        }

        parent::setAttributes($values, $safeOnly);
    }
}
