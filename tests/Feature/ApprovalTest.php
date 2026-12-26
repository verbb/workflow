<?php

it('approves submitted content through the entry editor', function(string $kind, string $action, int $site) {
    $fixture = workflowSubmission($kind, $site);
    // Read menu as the publisher in a separate request, just like opening the CP editor.
    $fixture = workflowRequest(['target' => $fixture['target'], 'siteId' => $fixture['target']['siteId']]);
    expect(array_column(array_column($fixture['menu'], 'params'), 'workflow-action'))->toContain($action);
    $result = workflowApprove($fixture, $action);
    expect($result['exception'] ?? null)->toBeNull();
    expect($result['response']['errors'] ?? [])->toBe([]);
    expect($result['submission']['status'])->toBe('approved');
    expect($result['submission']['complete'])->toBeTrue();
    expect($result['submission']['pending'])->toBeFalse();
    expect($result['submission']['reviewCount'])->toBe(2);
    expect($result['draftExists'])->toBeFalse();
    if ($action === 'approve-submission') {
        expect($result['canonical']['enabled'])->toBeTrue();
        expect($result['canonical']['enabledForSite'])->toBeTrue();
    }
    if ($action === 'approve-apply-submission' && in_array($kind, ['legacy', 'canonical'])) {
        expect($result['canonical']['enabled'])->toBeFalse();
    }
    if ($kind === 'draft') {
        expect($result['canonical']['summary'])->toBe('Revised summary');
        expect($result['revisionCount'])->toBeGreaterThan(0);
    }
})->with(['frontend', 'cp', 'draft', 'legacy', 'canonical'])->with(['approve-submission', 'approve-apply-submission'])->with([0, 1]);

it('supports Craft native draft application', function(string $kind) {
    $fixture = workflowSubmission($kind);
    $result = workflowApprove($fixture, overrides: ['route' => 'elements/apply-draft', 'body' => ['workflow-action' => null]]);
    expect($result['response']['errors'] ?? [])->toBe([]);
    expect($result['submission']['status'])->toBe('approved');
    expect($result['submission']['reviewCount'])->toBe(2);
})->with(['frontend', 'draft']);

it('approves a secondary-site draft while the primary site is current', function() {
    $fixture = workflowSubmission('draft', 1);
    $sites = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true)['sites'];
    $result = workflowApprove($fixture, overrides: ['currentSiteId' => $sites[0]]);
    workflowAssertSuccess($result);
    expect($result['submission']['status'])->toBe('approved');
    expect($result['submission']['complete'])->toBeTrue();
    expect($result['canonical']['summary'])->toBe('Revised summary');
});

it('does not let a non-publisher approve', function(string $kind) {
    $fixture = workflowSubmission($kind);
    $result = workflowApprove($fixture, overrides: ['user' => 'outsider']);
    workflowAssertDenied($result);
    expect($result['submission']['status'])->toBe('pending');
    expect($result['submission']['reviewCount'])->toBe(1);
    expect($result['menu'])->toBe([]);
})->with(['frontend', 'draft', 'legacy']);

it('does not allow self approval without permission', function() {
    $fixture = workflowSubmission('frontend', author: 'selfPublisher');
    $result = workflowApprove($fixture, overrides: ['user' => 'selfPublisher']);
    workflowAssertDenied($result);
    expect($result['submission']['status'])->toBe('pending');
    expect($result['submission']['reviewCount'])->toBe(1);
});

it('rejects a stale review without applying content', function(string $kind) {
    $fixture = workflowSubmission($kind);
    $result = workflowApprove($fixture, overrides: ['body' => ['workflowReviewId' => $fixture['submission']['reviewId'] + 10000]]);
    expect($result['submission']['status'])->toBe('pending');
    expect($result['canonical']['summary'])->toBe('Original summary');
})->with(['draft', 'legacy']);

it('validates publisher notes before applying content', function() {
    $fixture = workflowSubmission('draft');
    $result = workflowApprove($fixture, overrides: ['requireNotes' => true, 'body' => ['workflowNotes' => '']]);
    expect($result['submission']['status'])->toBe('pending');
    expect($result['canonical']['summary'])->toBe('Original summary');
});

it('says that notes are missing in the response', function(string $action, string $notes = '', string $kind = 'draft') {
    $context = ['editorNotesRequired' => true, 'publisherNotesRequired' => true];
    if ($action === 'save-submission') {
        $draft = workflowRequest(['fixture' => 'draft', 'author' => 'editor', 'user' => 'editor']);
        $result = workflowRequest(['route' => 'elements/save-draft', 'target' => $draft['target'], 'siteId' => $draft['target']['siteId'], 'user' => 'editor', 'context' => $context, 'body' => ['workflow-action' => $action, 'workflowNotes' => $notes]]);
    } else {
        // Craft's own button doesn't post an action.
        $body = $action === 'apply-draft' ? ['workflow-action' => null] : [];
        $result = workflowApprove(workflowSubmission($kind), $action, ['context' => $context, 'body' => ['workflowNotes' => $notes] + $body]);
    }
    expect($result['response']['errors'])->toBe(['workflowNotes' => ['Notes are required']]);
    expect($result['canonical']['summary'])->toBe('Original summary');
})->with([['save-submission'], ['save-submission', '  '], ['approve-submission'], ['approve-submission', '  '], ['approve-submission', '  ', 'canonical'], ['approve-apply-submission'], ['apply-draft']]);

it('accepts an enabled front-end submission', function() {
    $result = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'user' => 'editor', 'body' => ['workflow-action' => 'save-submission', 'enabled' => true]]);
    expect($result['exception'] ?? null)->toBeNull();
    expect($result['submission']['status'])->toBe('pending');
    expect($result['submission']['reviewCount'])->toBe(1);
    expect($result['draftExists'])->toBeTrue();
});
