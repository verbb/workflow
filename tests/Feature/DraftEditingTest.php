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

it('only says an entry is locked when draft locking is on', function(bool $lock) {
    $context = ['lockDraftSubmissions' => $lock, 'reviewStages' => 2];
    $fixture = workflowSubmission('draft', context: $context);
    foreach (['editor', 'reviewerTwo'] as $user) {
        $result = workflowRequest(['target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'user' => $user, 'context' => $context, 'inspectSidebar' => true]);
        expect($result['sidebar'])->toContain('is awaiting approval.');
        expect(str_contains($result['sidebar'], 'Changes cannot be made until approved.'))->toBe($lock);
    }

    // The wording before a draft is submitted.
    $draft = workflowRequest(['context' => $context, 'fixture' => 'draft', 'user' => 'editor', 'author' => 'editor', 'inspectSidebar' => true]);
    expect($draft['sidebar'])->toContain('data-value="save-submission"');
    expect(str_contains($draft['sidebar'], 'will lock further edits'))->toBe($lock);
})->with([true, false]);

it('keeps a pending submission working when it is turned off for its site', function() {
    $fixture = workflowSubmission('draft');
    $submission = verbb\workflow\elements\Submission::find()->id($fixture['submission']['id'])->siteId($fixture['target']['siteId'])->one();
    $submission->setEnabledForSite([$submission->siteId => false]);
    expect(Craft::$app->getElements()->saveElement($submission))->toBeTrue();

    $edited = workflowEdit($fixture, 'editor', ['fields' => ['summary' => 'Changed after submitting']]);
    expect($edited['entry']['summary'])->toBe('Revised summary');
    $panel = workflowRequest(['target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'inspectSidebar' => true]);
    expect($panel['sidebar'])->toContain('approve-submission');
    $approved = workflowApprove($fixture);
    workflowAssertSuccess($approved);
    expect($approved['submission']['complete'])->toBeTrue();
});

it('does not look for a submission for each nested entry in a form', function() {
    $result = workflowRequest(['fixture' => 'canonical', 'user' => 'publisher', 'context' => ['complexContent' => true], 'inspectBlockForms' => true]);
    expect($result['exception'] ?? null)->toBeNull();
    expect($result['blockForms'])->toBe(1);
    expect($result['blockSubmissionQueries'])->toBe(0);
});

it('lets Craft save a submitted draft from its queue', function(string $user, bool $queue) {
    $fixture = workflowSubmission('draft');
    $result = workflowRequest(['target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'user' => $user, 'alter' => 'resaveDraft', 'queue' => $queue]);
    expect($result['resaved'])->toBe($queue);
    expect(workflowInspect($fixture)['entry']['summary'])->toBe($queue ? 'Replaced by Craft' : 'Revised summary');
})->with([
    'queue run by the editor' => ['editor', true],
    'queue run by someone else' => ['editorTwo', true],
    // Craft also marks an entry this way when someone moves it to another section.
    'the editor' => ['editor', false],
]);

it('allows the editor to edit when draft locking is disabled', function() {
    $fixture = workflowSubmission('draft');
    $result = workflowEdit($fixture, 'editor', ['fields' => ['summary' => 'Unlocked change']], ['lockDraftSubmissions' => false]);
    workflowAssertSuccess($result);
    expect($result['entry']['summary'])->toBe('Unlocked change');
    expect($result['submission']['reviewCount'])->toBe(1);
});

it('allows the editor to edit when the section is no longer enabled', function() {
    $fixture = workflowSubmission('draft');
    $context = ['enabledSections' => []];
    $result = workflowEdit($fixture, 'editor', ['fields' => ['summary' => 'Unlocked change']], $context);
    workflowAssertSuccess($result);
    expect($result['entry']['summary'])->toBe('Unlocked change');
    $forms = workflowRequest(['target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'user' => 'editor', 'context' => $context, 'inspectForms' => true]);
    expect($forms['formStatic']['entry'])->toBeFalse();
});

it('allows the editor to edit once their site has no editor or publisher group', function(string $role) {
    $sites = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true)['sites'];
    $fixture = workflowSubmission('draft');
    $change = ['fields' => ['summary' => 'Unlocked change']];
    $onSecondSite = ['target' => ['siteId' => $sites[1]] + $fixture['target']] + $fixture;

    // Another site's groups make no difference.
    foreach ([$fixture, $onSecondSite] as $draft) {
        expect(workflowEdit($draft, 'editor', $change, ['clearedGroup' => [$role, 1]])['entry']['summary'])->toBe('Revised summary');
    }

    foreach ([$fixture, $onSecondSite] as $i => $draft) {
        $change['fields']['summary'] = "Unlocked change $i";
        $result = workflowEdit($draft, 'editor', $change, ['clearedGroup' => [$role, 0]]);
        workflowAssertSuccess($result);
        expect($result['entry']['summary'])->toBe("Unlocked change $i");
    }

    $forms = workflowRequest(['target' => $fixture['target'], 'siteId' => $sites[0], 'user' => 'editor', 'context' => ['clearedGroup' => [$role, 0]], 'inspectForms' => true]);
    expect($forms['formStatic']['entry'])->toBeFalse();

    // It still needs its approval before it can be published.
    $applied = workflowRequest(['route' => 'elements/apply-draft', 'target' => $fixture['target'], 'siteId' => $sites[0], 'user' => 'canonicalEditor', 'context' => ['clearedGroup' => [$role, 0]]]);
    expect($applied['exception']['class'] ?? null)->toBe(yii\web\ForbiddenHttpException::class);
    expect($applied['draftExists'])->toBeTrue();
})->with(['editor', 'publisher']);

it('lets Craft apply a draft when the section is no longer enabled', function(string $user, bool $requireNotes, bool $isComplete) {
    $fixture = workflowSubmission('draft', author: 'editorTwo');
    $result = workflowApprove($fixture, overrides: ['route' => 'elements/apply-draft', 'user' => $user, 'requireNotes' => $requireNotes, 'context' => ['enabledSections' => []], 'body' => ['workflow-action' => null, 'submissionId' => null, 'workflowReviewId' => null, 'workflowNotes' => '']]);
    workflowAssertSuccess($result);
    expect($result['draftExists'])->toBeFalse();
    expect($result['submission']['complete'])->toBe($isComplete);
})->with([['canonicalEditor', false, false], ['publisher', false, true], ['publisher', true, false]]);

it('keeps the usual approval checks when the section is no longer enabled', function(string $notes, bool $isComplete) {
    $fixture = workflowSubmission('draft');
    $result = workflowMcp('workflow_submissions_approve', ['submissionId' => $fixture['submission']['id'], 'notes' => $notes], 'publisher', ['context' => ['enabledSections' => [], 'publisherNotesRequired' => true]] + $fixture);
    expect($result['submission']['complete'])->toBe($isComplete);
    expect($result['draftExists'])->toBe(!$isComplete);
})->with([['Good to go', true], ['', false]]);

it('does not bypass locking with an unknown action', function() {
    $fixture = workflowSubmission('draft');
    $result = workflowEdit($fixture, 'editor', ['workflow-action' => 'unknown-action', 'fields' => ['summary' => 'Blocked change']]);
    expect($result['entry']['summary'])->toBe('Revised summary');
    expect($result['submission']['reviewCount'])->toBe(1);
});

it('keeps unsaved notes as typed when the entry fails to save', function() {
    $fixture = workflowRequest(['fixture' => 'draft', 'author' => 'editor', 'user' => 'editor']);
    $result = workflowRequest(['route' => 'elements/save-draft', 'target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'user' => 'editor', 'inspectSidebar' => true, 'body' => ['workflow-action' => 'save-submission', 'workflowNotes' => 'Tom & "Jo" café', 'fields' => ['summary' => '']]]);
    expect($result['submission'] ?? null)->toBeNull();
    expect(html_entity_decode($result['sidebar']))->toContain('Tom & "Jo" café');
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

it('leaves the live entry editable after a pending draft is deleted', function() {
    $fixture = workflowSubmission('draft');
    workflowAssertSuccess(workflowRequest(['target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'alter' => 'deleteDraft']));
    $target = array_replace($fixture['target'], ['elementId' => $fixture['target']['canonicalId'], 'draftId' => null]);
    $result = workflowRequest(['target' => $target, 'siteId' => $target['siteId'], 'user' => 'editor', 'inspectForms' => true, 'inspectSidebar' => true]);
    expect($result['exception'] ?? null)->toBeNull();
    expect($result['submission']['pending'])->toBeTrue();
    expect($result['formStatic']['canonical'])->toBeFalse();
    expect($result['sidebar'])->not->toContain('data-value="revoke-submission"');
    expect($result['sidebar'])->toContain('workflow-history-info');
});

it('keeps a rejection in the history of its live entry once the draft is published', function(string $user) {
    $rejected = workflowAction(workflowSubmission('cp'), 'reject-submission', overrides: ['body' => ['workflowNotes' => 'Needs a source']]);
    workflowAssertSuccess($rejected);
    $target = $rejected['target'];
    workflowAssertSuccess(workflowRequest(['route' => 'elements/apply-draft', 'target' => $target, 'siteId' => $target['siteId'], 'user' => 'publisher']));
    $target = array_replace($target, ['elementId' => $target['canonicalId'], 'draftId' => null]);
    $result = workflowRequest(['target' => $target, 'siteId' => $target['siteId'], 'user' => $user, 'inspectForms' => true, 'inspectSidebar' => true]);
    expect($result['exception'] ?? null)->toBeNull();
    expect($result['sidebar'])->toContain('Needs a source')->not->toContain('name="submissionId"');
    expect($result['submission']['complete'])->toBeFalse();
})->with(['editor', 'canonicalEditor', 'publisher']);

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

it('lets a publisher edit a pending draft on the site it was submitted from', function(int $site) {
    $fixture = workflowSubmission('draft', $site);
    expect($fixture['localizations'])->toHaveCount(2);

    $edit = ['route' => 'elements/save-draft', 'target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'body' => ['fields' => ['summary' => 'Edited while pending']]];
    workflowAssertDenied(workflowRequest(['user' => 'editor'] + $edit));
    workflowAssertSuccess(workflowRequest(['user' => 'publisher'] + $edit));
    expect(workflowInspect($fixture)['entry']['summary'])->toBe('Edited while pending');
})->with(['primary site' => [0], 'secondary site' => [1]]);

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
