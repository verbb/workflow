<?php

// Craft 5.12's MCP server: Workflow's tools, its read-only element adapter and its query boundary.
uses()->group('mcp');

beforeEach(function() {
    // The list stops at 100, and other tests leave submissions pending.
    Craft::$app->getDb()->createCommand()->update('{{%workflow_submissions}}', ['isPending' => false], ['isPending' => true])->execute();
});

function workflowMcpIds(array $result): array
{
    expect($result['exception'] ?? null)->toBeNull();
    expect($result['mcp']['error'] ?? null)->toBeNull();

    return array_column($result['mcp']['result']['submissions'], 'id');
}

function workflowMcpSubjects(array $result): array
{
    // Each fixture entry has its own random title.
    return array_map(fn($subject) => preg_replace('/Article \w+/', 'Article', $subject), array_column($result['mail'], 'subject'));
}

function workflowMcpListed(array $fixture, string $user): ?array
{
    $result = workflowMcp('workflow_submissions_list', ['limit' => 100], $user, $fixture);
    $rows = array_column($result['mcp']['result']['submissions'] ?? [], null, 'id');

    return $rows[$fixture['submission']['id']] ?? null;
}

it('registers the submission adapter and Workflow tools for each server and scope', function() {
    $schema = workflowMcp('schema', ['type' => 'submission']);
    expect($schema['exception'] ?? null)->toBeNull();
    expect($schema['mcp']['result']['type'])->toBe('workflow-submissions')
        ->and($schema['mcp']['result']['name'])->toBe('Submissions')
        ->and($schema['mcp']['result']['elementType'])->toBe(verbb\workflow\elements\Submission::class)
        ->and($schema['mcp']['result'])->not->toHaveKey('createAttributes');

    $read = workflowMcp('discover', input: ['mcp' => ['scopes' => [craft\services\Mcp::SCOPE_READ]]])['mcp']['result'];
    expect($read)->toHaveKeys(['workflow_submissions_list', 'workflow_submissions_get'])
        ->not->toHaveKeys(['workflow_submissions_approve', 'workflow_submissions_reject']);

    $write = workflowMcp('discover', input: ['mcp' => ['scopes' => [craft\services\Mcp::SCOPE_WRITE]]])['mcp']['result'];
    expect($write)->toHaveKeys(['workflow_submissions_list', 'workflow_submissions_get', 'workflow_submissions_approve', 'workflow_submissions_reject'])
        ->and($write['workflow_submissions_approve']['annotations']['destructiveHint'])->toBeTrue()
        ->and($write['workflow_submissions_reject']['annotations']['destructiveHint'])->toBeFalse()
        ->and($write['workflow_submissions_approve']['inputSchema']['required'])->toBe(['submissionId']);

    // Workflow skips its entry and draft hooks on console requests, so decisions stay on the HTTP server.
    $stdio = workflowMcp('discover', input: ['mcp' => ['server' => 'stdio']])['mcp']['result'];
    expect($stdio)->toHaveKeys(['workflow_submissions_list', 'workflow_submissions_get'])
        ->not->toHaveKeys(['workflow_submissions_approve', 'workflow_submissions_reject']);

    $public = workflowMcp('discover', input: ['mcp' => ['server' => 'public']])['mcp']['result'];
    expect($public)->not->toHaveKeys(['workflow_submissions_list', 'workflow_submissions_get', 'workflow_submissions_approve', 'workflow_submissions_reject']);
});

it('lists submissions waiting for the user in the role they decide in', function() {
    $fixture = workflowSubmission('draft', context: ['reviewStages' => 2]);

    $publisher = workflowMcpListed($fixture, 'publisher');
    expect($publisher['role'])->toBe('publisher')
        ->and($publisher['canApprove'])->toBeTrue()
        ->and($publisher['canReject'])->toBeTrue()
        ->and($publisher['draftId'])->toBe($fixture['target']['draftId'])
        ->and($publisher['latestReviewId'])->toBe($fixture['submission']['reviewId'])
        ->and($publisher['editor']['id'])->toBeInt();

    expect(workflowMcpListed($fixture, 'reviewerOne')['role'])->toBe('reviewer');

    foreach (['reviewerTwo', 'editor', 'outsider', 'secondaryPublisher'] as $user) {
        expect(workflowMcpListed($fixture, $user))->toBeNull();
    }

    $approved = workflowAction($fixture, 'approve-review', 'reviewerOne');
    workflowAssertSuccess($approved);
    expect(workflowMcpListed($approved, 'reviewerOne'))->toBeNull()
        ->and(workflowMcpListed($approved, 'reviewerTwo')['role'])->toBe('reviewer');
});

it('filters listed submissions by site and applies the limit after authorization', function() {
    $fixture = workflowSubmission('draft');
    $other = workflowSubmission('draft', 1);

    $primary = workflowMcpIds(workflowMcp('workflow_submissions_list', ['siteId' => $fixture['target']['siteId'], 'limit' => 100], fixture: $fixture));
    expect($primary)->toContain($fixture['submission']['id'])->not->toContain($other['submission']['id']);

    $limited = workflowMcp('workflow_submissions_list', ['limit' => 1], fixture: $fixture);
    expect(workflowMcpIds($limited))->toHaveCount(1);
});

it('leaves out a publisher’s own submission when they can’t approve it', function() {
    $fixture = workflowSubmission('draft', author: 'selfPublisher');
    expect(workflowMcpListed($fixture, 'selfPublisher'))->toBeNull()
        ->and(workflowMcpListed($fixture, 'publisher'))->not->toBeNull();

    $denied = workflowMcp('workflow_submissions_approve', ['submissionId' => $fixture['submission']['id']], 'selfPublisher', $fixture);
    expect($denied['mcp']['error'])->toContain('isn’t waiting for you to approve it')
        ->and($denied['submission']['reviewCount'])->toBe(1);

    $allowed = workflowMcp('workflow_submissions_approve', ['submissionId' => $fixture['submission']['id']], 'selfPublisher', array_replace($fixture, ['context' => ['selfApprovalGroup' => true]]));
    expect($allowed['mcp']['result']['published'])->toBeTrue()
        ->and($allowed['submission']['complete'])->toBeTrue();
});

it('reads a submission with its draft, live-entry changes and plain-text notes', function() {
    $fixture = workflowSubmission('draft', context: ['reviewStages' => 1]);
    $rejected = workflowMcp('workflow_submissions_reject', ['submissionId' => $fixture['submission']['id'], 'notes' => 'Shorten the summary & check <b>links</b>.'], 'reviewerOne', $fixture);
    expect($rejected['mcp']['error'] ?? null)->toBeNull();
    $resubmitted = workflowResubmit($rejected);
    workflowAssertSuccess($resubmitted);

    $result = workflowMcp('workflow_submissions_get', ['submissionId' => $fixture['submission']['id']], 'publisher', $resubmitted);
    expect($result['mcp']['error'] ?? null)->toBeNull();
    $read = $result['mcp']['result'];

    expect($read['submission']['status'])->toBe('pending')
        ->and($read['submission']['role'])->toBe('publisher')
        ->and($read['submission']['latestReviewId'])->toBe($resubmitted['submission']['reviewId'])
        ->and($read['entry']['id'])->toBe($fixture['target']['elementId'])
        ->and($read['entry']['summary'])->toBe('Revised summary');

    $changes = array_column($read['changes'], null, 'name');
    expect($changes['summary'])->toBe(['name' => 'summary', 'kind' => 'field', 'type' => 'change', 'old' => 'Original summary', 'new' => 'Revised summary'])
        ->and($changes['title']['kind'])->toBe('attribute')
        ->and($changes['title']['new'])->toEndWith(' revised');

    expect(array_column($read['reviews'], 'status'))->toBe(['pending', 'rejected', 'pending'])
        ->and($read['reviews'][1]['role'])->toBe('reviewer')
        ->and($read['reviews'][1]['notes'])->toBe('Shorten the summary & check <b>links</b>.');
});

it('leaves newer live-entry edits that approving would keep out of the changes', function() {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $fixture = workflowSubmission('draft');
    // The fixture makes the entry and its draft in one request, which Craft records as a change to the draft's authors.
    craft\helpers\Db::delete('{{%changedattributes}}', ['elementId' => $fixture['target']['elementId'], 'attribute' => 'authorIds']);
    sleep(1);
    workflowRequest(['target' => array_replace($fixture['target'], ['elementId' => $fixture['target']['canonicalId'], 'draftId' => null]), 'alter' => 'attributes', 'attributes' => ['slug' => 'newer-live-slug', 'authorIds' => [$f['users']['editorTwo']]], 'fields' => ['summary' => 'Newer live summary', 'details' => [['col1' => 'Newer live row']]]]);
    $result = workflowMcp('workflow_submissions_get', ['submissionId' => $fixture['submission']['id']], 'publisher', $fixture);
    expect($result['mcp']['error'] ?? null)->toBeNull();
    $changes = array_column($result['mcp']['result']['changes'], null, 'name');
    expect($changes)->toHaveKeys(['title', 'summary'])->not->toHaveKeys(['details', 'slug', 'authorId']);
    expect($changes['summary']['old'])->toBe('Newer live summary');
});

it('lists changes to the status of a site, the parent and the authors', function(string $alter, string $expected, array $authors = []) {
    $fixtures = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $context = ['sectionType' => 'structure', 'maxAuthors' => 3, 'enabledSections' => '*'];
    $fixture = workflowSubmission('draft', author: 'canonicalEditor', context: $context);
    $changes = function(array $fixture) {
        $result = workflowMcp('workflow_submissions_get', ['submissionId' => $fixture['submission']['id']], 'publisher', $fixture);
        expect($result['mcp']['error'] ?? null)->toBeNull();

        return array_column($result['mcp']['result']['changes'], 'name');
    };
    $before = $changes($fixture);
    expect($before)->toEqualCanonicalizing(['title', 'summary', 'localizedSummary']);

    $statuses = array_column($fixture['localizations'], 'enabledForSite', 'siteId');
    $statuses[$fixtures['sites'][1]] = !$statuses[$fixtures['sites'][1]];
    $attributes = match ($expected) {
        'siteStatuses:french' => ['enabledForSite' => $statuses],
        'otherAuthorIds' => ['authorIds' => [$fixtures['users']['canonicalEditor'], ...array_map(fn(string $user) => $fixtures['users'][$user], $authors)]],
        default => [],
    };

    $rejected = workflowAction($fixture, 'reject-submission');
    $altered = workflowRequest(['target' => $fixture['target'], 'context' => $fixture['context'], 'alter' => $alter, 'attributes' => $attributes]);
    workflowAssertSuccess($altered);
    $resubmitted = workflowResubmit($rejected, 'canonicalEditor');
    workflowAssertSuccess($resubmitted);
    expect(array_values(array_diff($changes($resubmitted), $before)))->toBe([$expected]);

    // The review history compares each submission with the last one
    $content = verbb\workflow\Workflow::$plugin->getContent();
    [$latest, $previous] = array_column($resubmitted['history'], 'data');
    expect(array_keys($content->getDiff($previous, $latest)))->toBe([explode(':', $expected)[0]]);

    $approved = workflowApprove($resubmitted);
    workflowAssertSuccess($approved);
    [$latest, $previous] = array_column($approved['history'], 'data');
    expect($content->getDiff($previous, $latest))->toBe([]);
})->with([
    'status of another site' => ['attributes', 'siteStatuses:french'],
    'parent' => ['moveUnderNewEntry', 'parentId'],
    'second author' => ['attributes', 'otherAuthorIds', ['editorTwo']],
]);

it('leaves out a site that the live entry was added to later', function() {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $fixture = workflowSubmission('draft', author: 'canonicalEditor', context: ['propagation' => 'custom', 'enabledSections' => '*']);
    $live = ['elementId' => $fixture['target']['canonicalId'], 'canonicalId' => $fixture['target']['canonicalId'], 'draftId' => null, 'siteId' => $f['sites'][0]];
    workflowAssertSuccess(workflowRequest(['target' => $live, 'context' => $fixture['context'], 'alter' => 'attributes', 'attributes' => ['enabledForSite' => array_fill_keys($f['sites'], true)]]));
    expect(craft\elements\Entry::find()->id($live['elementId'])->siteId($f['sites'][1])->status(null)->exists())->toBeTrue();
    $result = workflowMcp('workflow_submissions_get', ['submissionId' => $fixture['submission']['id']], 'publisher', $fixture);
    expect($result['mcp']['error'] ?? null)->toBeNull();
    expect(array_column($result['mcp']['result']['changes'], 'name'))->not->toContain('siteStatuses:french');
    workflowAssertSuccess(workflowApprove($fixture));
    expect(craft\elements\Entry::find()->id($live['elementId'])->siteId($f['sites'][1])->status(null)->exists())->toBeTrue();
});

it('lets reviewers without the Submissions permission read and decide, but hides others', function() {
    $fixture = workflowSubmission('draft', context: ['reviewStages' => 1]);

    workflowWithPermissions(['reviewersOne' => ['remove' => ['workflow-overview']]], function() use ($fixture) {
        expect(workflowMcpListed($fixture, 'reviewerOne')['role'])->toBe('reviewer');
        $read = workflowMcp('workflow_submissions_get', ['submissionId' => $fixture['submission']['id']], 'reviewerOne', $fixture);
        expect($read['mcp']['result']['submission']['id'])->toBe($fixture['submission']['id']);

        // The elements tools follow Submission::canView(), which needs the Submissions permission.
        $listed = workflowMcp('elements_list', ['type' => 'workflow-submissions', 'criteria' => ['ownerId' => $fixture['target']['canonicalId']]], 'reviewerOne', $fixture);
        expect($listed['mcp']['result']['count'])->toBe(0);
    });

    $outsider = workflowMcp('workflow_submissions_get', ['submissionId' => $fixture['submission']['id']], 'outsider', $fixture);
    expect($outsider['mcp']['result']['submission']['role'])->toBeNull();

    workflowWithPermissions(['outsiders' => ['remove' => ['workflow-overview']]], function() use ($fixture) {
        $denied = workflowMcp('workflow_submissions_get', ['submissionId' => $fixture['submission']['id']], 'outsider', $fixture);
        expect($denied['mcp']['error'])->toContain('No submission');
    });
});

it('publishes a submission like the submission page, with the same notifications', function(string $kind) {
    $context = ['notifications' => true];
    $control = workflowStatus(workflowSubmission($kind, context: $context));
    workflowAssertSuccess($control);

    $fixture = workflowSubmission($kind, context: $context);
    $result = workflowMcp('workflow_submissions_approve', ['submissionId' => $fixture['submission']['id'], 'notes' => 'Ready to go', 'expectedReviewId' => $fixture['submission']['reviewId']], 'publisher', $fixture);

    expect($result['exception'] ?? null)->toBeNull()
        ->and($result['mcp']['error'] ?? null)->toBeNull()
        ->and($result['mcp']['result']['role'])->toBe('publisher')
        ->and($result['mcp']['result']['published'])->toBeTrue()
        ->and($result['mcp']['result']['status'])->toBe('approved')
        ->and($result['submission']['complete'])->toBeTrue()
        ->and($result['history'][0])->toMatchArray(['role' => 'publisher', 'status' => 'approved', 'userId' => $control['history'][0]['userId'], 'notes' => 'Ready to go'])
        ->and($result['canonical']['enabled'])->toBeTrue()
        ->and($result['canonical']['summary'])->toBe($control['canonical']['summary'])
        ->and($result['draftExists'])->toBe($control['draftExists'])
        ->and(workflowRecipients($result))->toBe(workflowRecipients($control))
        ->and(workflowMcpSubjects($result))->toBe(workflowMcpSubjects($control));
})->with(['draft', 'canonical']);

it('records reviewer decisions like the entry sidebar, with the same notifications', function(string $status, string $action) {
    $context = ['reviewStages' => 2, 'notifications' => true, 'reviewerApprovalNotifications' => true];
    $control = workflowAction(workflowSubmission('draft', context: $context), $action, 'reviewerOne');
    workflowAssertSuccess($control);

    $fixture = workflowSubmission('draft', context: $context);
    $tool = $status === 'approved' ? 'workflow_submissions_approve' : 'workflow_submissions_reject';
    $result = workflowMcp($tool, ['submissionId' => $fixture['submission']['id'], 'notes' => 'Reviewed'], 'reviewerOne', $fixture);

    expect($result['mcp']['error'] ?? null)->toBeNull()
        ->and($result['mcp']['result']['role'])->toBe('reviewer')
        ->and($result['mcp']['result']['published'])->toBeFalse()
        ->and($result['history'][0])->toMatchArray(['role' => 'reviewer', 'status' => $status, 'notes' => 'Reviewed'])
        ->and($result['history'][0]['data']['reviewerGroupUid'] ?? null)->toBe($control['history'][0]['data']['reviewerGroupUid'] ?? null)
        ->and($result['submission']['pending'])->toBe($control['submission']['pending'])
        ->and($result['nextReviewer'])->toBe($control['nextReviewer'])
        ->and($result['canonical']['summary'])->toBe('Original summary')
        ->and(workflowRecipients($result))->toBe(workflowRecipients($control));
})->with([['approved', 'approve-review'], ['rejected', 'reject-review']]);

it('reads and approves a submission when the entry’s label format has an error', function() {
    $fixture = workflowSubmission('cp', context: ['withoutTitles' => true, 'uiLabelFormat' => 'Quote: {summary}']);
    $fixture['context']['uiLabelFormat'] = '{summary|missingFilter}';

    $read = workflowMcp('workflow_submissions_get', ['submissionId' => $fixture['submission']['id']], 'publisher', $fixture);
    expect($read['mcp']['error'] ?? null)->toBeNull()
        ->and($read['mcp']['result']['submission']['title'])->toBeNull();

    $approved = workflowMcp('workflow_submissions_approve', ['submissionId' => $fixture['submission']['id']], 'publisher', $fixture);
    expect($approved['mcp']['error'] ?? null)->toBeNull()
        ->and($approved['mcp']['result']['published'])->toBeTrue();
});

it('rejects as a publisher and returns the submission to its editor', function() {
    $fixture = workflowSubmission('draft', context: ['notifications' => true]);
    $result = workflowMcp('workflow_submissions_reject', ['submissionId' => $fixture['submission']['id'], 'notes' => 'Needs a better title'], 'publisher', $fixture);

    expect($result['mcp']['result']['status'])->toBe('rejected')
        ->and($result['submission']['pending'])->toBeFalse()
        ->and($result['submission']['complete'])->toBeFalse()
        ->and($result['history'][0])->toMatchArray(['role' => 'publisher', 'status' => 'rejected', 'notes' => 'Needs a better title'])
        ->and($result['canonical']['summary'])->toBe('Original summary')
        ->and(workflowRecipients($result))->toBe(['editor@example.test']);
});

it('refuses decisions the user can’t make without changing anything', function(string $tool, string $user) {
    $fixture = workflowSubmission('draft', context: ['reviewStages' => 2]);
    $result = workflowMcp($tool, ['submissionId' => $fixture['submission']['id']], $user, $fixture);

    expect($result['mcp']['error'])->toContain('isn’t waiting for you')
        ->and($result['submission']['reviewCount'])->toBe(1)
        ->and($result['canonical'])->toBe($fixture['canonical']);
})->with([
    ['workflow_submissions_approve', 'reviewerTwo'],
    ['workflow_submissions_approve', 'editor'],
    ['workflow_submissions_reject', 'editor'],
    ['workflow_submissions_approve', 'outsider'],
    ['workflow_submissions_approve', 'limitedPublisher'],
    ['workflow_submissions_reject', 'secondaryPublisher'],
]);

it('refuses decisions on completed submissions', function() {
    $fixture = workflowSubmission('draft');
    $approved = workflowStatus($fixture);
    workflowAssertSuccess($approved);

    $result = workflowMcp('workflow_submissions_reject', ['submissionId' => $fixture['submission']['id']], 'publisher', $approved);
    expect($result['mcp']['error'])->toContain('isn’t waiting for you')
        ->and($result['submission']['reviewCount'])->toBe($approved['submission']['reviewCount']);
});

it('keeps required publisher notes', function() {
    $fixture = workflowSubmission('draft', context: ['publisherNotesRequired' => true]);
    $missing = workflowMcp('workflow_submissions_approve', ['submissionId' => $fixture['submission']['id'], 'notes' => ' '], 'publisher', $fixture);

    expect($missing['mcp']['error'])->toBe('Notes are required')
        ->and($missing['submission']['complete'])->toBeFalse()
        ->and($missing['draftExists'])->toBeTrue()
        ->and($missing['canonical']['summary'])->toBe('Original summary');

    $approved = workflowMcp('workflow_submissions_approve', ['submissionId' => $fixture['submission']['id'], 'notes' => 'Checked'], 'publisher', $fixture);
    expect($approved['mcp']['result']['published'])->toBeTrue()
        ->and($approved['canonical']['summary'])->toBe('Revised summary');
});

it('refuses a decision on a submission that changed since it was read', function() {
    $fixture = workflowSubmission('draft', context: ['reviewStages' => 2]);
    $reviewed = workflowAction($fixture, 'approve-review', 'reviewerOne');
    workflowAssertSuccess($reviewed);

    $stale = workflowMcp('workflow_submissions_approve', ['submissionId' => $fixture['submission']['id'], 'expectedReviewId' => $fixture['submission']['reviewId']], 'publisher', $reviewed);
    expect($stale['mcp']['error'])->toContain('changed since it was read')
        ->and($stale['submission']['complete'])->toBeFalse()
        ->and($stale['submission']['reviewCount'])->toBe(2);
});

it('keeps the elements tools read-only for submissions', function() {
    $fixture = workflowSubmission('draft');
    $id = $fixture['submission']['id'];

    $read = workflowMcp('elements_get', ['type' => 'workflow-submissions', 'id' => $id], 'publisher', $fixture);
    expect($read['mcp']['result']['element'])->toMatchArray(['id' => $id, 'status' => 'pending', 'isPending' => true]);

    $listed = workflowMcp('elements_list', ['type' => 'workflow-submissions', 'criteria' => ['ownerId' => $fixture['target']['canonicalId'], 'isPending' => true]], 'publisher', $fixture);
    expect(array_column($listed['mcp']['result']['elements'], 'id'))->toContain($id);

    $update = workflowMcp('elements_update', ['type' => 'workflow-submissions', 'id' => $id, 'attributes' => []], 'admin', $fixture);
    expect($update['mcp']['error'])->toContain('read-only');

    $delete = workflowMcp('elements_delete', ['type' => 'workflow-submissions', 'id' => $id], 'admin', $fixture);
    expect($delete['mcp']['error'])->not->toBeNull()
        ->and($delete['submissionCount'])->toBe(1);
});

it('keeps submissions out of Craft’s generic MCP queries for users who can’t view them', function() {
    $fixture = workflowSubmission('draft');
    $criteria = ['ownerId' => $fixture['target']['canonicalId'], 'limit' => 1];

    workflowWithPermissions(['outsiders' => ['remove' => ['workflow-overview']]], function() use ($fixture, $criteria) {
        $listed = workflowMcp('elements_list', ['type' => 'workflow-submissions', 'criteria' => $criteria], 'outsider', $fixture);
        expect($listed['mcp']['result']['count'])->toBe(0)
            ->and($listed['mcp']['result']['nextOffset'])->toBeNull();

        $searched = workflowMcp('search_query', ['query' => 'Article', 'types' => ['submission'], 'criteria' => ['limit' => 1]], 'outsider', $fixture);
        expect($searched['mcp']['result']['counts']['submission'])->toBe(0)
            ->and($searched['mcp']['result']['pagination']['submission']['nextOffset'])->toBeNull();
    });

    // A second submission for the same entry proves pagination still works for users who can view submissions.
    $revoked = workflowAction($fixture, 'revoke-submission', 'editor');
    workflowAssertSuccess($revoked);
    workflowAssertSuccess(workflowResubmit($revoked, overrides: ['body' => ['submissionId' => null, 'workflowReviewId' => null]]));
    $visible = workflowMcp('elements_list', ['type' => 'workflow-submissions', 'criteria' => $criteria], 'outsider', $fixture);
    expect($visible['mcp']['result']['count'])->toBe(1)
        ->and($visible['mcp']['result']['nextOffset'])->toBe(1);
});
