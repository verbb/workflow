<?php

it('submits ordinary HTML front-end forms', function(int $site) {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $result = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'json' => false, 'user' => 'editor', 'siteId' => $f['sites'][$site], 'body' => ['workflow-action' => 'save-submission']]);
    workflowAssertSuccess($result);
    expect($result['submission']['pending'])->toBeTrue();
    expect($result['submission']['reviewCount'])->toBe(1);
    expect($result['draftExists'])->toBeTrue();
    expect($result['redirect'])->toBeString();
})->with([0, 1]);

it('uses the current site for front-end forms without a site', function() {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $result = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'json' => false, 'user' => 'editor', 'siteId' => $f['sites'][1], 'body' => ['siteId' => null, 'workflow-action' => 'save-submission', 'fields' => ['summary' => 'Submitted content', 'localizedSummary' => 'French only']]]);
    workflowAssertSuccess($result);
    expect($result['submission']['pending'])->toBeTrue();
    $entry = fn(int $siteId) => craft\elements\Entry::find()->id($result['target']['elementId'])->drafts(null)->siteId($siteId)->status(null)->one();
    expect($entry($f['sites'][1])->getFieldValue('localizedSummary'))->toBe('French only');
});

it('still uses the primary site for a front-end form when the section is not on the current site', function() {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $title = 'Primary site only ' . bin2hex(random_bytes(5));
    $result = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'json' => false, 'user' => 'editor', 'siteId' => $f['sites'][1], 'context' => ['primarySiteOnly' => true], 'body' => ['title' => $title, 'siteId' => null, 'workflow-action' => 'save-submission', 'fields' => ['summary' => 'Submitted content']]]);
    workflowAssertSuccess($result);
    $entry = craft\elements\Entry::find()->title($title)->drafts(null)->siteId($f['sites'][0])->status(null)->one();
    expect($entry->getFieldValue('summary'))->toBe('Submitted content');
    expect(verbb\workflow\elements\Submission::find()->ownerId($entry->getCanonicalId())->ownerSiteId($f['sites'][0])->siteId($f['sites'][0])->exists())->toBeTrue();
});

it('allows explicitly configured self approval', function(array $context) {
    $fixture = workflowSubmission('draft', author: 'selfPublisher', context: $context);
    $result = workflowApprove($fixture, overrides: ['user' => 'selfPublisher']);
    workflowAssertSuccess($result);
    expect($result['submission']['complete'])->toBeTrue();
})->with([[['selfApprovalGroup' => true]], [['selfApprovalEvent' => true]]]);

it('honours different publisher groups on different sites', function() {
    $fixture = workflowSubmission('draft', 1, context: ['separateSitePublisher' => true]);
    $denied = workflowApprove($fixture);
    expect($denied['submission']['reviewCount'])->toBe(1);
    $allowed = workflowApprove($fixture, overrides: ['user' => 'secondaryPublisher']);
    workflowAssertSuccess($allowed);
    expect($allowed['submission']['complete'])->toBeTrue();
});

it('does not allow a publisher to edit a site without Craft site permission', function() {
    $fixture = workflowSubmission('draft');
    $result = workflowApprove($fixture, overrides: ['user' => 'secondaryPublisher']);
    expect($result['submission']['reviewCount'])->toBe(1);
    expect($result['canonical'])->toBe($fixture['canonical']);
});

it('does not accept anonymous approvals', function() {
    $fixture = workflowSubmission('draft');
    $result = workflowApprove($fixture, overrides: ['user' => 'guest']);
    expect($result['submission']['reviewCount'])->toBe(1);
    expect($result['canonical'])->toBe($fixture['canonical']);
});

it('asks for required notes on the submission page and index', function() {
    $fixture = workflowSubmission('draft');
    $context = ['publisherNotesRequired' => true];
    $page = workflowRequest(['route' => 'workflow/submissions/edit', 'params' => ['submissionId' => $fixture['submission']['id']], 'context' => $context, 'json' => false, 'renderResponse' => true]);
    expect($page['html'])->toContain('name="workflowNotes"');
    $missing = workflowStatus($fixture, overrides: ['context' => $context, 'body' => ['workflowNotes' => ''], 'reopenSubmission' => true]);
    expect($missing['exception'] ?? null)->toBeNull();
    expect($missing['submission']['reviewCount'])->toBe(1);
    // The page that comes back has to keep the chosen status, or saving it again does nothing.
    expect($missing['page'])->toContain('Notes are required');
    expect($missing['page'])->toMatch('/name="status" value="approved"/');
    $bulk = workflowBulk([$fixture], 'approved', context: $context);
    expect($bulk['response']['message'])->toBe('Notes are required to approve. Open each submission to add them.');
    expect(workflowInspect($fixture)['submission']['reviewCount'])->toBe(1);
    $approved = workflowStatus($fixture, overrides: ['context' => $context]);
    workflowAssertSuccess($approved);
    expect($approved['submission']['complete'])->toBeTrue();
});

it('copies a front-end submission to every site', function() {
    $sites = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true)['sites'];
    $title = 'Every site ' . bin2hex(random_bytes(5));
    workflowAssertSuccess(workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'user' => 'editor', 'body' => ['workflow-action' => 'save-submission', 'title' => $title, 'enabled' => true, 'fields' => ['summary' => 'Shared text', 'localizedSummary' => 'Translated text']]]));
    $drafts = craft\elements\Entry::find()->title($title)->siteId($sites)->drafts()->status(null)->all();
    expect($drafts)->toHaveCount(2);
    foreach ($drafts as $draft) {
        expect((string)$draft->getFieldValue('summary'))->toBe('Shared text');
        expect((string)$draft->getFieldValue('localizedSummary'))->toBe('Translated text');
    }
});

it('keeps a cleared field blank on every site of a front-end submission', function() {
    $sites = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true)['sites'];
    $title = 'Cleared ' . bin2hex(random_bytes(5));
    $uid = craft\helpers\StringHelper::UUID();
    $submit = fn(string $title, string $quantity) => workflowAssertSuccess(workflowRequest(['context' => ['numberField' => $uid], 'route' => 'workflow/elements/save-entry', 'cp' => false, 'user' => 'editor', 'body' => ['workflow-action' => 'save-submission', 'title' => $title, 'enabled' => true, 'fields' => ['summary' => 'Shared text', 'quantity' => $quantity]]]));
    $values = fn(string $title) => array_map(fn($content) => json_decode($content, true)[$uid] ?? null, (new craft\db\Query())->select('content')->from(craft\db\Table::ELEMENTS_SITES)->where(['title' => $title, 'siteId' => $sites])->column());
    $submit($title, '');
    expect($values($title))->toBe([null, null]);
    $submit($title . ' filled in', '7');
    expect($values($title . ' filled in'))->toBe([7, 7]);
});

it('requires editor notes when creating submissions', function() {
    $result = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'user' => 'editor', 'context' => ['editorNotesRequired' => true], 'body' => ['workflow-action' => 'save-submission', 'workflowNotes' => '']]);
    expect($result['exception'] ?? $result['error'])->not->toBeNull();
    expect($result['submission'] ?? null)->toBeNull();
});

it('uses the notes setting of the entry site rather than the current site', function() {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    // Notes are only required on the primary site, which is always the current one in the control panel.
    $context = ['editorNotesRequired' => true];
    foreach ([0 => false, 1 => true] as $site => $allowed) {
        $fixture = workflowRequest(['fixture' => 'draft', 'author' => 'editor', 'user' => 'editor', 'siteId' => $f['sites'][$site]]);
        $result = workflowRequest(['route' => 'elements/save-draft', 'target' => $fixture['target'], 'siteId' => $f['sites'][$site], 'currentSiteId' => $f['sites'][0], 'user' => 'editor', 'context' => $context, 'body' => ['workflow-action' => 'save-submission', 'workflowNotes' => '']]);
        expect(isset($result['submission']))->toBe($allowed);
    }
});

it('refuses new submissions in disabled sections', function() {
    $result = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'user' => 'editor', 'context' => ['enabledSections' => []], 'body' => ['workflow-action' => 'save-submission']]);
    expect($result['submission'] ?? null)->toBeNull();
});

it('updates mixed selections through the Craft bulk action', function() {
    $own = workflowSubmission('draft', author: 'selfPublisher');
    $other = workflowSubmission('draft');
    $result = workflowBulk([$own, $other], 'approved', 'selfPublisher');
    expect($result['exception'] ?? null)->toBeNull();
    expect($result['httpStatus'])->toBe(200);
    expect($result['response']['message'])->toBe('Status updated, with some failures due to validation errors.');
    expect(workflowInspect($own)['submission']['pending'])->toBeTrue();
    expect(workflowInspect($other)['submission']['complete'])->toBeTrue();
});

it('reports failure when every bulk item is unauthorized', function() {
    $fixture = workflowSubmission('draft');
    $result = workflowBulk([$fixture], 'approved', 'outsider');
    expect($result['response']['success'] ?? false)->toBeFalse();
    expect(workflowInspect($fixture)['submission']['reviewCount'])->toBe(1);
});

it('carries on with a bulk approval after one submission fails validation', function() {
    // The index returns the newest first, so the invalid submission comes between the other two.
    $last = workflowSubmission('draft');
    $invalid = workflowSubmission('draft');
    $first = workflowSubmission('draft');
    workflowAssertSuccess(workflowRequest(['target' => $invalid['target'], 'siteId' => $invalid['target']['siteId'], 'alter' => 'invalid']));
    $result = workflowBulk([$last, $invalid, $first], 'approved');
    expect($result['exception'] ?? null)->toBeNull();
    expect($result['response']['message'])->toBe('Status updated, with some failures due to validation errors.');
    expect(workflowInspect($invalid)['submission']['pending'])->toBeTrue();
    expect(workflowInspect($first)['submission']['complete'])->toBeTrue();
    expect(workflowInspect($last)['submission']['complete'])->toBeTrue();
});

it('rejects unsupported bulk statuses', function() {
    $fixture = workflowSubmission('draft');
    $result = workflowBulk([$fixture], 'not-a-status');
    expect($result['exception']['class'] ?? null)->toBe(yii\web\BadRequestHttpException::class);
    expect(workflowInspect($fixture)['submission']['reviewCount'])->toBe(1);
});

it('does not publish a draft through another site while it awaits approval', function(string $user, array $body) {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $fixture = workflowSubmission('draft');
    $result = workflowRequest(['route' => 'elements/apply-draft', 'target' => $fixture['target'], 'siteId' => $f['sites'][1], 'user' => $user, 'body' => $body]);

    expect($result['exception']['class'] ?? null)->toBe(yii\web\ConflictHttpException::class);
    expect($result['exception']['message'])->toContain('is still awaiting approval');

    $after = workflowInspect($fixture);
    expect($after['draftExists'])->toBeTrue();
    expect($after['canonical'])->toBe($fixture['canonical']);
    expect($after['submission']['pending'])->toBeTrue();

    // It can still be approved on the site it was submitted on.
    workflowAssertSuccess(workflowApprove($fixture));
    expect(workflowInspect($fixture)['canonical']['summary'])->toBe('Revised summary');
})->with([
    'someone without a Workflow role' => ['canonicalEditor', []],
    'an admin' => ['admin', []],
]);

it('does not approve a submission through another site', function(string $user) {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $fixture = workflowSubmission('draft');
    $result = workflowRequest(['route' => 'elements/apply-draft', 'target' => $fixture['target'], 'siteId' => $f['sites'][1], 'user' => $user, 'body' => ['workflow-action' => 'approve-submission']]);

    expect($result['response']['errors'] ?? [])->not->toBeEmpty();

    $after = workflowInspect($fixture);
    expect($after['draftExists'])->toBeTrue();
    expect($after['canonical'])->toBe($fixture['canonical']);
    expect($after['submission']['pending'])->toBeTrue();
})->with(['canonicalEditor', 'publisher']);

it('publishes a draft that isn’t awaiting approval through any site', function() {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $fixture = workflowRequest(['fixture' => 'draft', 'siteId' => $f['sites'][0], 'user' => 'editor', 'author' => 'editor']);
    $result = workflowRequest(['route' => 'elements/apply-draft', 'target' => $fixture['target'], 'siteId' => $f['sites'][1], 'user' => 'admin']);
    workflowAssertSuccess($result);
    expect($result['canonical']['summary'])->toBe('Revised summary');
});

it('offers bulk statuses for the site the index is showing', function(int $site, bool $offered) {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $result = workflowRequest(['route' => 'element-indexes/get-elements', 'user' => 'secondaryPublisher', 'currentSiteId' => $f['sites'][0], 'context' => ['separateSitePublisher' => true], 'body' => ['elementType' => verbb\workflow\elements\Submission::class, 'source' => '*', 'context' => 'index', 'viewState' => ['mode' => 'table', 'static' => false], 'criteria' => ['siteId' => $f['sites'][$site], 'status' => null]]]);
    expect($result['exception'] ?? null)->toBeNull();
    $trigger = array_values(array_filter($result['actions'], fn($action) => $action['type'] === verbb\workflow\elements\actions\SetStatus::class))[0]['trigger'];
    expect(str_contains($trigger, 'data-value="approved"'))->toBe($offered);
})->with([[1, true], [0, false]]);

it('leaves other entries saved in the same request out of the action', function() {
    $other = workflowRequest(['fixture' => 'canonical', 'user' => 'publisher'])['target'];
    $draft = workflowRequest(['fixture' => 'draft', 'author' => 'selfPublisher', 'user' => 'selfPublisher']);
    $submitted = workflowRequest(['route' => 'elements/save-draft', 'target' => $draft['target'], 'siteId' => $draft['target']['siteId'], 'user' => 'selfPublisher', 'saveOther' => $other, 'body' => ['workflow-action' => 'save-submission']]);
    workflowAssertSuccess($submitted);
    expect($submitted['otherSaved'])->toBeTrue();
    expect($submitted['submission']['status'])->toBe('pending');
    expect(verbb\workflow\elements\Submission::find()->ownerId($other['elementId'])->siteId('*')->status(null)->exists())->toBeFalse();

    $approved = workflowApprove($submitted, overrides: ['saveOther' => $other]);
    workflowAssertSuccess($approved);
    expect($approved['otherSaved'])->toBeTrue();
    expect($approved['submission']['complete'])->toBeTrue();
    expect($approved['canonical']['summary'])->toBe('Revised summary');
});

it('still submits and rejects an entry when another one is saved before it', function() {
    $other = workflowRequest(['fixture' => 'canonical', 'user' => 'publisher'])['target'];
    $draft = workflowRequest(['fixture' => 'draft', 'author' => 'editor', 'user' => 'editor']);
    $before = ['saveOther' => $other, 'saveOtherBefore' => true];
    $submitted = workflowRequest(['route' => 'elements/save-draft', 'target' => $draft['target'], 'siteId' => $draft['target']['siteId'], 'user' => 'editor', 'body' => ['workflow-action' => 'save-submission']] + $before);
    workflowAssertSuccess($submitted);
    expect($submitted['submission']['status'])->toBe('pending');
    $rejected = workflowAction($submitted, 'reject-submission', overrides: $before);
    workflowAssertSuccess($rejected);
    expect($rejected['submission']['status'])->toBe('rejected');
});

it('submits the posted entry when another one cannot be saved before it', function() {
    $other = workflowRequest(['fixture' => 'canonical', 'user' => 'publisher'])['target'];
    $draft = workflowRequest(['fixture' => 'draft', 'author' => 'selfPublisher', 'user' => 'selfPublisher']);
    $submitted = workflowRequest(['route' => 'elements/save-draft', 'target' => $draft['target'], 'siteId' => $draft['target']['siteId'], 'user' => 'selfPublisher', 'saveOther' => $other, 'saveOtherBefore' => true, 'saveOtherSummary' => '', 'body' => ['workflow-action' => 'save-submission']]);
    workflowAssertSuccess($submitted);
    expect($submitted['otherSaved'])->toBeFalse();
    expect($submitted['submission']['status'])->toBe('pending');
});

it('submits the posted draft when its live entry is saved in the same request', function(bool $before) {
    $draft = workflowRequest(['fixture' => 'draft', 'author' => 'selfPublisher', 'user' => 'selfPublisher']);
    $live = ['elementId' => $draft['target']['canonicalId']];
    $submitted = workflowRequest(['route' => 'elements/save-draft', 'target' => $draft['target'], 'siteId' => $draft['target']['siteId'], 'user' => 'selfPublisher', 'saveOther' => $live, 'saveOtherBefore' => $before, 'body' => ['workflow-action' => 'save-submission']]);
    workflowAssertSuccess($submitted);
    expect($submitted['otherSaved'])->toBeTrue();
    $submissions = verbb\workflow\elements\Submission::find()->ownerId($live['elementId'])->siteId($draft['target']['siteId'])->status(null);
    expect((int)(clone $submissions)->count())->toBe(1);
    expect($submissions->ownerDraftId($draft['target']['draftId'])->exists())->toBeTrue();
})->with(['before the draft' => true, 'after the draft' => false]);

it('refuses an action on a draft that someone else has already dealt with', function(string $action, string $user, string $how) {
    $fixture = workflowSubmission('draft');
    if ($how === 'deleted') {
        workflowAssertSuccess(workflowRequest(['target' => $fixture['target'], 'alter' => 'deleteDraft']));
    } elseif ($how === 'deleted for its site') {
        // Craft only leaves it this way in sections where people choose the sites
        craft\helpers\Db::delete('{{%elements_sites}}', ['elementId' => $fixture['target']['elementId'], 'siteId' => $fixture['target']['siteId']]);
    } else {
        workflowAssertSuccess(workflowApprove($fixture));
    }
    $drafts = fn() => craft\elements\Entry::find()->draftOf($fixture['target']['canonicalId'])->provisionalDrafts(null)->siteId('*')->unique()->status(null)->ids();
    $before = $drafts();
    expect($before)->toHaveCount($how === 'deleted for its site' ? 1 : 0);
    expect(craft\elements\Entry::find()->draftId($fixture['target']['draftId'])->siteId($fixture['target']['siteId'])->status(null)->exists())->toBeFalse();

    // A slideout that was already open still posts the draft
    $stale = workflowRequest(['route' => 'elements/save-draft', 'target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'user' => $user, 'body' => ['workflow-action' => $action, 'submissionId' => $fixture['submission']['id'], 'workflowReviewId' => $fixture['submission']['reviewId'], 'workflowNotes' => 'Too late']]);
    expect(json_encode($stale['json'] ?? $stale))->toContain($how === 'approved' ? 'This submission changed before the action could be completed.' : 'You are not allowed to perform this Workflow action.');
    expect($drafts())->toBe($before);
    expect($stale['submission']['status'])->toBe($how === 'approved' ? 'approved' : 'pending');
})->with([
    'reject' => ['reject-submission', 'publisher'],
    'revoke' => ['revoke-submission', 'editor'],
])->with(['approved', 'deleted', 'deleted for its site']);

it('submits a new entry from a front-end form that posts another entry ID', function() {
    $other = workflowRequest(['fixture' => 'canonical', 'user' => 'publisher'])['target'];
    $result = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'user' => 'editor', 'body' => ['workflow-action' => 'save-submission', 'entryId' => $other['elementId']]]);
    workflowAssertSuccess($result);
    expect($result['submission']['pending'])->toBeTrue();
});

it('submits a new entry that is made again after it fails to save', function() {
    $result = workflowRequest(['submitNewTwice' => true, 'user' => 'selfPublisher']);
    expect($result['newSaved'])->toBe([false, true]);
    expect($result['submission']['status'])->toBe('pending');
});

it('submits a front-end form when another entry cannot be saved before it', function() {
    $other = workflowRequest(['fixture' => 'canonical', 'user' => 'publisher'])['target'];
    $result = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'user' => 'selfPublisher', 'saveOther' => $other, 'saveOtherBefore' => true, 'saveOtherSummary' => '', 'body' => ['workflow-action' => 'save-submission']]);
    workflowAssertSuccess($result);
    expect($result['otherSaved'])->toBeFalse();
    expect($result['submission']['pending'])->toBeTrue();
});

it('leaves an entry saved after a refused front-end form out of the action', function() {
    $other = workflowRequest(['fixture' => 'canonical', 'user' => 'publisher'])['target'];
    $result = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'user' => 'selfPublisher', 'saveAfterFailure' => $other, 'body' => ['workflow-action' => 'save-submission', 'fields' => ['summary' => '']]]);
    expect($result['exception']['message'] ?? null)->toContain('Summary');
    expect($result['savedAfterFailure'])->toBeTrue();
    expect(verbb\workflow\elements\Submission::find()->ownerId($other['elementId'])->siteId('*')->status(null)->exists())->toBeFalse();
});

it('submits a new entry from a site controller that posts another entry ID', function(bool $updateFirst) {
    $other = workflowRequest(['fixture' => 'canonical', 'user' => 'publisher'])['target'];
    $result = workflowRequest(['submitReplyTo' => $other['elementId'], 'user' => 'selfPublisher', 'updateFirst' => $updateFirst]);
    expect($result['updatedFirst'] ?? null)->toBe($updateFirst ? false : null);
    expect($result['submission']['status'])->toBe('pending');
})->with(['on its own' => false, 'after an update that is refused' => true]);

it('approves one submission for each entry in a bulk action', function() {
    $first = workflowSubmission('draft');
    workflowAssertSuccess(workflowEdit($first, 'publisher', ['title' => 'Title from the first draft']));
    $created = workflowRequest(['target' => $first['target'], 'alter' => 'siblingDraft']);
    $second = workflowRequest(['target' => $created['siblingTarget'], 'route' => 'elements/save-draft', 'user' => 'editor', 'body' => ['workflow-action' => 'save-submission', 'fields' => ['summary' => 'Summary from the second draft']]]);
    $other = workflowSubmission('draft');
    $result = workflowBulk([$first, $second, $other], 'approved', overrides: ['endRequest' => true]);
    expect($result['exception'] ?? null)->toBeNull();
    expect($result['response']['message'])->toBe('Some entries have more than one submission. Approve again to publish the next one.');
    expect(workflowInspect($other)['submission']['complete'])->toBeTrue();
    $pending = array_values(array_filter([$first, $second], fn($fixture) => workflowInspect($fixture)['submission']['pending']));
    expect($pending)->toHaveCount(1);
    expect(workflowInspect($pending[0])['draftExists'])->toBeTrue();

    $result = workflowBulk($pending, 'approved', overrides: ['endRequest' => true]);
    expect($result['response']['message'])->toBe('Status updated.');
    $canonical = workflowInspect($first)['canonical'];
    expect($canonical['title'])->toBe('Title from the first draft');
    expect($canonical['summary'])->toBe('Summary from the second draft');
});

it('says in Preview why its button was refused', function() {
    $fixture = workflowSubmission('cp');
    // Craft's Preview asks for the fields again after a refusal, and only then with `prevalidate`.
    $refresh = fn(string $user, bool $requireNotes, bool $prevalidate = true, array $context = []) => workflowRequest([
        'context' => $context,
        'route' => 'elements/update-field-layout',
        'target' => $fixture['target'],
        'siteId' => $fixture['target']['siteId'],
        'user' => $user,
        'requireNotes' => $requireNotes,
        'body' => ['action' => 'elements/update-field-layout', 'prevalidate' => $prevalidate],
    ]);
    $notes = 'Notes are required to approve. Close Preview to add them.';
    $locked = 'Unable to edit entry once it has been submitted for review.';

    $publisher = $refresh('publisher', true);
    workflowAssertSuccess($publisher);
    expect($publisher['bodyHtml'])->toContain($notes);
    expect($refresh('publisher', true, false)['bodyHtml'])->not->toContain($notes);
    expect($refresh('publisher', false)['bodyHtml'])->not->toContain('displayError');
    expect($refresh('editor', true)['bodyHtml'])->toContain($locked)->not->toContain($notes);
    // Without the lock, an editor's button only saves the draft, so Workflow didn't refuse it.
    expect($refresh('editor', true, context: ['lockDraftSubmissions' => false])['bodyHtml'])->not->toContain('displayError');
});

it('says in Preview why shared content was refused on another site', function() {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $fixture = workflowSubmission('cp');
    $refresh = fn(string $user, array $fields) => workflowRequest([
        'route' => 'elements/update-field-layout',
        'target' => $fixture['target'],
        'siteId' => $f['sites'][1],
        'user' => $user,
        'body' => ['action' => 'elements/update-field-layout', 'prevalidate' => true, 'fields' => $fields],
    ])['bodyHtml'];
    $message = 'Unable to edit content shared with';

    expect($refresh('editor', ['summary' => 'Changed in Preview']))->toContain($message);
    expect($refresh('editor', ['localizedSummary' => 'Changed in Preview']))->not->toContain('displayError');
    expect($refresh('publisher', ['summary' => 'Changed in Preview']))->not->toContain('displayError');
});

it('refuses a decision from Preview once someone else has made one', function() {
    // Craft's Preview has the editor's content, but not the sidebar that the Workflow panel is in.
    $preview = function(array $fixture): array {
        $page = workflowRequest(['route' => 'elements/edit', 'target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'user' => 'publisher', 'editorContent' => true]);
        preg_match_all('/name="(submissionId|workflowReviewId)" value="(\d+)"/', $page['editorContent'], $matches);

        return array_combine($matches[1], $matches[2]);
    };
    $post = fn(array $fixture, string $route, array $body, bool $requireNotes = false) => workflowRequest([
        'route' => $route,
        'target' => $fixture['target'],
        'siteId' => $fixture['target']['siteId'],
        'user' => 'publisher',
        'requireNotes' => $requireNotes,
        'body' => $body + ['action' => $route],
    ]);
    $refresh = ['prevalidate' => true];
    $changed = 'This submission changed before the action could be completed.';

    $fixture = workflowSubmission('cp');
    $inputs = $preview($fixture);
    expect($inputs)->toEqual(['submissionId' => $fixture['submission']['id'], 'workflowReviewId' => $fixture['submission']['reviewId']]);
    expect($post($fixture, 'elements/update-field-layout', $inputs + $refresh)['bodyHtml'])->not->toContain('displayError');

    $rejected = workflowAction($fixture, 'reject-submission', 'admin');
    workflowAssertSuccess($rejected);
    $refused = $post($fixture, 'elements/apply-draft', $inputs);
    expect($refused['exception']['class'] ?? null)->toBe(yii\web\ConflictHttpException::class);
    expect(workflowInspect($fixture)['draftExists'])->toBeTrue();
    expect($post($fixture, 'elements/update-field-layout', $inputs + $refresh)['bodyHtml'])->toContain($changed);

    // Nothing in the way, with notes from the panel.
    $fixture = workflowSubmission('cp');
    $inputs = $preview($fixture) + ['workflowNotes' => 'Checked in Preview'];
    expect($post($fixture, 'elements/update-field-layout', $inputs + $refresh, true)['bodyHtml'])->not->toContain('displayError');
    $approved = $post($fixture, 'elements/apply-draft', $inputs, true);
    workflowAssertSuccess($approved);
    expect($approved['submission']['status'])->toBe('approved');
    expect($approved['history'][0]['notes'])->toBe('Checked in Preview');
});
