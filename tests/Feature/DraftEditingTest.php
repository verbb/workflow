<?php

it('enforces pending draft locking for each workflow role', function(string $user, bool $allowed) {
    $fixture = workflowSubmission('draft', context: ['reviewStages' => 2]);
    $result = workflowEdit($fixture, $user, ['fields' => ['summary' => 'Edited while pending']]);

    if ($allowed) {
        workflowAssertSuccess($result);
    } else {
        workflowAssertDenied($result);
    }

    expect($result['entry']['summary'])->toBe($allowed ? 'Edited while pending' : 'Revised summary');
    expect($result['submission']['reviewCount'])->toBe(1);
    expect($result['canonical']['summary'])->toBe('Original summary');
})->with([['editor', false], ['editorTwo', false], ['reviewerOne', true], ['reviewerTwo', false], ['publisher', true], ['outsider', false], ['admin', true]]);

it('allows the editor to edit when draft locking is disabled', function() {
    $fixture = workflowSubmission('draft');
    $result = workflowEdit($fixture, 'editor', ['fields' => ['summary' => 'Unlocked change']], ['lockDraftSubmissions' => false]);
    workflowAssertSuccess($result);
    expect($result['entry']['summary'])->toBe('Unlocked change');
    expect($result['submission']['reviewCount'])->toBe(1);
});

it('does not bypass locking with an unknown action', function() {
    $fixture = workflowSubmission('draft');
    $result = workflowEdit($fixture, 'editor', ['workflow-action' => 'unknown-action', 'fields' => ['summary' => 'Blocked change']]);
    expect($result['entry']['summary'])->toBe('Revised summary');
    expect($result['submission']['reviewCount'])->toBe(1);
});

it('publishes the publishers edits with the approval snapshot', function() {
    $fixture = workflowSubmission('draft');
    $result = workflowApprove($fixture, overrides: ['body' => ['fields' => ['summary' => 'Final publisher edit']]]);
    workflowAssertSuccess($result);
    expect($result['canonical']['summary'])->toBe('Final publisher edit');
    expect(array_values($result['history'][0]['data']['fields']))->toContain('Final publisher edit');
    expect(array_values($result['history'][1]['data']['fields']))->toContain('Revised summary');
});

it('locks only the submitted draft form and leaves the live entry editable', function(string $user, bool $draftStatic) {
    $fixture = workflowSubmission('draft');
    $result = workflowRequest(['target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'user' => $user, 'context' => $fixture['context'] ?? [], 'inspectForms' => true]);
    expect($result['exception'] ?? null)->toBeNull();
    expect($result['formStatic'])->toBe(['canonical' => false, 'entry' => $draftStatic]);
})->with([['editor', true], ['publisher', false], ['admin', false]]);

it('locks a pending draft that only exists on a secondary site while the primary site is current', function() {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $fixture = workflowSubmission('draft', 1, context: ['propagation' => 'none', 'enabledSections' => '*']);
    expect($fixture['localizations'])->toHaveCount(1);

    $edit = workflowRequest(['route' => 'elements/save-draft', 'target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'currentSiteId' => $f['sites'][0], 'user' => 'editor', 'context' => $fixture['context'], 'body' => ['title' => 'Edited after submitting', 'fields' => ['summary' => 'Edited while pending']]]);
    workflowAssertDenied($edit);
    expect($edit['entry']['summary'])->toBe('Revised summary');
    expect($edit['entry']['title'])->toEndWith(' revised');

    $forms = workflowRequest(['target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'currentSiteId' => $f['sites'][0], 'user' => 'editor', 'context' => $fixture['context'], 'inspectForms' => true]);
    expect($forms['exception'] ?? null)->toBeNull();
    expect($forms['formStatic'])->toBe(['canonical' => false, 'entry' => true]);

    // Only the submitted content reaches the live entry.
    $approved = workflowApprove($fixture, overrides: ['currentSiteId' => $f['sites'][0]]);
    workflowAssertSuccess($approved);
    expect($approved['submission']['complete'])->toBeTrue();
    expect($approved['canonical']['summary'])->toBe('Revised summary');
    expect($approved['canonical']['title'])->toEndWith(' revised');
});

it('locks shared content of a pending draft on its other sites', function(string $user, array $settings, bool $allowed) {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $fixture = workflowSubmission('draft');
    $result = workflowRequest(['route' => 'elements/save-draft', 'target' => $fixture['target'], 'siteId' => $f['sites'][1], 'user' => $user, 'context' => $settings, 'body' => ['fields' => ['summary' => 'Edited through another site']]]);

    if ($allowed) {
        workflowAssertSuccess($result);
    } else {
        workflowAssertDenied($result);
    }

    expect(workflowInspect($fixture)['entry']['summary'])->toBe($allowed ? 'Edited through another site' : 'Revised summary');
})->with([
    'editor' => ['editor', [], false],
    'editor, without locking' => ['editor', ['lockDraftSubmissions' => false], true],
    'publisher' => ['publisher', [], true],
]);

it('keeps separately translated content of a pending draft editable on its other sites', function() {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $fixture = workflowSubmission('draft');

    // A form that posts every field, with only the translated one changed
    $result = workflowRequest(['route' => 'elements/save-draft', 'target' => $fixture['target'], 'siteId' => $f['sites'][1], 'user' => 'editor', 'body' => ['fields' => ['summary' => 'Revised summary', 'localizedSummary' => 'Translated']]]);
    workflowAssertSuccess($result);
    expect(workflowInspect($fixture)['entry']['summary'])->toBe('Revised summary');
});

it('locks entries nested in a pending draft', function(string $user, int $site, bool $allowed) {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $fixture = workflowSubmission('draft', context: ['complexContent' => true]);
    expect($fixture['entryBlocks'])->toBe(['Original nested content']);

    $result = workflowRequest(['route' => 'elements/save', 'nested' => true, 'target' => $fixture['target'], 'siteId' => $f['sites'][$site], 'user' => $user, 'context' => $fixture['context'], 'body' => ['fields' => ['summary' => 'Edited block']]]);

    if ($allowed) {
        workflowAssertSuccess($result);
    } else {
        workflowAssertDenied($result);
    }

    expect(workflowInspect($fixture)['entryBlocks'])->toBe([$allowed ? 'Edited block' : 'Original nested content']);
})->with([
    'editor' => ['editor', 0, false],
    'editor, through another site' => ['editor', 1, false],
    'publisher' => ['publisher', 0, true],
]);
