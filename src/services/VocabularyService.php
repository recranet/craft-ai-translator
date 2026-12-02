<?php

namespace recranet\aitranslator\services;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use recranet\aitranslator\AiTranslator;
use recranet\aitranslator\models\Vocabulary;
use yii\base\Component;

/**
 * Loads and saves the editorial vocabulary (glossary, term translations,
 * tone of voice) from the database.
 *
 * Until it is saved for the first time, the values from the plugin settings
 * (project config) are used, so existing installs keep working and the
 * boilerplate can ship defaults.
 */
class VocabularyService extends Component
{
    public const TABLE = '{{%aitranslator_vocabulary}}';
    private const HANDLE = 'default';

    private ?Vocabulary $vocabulary = null;

    public function get(): Vocabulary
    {
        if ($this->vocabulary !== null) {
            return $this->vocabulary;
        }

        $vocabulary = new Vocabulary();
        $stored = null;

        try {
            $stored = (new Query())
                ->select('value')
                ->from(self::TABLE)
                ->where(['handle' => self::HANDLE])
                ->scalar();
        } catch (\Throwable $e) {
            // Table missing until the migration has run
            Craft::warning("Could not load the AI Translator vocabulary: {$e->getMessage()}", __METHOD__);
        }

        if (is_string($stored) && is_array($data = Json::decodeIfJson($stored))) {
            $vocabulary->setAttributes($data, false);
        } else {
            $settings = AiTranslator::getInstance()->getSettings();
            $vocabulary->setAttributes([
                'glossary' => $settings->glossary,
                'toneInstructions' => $settings->toneInstructions,
                'termTranslations' => $settings->termTranslations,
                'languageTone' => $settings->languageTone,
            ], false);
        }

        return $this->vocabulary = $vocabulary;
    }

    public function save(Vocabulary $vocabulary): bool
    {
        if (!$vocabulary->validate()) {
            return false;
        }

        $db = Craft::$app->getDb();
        $now = Db::prepareDateForDb(new \DateTime());
        $value = Json::encode($vocabulary->toStorage());

        $exists = (new Query())->from(self::TABLE)->where(['handle' => self::HANDLE])->exists();

        if ($exists) {
            $db->createCommand()->update(self::TABLE, ['value' => $value, 'dateUpdated' => $now], ['handle' => self::HANDLE])->execute();
        } else {
            $db->createCommand()->insert(self::TABLE, [
                'handle' => self::HANDLE,
                'value' => $value,
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ])->execute();
        }

        $this->vocabulary = $vocabulary;

        return true;
    }
}
