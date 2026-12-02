<?php

namespace recranet\aitranslator\web\assets\translator;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;

class TranslatorAsset extends AssetBundle
{
    public $sourcePath = __DIR__ . '/dist';

    public $depends = [
        CpAsset::class,
    ];

    public $js = [
        'translator.js',
    ];

    public $css = [
        'translator.css',
    ];

    public function registerAssetFiles($view): void
    {
        parent::registerAssetFiles($view);

        if ($view instanceof \craft\web\View) {
            $view->registerTranslations('ai-translator', [
                'Cancel',
                'Notice',
                'You have unsaved changes. The translation is added to them; review it and save as usual.',
                'Draft (review before publishing)',
                'Nothing to translate.',
                'Overwrite existing translations',
                'Save as',
                'Save directly',
                'Select at least one target site.',
                'There are no other sites to translate from.',
                'There are no other sites to translate to.',
                'Translate',
                'Translate from',
                'Translate this entry from another site.',
                'Translate to',
                'Translate with AI',
                'Translate with AI from {site}',
                'Translation failed.',
                '{count} elements selected.',
            ]);
        }
    }
}
