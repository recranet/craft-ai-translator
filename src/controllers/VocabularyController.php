<?php

namespace recranet\aitranslator\controllers;

use Craft;
use craft\web\Controller;
use recranet\aitranslator\AiTranslator;
use recranet\aitranslator\models\Vocabulary;
use yii\web\Response;

class VocabularyController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requireCpRequest();
        $this->requirePermission('ai-translator:manageVocabulary');
        $this->requirePermission('utility:ai-translator-vocabulary');

        return parent::beforeAction($action);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();

        $vocabulary = new Vocabulary();
        $vocabulary->setAttributes([
            'glossary' => (string)$request->getBodyParam('glossary', ''),
            'toneInstructions' => (string)$request->getBodyParam('toneInstructions', ''),
            'termTranslations' => $request->getBodyParam('termTranslations', []),
            'languageTone' => $request->getBodyParam('languageTone', []),
        ]);

        if (!AiTranslator::getInstance()->vocabulary->save($vocabulary)) {
            return $this->asModelFailure($vocabulary, Craft::t('ai-translator', 'Couldn’t save the glossary.'), 'vocabulary');
        }

        return $this->asSuccess(Craft::t('ai-translator', 'Glossary saved.'));
    }
}
