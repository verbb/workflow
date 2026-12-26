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
