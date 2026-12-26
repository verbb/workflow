<?php

it('offers and applies submission status changes', function(string $kind, int $site) {
    $fixture = workflowSubmission($kind, $site);
    $fixture = workflowRequest(['target' => $fixture['target'], 'siteId' => $fixture['target']['siteId']]);
    expect(array_keys($fixture['submission']['statuses']))->toBe(['approved', 'rejected', 'revoked']);
    $result = workflowStatus($fixture);
    expect($result['exception'] ?? null)->toBeNull();
    expect($result['error'])->toBeNull();
    expect($result['submission']['status'])->toBe('approved');
    expect($result['submission']['reviewCount'])->toBe(2);
    expect($result['draftExists'])->toBeFalse();
    if ($kind === 'legacy') {
        expect($result['canonical']['enabled'])->toBeTrue();
        expect($result['canonical']['enabledForSite'])->toBeTrue();
    }
})->with(['frontend', 'draft', 'legacy'])->with([0, 1]);

it('shows a submission from another site to a publisher who can only edit the primary site', function() {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $fixture = workflowSubmission('draft', 1);
    $permission = 'editSite:' . Craft::$app->getSites()->getSiteById($f['sites'][1])->uid;
    workflowWithPermissions(['publishers' => ['remove' => [$permission]]], function() use ($f, $fixture) {
        $page = workflowRequest(['route' => 'workflow/submissions/edit', 'user' => 'publisher', 'params' => ['submissionId' => $fixture['submission']['id']], 'siteId' => $f['sites'][0], 'json' => false, 'renderResponse' => true]);
        workflowAssertSuccess($page);
        expect($page['html'])->not->toContain('data-value="approved"');
    });
});

it('manages submissions made on another site from the primary site', function(bool $bulk) {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $fixture = workflowSubmission('draft', 1);

    if ($bulk) {
        $primary = $fixture;
        $primary['target']['siteId'] = $f['sites'][0];
        workflowAssertSuccess(workflowBulk([$primary], 'approved'));
    } else {
        $page = workflowRequest(['route' => 'workflow/submissions/edit', 'params' => ['submissionId' => $fixture['submission']['id']], 'siteId' => $f['sites'][0], 'json' => false, 'renderResponse' => true]);
        workflowAssertSuccess($page);
        expect($page['html'])->toContain('data-value="approved"');
        workflowAssertSuccess(workflowStatus($fixture, overrides: ['currentSiteId' => $f['sites'][0]]));
    }

    $after = workflowInspect($fixture);
    expect($after['submission']['complete'])->toBeTrue();
    expect($after['canonical']['summary'])->toBe('Revised summary');
})->with(['submission page' => false, 'submissions index' => true]);

it('can reject or revoke a canonical submission without publishing it', function(string $status) {
    $fixture = workflowSubmission('legacy');
    $result = workflowStatus($fixture, $status);
    expect($result['exception'] ?? null)->toBeNull();
    expect($result['submission']['status'])->toBe($status);
    expect($result['submission']['reviewCount'])->toBe(2);
    expect($result['canonical']['enabled'])->toBeFalse();
})->with(['rejected', 'revoked']);

it('saves a submission page whose status has not changed', function() {
    $rejected = workflowAction(workflowSubmission('draft'), 'reject-submission');
    $result = workflowStatus($rejected, 'rejected');
    workflowAssertSuccess($result);
    expect($result['submission']['reviewCount'])->toBe(2);
});

it('completes a submission approved by its last reviewer', function(bool $bulk) {
    $reviewed = workflowAction(workflowSubmission('draft', context: ['reviewStages' => 1]), 'approve-review', 'reviewerOne');
    workflowAssertSuccess($reviewed);
    expect($reviewed['submission']['pending'])->toBeTrue();
    $page = workflowRequest(['route' => 'workflow/submissions/edit', 'params' => ['submissionId' => $reviewed['submission']['id']], 'json' => false, 'renderResponse' => true]);
    expect($page['html'])->toContain('<span class="status pending"></span>Pending');
    expect($page['html'])->not->toMatch('/data-value="approved"[^>]*class="sel"/');
    $result = $bulk ? workflowBulk([$reviewed], 'approved') : workflowStatus($reviewed);
    workflowAssertSuccess($result);
    $after = workflowInspect($reviewed);
    expect($after['submission']['complete'])->toBeTrue();
    expect($after['canonical']['summary'])->toBe('Revised summary');
})->with(['submission page' => false, 'submissions index' => true]);

it('rolls back canonical publication when required approval notes are missing', function() {
    $fixture = workflowSubmission('legacy');
    $result = workflowStatus($fixture, overrides: ['requireNotes' => true, 'body' => ['workflowNotes' => '']]);
    expect($result['submission']['status'])->toBe('pending');
    expect($result['submission']['reviewCount'])->toBe(1);
    expect($result['canonical']['enabled'])->toBeFalse();
});

it('handles a submission whose entry has the longest title Craft allows', function() {
    $fixture = workflowSubmission('draft');
    $title = str_pad('Long title ' . bin2hex(random_bytes(5)) . ' ', 255, 'é');
    $title = mb_substr($title . str_repeat('é', 255), 0, 255);
    craft\helpers\Db::update(craft\db\Table::ELEMENTS_SITES, ['title' => $title], ['elementId' => [$fixture['target']['elementId'], $fixture['target']['canonicalId']]]);
    $rejected = workflowAction($fixture, 'reject-submission');
    workflowAssertSuccess($rejected);
    expect($rejected['submission']['status'])->toBe('rejected');
    $resubmitted = workflowResubmit($rejected);
    workflowAssertSuccess($resubmitted);
    $approved = workflowApprove($resubmitted);
    workflowAssertSuccess($approved);
    expect($approved['submission']['status'])->toBe('approved');
    expect($approved['canonical']['summary'])->toBe('Revised summary');
});
