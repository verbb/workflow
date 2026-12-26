<?php
namespace verbb\workflow\migrations;

use craft\db\Migration;
use craft\db\Query;

class m261226_000000_review_element_id extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        // Before 3.0.6, reviews stored the ID of the draft's own element instead of the entry it belongs to.
        $reviews = (new Query())
            ->select(['reviews.id', 'elements.canonicalId'])
            ->from(['reviews' => '{{%workflow_reviews}}'])
            ->innerJoin(['elements' => '{{%elements}}'], '[[elements.id]] = [[reviews.elementId]] AND [[elements.draftId]] = [[reviews.draftId]]')
            ->where(['not', ['elements.canonicalId' => null]])
            ->all($this->db);

        foreach ($reviews as $review) {
            $this->update('{{%workflow_reviews}}', ['elementId' => $review['canonicalId']], ['id' => $review['id']], [], false);
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261226_000000_review_element_id cannot be reverted.\n";

        return false;
    }
}
