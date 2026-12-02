<?php

namespace recranet\aitranslator\tests;

use PHPUnit\Framework\TestCase;
use recranet\aitranslator\models\Vocabulary;

class VocabularyTest extends TestCase
{
    public function testEditableTableRowsAreNormalised(): void
    {
        $vocabulary = new Vocabulary();
        $vocabulary->setAttributes([
            'glossary' => "Recranet\n\n  Roompot \n",
            'termTranslations' => [
                'new1' => ['language' => 'de', 'source' => 'stacaravan', 'target' => 'Mobilheim'],
                'new2' => ['language' => 'de', 'source' => ' ', 'target' => ''],
            ],
            'languageTone' => '',
        ], false);

        $this->assertSame(['Recranet', 'Roompot'], $vocabulary->getGlossaryTerms());
        $this->assertSame([['language' => 'de', 'source' => 'stacaravan', 'target' => 'Mobilheim']], $vocabulary->termTranslations);
        $this->assertSame([], $vocabulary->languageTone);
        $this->assertSame([['source' => 'stacaravan', 'target' => 'Mobilheim']], $vocabulary->getTermTranslationsFor('de-DE'));
    }
}
