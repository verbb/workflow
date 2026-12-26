<?php

it('completes an ordered review cycle before publication', function(string $kind, int $stages) {
    $fixture = workflowSubmission($kind, context: ['reviewStages' => $stages]);
    expect($fixture['nextReviewer'])->toBe('reviewersOne');
    foreach (array_slice(['reviewerOne', 'reviewerTwo'], 0, $stages) as $index => $user) {
        $fixture = workflowAction($fixture, 'approve-review', $user);
        workflowAssertSuccess($fixture);
        expect($fixture['submission']['pending'])->toBeTrue();
        expect($fixture['submission']['complete'])->toBeFalse();
        expect($fixture['history'][0]['role'])->toBe('reviewer');
        expect($fixture['submission']['reviewCount'])->toBe($index + 2);
        expect($fixture['nextReviewer'])->toBe($index + 1 < $stages ? 'reviewersTwo' : null);
    }
    $published = workflowApprove($fixture);
    workflowAssertSuccess($published);
    expect($published['submission']['complete'])->toBeTrue();
    expect($published['submission']['reviewCount'])->toBe($stages + 2);
    expect($published['canonical']['enabled'])->toBeTrue();
})->with(['frontend', 'draft', 'canonical'])->with([1, 2]);

it('only allows the current reviewer to record the next review', function(string $user) {
    $fixture = workflowSubmission('draft', context: ['reviewStages' => 2]);
    $result = workflowAction($fixture, 'approve-review', $user);
    expect($result['submission']['reviewCount'])->toBe(1);
    expect($result['nextReviewer'])->toBe('reviewersOne');
    expect($result['canonical'])->toBe($fixture['canonical']);
})->with(['reviewerTwo', 'editor', 'outsider']);

it('cannot approve the same reviewer stage twice', function() {
    $fixture = workflowSubmission('draft', context: ['reviewStages' => 2]);
    $first = workflowAction($fixture, 'approve-review', 'reviewerOne');
    workflowAssertSuccess($first);
    $duplicate = workflowAction($first, 'approve-review', 'reviewerOne');
    expect($duplicate['submission']['reviewCount'])->toBe(2);
    expect($duplicate['nextReviewer'])->toBe('reviewersTwo');
});

it('keeps the publisher panel for editors who also publish after a reviewer approves', function() {
    $fixture = workflowSubmission('draft', context: ['reviewStages' => 1]);
    workflowAssertSuccess(workflowAction($fixture, 'approve-review', 'reviewerOne'));
    $result = workflowRequest(['target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'user' => 'selfPublisher', 'context' => $fixture['context'], 'inspectSidebar' => true]);
    expect($result['sidebar'])->toContain('approve-submission');
    expect($result['sidebar'])->not->toContain('data-value="revoke-submission"');
});

it('shows the reviewer panel to editors in the second reviewer group when it is their turn', function() {
    $fixture = workflowSubmission('draft', context: ['reviewStages' => 2]);
    workflowAssertSuccess(workflowAction($fixture, 'approve-review', 'reviewerOne'));
    workflowWithUsers(['reviewerTwo' => ['groups' => ['editors', 'reviewersTwo']]], function() use ($fixture) {
        $result = workflowRequest(['target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'user' => 'reviewerTwo', 'context' => $fixture['context'], 'inspectSidebar' => true]);
        expect($result['sidebar'])->toContain('approve-review');
        expect($result['sidebar'])->not->toContain('data-value="revoke-submission"');
    });
});

it('restarts review after rejection and resubmission', function(string $action, string $user) {
    $fixture = workflowSubmission('draft', context: ['reviewStages' => 2]);
    $rejected = workflowAction($fixture, $action, $user);
    workflowAssertSuccess($rejected);
    expect($rejected['submission']['pending'])->toBeFalse();
    expect($rejected['submission']['complete'])->toBeFalse();
    expect($rejected['canonical']['summary'])->toBe('Original summary');
    $resubmitted = workflowResubmit($rejected, overrides: ['body' => ['fields' => ['summary' => 'Corrected submission']]]);
    workflowAssertSuccess($resubmitted);
    expect($resubmitted['submission']['id'])->toBe($fixture['submission']['id']);
    expect($resubmitted['submission']['reviewCount'])->toBe(3);
    expect($resubmitted['nextReviewer'])->toBe('reviewersOne');
    expect($resubmitted['history'][0]['data']['fields'])->not->toBe($resubmitted['history'][1]['data']['fields']);
    expect($resubmitted['history'][1]['status'])->toBe('rejected');
    $approved = workflowApprove($resubmitted);
    workflowAssertSuccess($approved);
    expect($approved['canonical']['summary'])->toBe('Corrected submission');
})->with([['reject-review', 'reviewerOne'], ['reject-submission', 'publisher']]);

it('lets a publisher apply a rejected draft with the native action', function() {
    $rejected = workflowAction(workflowSubmission('draft'), 'reject-submission');
    workflowAssertSuccess($rejected);
    // The rejected draft's page still posts its latest review.
    $body = ['submissionId' => $rejected['submission']['id'], 'workflowReviewId' => $rejected['submission']['reviewId']];
    $stale = workflowRequest(['route' => 'elements/apply-draft', 'target' => $rejected['target'], 'siteId' => $rejected['target']['siteId'], 'user' => 'publisher', 'body' => array_replace($body, ['workflowReviewId' => $rejected['submission']['reviewId'] - 1])]);
    expect($stale['exception']['class'] ?? null)->toBe(yii\web\ConflictHttpException::class);
    $result = workflowRequest(['route' => 'elements/apply-draft', 'target' => $rejected['target'], 'siteId' => $rejected['target']['siteId'], 'user' => 'publisher', 'body' => $body]);
    workflowAssertSuccess($result);
    expect($result['canonical']['summary'])->toBe('Revised summary');
});

it('lets an editor revoke and create a new submission', function(string $kind) {
    $fixture = workflowSubmission($kind);
    $revoked = workflowAction($fixture, 'revoke-submission', $kind === 'canonical' ? 'canonicalEditor' : 'editor');
    workflowAssertSuccess($revoked);
    expect($revoked['submission']['complete'])->toBeTrue();
    expect($revoked['submission']['status'])->toBe('revoked');
    $resubmitted = workflowResubmit($revoked, $kind === 'canonical' ? 'canonicalEditor' : 'editor', ['body' => ['submissionId' => null, 'workflowReviewId' => null]]);
    workflowAssertSuccess($resubmitted);
    expect($resubmitted['submission']['id'])->not->toBe($fixture['submission']['id']);
    expect($resubmitted['submissionCount'])->toBe(2);
    expect($resubmitted['submission']['reviewCount'])->toBe(1);
})->with(['frontend', 'draft', 'canonical']);

it('does not let another editor resubmit rejected content', function() {
    $fixture = workflowSubmission('draft');
    $rejected = workflowAction($fixture, 'reject-submission');
    workflowAssertSuccess($rejected);
    $result = workflowResubmit($rejected, 'editorTwo');
    expect($result['submission']['status'])->toBe('rejected');
    expect($result['submission']['reviewCount'])->toBe(2);
});

it('can approve without applying content through a registered action', function() {
    $fixture = workflowSubmission('draft', context: ['approveOnly' => true]);
    $approved = workflowAction($fixture, 'approve-only-submission');
    workflowAssertSuccess($approved);
    expect($approved['submission']['complete'])->toBeTrue();
    expect($approved['submission']['status'])->toBe('approved');
    expect($approved['draftExists'])->toBeTrue();
    expect($approved['canonical']['summary'])->toBe('Original summary');
});

it('leaves an action without a menu item out of the menu', function() {
    // The panel lists what the person looking at it can do
    $labels = function(array $context) {
        $menu = workflowInspect(workflowSubmission('draft', context: $context))['menu'];
        expect(array_is_list($menu))->toBeTrue();
        return array_map(fn(array $item) => $item['label'] ?? null, $menu);
    };
    $before = $labels(['approveOnly' => true]);
    expect($before)->not->toBeEmpty();
    expect($labels(['approveOnly' => true, 'hiddenAction' => true]))->toBe($before);
});

it('rejects duplicate pending submissions', function(string $kind) {
    $fixture = workflowSubmission($kind);
    $duplicate = workflowResubmit($fixture, $kind === 'canonical' ? 'canonicalEditor' : 'editor', ['body' => ['submissionId' => null, 'workflowReviewId' => null]]);
    expect($duplicate['submissionCount'])->toBe(1);
    expect($duplicate['submission']['reviewCount'])->toBe(1);
})->with(['frontend', 'draft', 'canonical']);

it('finishes submissions made before 3.0.6 after upgrading', function(string $status) {
    $fixture = workflowSubmission('draft');
    if ($status === 'rejected') {
        $fixture = workflowAction($fixture, 'reject-submission');
        workflowAssertSuccess($fixture);
    }
    // These versions stored the ID of the draft's own element.
    $draftElementId = (int)(new craft\db\Query())->select('id')->from('{{%elements}}')->where(['draftId' => $fixture['target']['draftId']])->scalar();
    expect($draftElementId)->not->toBe($fixture['target']['canonicalId']);
    craft\helpers\Db::update('{{%workflow_reviews}}', ['elementId' => $draftElementId], ['submissionId' => $fixture['submission']['id']]);
    $stuck = $status === 'rejected' ? workflowResubmit($fixture) : workflowApprove($fixture);
    expect($stuck['submission']['status'])->toBe($status);

    ob_start();
    foreach (glob(Craft::getAlias('@verbb/workflow/migrations/*_review_element_id.php')) as $file) {
        $class = 'verbb\\workflow\\migrations\\' . basename($file, '.php');
        expect((new $class())->safeUp())->toBeTrue();
        expect((new $class())->safeUp())->toBeTrue();
    }
    ob_end_clean();

    if ($status === 'rejected') {
        $fixture = workflowResubmit($fixture);
        workflowAssertSuccess($fixture);
        expect($fixture['submission']['status'])->toBe('pending');
    }
    $approved = workflowApprove($fixture);
    workflowAssertSuccess($approved);
    expect($approved['submission']['status'])->toBe('approved');
    expect($approved['canonical']['summary'])->toBe('Revised summary');
})->with(['pending', 'rejected']);

it('leaves other reviews alone when correcting the entry they belong to', function() {
    $new = workflowSubmission('frontend');
    $draft = workflowSubmission('draft');
    $deleted = workflowSubmission('draft');
    craft\helpers\Db::update('{{%workflow_reviews}}', ['elementId' => null, 'draftId' => null], ['submissionId' => $deleted['submission']['id']]);
    $ids = [$new['submission']['id'], $draft['submission']['id'], $deleted['submission']['id']];
    $rows = fn() => (new craft\db\Query())->select(['id', 'elementId', 'draftId', 'data', 'dateUpdated'])->from('{{%workflow_reviews}}')->where(['submissionId' => $ids])->orderBy('id')->all();
    $before = $rows();
    ob_start();
    (new verbb\workflow\migrations\m261226_000000_review_element_id())->safeUp();
    ob_end_clean();
    expect($rows())->toBe($before);
});

it('leaves other drafts that a site applies in the same request alone', function() {
    $other = workflowRequest(['fixture' => 'draft', 'author' => 'editor']);
    $fixture = workflowSubmission('cp');
    $result = workflowRequest([
        'context' => ['appliesWith' => $other['target']],
        'route' => 'elements/apply-draft',
        'target' => $fixture['target'],
        'siteId' => $fixture['target']['siteId'],
        'user' => 'publisher',
        'body' => ['submissionId' => $fixture['submission']['id'], 'workflowReviewId' => $fixture['submission']['reviewId']],
    ]);
    workflowAssertSuccess($result);
    expect($result['submission']['status'])->toBe('approved');
    $applied = workflowInspect($other);
    expect($applied['draftExists'])->toBeFalse();
    expect($applied['canonical']['summary'])->toBe('Revised summary');
});
