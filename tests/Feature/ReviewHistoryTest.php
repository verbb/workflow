<?php

it('preserves review note line breaks while keeping HTML escaped', function(string $newline, bool $encoded) {
    $fixture = workflowSubmission('draft');
    $notes = 'First & feedback' . $newline . $newline . '<strong>Second</strong><br>';
    $review = verbb\workflow\Workflow::$plugin->getReviews()->getReviewById($fixture['submission']['reviewId']);
    $review->setNotes($notes);
    expect(verbb\workflow\Workflow::$plugin->getReviews()->saveReview($review))->toBeTrue();

    // Cover both current encoded storage and legacy records containing plain text.
    if (!$encoded) {
        Craft::$app->getDb()->createCommand()->update('{{%workflow_reviews}}', ['notes' => $notes], ['id' => $review->id])->execute();
    }

    $result = workflowRequest([
        'route' => 'workflow/submissions/edit',
        'params' => ['submissionId' => $fixture['submission']['id']],
        'json' => false,
        'renderResponse' => true,
    ]);
    workflowAssertSuccess($result);
    preg_match('/<p>[^<]*Notes: .*?<\/p>/s', $result['html'], $matches);
    expect($matches)->not->toBeEmpty();
    expect($matches[0])->toContain('First &amp; feedback<br />' . $newline . '<br />' . $newline . '&lt;strong&gt;Second&lt;/strong&gt;&lt;br&gt;');
    expect($matches[0])->not->toContain('<strong>Second</strong>');
})->with(["\n", "\r\n", "\r"])->with([true, false]);

it('renders the review comparison through its controller', function() {
    $fixture = workflowSubmission('draft');
    $approved = workflowApprove($fixture);
    workflowAssertSuccess($approved);
    $result = workflowRequest(['route' => 'workflow/reviews/get-compare-modal-body', 'body' => ['reviewId' => $approved['submission']['reviewId']]]);
    workflowAssertSuccess($result);
    expect($result['html'])->toContain('workflow-compare-review-content');
});

it('renders compared fields under the namespace the change markers look for', function() {
    $rejected = workflowAction(workflowSubmission('draft'), 'reject-submission');
    $resubmitted = workflowResubmit($rejected, overrides: ['body' => ['fields' => ['summary' => 'Corrected submission']]]);
    workflowAssertSuccess($resubmitted);
    $result = workflowRequest(['route' => 'workflow/reviews/get-compare-modal-body', 'body' => ['reviewId' => $resubmitted['submission']['reviewId']]]);
    workflowAssertSuccess($result);
    expect($result['html'])->toContain('id="worklow-compare-2-fields-summary-field"');
});

it('keeps the approved Content Block content in the approval review', function() {
    $rejected = workflowAction(workflowSubmission('draft', context: ['propagation' => 'all', 'enabledSections' => '*', 'nestedContent' => true]), 'reject-submission');
    $resubmitted = workflowResubmit($rejected, overrides: ['body' => ['fields' => ['callout' => ['fields' => ['summary' => 'New callout content']]]]]);
    workflowAssertSuccess($resubmitted);
    $approved = workflowApprove($resubmitted);
    workflowAssertSuccess($approved);

    foreach ([$resubmitted, $approved] as $result) {
        $data = verbb\workflow\Workflow::$plugin->getReviews()->getReviewById($result['submission']['reviewId'])->data;
        $callout = array_values(array_filter($data['fields'], fn($key) => str_starts_with($key, 'callout:'), ARRAY_FILTER_USE_KEY))[0] ?? null;
        expect($callout['fields']['summary'] ?? null)->toBe('New callout content');
    }
});

it('only offers Compare while the entry exists', function() {
    $rejected = workflowAction(workflowSubmission('draft'), 'reject-submission');
    workflowAssertSuccess($rejected);
    $page = fn() => workflowRequest(['route' => 'workflow/submissions/edit', 'params' => ['submissionId' => $rejected['submission']['id']], 'json' => false, 'renderResponse' => true]);
    expect($page()['html'])->toContain('workflow/reviews/compare/');

    $entry = craft\elements\Entry::find()->id($rejected['target']['canonicalId'])->siteId($rejected['target']['siteId'])->status(null)->one();
    expect(Craft::$app->getElements()->deleteElement($entry))->toBeTrue();
    $result = $page();
    workflowAssertSuccess($result);
    expect($result['html'])->toContain('[Deleted element]')->not->toContain('workflow/reviews/compare/');
});

it('shows entries nested inside a stored block after its draft is applied', function() {
    $rejected = workflowAction(workflowSubmission('draft', context: ['propagation' => 'all', 'enabledSections' => '*', 'nestedContent' => true]), 'reject-submission');
    $inner = ['sortOrder' => ['new1'], 'entries' => ['new1' => ['type' => 'textBlock', 'title' => 'Inner block title', 'enabled' => '1', 'fields' => ['summary' => 'Inner block content']]]];
    $sections = ['sortOrder' => ['new1'], 'entries' => ['new1' => ['type' => 'sectionBlock', 'title' => 'Section title', 'enabled' => '1', 'fields' => ['body' => $inner]]]];
    $resubmitted = workflowResubmit($rejected, overrides: ['body' => ['fields' => ['sections' => $sections]]]);
    workflowAssertSuccess($resubmitted);
    $approved = workflowApprove($resubmitted);
    workflowAssertSuccess($approved);

    foreach ([$resubmitted, $approved] as $result) {
        $compare = workflowRequest(['route' => 'workflow/reviews/get-compare-modal-body', 'body' => ['reviewId' => $result['submission']['reviewId']]]);
        workflowAssertSuccess($compare);
        expect($compare['html'])->toContain('Inner block title')->not->toContain('can only be created after');
    }
});

it('shows a review whose section or entry type has since been deleted', function(string $attribute) {
    $rejected = workflowAction(workflowSubmission('draft'), 'reject-submission');
    $review = verbb\workflow\Workflow::$plugin->getReviews()->getReviewById($rejected['submission']['reviewId']);
    $review->data[$attribute] = 999999;
    $element = $review->getElementRevision();
    expect($element->getFieldLayout())->not->toBeNull();
    expect($element->getFieldValue('summary'))->toBe('Revised summary');
})->with(['section' => 'sectionId', 'entry type' => 'typeId']);

it('does not compare reviews belonging to unrelated submissions', function() {
    $first = workflowSubmission('draft');
    $second = workflowSubmission('draft');
    $result = workflowRequest(['route' => 'workflow/reviews/compare', 'params' => ['newReviewId' => $first['submission']['reviewId'], 'oldReviewId' => $second['submission']['reviewId']]]);
    expect($result['exception']['class'])->toBe(yii\web\NotFoundHttpException::class);
});

it('does not copy nested entries when viewing changes', function() {
    $fixture = workflowSubmission('draft', context: ['complexContent' => true]);
    $owned = fn() => (int)(new craft\db\Query())->from(craft\db\Table::ENTRIES)->where(['primaryOwnerId' => $fixture['target']['elementId']])->count();
    $before = $owned();
    workflowAssertSuccess(workflowRequest(['route' => 'workflow/reviews/get-compare-modal-body', 'body' => ['reviewId' => $fixture['submission']['reviewId']]]));
    expect($owned())->toBe($before);
});

it('does not copy entries nested inside a changed block when viewing changes', function() {
    $rejected = workflowAction(workflowSubmission('draft', context: ['propagation' => 'all', 'enabledSections' => '*', 'nestedContent' => true]), 'reject-submission');
    $inner = ['sortOrder' => ['new1'], 'entries' => ['new1' => ['type' => 'textBlock', 'title' => 'Inner block title', 'enabled' => '1', 'fields' => ['summary' => 'Inner block content']]]];
    $sections = ['sortOrder' => ['new1'], 'entries' => ['new1' => ['type' => 'sectionBlock', 'title' => 'Section title', 'enabled' => '1', 'fields' => ['body' => $inner]]]];
    $approved = workflowApprove(workflowResubmit($rejected, overrides: ['body' => ['fields' => ['sections' => $sections]]]));
    workflowAssertSuccess($approved);

    $live = ['elementId' => $rejected['target']['canonicalId'], 'draftId' => null] + $rejected['target'];
    $created = workflowRequest(['target' => $live, 'siteId' => $live['siteId'], 'context' => $rejected['context'], 'alter' => 'siblingDraft']);
    workflowAssertSuccess($created);
    $blockId = (new craft\db\Query())->select('id')->from(craft\db\Table::ENTRIES)->where(['primaryOwnerId' => $live['canonicalId']])->scalar();
    $changed = ['sortOrder' => [$blockId], 'entries' => [$blockId => ['type' => 'sectionBlock', 'title' => 'New section title', 'enabled' => '1']]];
    $submitted = workflowEdit(['target' => $created['siblingTarget'], 'context' => $rejected['context']], 'editor', ['workflow-action' => 'save-submission', 'fields' => ['sections' => $changed]]);
    workflowAssertSuccess($submitted);

    $count = fn() => (int)(new craft\db\Query())->from(craft\db\Table::ELEMENTS)->count();
    $before = $count();
    $compare = workflowRequest(['route' => 'workflow/reviews/get-compare-modal-body', 'body' => ['reviewId' => $submitted['submission']['reviewId']]]);
    workflowAssertSuccess($compare);
    expect($compare['html'])->toContain('New section title')->toContain('Inner block title');
    expect($count())->toBe($before);
});

it('shows a review after a field inside its blocks is renamed or deleted', function() {
    $fixture = workflowSubmission('draft', context: ['complexContent' => true]);
    $review = verbb\workflow\Workflow::$plugin->getReviews()->getReviewById($fixture['submission']['reviewId']);
    foreach ($review->data['fields'] as $key => $blocks) {
        if (str_starts_with($key, 'body:')) {
            // The handle the field had when the review was stored.
            $review->data['fields'][$key] = array_map(fn($block) => ['fields' => $block['fields'] + ['previousHandle' => 'Old text']] + $block, $blocks);
        }
    }
    $blocks = $review->getElementRevision()->getFieldValue('body')->all();
    expect($blocks)->toHaveCount(1);
    expect($blocks[0]->getFieldValue('summary'))->toBe('Original nested content');
});

it('shows no content for a field that was added after a review', function() {
    $getRevision = function(array $context, array $handles) {
        $rejected = workflowAction(workflowSubmission('draft', context: $context), 'reject-submission');
        $review = verbb\workflow\Workflow::$plugin->getReviews()->getReviewById($rejected['submission']['reviewId']);
        $review->data['fields'] = array_filter($review->data['fields'], fn($key) => !in_array(explode(':', $key)[0], $handles, true), ARRAY_FILTER_USE_KEY);
        return $review->getElementRevision();
    };
    $element = $getRevision(['complexContent' => true], ['body', 'relatedEntries']);
    expect($element->getFieldValue('summary'))->toBe('Revised summary');
    expect($element->getFieldValue('body')->all())->toBe([]);
    expect($element->getFieldValue('relatedEntries')->all())->toBe([]);
});

it('shows a review from before a field was changed to Matrix', function() {
    $fixture = workflowSubmission('draft', context: ['complexContent' => true]);
    $review = verbb\workflow\Workflow::$plugin->getReviews()->getReviewById($fixture['submission']['reviewId']);
    foreach (array_keys($review->data['fields']) as $key) {
        if (str_starts_with($key, 'body:')) {
            // A relation field stores IDs, and a text field stores a string.
            foreach ([[123, 456], 'Old text'] as $stored) {
                $review->data['fields'][$key] = $stored;
                expect($review->getElementRevision()->getFieldValue('body')->all())->toBe([]);
            }
        }
    }
});

it('shows a review from before a field was changed from Matrix', function() {
    $fixture = workflowSubmission('draft', context: ['complexContent' => true]);
    $review = verbb\workflow\Workflow::$plugin->getReviews()->getReviewById($fixture['submission']['reviewId']);
    $keys = array_column(array_map(fn($key) => [explode(':', $key)[0], $key], array_keys($review->data['fields'])), 1, 0);
    $blocks = $review->data['fields'][$keys['body']];
    expect($blocks)->not->toBeEmpty();
    $review->data['fields'][$keys['summary']] = $blocks;
    $element = $review->getElementRevision();
    expect((string)$element->getFieldValue('summary'))->toBe('');
    expect($element->getFieldValue('body')->all())->toHaveCount(count($blocks));
});

it('shows the submitted content of a review from Workflow 1', function() {
    $fixture = workflowSubmission('draft', context: ['complexContent' => true]);
    $review = verbb\workflow\Workflow::$plugin->getReviews()->getReviewById($fixture['submission']['reviewId']);
    // Workflow 1 stored fields by their ID only.
    $review->data['fields'] = array_combine(array_map(fn($key) => explode(':', $key)[1], array_keys($review->data['fields'])), $review->data['fields']);
    $element = $review->getElementRevision();
    expect($element->getFieldValue('summary'))->toBe('Revised summary');
    $blocks = $element->getFieldValue('body')->all();
    expect($blocks)->toHaveCount(1);
    expect($blocks[0]->getFieldValue('summary'))->toBe('Original nested content');
});

it('does not count a disabled block as a change in the next review', function() {
    $block = fn(string $title, string $enabled) => ['type' => 'textBlock', 'title' => $title, 'enabled' => $enabled, 'fields' => ['summary' => $title . ' content']];
    $body = ['sortOrder' => ['new1', 'new2'], 'entries' => ['new1' => $block('First block', '1'), 'new2' => $block('Disabled block', '')]];
    $rejected = workflowAction(workflowSubmission('draft'), 'reject-submission');
    $submitted = workflowResubmit($rejected, overrides: ['body' => ['fields' => ['body' => $body]]]);
    workflowAssertSuccess($submitted);
    $again = workflowAction($submitted, 'reject-submission');
    workflowAssertSuccess($again);

    $titles = array_map(function($result) {
        $data = verbb\workflow\Workflow::$plugin->getReviews()->getReviewById($result['submission']['reviewId'])->data;
        $blocks = array_values(array_filter($data['fields'], fn($key) => str_starts_with($key, 'body:'), ARRAY_FILTER_USE_KEY))[0] ?? [];
        return array_column($blocks, 'title');
    }, [$submitted, $again]);
    expect($titles)->toBe([['First block'], ['First block']]);
});

it('does not count a Content Block that was left blank as a change', function() {
    $fixture = workflowSubmission('draft', context: ['propagation' => 'all', 'enabledSections' => '*', 'nestedContent' => true]);
    $content = verbb\workflow\Workflow::$plugin->getContent();
    Craft::$app->getFields()->refreshFields();
    $key = 'callout:' . Craft::$app->getFields()->getFieldByHandle('callout')->id;

    // Craft doesn't save a Content Block until it's shown, so the first review can have nothing for it.
    $before = verbb\workflow\Workflow::$plugin->getReviews()->getReviewById($fixture['submission']['reviewId'])->data;
    unset($before['fields'][$key]);
    $withText = fn(?string $text) => array_replace_recursive($before, ['fields' => [$key => ['fields' => ['summary' => $text]]]]);
    expect($content->getDiff($before, $withText(null)))->toBe([]);
    expect($content->getDiff($withText(null), $before))->toBe([]);
    expect($content->getDiff($before, $withText('Callout text')))->not->toBe([]);
});

it('requires management permission to delete a review', function(string $user, bool $allowed) {
    $fixture = workflowSubmission('draft');
    $approved = workflowApprove($fixture);
    workflowAssertSuccess($approved);
    $result = workflowRequest(['route' => 'workflow/reviews/delete-review', 'target' => $fixture['target'], 'user' => $user, 'body' => ['reviewId' => $fixture['submission']['reviewId']]]);
    if ($allowed) {
        workflowAssertSuccess($result);
    }
    expect($result['submission']['reviewCount'])->toBe($allowed ? 1 : 2);
    expect($result['canonical'])->toBe($approved['canonical']);
})->with([['publisher', true], ['editor', false], ['outsider', false]]);

it('deletes submission history without deleting its entry', function() {
    $fixture = workflowSubmission('draft');
    $approved = workflowApprove($fixture);
    $result = workflowRequest(['route' => 'workflow/submissions/delete-submission', 'target' => $fixture['target'], 'body' => ['submissionId' => $fixture['submission']['id']]]);
    workflowAssertSuccess($result);
    expect($result['submissionCount'])->toBe(0);
    expect($result['canonical'])->toBe($approved['canonical']);
});

it('can submit a draft again after its pending submission is deleted', function() {
    $fixture = workflowSubmission('draft');
    workflowAssertSuccess(workflowRequest(['route' => 'workflow/submissions/delete-submission', 'target' => $fixture['target'], 'body' => ['submissionId' => $fixture['submission']['id']]]));
    $result = workflowRequest(['route' => 'elements/save-draft', 'target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'user' => 'editor', 'body' => ['workflow-action' => 'save-submission']]);
    workflowAssertSuccess($result);
    expect($result['submission']['id'])->not->toBe($fixture['submission']['id']);
    expect($result['submission']['pending'])->toBeTrue();
});

it('keeps the text of a note when its review is saved again', function() {
    $fixture = workflowSubmission('draft');
    $reviews = verbb\workflow\Workflow::$plugin->getReviews();
    $load = fn() => $reviews->getReviewById($fixture['submission']['reviewId']);
    $typed = 'A "new" draft & <b>copy</b>';
    $shown = 'A &quot;new&quot; draft &amp; &lt;b&gt;copy&lt;/b&gt;';

    $review = $load();
    $review->setNotes($typed);
    expect($reviews->saveReview($review))->toBeTrue();
    expect($load()->getNotes())->toBe($shown);

    // Nothing about the note has changed.
    expect($reviews->saveReview($load()))->toBeTrue();
    expect($reviews->saveReview($load()))->toBeTrue();
    expect($load()->getNotes())->toBe($shown);

    // What a site's own `beforeSaveReview` handler can do.
    $review = $load();
    $review->notes .= ' & more';
    expect($reviews->saveReview($review))->toBeTrue();
    expect($load()->getNotes())->toBe($shown . ' &amp; more');

    $new = new verbb\workflow\models\Review(['notes' => $typed]);
    $new->notes .= ' & more';
    expect($new->getEncodedNotes())->toBe($shown . ' &amp; more');

    // Cleared, then put back.
    $review = $load();
    $notes = $review->notes;
    $review->notes = '';
    $review->notes = $notes;
    expect($review->getEncodedNotes())->toBe($notes);

    // Text set over a blank note is as it was typed.
    $blank = new verbb\workflow\models\Review(['notes' => '']);
    $blank->setNotes('Type &amp; here');
    expect($blank->getEncodedNotes())->toBe('Type &amp;amp; here');
});

it('names each toggle in the Workflow panel after its heading', function(string $user, int $toggles) {
    $context = ['reviewStages' => 1];
    $fixture = workflowSubmission('draft', context: $context);
    workflowAssertSuccess(workflowAction($fixture, 'revoke-submission', 'editor'));
    workflowAssertSuccess(workflowResubmit($fixture, 'editor', ['body' => ['submissionId' => null, 'workflowReviewId' => null]]));
    $panel = workflowRequest(['target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'user' => $user, 'context' => $context, 'inspectSidebar' => true]);

    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">' . $panel['sidebar'], LIBXML_NOERROR);
    $xpath = new DOMXPath($document);
    $links = $xpath->query('//a[contains(@class, "fieldtoggle")]');
    expect($links->length)->toBeGreaterThanOrEqual($toggles);

    foreach ($links as $link) {
        expect($link->getAttribute('role'))->toBe('button');
        expect($link->getAttribute('aria-expanded'))->toBe('false');
        expect($link->getAttribute('aria-controls'))->toBe($link->getAttribute('data-target'));
        $labels = $xpath->query('//*[@id="' . $link->getAttribute('aria-labelledby') . '"]');
        expect($labels->length)->toBe(1);
        expect(trim($labels->item(0)->textContent))->not->toBeEmpty();
    }
})->with([['editor', 4], ['reviewerOne', 4], ['publisher', 4]]);

it('does not count a change to a block’s field layout as a change to its content', function() {
    $fixture = workflowSubmission('draft', context: ['complexContent' => true, 'removedSwitch' => true]);
    $content = verbb\workflow\Workflow::$plugin->getContent();
    $data = verbb\workflow\Workflow::$plugin->getReviews()->getReviewById($fixture['submission']['reviewId'])->data;
    $key = current(array_filter(array_keys($data['fields']), fn($key) => str_starts_with($key, 'body:')));
    $blockId = array_key_first($data['fields'][$key]);
    $withFields = function(array $fields) use ($data, $key, $blockId) {
        $data['fields'][$key][$blockId]['fields'] = $fields;
        return $data;
    };
    $before = $withFields(['summary' => 'First', 'localizedSummary' => 'Second']);

    // Moved, added and removed fields.
    expect($content->getDiff($before, $withFields(['localizedSummary' => 'Second', 'summary' => 'First'])))->toBe([]);
    expect($content->getDiff($before, $withFields(['summary' => 'First', 'contactEmail' => null, 'relatedEntries' => [], 'localizedSummary' => 'Second'])))->toBe([]);
    expect($content->getDiff($withFields(['summary' => 'First', 'contactEmail' => null, 'localizedSummary' => 'Second']), $before))->toBe([]);

    // Real changes made at the same time.
    expect($content->getDiff($before, $withFields(['localizedSummary' => 'Changed', 'summary' => 'First'])))->not->toBe([]);
    expect($content->getDiff($before, $withFields(['localizedSummary' => 'First', 'summary' => 'Second'])))->not->toBe([]);
    expect($content->getDiff($before, $withFields(['localizedSummary' => null, 'summary' => 'First'])))->not->toBe([]);

    // A lightswitch is never blank, and this one has since been removed from the layout.
    Craft::$app->getFields()->refreshFields();
    expect($content->getDiff($withFields(['summary' => 'First', 'removedSwitch' => false, 'localizedSummary' => 'Second']), $before))->toBe([]);
    expect($content->getDiff($withFields(['summary' => 'First', 'removedSwitch' => true, 'localizedSummary' => 'Second']), $before))->not->toBe([]);

    // A review from before the field was changed to Matrix.
    $old = $data;
    $old['fields'][$key] = [123, 456];
    expect($content->getDiff($old, $data))->not->toBe([]);
});
