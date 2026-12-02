<?php

namespace recranet\aitranslator;

use Craft;
use craft\base\Element;
use craft\base\Model;
use craft\base\Plugin;
use craft\elements\Category;
use craft\elements\Entry;
use craft\events\DefineHtmlEvent;
use craft\events\DraftEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterElementActionsEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\services\Drafts;
use craft\services\UserPermissions;
use craft\services\Utilities;
use craft\web\Application;
use craft\web\View;
use recranet\aitranslator\elements\actions\TranslateElementsAction;
use recranet\aitranslator\models\Settings;
use recranet\aitranslator\records\TranslationRecord;
use recranet\aitranslator\services\DraftSyncService;
use recranet\aitranslator\services\ExampleService;
use recranet\aitranslator\services\VocabularyService;
use recranet\aitranslator\services\ElementTranslatorService;
use recranet\aitranslator\services\TranslationsService;
use recranet\aitranslator\utilities\TranslateUtility;
use recranet\aitranslator\utilities\VocabularyUtility;
use recranet\aitranslator\web\assets\translator\TranslatorAsset;
use yii\base\Event;

/**
 * @property TranslationsService $translations
 * @property ElementTranslatorService $elementTranslator
 * @property DraftSyncService $draftSync
 * @property ExampleService $examples
 * @property VocabularyService $vocabulary
 * @method Settings getSettings()
 */
class AiTranslator extends Plugin
{
    /** @var array<int, int> draftId => translation record id, while Craft applies the draft */
    private array $applyingDraftRecords = [];

    public string $schemaVersion = '1.2.0';
    public bool $hasCpSettings = true;

    public static function config(): array
    {
        return [
            'components' => [
                'translations' => TranslationsService::class,
                'elementTranslator' => ElementTranslatorService::class,
                'draftSync' => DraftSyncService::class,
                'examples' => ExampleService::class,
                'vocabulary' => VocabularyService::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        $this->registerPermissions();
        $this->registerElementAction();
        $this->registerSidebarButton();
        $this->registerUtility();
        $this->registerCpAssets();
        $this->registerDraftSync();
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('ai-translator/_settings', [
            'settings' => $this->getSettings(),
        ]);
    }

    private function registerPermissions(): void
    {
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            function (RegisterUserPermissionsEvent $event) {
                $event->permissions[] = [
                    'heading' => Craft::t('ai-translator', 'AI Translator'),
                    'permissions' => [
                        'ai-translator:translate' => [
                            'label' => Craft::t('ai-translator', 'Translate content with AI'),
                        ],
                        'ai-translator:manageVocabulary' => [
                            'label' => Craft::t('ai-translator', 'Manage glossary and tone of voice'),
                        ],
                    ],
                ];
            }
        );
    }

    private function registerElementAction(): void
    {
        foreach ([Entry::class, Category::class] as $elementType) {
            Event::on(
                $elementType,
                Element::EVENT_REGISTER_ACTIONS,
                function (RegisterElementActionsEvent $event) {
                    if (Craft::$app->getUser()->checkPermission('ai-translator:translate')) {
                        $event->actions[] = TranslateElementsAction::class;
                    }
                }
            );
        }
    }

    private function registerSidebarButton(): void
    {
        foreach ([Entry::class, Category::class] as $elementType) {
            Event::on(
                $elementType,
                Element::EVENT_DEFINE_SIDEBAR_HTML,
                function (DefineHtmlEvent $event) {
                    /** @var Element $element */
                    $element = $event->sender;

                    if (
                        !$element->id ||
                        !Craft::$app->getUser()->checkPermission('ai-translator:translate') ||
                        count(Craft::$app->getSites()->getAllSites()) < 2
                    ) {
                        return;
                    }

                    $siteName = Craft::$app->getSites()->getSiteById($element->siteId)?->getName() ?? '';

                    $event->html .= Html::tag('fieldset',
                        Html::tag('legend', Craft::t('ai-translator', 'AI Translator'), ['class' => 'h6']) .
                        Html::button(Craft::t('ai-translator', 'Translate with AI'), [
                            'class' => 'btn ai-translator-sidebar-btn',
                            'data' => [
                                'icon' => 'language',
                                'element-id' => $element->getCanonicalId(),
                                'site-id' => $element->siteId,
                                'element-type' => get_class($element),
                            ],
                        ]) .
                        Html::tag('p', Craft::t('ai-translator', 'Fills {site} with a translation from another site.', ['site' => $siteName]), [
                            'class' => 'ai-translator-sidebar-help',
                        ]),
                        ['class' => 'ai-translator-sidebar']
                    );
                }
            );
        }
    }

    /**
     * Before Craft applies one of our translation drafts, make its copies for
     * the non-target sites equal to the live element again. See DraftSyncService.
     */
    private function registerDraftSync(): void
    {
        Event::on(
            Drafts::class,
            Drafts::EVENT_BEFORE_APPLY_DRAFT,
            function (DraftEvent $event) {
                $draft = $event->draft;

                if (!$draft?->draftId) {
                    return;
                }

                $record = TranslationRecord::findOne(['draftId' => $draft->draftId]);

                if ($record) {
                    $this->draftSync->syncOtherSitesFromLive($draft, (int)$record->targetSiteId);
                    $this->applyingDraftRecords[$draft->draftId] = (int)$record->id;
                }
            }
        );

        // Once applied, the draft's AI translation is live: move its tracking
        // to the live hashes, so the utility counts it as translated and the
        // example finder never mistakes it for a human translation
        Event::on(
            Drafts::class,
            Drafts::EVENT_AFTER_APPLY_DRAFT,
            function (DraftEvent $event) {
                $draftId = $event->draft?->draftId;
                $recordId = $draftId ? ($this->applyingDraftRecords[$draftId] ?? null) : null;

                if (!$recordId) {
                    return;
                }

                unset($this->applyingDraftRecords[$draftId]);
                $record = TranslationRecord::findOne($recordId);

                if ($record && $record->draftFieldHashes !== null) {
                    $record->fieldHashes = $record->draftFieldHashes;
                    $record->draftFieldHashes = null;
                    $record->draftId = null;
                    $record->save(false);
                }
            }
        );
    }

    private function registerUtility(): void
    {
        Event::on(
            Utilities::class,
            Utilities::EVENT_REGISTER_UTILITIES,
            function (RegisterComponentTypesEvent $event) {
                if (Craft::$app->getUser()->checkPermission('ai-translator:translate')) {
                    $event->types[] = TranslateUtility::class;
                }

                if (Craft::$app->getUser()->checkPermission('ai-translator:manageVocabulary')) {
                    $event->types[] = VocabularyUtility::class;
                }
            }
        );
    }

    /**
     * Loads the CP JS/CSS (modal, sidebar button, per-field buttons) and a
     * config object with the site list and defaults.
     */
    private function registerCpAssets(): void
    {
        $request = Craft::$app->getRequest();

        if ($request->getIsConsoleRequest() || !$request->getIsCpRequest()) {
            return;
        }

        Event::on(
            Application::class,
            Application::EVENT_INIT,
            function () {
                if (!Craft::$app->getUser()->checkPermission('ai-translator:translate')) {
                    return;
                }

                $settings = $this->getSettings();
                $sites = array_map(static fn($site) => [
                    'id' => (int)$site->id,
                    'name' => (string)$site->name,
                    'language' => $site->language,
                ], Craft::$app->getSites()->getEditableSites());

                $config = Json::encode([
                    'sites' => $sites,
                    'primarySiteId' => (int)Craft::$app->getSites()->getPrimarySite()->id,
                    'defaultMode' => $settings->defaultMode,
                    'defaultOverwrite' => $settings->defaultOverwrite,
                ]);

                $view = Craft::$app->getView();
                $view->registerAssetBundle(TranslatorAsset::class);
                $view->registerJs("window.AiTranslatorConfig = {$config};", View::POS_HEAD);
            }
        );
    }
}
