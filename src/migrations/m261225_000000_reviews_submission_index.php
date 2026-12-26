<?php
namespace verbb\workflow\migrations;

use craft\db\Migration;

class m261225_000000_reviews_submission_index extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        // MySQL already has one for the foreign key, but PostgreSQL doesn't add those.
        $this->createIndexIfMissing('{{%workflow_reviews}}', 'submissionId');

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261225_000000_reviews_submission_index cannot be reverted.\n";

        return false;
    }
}
