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

it('publishes new entries when their submission is approved', function(int $site, string $path, array $dates, string $status) {
    $fixture = workflowSubmission('frontend', $site);
    expect($fixture['entry']['enabled'])->toBeFalse();
    if ($dates) {
        workflowAssertSuccess(workflowRequest(['target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'alter' => 'attributes', 'attributes' => $dates]));
    }
    $result = $path === 'status' ? workflowStatus($fixture) : workflowApprove($fixture);
    workflowAssertSuccess($result);
    expect($result['submission']['status'])->toBe('approved');
    expect($result['canonical']['status'])->toBe($status);
})->with([0, 1])->with(['status', 'editor'])->with([
    'no dates' => [[], 'live'],
    'a post date that has not come yet' => [['postDate' => '2100-01-01 10:00'], 'pending'],
    'an expiry date that has passed' => [['expiryDate' => '2020-01-01 10:00'], 'expired'],
]);

it('does not turn an entry back on for a submission that could be for a deleted draft', function(string $kind, bool $wasEnabled, bool $expected, string $attribute) {
    // Before 3.0.22, a submission whose draft was deleted looks the same as one for the entry itself.
    $fixture = workflowSubmission($kind);
    $review = verbb\workflow\Workflow::$plugin->getReviews()->getReviewById($fixture['submission']['reviewId']);
    $review->data['enabled'] = $wasEnabled;
    expect(verbb\workflow\Workflow::$plugin->getReviews()->saveReview($review))->toBeTrue();
    workflowAssertSuccess(workflowRequest(['target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'alter' => 'attributes', 'attributes' => ['enabled' => true, 'enabledForSite' => true, $attribute => false]]));
    $result = workflowStatus($fixture);
    workflowAssertSuccess($result);
    expect($result['submission']['status'])->toBe('approved');
    expect($result['submission']['complete'])->toBeTrue();
    expect($result['canonical'][$attribute])->toBe($expected);
    expect($result['canonical']['status'] === 'live')->toBe($expected);
})->with([
    'before 3.0.22, turned off since' => ['legacy', true, false],
    'before 3.0.22, submitted disabled' => ['legacy', false, true],
    'since 3.0.22' => ['canonical', true, true],
])->with(['enabled', 'enabledForSite']);

it('does not put an entry back online for an old submission made while it was disabled', function() {
    $fixture = workflowSubmission('legacy');
    $save = fn(bool $enabled) => workflowAssertSuccess(workflowRequest(['target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'alter' => 'attributes', 'attributes' => ['enabled' => $enabled], 'endRequest' => true]));
    // It was published without its approval, and later taken down.
    $save(true);
    Craft::$app->getRevisions()->createRevision(craft\elements\Entry::find()->id($fixture['target']['canonicalId'])->siteId($fixture['target']['siteId'])->status(null)->one(), force: true);
    $save(false);
    $result = workflowStatus($fixture);
    workflowAssertSuccess($result);
    expect($result['submission']['status'])->toBe('approved');
    expect($result['canonical']['enabled'])->toBeFalse();
});

it('keeps a draft of an existing entry disabled when its submission is approved', function() {
    $fixture = workflowSubmission('draft');
    $disabled = workflowRequest(['target' => $fixture['target'], 'siteId' => $fixture['target']['siteId'], 'alter' => 'attributes', 'attributes' => ['enabled' => false]]);
    workflowAssertSuccess($disabled);
    $result = workflowStatus($fixture);
    workflowAssertSuccess($result);
    expect($result['canonical']['enabled'])->toBeFalse();
    expect($result['submission']['complete'])->toBeTrue();
});

it('gives a draft without a post date one when its submission is approved', function() {
    $fixture = workflowRequest(['fixture' => 'draft', 'author' => 'editor', 'user' => 'editor']);
    // Craft adds the date itself if it merges the draft, which it does when both were saved in the same second.
    craft\helpers\Db::update(craft\db\Table::ELEMENTS, ['dateUpdated' => craft\helpers\Db::prepareDateForDb(new DateTime('-1 hour'))], ['id' => $fixture['target']['canonicalId']], [], false);
    $submitted = workflowEdit($fixture, 'editor', ['workflow-action' => 'save-submission', 'postDate' => ['date' => '', 'time' => '']]);
    workflowAssertSuccess($submitted);
    $draft = craft\elements\Entry::find()->id($fixture['target']['elementId'])->siteId($fixture['target']['siteId'])->drafts()->status(null)->one();
    expect($draft->enabled)->toBeTrue();
    expect($draft->postDate)->toBeNull();
    $result = workflowStatus($submitted);
    workflowAssertSuccess($result);
    expect($result['submission']['status'])->toBe('approved');
    expect($result['canonical']['status'])->toBe('live');
});

it('does not keep its message for the next page when a slideout or the index shows its own', function() {
    $submitted = workflowSubmission('draft');
    expect($submitted['keptMessages'])->toBe(0);
    $rejected = workflowAction($submitted, 'reject-submission');
    workflowAssertSuccess($rejected);
    expect($rejected['keptMessages'])->toBe(0);
    $resubmitted = workflowResubmit($rejected);
    expect(workflowApprove($resubmitted)['keptMessages'])->toBe(0);

    // The entry's own page and front-end forms are loaded again, so they still need it.
    $page = workflowAction(workflowSubmission('draft'), 'reject-submission', overrides: ['json' => false]);
    expect($page['submission']['status'])->toBe('rejected');
    expect($page['keptMessages'])->toBeGreaterThan(0);
    $frontend = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'user' => 'editor', 'body' => ['workflow-action' => 'save-submission', 'title' => 'Message ' . bin2hex(random_bytes(5)), 'enabled' => true, 'fields' => ['summary' => 'Sent as JSON']]]);
    workflowAssertSuccess($frontend);
    expect($frontend['keptMessages'])->toBeGreaterThan(0);
});
