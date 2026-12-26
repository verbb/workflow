<?php

use craft\db\Query;
use craft\db\Table;
use craft\helpers\Markdown;
use verbb\workflow\migrations\m261201_000000_raw_notes_and_links_in_system_messages;
use verbb\workflow\models\Review;

it('prints review notes encoded once in each default email', function(string $key) {
    // The notes part of the default body, rendered as Craft's mailer renders a system message: plain text first, then
    // the HTML body with escaping, then Markdown. Before Twig 3.31.1 (Craft 5.12.4) the HTML render reused the
    // plain-text compile, and from 3.31.1 it escapes, so the already-encoded notes must not be escaped again.
    $body = Craft::$app->getSystemMessages()->getMessage($key)->body;
    expect(preg_match('/\{% if review\.notes %\}.*?\{% endif %\}/s', $body, $match))->toBe(1);

    $review = new Review(['role' => Review::ROLE_PUBLISHER]);
    $review->setNotes('Don\'t <b>bold</b> & co');
    $view = Craft::$app->getView();
    $text = $view->renderSandboxedString($match[0], ['review' => $review]);
    $html = Markdown::process($view->renderSandboxedString($match[0], ['review' => $review], escapeHtml: true), 'gfm-comment');

    expect($html)->toContain('Don\'t &lt;b&gt;bold&lt;/b&gt; &amp; co')
        ->not->toContain('<b>bold')
        ->not->toContain('&amp;lt;')
        ->not->toContain('&amp;amp;')
        ->and($text)->toContain('Don\'t &lt;b&gt;bold&lt;/b&gt; &amp; co');
})->with(['workflow_publisher_notification', 'workflow_editor_review_notification', 'workflow_editor_notification']);

it('renders every translated default email with its notes', function(string $language, string $key) {
    $fixture = workflowSubmission('draft');
    $submission = verbb\workflow\Workflow::$plugin->getSubmissions()->getSubmissionById($fixture['submission']['id'], $fixture['target']['siteId']);
    $review = $submission->getLastReview();
    $review->setNotes('Translated notes');
    $variables = ['submission' => $submission, 'review' => $review, 'user' => $submission->getEditor()];

    foreach (['subject', 'body'] as $part) {
        $text = Craft::$app->getView()->renderSandboxedString(Craft::t('workflow', "{$key}_{$part}", language: $language), $variables);
        expect($text)->toContain($submission->getOwnerTitle());
    }

    expect($text)->toContain('Translated notes')->toContain($submission->getOwnerCpUrl());
})->with(['en', 'nb'])->with(['workflow_publisher_notification', 'workflow_editor_review_notification', 'workflow_editor_notification']);

it('translates each default email that has Norwegian text', function() {
    foreach (['workflow_publisher_notification', 'workflow_editor_review_notification', 'workflow_editor_notification'] as $key) {
        expect(Craft::t('workflow', "{$key}_body", language: 'nb'))->toStartWith('Hei ');
    }
});

it('prints notes and the draft link raw in saved system messages, leaving other tags alone', function() {
    $db = Craft::$app->getDb();
    $rows = [
        'workflow_editor_notification' => "Notes: \"{{ review.notes }}\" and {{submission.notes}}.\n{{ review.notes|e }}\n{{ submission.ownerCpUrl }}",
        'workflow_publisher_notification' => 'No notes here.',
        'unrelated_message' => '{{ review.notes }}',
    ];

    foreach ($rows as $key => $body) {
        $db->createCommand()->insert(Table::SYSTEMMESSAGES, ['language' => 'en-test', 'key' => $key, 'subject' => 'Subject', 'body' => $body])->execute();
    }

    $read = fn(string $key) => (new Query())->select(['body'])->from(Table::SYSTEMMESSAGES)->where(['key' => $key, 'language' => 'en-test'])->scalar();

    try {
        $migration = new m261201_000000_raw_notes_and_links_in_system_messages(['compact' => true]);
        expect($migration->safeUp())->toBeTrue();

        $expected = "Notes: \"{{ review.notes|raw }}\" and {{ submission.notes|raw }}.\n{{ review.notes|e }}\n{{ submission.ownerCpUrl|raw }}";
        expect($read('workflow_editor_notification'))->toBe($expected)
            ->and($read('workflow_publisher_notification'))->toBe('No notes here.')
            ->and($read('unrelated_message'))->toBe('{{ review.notes }}');

        // A repeat run must leave rewritten messages alone.
        $migration->safeUp();
        expect($read('workflow_editor_notification'))->toBe($expected);
    } finally {
        $db->createCommand()->delete(Table::SYSTEMMESSAGES, ['language' => 'en-test'])->execute();
    }
});
