<?php

it('submits and approves singles structures and different propagation policies', function(string $sectionType, string $propagation, int $site) {
    $fixture = workflowSubmission('draft', $site, author: 'canonicalEditor', context: ['sectionType' => $sectionType, 'propagation' => $propagation, 'enabledSections' => '*', 'reviewStages' => 1]);
    $reviewed = workflowAction($fixture, 'approve-review', 'reviewerOne');
    workflowAssertSuccess($reviewed);
    $approved = workflowApprove($reviewed);
    workflowAssertSuccess($approved);
    expect($approved['submission']['complete'])->toBeTrue();
    expect($approved['canonical']['summary'])->toBe('Revised summary');
    expect($approved['submission']['reviewCount'])->toBe(3);
    expect($approved['submissionCount'])->toBe(1);
    if ($sectionType !== 'single') {
        expect($approved['localizations'])->toHaveCount($propagation === 'all' ? 2 : 1);
    }
})->with(['single', 'structure'])->with(['all', 'none'])->with([0, 1]);

it('approves a draft submitted on a site that its live entry is not on yet', function(string $method) {
    $sites = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true)['sites'];
    $context = ['propagation' => 'custom', 'enabledSections' => '*'];
    $draft = workflowRequest(['fixture' => 'draft', 'author' => 'editor', 'user' => 'editor', 'siteId' => $sites[0], 'context' => $context + ['addedSite' => $sites[1]]]);
    expect($draft['exception'] ?? null)->toBeNull();
    expect($draft['localizations'])->toHaveCount(1);
    $target = ['siteId' => $sites[1]] + $draft['target'];
    $submitted = workflowRequest(['route' => 'elements/save-draft', 'target' => $target, 'siteId' => $sites[1], 'user' => 'editor', 'context' => $context, 'body' => ['workflow-action' => 'save-submission', 'enabled' => true, 'enabledForSite' => true, 'fields' => ['summary' => 'Submitted on the added site']]]);
    workflowAssertSuccess($submitted);
    $submission = fn() => verbb\workflow\elements\Submission::find()->id($submitted['submission']['id'])->siteId($sites[1])->status(null)->one();
    $title = $submission()->title;

    $result = match ($method) {
        'panel' => workflowApprove($submitted),
        'apply' => workflowApprove($submitted, overrides: ['body' => ['workflow-action' => null]]),
        'status' => workflowStatus($submitted, 'approved'),
    };
    workflowAssertSuccess($result);

    expect($submission()->isComplete)->toBeTrue()
        ->and($submission()->isPending)->toBeFalse()
        ->and(array_column($result['localizations'], 'summary', 'siteId')[$sites[1]])->toBe('Submitted on the added site');
    $review = $submission()->getLastReview();
    expect($review->status)->toBe('approved')
        ->and($review->elementSiteId)->toBe($sites[1])
        ->and($review->data['fields'])->toBe($submission()->getReviews()[1]->data['fields'])
        ->and($title)->toContain('Article ')->not->toContain('Deleted');
})->with(['panel', 'apply', 'status']);

it('preserves disabled site state when approving and applying content', function() {
    $fixture = workflowSubmission('draft', 1);
    $disabled = workflowRequest(['target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'alter' => 'attributes', 'attributes' => ['enabledForSite' => false]]);
    workflowAssertSuccess($disabled);
    $fixture['entry']['enabledForSite'] = false;
    $approved = workflowApprove($fixture, 'approve-apply-submission');
    workflowAssertSuccess($approved);
    expect($approved['canonical']['enabledForSite'])->toBeFalse();
    expect($approved['canonical']['summary'])->toBe('Revised summary');
    expect($approved['submission']['complete'])->toBeTrue();
});

it('only shows the Workflow panel on the entry being submitted', function() {
    $fixture = workflowRequest(['fixture' => 'draft', 'author' => 'editor', 'user' => 'editor', 'context' => ['complexContent' => true], 'inspectSidebar' => true]);
    expect($fixture['sidebar'])->toContain('workflow-pane');
    // A new card is a draft of its own until it's created.
    $block = craft\elements\Entry::find()->ownerId($fixture['target']['elementId'])->siteId($fixture['target']['siteId'])->status(null)->one();
    $card = new craft\elements\Entry(['fieldId' => $block->fieldId, 'typeId' => $block->typeId, 'siteId' => $block->siteId, 'title' => 'New card']);
    $card->setOwner($block->getOwner());
    $card->setPrimaryOwnerId($block->getOwner()->id);
    expect(Craft::$app->getDrafts()->saveElementAsDraft($card, null, markAsSaved: false))->toBeTrue();
    $block = $card;
    $nested = workflowRequest(['target' => ['elementId' => $block->id, 'canonicalId' => $block->getCanonicalId(), 'draftId' => $block->draftId, 'siteId' => $block->siteId], 'user' => 'editor', 'context' => ['enabledSections' => '*'], 'inspectSidebar' => true]);
    expect($nested['exception'] ?? null)->toBeNull();
    expect($nested['sidebar'])->not->toContain('workflow-pane');
});

it('keeps the other sites as the publisher set them when publishing', function(string $kind, bool $stored, ?bool $posted, bool $expected) {
    [$siteId, $otherSiteId] = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true)['sites'];
    $fixture = workflowSubmission($kind);
    workflowAssertSuccess(workflowRequest(['target' => array_replace($fixture['target'], ['siteId' => $otherSiteId]), 'siteId' => $otherSiteId, 'alter' => 'attributes', 'attributes' => ['enabledForSite' => $stored]]));
    $sites = $posted === null ? [$siteId => true] : [$siteId => true, $otherSiteId => $posted];
    $approved = workflowApprove($fixture, overrides: ['body' => ['enabledForSite' => $sites]]);
    workflowAssertSuccess($approved);
    $enabled = array_column($approved['localizations'], 'enabledForSite', 'siteId');
    expect($enabled[$siteId])->toBeTrue();
    expect($enabled[$otherSiteId])->toBe($expected);
})->with(['a draft' => 'draft', 'a new entry' => 'cp'])->with([
    'switched off' => [true, false, false],
    'switched on' => [false, true, true],
    'left off' => [false, null, false],
    'left on' => [true, null, true],
]);

it('propagates shared fields while preserving other localized content', function() {
    $fixture = workflowSubmission('draft', 1);
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $target = $fixture['target'];
    $target['siteId'] = $f['sites'][0];
    $target['elementId'] = $target['canonicalId'];
    $target['draftId'] = null;
    $beforeLocalized = craft\elements\Entry::find()->id($target['canonicalId'])->siteId($f['sites'][0])->status(null)->one()->getFieldValue('localizedSummary');
    $approved = workflowApprove($fixture);
    workflowAssertSuccess($approved);
    $after = workflowRequest(['target' => $target, 'siteId' => $target['siteId']]);
    expect($after['canonical']['summary'])->toBe('Revised summary');
    $primary = craft\elements\Entry::find()->id($target['canonicalId'])->siteId($f['sites'][0])->status(null)->one();
    $secondary = craft\elements\Entry::find()->id($target['canonicalId'])->siteId($f['sites'][1])->status(null)->one();
    expect($primary->getFieldValue('localizedSummary'))->toBe($beforeLocalized);
    expect($secondary->getFieldValue('localizedSummary'))->toBe('Revised localized content');
});

it('shows section names encoded once in the permissions settings', function() {
    $result = workflowRequest(['route' => 'workflow/settings/permissions', 'user' => 'admin', 'json' => false, 'renderResponse' => true, 'context' => ['sectionName' => 'News <b>& Events']]);
    expect($result['exception'] ?? null)->toBeNull();
    expect($result['html'])->toContain('News &lt;b&gt;&amp; Events');
    expect($result['html'])->not->toContain('&amp;amp;');
});

it('keeps newer live edits after a locked draft is opened on another site', function() {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $fixture = workflowSubmission('draft');
    // Craft compares whole seconds when it looks for newer live edits.
    sleep(2);
    $live = ['elementId' => $fixture['target']['canonicalId'], 'canonicalId' => $fixture['target']['canonicalId'], 'draftId' => null, 'siteId' => $f['sites'][0]];
    workflowAssertSuccess(workflowRequest(['target' => $live, 'alter' => 'attributes', 'attributes' => ['slug' => 'newer-live-slug']]));
    workflowAssertSuccess(workflowRequest(['target' => ['siteId' => $f['sites'][1]] + $fixture['target'], 'siteId' => $f['sites'][1], 'user' => 'editor', 'alter' => 'mergeCanonical']));
    workflowAssertSuccess(workflowApprove($fixture));
    $entry = craft\elements\Entry::find()->id($fixture['target']['canonicalId'])->siteId($f['sites'][0])->status(null)->one();
    expect($entry->slug)->toBe('newer-live-slug');
    expect($entry->getFieldValue('summary'))->toBe('Revised summary');
});

it('removes nested content and relations only after the draft is approved', function() {
    $fixture = workflowSubmission('draft', context: ['complexContent' => true]);
    $edited = workflowEdit($fixture, 'publisher', ['fields' => ['body' => ['entries' => [], 'sortOrder' => []], 'relatedEntries' => [], 'details' => []]]);
    workflowAssertSuccess($edited);
    expect($edited['content'])->toBe($fixture['content']);
    $approved = workflowApprove($edited);
    workflowAssertSuccess($approved);
    expect($approved['content']['related'])->toBe([]);
    expect($approved['content']['blocks'])->toBe([]);
    expect($approved['content']['details'])->toBeNull();
    expect($approved['submissionCount'])->toBe(1);
});

it('still shows a submission after its section is deleted', function() {
    $fixture = workflowSubmission('draft', context: ['sectionType' => 'channel', 'enabledSections' => '*']);
    $entry = craft\elements\Entry::find()->id($fixture['target']['canonicalId'])->siteId($fixture['target']['siteId'])->status(null)->one();
    $deleted = workflowRequest(['route' => 'sections/delete-section', 'user' => 'admin', 'body' => ['id' => $entry->sectionId]]);
    expect($deleted['exception'] ?? null)->toBeNull();
    expect(craft\elements\Entry::find()->id($entry->id)->status(null)->exists())->toBeFalse();

    $page = workflowRequest(['route' => 'workflow/submissions/edit', 'params' => ['submissionId' => $fixture['submission']['id']], 'json' => false, 'renderResponse' => true]);
    expect($page['exception'] ?? null)->toBeNull();
    $index = workflowRequest(['route' => 'element-indexes/get-elements', 'body' => ['elementType' => verbb\workflow\elements\Submission::class, 'source' => '*', 'context' => 'index', 'viewState' => ['mode' => 'table', 'static' => false], 'criteria' => ['siteId' => $fixture['target']['siteId'], 'status' => null]]]);
    expect($index['exception'] ?? null)->toBeNull();
});

it('keeps a newer live email address that the draft did not change', function(?string $email) {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $fixture = workflowSubmission('draft', context: ['contactEmail' => $email]);
    $live = array_replace($fixture['target'], ['elementId' => $fixture['target']['canonicalId'], 'draftId' => null]);
    workflowAssertSuccess(workflowRequest(['target' => $live, 'siteId' => $live['siteId'], 'alter' => 'attributes', 'fields' => ['contactEmail' => 'new@example.test']]));
    workflowAssertSuccess(workflowApprove($fixture));

    foreach ($f['sites'] as $siteId) {
        $entry = craft\elements\Entry::find()->id($live['elementId'])->siteId($siteId)->status(null)->one();
        expect($entry->getFieldValue('contactEmail'))->toBe('new@example.test');
        expect($entry->getFieldValue('summary'))->toBe('Revised summary');
    }
})->with(['set' => ['old@example.test'], 'blank' => [null]]);

it('publishes an email address that the draft changed', function(string $posted) {
    $fixture = workflowRequest(['fixture' => 'draft', 'author' => 'editor', 'user' => 'editor', 'context' => ['contactEmail' => 'old@example.test']]);
    $submitted = workflowEdit($fixture, 'editor', ['workflow-action' => 'save-submission', 'fields' => ['contactEmail' => $posted]]);
    workflowAssertSuccess($submitted);
    $live = array_replace($fixture['target'], ['elementId' => $fixture['target']['canonicalId'], 'draftId' => null]);
    workflowAssertSuccess(workflowRequest(['target' => $live, 'siteId' => $live['siteId'], 'alter' => 'attributes', 'fields' => ['contactEmail' => 'new@example.test']]));
    workflowAssertSuccess(workflowApprove($submitted));
    $entry = craft\elements\Entry::find()->id($live['elementId'])->siteId($live['siteId'])->status(null)->one();
    expect($entry->getFieldValue('contactEmail'))->toBe(trim($posted) ?: null);
})->with(['another address' => ['editor@example.test'], 'spaces around it' => [' old@example.test '], 'no address' => ['']]);

it('keeps a newer live email address in a nested entry that the draft changed', function() {
    $body = fn(array $target) => craft\elements\Entry::find()->id($target['elementId'])->siteId($target['siteId'])->drafts(null)->status(null)->one()->getFieldValue('body')->status(null)->one();
    $post = fn(array $target, array $fields) => ['body' => ['entries' => ['uid:' . $body($target)->uid => ['type' => 'textBlock', 'title' => 'Original block', 'fields' => $fields]], 'sortOrder' => [$body($target)->uid]]];
    $fixture = workflowRequest(['fixture' => 'draft', 'author' => 'editor', 'user' => 'editor', 'context' => ['complexContent' => true]]);
    $submitted = workflowEdit($fixture, 'editor', ['workflow-action' => 'save-submission', 'fields' => $post($fixture['target'], ['summary' => 'Edited nested content'])]);
    workflowAssertSuccess($submitted);
    $live = array_replace($fixture['target'], ['elementId' => $fixture['target']['canonicalId'], 'draftId' => null]);
    workflowAssertSuccess(workflowRequest(['target' => $live, 'siteId' => $live['siteId'], 'alter' => 'attributes', 'fields' => $post($live, ['contactEmail' => 'new@example.test'])]));
    expect($body($live)->getFieldValue('contactEmail'))->toBe('new@example.test');
    workflowAssertSuccess(workflowApprove($submitted));
    expect($body($live)->getFieldValue('summary'))->toBe('Edited nested content');
    expect($body($live)->getFieldValue('contactEmail'))->toBe('new@example.test');
});
