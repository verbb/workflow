<?php

it('does not approve invalid content', function(string $kind, string $path) {
    $fixture = workflowSubmission($kind);
    workflowRequest(['target' => $fixture['target'], 'alter' => 'invalid']);
    $result = $path === 'status' ? workflowStatus($fixture) : workflowApprove($fixture);
    expect($result['submission']['status'])->toBe('pending');
    expect($result['submission']['reviewCount'])->toBe(1);
    if ($kind === 'draft') {
        expect($result['canonical']['summary'])->toBe('Original summary');
        expect($result['draftExists'])->toBeTrue();
    } else {
        expect($result['canonical']['enabled'])->toBeFalse();
    }
})->with(['draft', 'legacy'])->with(['editor', 'status']);

it('approves a draft whose live entry has since been corrected', function(string $field, mixed $value, string $path) {
    $context = ['requiredField' => $field];
    $fixture = workflowSubmission('draft');
    $live = array_replace($fixture['target'], ['elementId' => $fixture['target']['canonicalId'], 'draftId' => null]);
    $value ??= [$live['elementId']];
    // Craft leaves out nested entries that were added in the same second as the draft.
    sleep(1);
    workflowAssertSuccess(workflowRequest(['target' => $live, 'siteId' => $live['siteId'], 'alter' => 'attributes', 'fields' => [$field => $value]]));
    $path === 'index' ? workflowBulk([$fixture], 'approved', context: $context) : workflowStatus($fixture, overrides: ['context' => $context]);
    $result = workflowInspect($fixture);
    expect($result['submission']['status'])->toBe('approved');
    expect($result['canonical']['summary'])->toBe('Revised summary');
    $entry = craft\elements\Entry::find()->id($live['elementId'])->siteId($live['siteId'])->status(null)->one();
    expect($entry->isFieldEmpty($field))->toBeFalse();
})->with([
    'relation' => ['relatedEntries', null],
    'nested entries' => ['body', ['new1' => ['type' => 'textBlock', 'title' => 'Corrected block', 'fields' => ['summary' => 'Corrected content']]]],
])->with(['status', 'index']);

it('does not keep newer live changes in a draft that cannot be approved', function() {
    $fixture = workflowSubmission('draft');
    $live = array_replace($fixture['target'], ['elementId' => $fixture['target']['canonicalId'], 'draftId' => null]);
    $details = fn(array $target) => craft\elements\Entry::find()->id($target['elementId'])->siteId($target['siteId'])->drafts(null)->status(null)->one()->getFieldValue('details');
    workflowAssertSuccess(workflowRequest(['target' => $live, 'siteId' => $live['siteId'], 'alter' => 'attributes', 'fields' => ['details' => [['col1' => 'Newer live cell']]]]));
    $refused = workflowStatus($fixture, overrides: ['context' => ['requiredField' => 'relatedEntries']]);
    expect($refused['exception'] ?? null)->toBeNull();
    expect($refused['error'])->toBe('Related entries cannot be blank.');
    expect($refused['submission']['status'])->toBe('pending');
    expect($refused['submission']['reviewCount'])->toBe(1);
    expect($refused['canonical']['summary'])->toBe('Original summary');
    expect($details($fixture['target'])[0]['col1'] ?? null)->not->toBe('Newer live cell');
    $approved = workflowStatus($fixture);
    workflowAssertSuccess($approved);
    expect($approved['submission']['status'])->toBe('approved');
    expect($details($live)[0]['col1'])->toBe('Newer live cell');
});

it('merges a refused draft again when it is applied later in the request', function() {
    $fixture = workflowSubmission('draft');
    $live = array_replace($fixture['target'], ['elementId' => $fixture['target']['canonicalId'], 'draftId' => null]);
    workflowAssertSuccess(workflowRequest(['target' => $live, 'siteId' => $live['siteId'], 'alter' => 'attributes', 'fields' => ['details' => [['col1' => 'Newer live cell']]]]));
    $result = workflowRequest(['target' => $fixture['target'], 'siteId' => $live['siteId'], 'alter' => 'applyInvalid']);
    expect($result['exception']['class'])->toBe(craft\errors\InvalidElementException::class);
    expect($result['outdated'])->toBeTrue();
    expect($result['submission']['status'])->toBe('pending');
});

it('fills in a new entry’s required fields on its other sites when it is approved', function(string $method) {
    $sites = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true)['sites'];
    $context = ['requiredField' => 'localizedSummary'];
    $fixture = workflowSubmission('cp');
    workflowAssertSuccess(workflowRequest(['target' => $fixture['target'], 'siteId' => $sites[0], 'alter' => 'attributes', 'attributes' => ['enabled' => true, 'enabledForSite' => true], 'fields' => ['localizedSummary' => 'Written once']]));
    $value = fn(array $query) => Craft::configure(craft\elements\Entry::find()->siteId($sites[1])->status(null), $query)->one()->getFieldValue('localizedSummary');
    expect((string)$value(['id' => $fixture['target']['elementId'], 'drafts' => true]))->toBe('');
    $result = match ($method) {
        'page' => workflowStatus($fixture, overrides: ['context' => $context]),
        'index' => workflowRequest(['route' => 'element-indexes/perform-action', 'user' => 'publisher', 'context' => $context, 'body' => ['elementType' => verbb\workflow\elements\Submission::class, 'elementAction' => verbb\workflow\elements\actions\SetStatus::class, 'elementIds' => [$fixture['submission']['id']], 'status' => 'approved', 'viewState' => ['mode' => 'table', 'static' => false], 'source' => '*', 'context' => 'index', 'criteria' => ['siteId' => $sites[0], 'status' => null]]]),
        'mcp' => workflowMcp('workflow_submissions_approve', ['submissionId' => $fixture['submission']['id']], 'publisher', ['context' => $context] + $fixture),
    };
    expect($result['exception'] ?? $result['mcp']['error'] ?? null)->toBeNull();
    expect((string)$value(['id' => $fixture['target']['canonicalId']]))->toBe('Written once');
})->with(['page', 'index', 'mcp']);

it('approves a new entry that is also waiting for another site’s publisher', function(bool $enabled, string $method, string $postDate) {
    $sites = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true)['sites'];
    $context = ['separateSitePublisher' => true, 'createdPostDate' => $postDate === 'created'];
    $fixture = workflowSubmission('cp', context: $context);
    $target = ['siteId' => $sites[1]] + $fixture['target'];
    $other = workflowRequest(['context' => $context, 'route' => 'elements/save-draft', 'target' => $target, 'siteId' => $sites[1], 'user' => 'editor', 'body' => ['workflow-action' => 'save-submission']]);
    expect($other['submission']['status'])->toBe('pending');
    // Before 5.10, Craft stores the time that a new entry was created until it has a post date.
    $dateCreated = (new craft\db\Query())->select(['dateCreated'])->from(craft\db\Table::ELEMENTS)->where(['id' => $fixture['target']['elementId']])->scalar();
    Craft::$app->getDb()->createCommand()->update(craft\db\Table::ENTRIES, ['postDate' => $postDate === 'blank' ? null : $dateCreated], ['id' => $fixture['target']['elementId']])->execute();
    Craft::$app->getDb()->createCommand()->update(craft\db\Table::ELEMENTS, ['enabled' => $enabled], ['id' => $fixture['target']['elementId']])->execute();

    // Someone who can't approve it doesn't get to change it either.
    $refused = workflowStatus($fixture, overrides: ['user' => 'secondaryPublisher']);
    expect($refused['submission']['status'])->toBe('pending');
    expect((bool)(new craft\db\Query())->select(['enabled'])->from(craft\db\Table::ELEMENTS)->where(['id' => $fixture['target']['elementId']])->scalar())->toBe($enabled);

    $approve = fn(array $body = []) => $method === 'entry' ? workflowApprove($fixture, overrides: ['body' => ['enabled' => $enabled] + $body]) : workflowStatus($fixture);

    if ($method === 'entry') {
        // Choosing a date is still a change to what was submitted on the other site.
        $dated = $approve(['postDate' => ['date' => '2030-01-01', 'time' => '09:00', 'timezone' => 'UTC']]);
        expect(json_encode($dated['response']['errors'] ?? []))->toContain('Unable to edit content shared with French');
        expect($dated['submission']['status'])->toBe('pending');
    }

    $approved = $approve();
    workflowAssertSuccess($approved);
    expect($approved['submission']['status'])->toBe('approved');
    expect($approved['canonical']['enabled'])->toBeTrue();
    expect($approved['canonical']['status'])->toBe('live');
})->with(['enabled' => [true], 'disabled' => [false]])->with(['submission', 'entry'])->with(['blank', 'created']);

it('does not approve a draft that clears a required field on another site', function() {
    $sites = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true)['sites'];
    $fixture = workflowRequest(['fixture' => 'draft', 'author' => 'editor', 'user' => 'editor', 'siteId' => $sites[0]]);
    // Craft doesn't check a site that the entry is switched off for.
    workflowAssertSuccess(workflowRequest(['target' => ['siteId' => $sites[1], 'elementId' => $fixture['target']['canonicalId'], 'draftId' => null] + $fixture['target'], 'siteId' => $sites[1], 'alter' => 'attributes', 'attributes' => ['enabledForSite' => true]]));
    workflowAssertSuccess(workflowRequest(['target' => ['siteId' => $sites[1]] + $fixture['target'], 'siteId' => $sites[1], 'alter' => 'attributes', 'attributes' => ['enabledForSite' => true], 'fields' => ['localizedSummary' => '']]));
    $submitted = workflowEdit($fixture, 'editor', ['workflow-action' => 'save-submission']);
    workflowAssertSuccess($submitted);
    $live = fn() => craft\elements\Entry::find()->id($fixture['target']['canonicalId'])->siteId($sites[1])->status(null)->one()->getFieldValue('localizedSummary');
    expect($live())->toBe('Original localized content');

    $refused = workflowStatus($submitted, overrides: ['context' => ['requiredField' => 'localizedSummary']]);
    expect($refused['submission']['status'])->toBe('pending');
    expect($refused['exception']['message'] ?? $refused['error'])->toContain('French')->not->toContain('<');
    expect($live())->toBe('Original localized content');

    // It's the editor's choice when the field isn't required.
    workflowAssertSuccess(workflowStatus($submitted));
    expect((string)$live())->toBe('');
});

it('does not change a new entry over MCP when notes are missing', function() {
    $sites = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true)['sites'];
    $fixture = workflowSubmission('cp');
    workflowAssertSuccess(workflowRequest(['target' => $fixture['target'], 'siteId' => $sites[0], 'alter' => 'attributes', 'attributes' => ['enabled' => true, 'enabledForSite' => true], 'fields' => ['localizedSummary' => 'Written once']]));
    $result = workflowMcp('workflow_submissions_approve', ['submissionId' => $fixture['submission']['id']], 'publisher', ['context' => ['requiredField' => 'localizedSummary', 'publisherNotesRequired' => true]] + $fixture);
    expect($result['mcp']['error'])->toBe('Notes are required');
    $draft = craft\elements\Entry::find()->id($fixture['target']['elementId'])->siteId($sites[1])->drafts()->status(null)->one();
    expect((string)$draft->getFieldValue('localizedSummary'))->toBe('');
});

it('requires Craft entry permissions in addition to the publisher role', function(string $kind) {
    $fixture = workflowSubmission($kind);
    $result = workflowApprove($fixture, overrides: ['user' => 'limitedPublisher']);
    expect($result['submission']['status'])->toBe('pending');
    expect($result['submission']['reviewCount'])->toBe(1);
    expect($result['menu'])->toBe([]);
    expect($result['submission']['statuses'])->toBe([]);
})->with(['draft', 'legacy']);

it('rejects a submission ID belonging to another entry', function(string $kind) {
    $fixture = workflowSubmission($kind);
    $other = workflowSubmission($kind);
    $result = workflowApprove($fixture, overrides: ['submissionId' => $fixture['submission']['id'], 'body' => ['submissionId' => $other['submission']['id'], 'workflowReviewId' => $other['submission']['reviewId']]]);
    workflowAssertDenied($result);
    expect($result['submission']['status'])->toBe('pending');
    expect($result['submission']['reviewCount'])->toBe(1);
    expect($result['canonical'])->toBe($fixture['canonical']);
    $untouched = workflowInspect($other);
    expect($untouched['submission']['status'])->toBe('pending');
    expect($untouched['submission']['reviewCount'])->toBe(1);
    expect($untouched['canonical'])->toBe($other['canonical']);
})->with(['draft', 'legacy']);

it('rejects an approval posted to another site', function(string $kind) {
    $fixture = workflowSubmission($kind);
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $result = workflowApprove($fixture, overrides: ['siteId' => $f['sites'][1]]);
    expect($result['submission']['status'])->toBe('pending');
    expect($result['submission']['reviewCount'])->toBe(1);
    expect($result['canonical'])->toBe($fixture['canonical']);
})->with(['draft', 'legacy']);

it('does not approve a deleted draft as its canonical entry', function(bool $migrate) {
    $fixture = workflowSubmission('draft');
    if ($migrate) {
        $migrated = workflowRequest(['target' => $fixture['target'], 'alter' => 'migrateReview', 'submissionId' => $fixture['submission']['id']]);
        expect($migrated['exception'] ?? null)->toBeNull();
        expect($migrated['submission']['snapshotDraftId'])->toBe($fixture['target']['draftId']);
    }
    $deleted = workflowRequest(['target' => $fixture['target'], 'alter' => 'deleteDraft']);
    expect($deleted['exception'] ?? null)->toBeNull();
    expect($deleted['submission']['reviewDraftId'])->toBeNull();
    expect($deleted['submission']['statuses'])->toBe([]);
    $result = workflowStatus($fixture);
    expect($result['submission']['status'])->toBe('pending');
    expect($result['submission']['reviewCount'])->toBe(1);
    expect($result['canonical']['summary'])->toBe('Original summary');
})->with([false, true]);

it('does not apply a completed approval twice', function(string $kind) {
    $fixture = workflowSubmission($kind);
    $first = workflowApprove($fixture);
    expect($first['submission']['status'])->toBe('approved');
    $second = workflowApprove($fixture);
    expect($second['submission']['reviewCount'])->toBe(2);
    expect($second['canonical'])->toBe($first['canonical']);
})->with(['draft', 'legacy']);

it('does not count draft identity metadata as an editorial change', function() {
    $content = verbb\workflow\Workflow::$plugin->getContent();
    expect($content->getDiff(['title' => 'Same'], ['title' => 'Same', 'draftId' => 42]))->toBe([]);
});

it('rejects a different draft of the same entry', function() {
    $fixture = workflowSubmission('draft');
    $sibling = workflowRequest(['target' => $fixture['target'], 'alter' => 'siblingDraft']);
    expect($sibling['exception'] ?? null)->toBeNull();
    $result = workflowApprove($fixture, overrides: ['body' => ['draftId' => $sibling['siblingDraftId']]]);
    expect($result['submission']['status'])->toBe('pending');
    expect($result['canonical']['summary'])->toBe('Original summary');
});

it('requires publisher notes for native draft application', function() {
    $fixture = workflowSubmission('draft');
    $result = workflowApprove($fixture, overrides: ['requireNotes' => true, 'body' => ['workflow-action' => null, 'workflowNotes' => '']]);
    expect($result['submission']['status'])->toBe('pending');
    expect($result['submission']['reviewCount'])->toBe(1);
    expect($result['canonical']['summary'])->toBe('Original summary');
});

it('rejects stale status changes', function(string $kind) {
    $fixture = workflowSubmission($kind);
    $result = workflowStatus($fixture, overrides: ['body' => ['workflowReviewId' => $fixture['submission']['reviewId'] + 10000]]);
    expect($result['submission']['status'])->toBe('pending');
    expect($result['canonical'])->toBe($fixture['canonical']);
})->with(['draft', 'legacy']);
