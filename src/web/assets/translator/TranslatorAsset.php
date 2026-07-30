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
}
