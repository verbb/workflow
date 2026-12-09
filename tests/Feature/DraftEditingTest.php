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
