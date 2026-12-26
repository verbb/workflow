<?php

it('records one final decision when different publishers act at once', function(array $actions, string $kind) {
    $fixture = workflowSubmission($kind, context: ['notifications' => ['publishedAuthorNotifications' => false]]);
    $results = workflowRace($fixture, [['action' => $actions[0], 'user' => 'publisher'], ['action' => $actions[1], 'user' => 'selfPublisher']]);
    $final = workflowInspect($fixture);
    expect($final['submission']['reviewCount'])->toBe(2);
    expect($final['submission']['status'])->toBeIn(['approved', 'rejected']);
    expect(array_merge(...array_column($results, 'mail')))->toHaveCount(1);
    expect($final['canonical']['summary'])->toBe($final['submission']['status'] === 'approved' ? $fixture['entry']['summary'] : $fixture['canonical']['summary']);
})->with([
    [['approve-submission', 'approve-submission']],
    [['approve-submission', 'reject-submission']],
    [['reject-submission', 'reject-submission']],
])->with(['draft', 'canonical']);

it('decides a draft once when it is approved on two sites at the same time', function(string $otherAction, string $kind) {
    $sites = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true)['sites'];
    $context = ['separateSitePublisher' => true];
    $fixture = workflowSubmission($kind, context: $context);
    $other = workflowRequest(['context' => $context, 'route' => 'elements/save-draft', 'target' => ['siteId' => $sites[1]] + $fixture['target'], 'siteId' => $sites[1], 'user' => 'editor', 'body' => ['workflow-action' => 'save-submission']]);
    $results = workflowRace(['context' => $context] + $fixture, [
        ['action' => 'approve-submission', 'user' => 'publisher'],
        ['action' => $otherAction, 'user' => 'secondaryPublisher', 'fixture' => $other],
    ]);

    // Whoever is second is told that it changed, and doesn't get a database error.
    foreach (array_filter(array_column($results, 'exception')) as $exception) {
        expect($exception['class'])->toBeIn([yii\web\ConflictHttpException::class, yii\web\BadRequestHttpException::class]);
    }

    $final = workflowInspect($fixture);
    $otherFinal = workflowInspect($other);
    expect($final['submission']['status'])->toBe('approved');
    expect($final['submission']['reviewCount'])->toBe(2);
    expect($final['canonical']['summary'])->toBe($fixture['entry']['summary']);
    expect($otherFinal['submission']['pending'])->toBeFalse();
    expect($otherFinal['submission']['reviewCount'])->toBe(2);
    expect($otherFinal['submission']['status'])->toBeIn($otherAction === 'approve-submission' ? ['approved'] : ['approved', 'rejected']);
})->with([
    'both approve a draft' => ['approve-submission', 'draft'],
    'both approve a new entry' => ['approve-submission', 'cp'],
    // A new entry is left out here, because MySQL can stop one of them when they both save it.
    'one rejects a draft' => ['reject-submission', 'draft'],
])->repeat(3);

it('serializes an editor revocation against publisher approval', function() {
    $fixture = workflowSubmission('draft');
    workflowRace($fixture, [['action' => 'revoke-submission', 'user' => 'editor'], ['action' => 'approve-submission', 'user' => 'publisher']]);
    $final = workflowInspect($fixture);
    expect($final['submission']['reviewCount'])->toBe(2);
    expect($final['submission']['complete'])->toBeTrue();
    expect($final['submission']['status'])->toBeIn(['approved', 'revoked']);
    expect($final['canonical']['summary'])->toBe($final['submission']['status'] === 'approved' ? 'Revised summary' : 'Original summary');
});

it('records one stage decision when two members of a reviewer group act at once', function() {
    workflowWithUsers(['outsider' => ['groups' => ['reviewersOne']]], function() {
        $fixture = workflowSubmission('draft', context: ['reviewStages' => 2, 'notifications' => true]);
        $results = workflowRace($fixture, [['action' => 'approve-review', 'user' => 'reviewerOne'], ['action' => 'approve-review', 'user' => 'outsider']]);
        $final = workflowInspect($fixture);
        expect($final['submission']['reviewCount'])->toBe(2);
        expect($final['nextReviewer'])->toBe('reviewersTwo');
        expect(array_merge(...array_column($results, 'mail')))->toHaveCount(1);
    });
});
