<?php

it('notifies the first reviewer when content is submitted', function() {
    $fixture = workflowSubmission('draft', context: ['reviewStages' => 2, 'notifications' => true]);
    expect(workflowRecipients($fixture))->toBe(['reviewerOne@example.test']);
    expect($fixture['mail'][0]['sent'])->toBeTrue();
});

it('notifies the next reviewer and then publishers', function() {
    $fixture = workflowSubmission('draft', context: ['reviewStages' => 2, 'notifications' => true]);
    $first = workflowAction($fixture, 'approve-review', 'reviewerOne');
    workflowAssertSuccess($first);
    expect(workflowRecipients($first))->toBe(['reviewerTwo@example.test']);
    $second = workflowAction($first, 'approve-review', 'reviewerTwo');
    workflowAssertSuccess($second);
    expect(workflowRecipients($second))->toBe(['publisher@example.test', 'selfPublisher@example.test']);
});

it('notifies publishers directly when no review stage is configured', function() {
    $fixture = workflowSubmission('frontend', context: ['notifications' => true]);
    expect(workflowRecipients($fixture))->toBe(['publisher@example.test', 'selfPublisher@example.test']);
});

it('uses the name Craft shows for entries without a title', function(?string $format, string $name, bool $sandbox) {
    $context = ['notifications' => true, 'withoutTitles' => true, 'uiLabelFormat' => $format, 'twigSandbox' => $sandbox];
    $fixture = workflowSubmission('cp', context: $context);
    expect($fixture['entry']['title'])->toBeNull();
    expect($fixture['mail'][0]['subject'])->toStartWith("\"$name\" has been submitted");
    $page = workflowRequest(['route' => 'workflow/submissions/edit', 'params' => ['submissionId' => $fixture['submission']['id']], 'context' => $context, 'json' => false, 'renderResponse' => true]);
    expect($page['html'])->toContain("Submission for “{$name}” on");
    $approved = workflowApprove($fixture);
    workflowAssertSuccess($approved);
    expect($approved['mail'][0]['subject'])->toStartWith("Your submission for \"$name\" has been approved");
})->with([
    'without a label' => [null, 'Untitled entry', false],
    'with a label' => ['Quote: {summary}', 'Quote: Submitted content', false],
    'with a label in the Twig sandbox' => ['Quote: {summary}', 'Quote: Submitted content', true],
    'with a label that the Twig sandbox does not allow' => ['{% if craft.app %}Quote: {summary}{% endif %}', 'Quote: Submitted content', true],
]);

it('sends the editor one notification after rejection', function(string $action, string $user) {
    $fixture = workflowSubmission('draft', context: ['reviewStages' => 1, 'notifications' => true]);
    $result = workflowAction($fixture, $action, $user);
    workflowAssertSuccess($result);
    expect(workflowRecipients($result))->toBe(['editor@example.test']);
})->with([['reject-review', 'reviewerOne'], ['reject-submission', 'publisher']]);

it('honours notification settings and cancellation', function(array $context, int $count) {
    $fixture = workflowSubmission('draft', context: $context);
    $result = workflowApprove($fixture);
    workflowAssertSuccess($result);
    expect($result['mail'])->toHaveCount($count);
    foreach ($result['mail'] as $mail) {
        expect(array_keys($mail['to']))->toBe(['editor@example.test']);
    }
})->with([
    'all disabled' => [[], 0],
    'editor only' => [['notifications' => ['editorNotifications' => true, 'publishedAuthorNotifications' => false]], 1],
    'editor and author' => [['notifications' => true], 2],
    'cancelled by event' => [['notifications' => true, 'cancelMail' => true], 0],
]);

it('does not send approval mail for failures or repeated requests', function(string $failure) {
    $fixture = workflowSubmission('draft', context: ['notifications' => true]);
    if ($failure === 'repeat') {
        workflowAssertSuccess(workflowApprove($fixture));
        $result = workflowApprove($fixture);
    } else {
        $result = workflowApprove($fixture, overrides: $failure === 'notes' ? ['requireNotes' => true, 'body' => ['workflowNotes' => '']] : ['context' => ['failReviewSave' => true]]);
        expect($result['canonical']['summary'])->toBe('Original summary');
        expect($result['submission']['reviewCount'])->toBe(1);
    }
    expect($result['mail'])->toBe([]);
})->with(['notes', 'save failure', 'repeat']);

it('can notify editors of reviewer approval with reviewer reply details', function() {
    $fixture = workflowSubmission('draft', context: ['reviewStages' => 2, 'notifications' => true, 'reviewerApprovalNotifications' => true, 'editorNotificationsOptions' => ['replyToReviewer', 'ccReviewer']]);
    $result = workflowAction($fixture, 'approve-review', 'reviewerOne');
    workflowAssertSuccess($result);
    expect(workflowRecipients($result))->toBe(['editor@example.test', 'reviewerTwo@example.test']);
    $editorMail = array_values(array_filter($result['mail'], fn($mail) => isset($mail['to']['editor@example.test'])))[0];
    expect(array_keys($editorMail['replyTo']))->toBe(['reviewerOne@example.test']);
    expect(array_keys($editorMail['cc']))->toBe(['reviewerOne@example.test']);
});

it('sends every default notification with the Twig sandbox enabled', function() {
    $context = ['reviewStages' => 1, 'notifications' => true, 'reviewerApprovalNotifications' => true, 'twigSandbox' => true];

    $submitted = workflowSubmission('draft', context: $context);
    expect(workflowRecipients($submitted))->toBe(['reviewerOne@example.test']);

    $reviewed = workflowAction($submitted, 'approve-review', 'reviewerOne');
    workflowAssertSuccess($reviewed);
    expect(workflowRecipients($reviewed))->toContain('editor@example.test', 'publisher@example.test');

    $published = workflowApprove($reviewed);
    workflowAssertSuccess($published);
    expect($published['mail'])->toHaveCount(2);

    $rejected = workflowAction(workflowSubmission('frontend', context: ['notifications' => true, 'twigSandbox' => true]), 'reject-submission', 'publisher');
    workflowAssertSuccess($rejected);
    expect(workflowRecipients($rejected))->toBe(['editor@example.test']);

    foreach ([$submitted, $reviewed, $published, $rejected] as $result) {
        foreach ($result['mail'] as $mail) {
            expect($mail['sent'])->toBeTrue();
            expect($mail['subject'])->not->toContain('{{');
        }
    }
});
