<?php
namespace verbb\workflow\migrations;

use craft\db\Migration;
use craft\db\Query;
use craft\db\Table;

class m261201_000000_raw_notes_and_links_in_system_messages extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        // From Twig 3.31.1 (Craft 5.12.4) Craft escapes a message's HTML body. Review notes are stored and returned
        // HTML-encoded, so they print with `raw`, as in the control panel, or they'd be encoded twice. A draft's edit
        // URL prints with `raw` too, as Craft passes its own links, or Markdown would encode its `&` again and break
        // the link. Saved messages don't pick up new defaults, so only these whole tags are rewritten in them.
        $pattern = '/\{\{\s*(review\.notes|submission\.notes|submission\.ownerCpUrl)\s*\}\}/';

        $messages = (new Query())
            ->select(['id', 'body'])
            ->from(Table::SYSTEMMESSAGES)
            ->where(['key' => ['workflow_publisher_notification', 'workflow_editor_review_notification', 'workflow_editor_notification', 'workflow_published_author_notification']])
            ->all($this->db);

        foreach ($messages as $message) {
            $body = preg_replace($pattern, '{{ $1|raw }}', $message['body']);

            if ($body !== $message['body']) {
                $this->update(Table::SYSTEMMESSAGES, ['body' => $body], ['id' => $message['id']]);
            }
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261201_000000_raw_notes_and_links_in_system_messages cannot be reverted.\n";

        return false;
    }
}
