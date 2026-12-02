<?php

namespace recranet\aitranslator\migrations;

use craft\db\Migration;

class Install extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->tableExists('{{%aitranslator_translations}}')) {
            $this->createTable('{{%aitranslator_translations}}', [
                'id' => $this->primaryKey(),
                'elementId' => $this->integer()->notNull(),
                'targetSiteId' => $this->integer()->notNull(),
                'sourceSiteId' => $this->integer()->notNull(),
                'draftId' => $this->integer()->null(),
                'fieldHashes' => $this->mediumText(),
                'draftFieldHashes' => $this->mediumText(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);

            $this->createIndex(null, '{{%aitranslator_translations}}', ['elementId', 'targetSiteId'], true);
            $this->addForeignKey(null, '{{%aitranslator_translations}}', 'elementId', '{{%elements}}', 'id', 'CASCADE');
            $this->addForeignKey(null, '{{%aitranslator_translations}}', 'targetSiteId', '{{%sites}}', 'id', 'CASCADE');
        }

        if (!$this->db->tableExists('{{%aitranslator_vocabulary}}')) {
            $this->createTable('{{%aitranslator_vocabulary}}', [
                'id' => $this->primaryKey(),
                'handle' => $this->string()->notNull(),
                'value' => $this->mediumText(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);

            $this->createIndex(null, '{{%aitranslator_vocabulary}}', ['handle'], true);
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%aitranslator_vocabulary}}');
        $this->dropTableIfExists('{{%aitranslator_translations}}');

        return true;
    }
}
