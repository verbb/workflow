<?php

it('submits front-end content from a custom fields location', function(bool $json) {
    $result = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'json' => $json, 'user' => 'editor', 'body' => ['workflow-action' => 'save-submission', 'fieldsLocation' => 'article', 'article' => ['summary' => 'Custom form fields'], 'fields' => []]]);
    workflowAssertSuccess($result);
    expect($result['entry']['summary'])->toBe('Custom form fields');
    expect($result['submission']['pending'])->toBeTrue();
    expect($result['submission']['reviewCount'])->toBe(1);
})->with([true, false]);

it('rejects anonymous front-end submissions before creating review history', function(bool $json) {
    $result = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'json' => $json, 'user' => 'guest', 'body' => ['workflow-action' => 'save-submission']]);
    expect($result['exception']['class'] ?? null)->toBeIn([yii\web\UnauthorizedHttpException::class, yii\web\ForbiddenHttpException::class]);
    expect($result['submission'] ?? null)->toBeNull();
})->with([true, false]);

it('rejects a front-end submission when Craft creation permission was removed', function() {
    workflowWithPermissions(['editors' => ['remove' => ['createEntries']]], function() {
        $result = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'user' => 'editor', 'body' => ['workflow-action' => 'save-submission']]);
        workflowAssertDenied($result);
        expect($result['submission'] ?? null)->toBeNull();
    });
    workflowAssertSuccess(workflowSubmission('frontend'));
});

it('does not record a front-end submission with invalid required content', function(bool $json) {
    $result = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'json' => $json, 'user' => 'editor', 'body' => ['workflow-action' => 'save-submission', 'fields' => ['summary' => '']]]);
    expect($result['exception']['class'] ?? null)->toBe(yii\web\BadRequestHttpException::class);
    expect($result['exception']['message'])->toContain('Summary');
    expect($result['submission'] ?? null)->toBeNull();
})->with([true, false]);

it('submits a front-end form with blank dates', function(array $dates, ?string $namespace) {
    $result = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'user' => 'editor', 'namespace' => $namespace, 'body' => ['workflow-action' => 'save-submission'] + $dates]);
    workflowAssertSuccess($result);
    expect($result['submission']['pending'])->toBeTrue();
    $entry = craft\elements\Entry::find()->id($result['target']['elementId'])->drafts(null)->siteId($result['target']['siteId'])->status(null)->one();
    expect($entry->title)->toBe($result['entry']['title'])->not->toBeEmpty();
    expect($entry->expiryDate?->format('Y-m-d'))->toBe(is_string($dates['expiryDate'] ?? null) && $dates['expiryDate'] ? $dates['expiryDate'] : null);
})->with([
    'both' => [['postDate' => '', 'expiryDate' => '']],
    'one of them' => [['postDate' => '', 'expiryDate' => '2030-01-01']],
    'date and time inputs' => [['expiryDate' => ['date' => '', 'time' => '', 'timezone' => 'UTC']]],
    'none' => [['expiryDate' => '2030-01-01']],
    'no date inputs' => [[]],
])->with(['plain' => null, 'namespaced' => 'form.entry', 'namespaced with brackets' => 'form[entry]']);

it('says why a front-end submission was refused', function(string $user, array $body, string $reason, bool $json) {
    $result = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'json' => $json, 'user' => $user, 'body' => ['workflow-action' => 'save-submission'] + $body]);
    expect($result['exception']['class'] ?? null)->toBe(yii\web\BadRequestHttpException::class);
    expect($result['exception']['message'])->toContain($reason);
    expect($result['submission'] ?? null)->toBeNull();
})->with([
    'someone who is not an editor' => ['publisher', [], 'You are not allowed to perform this Workflow action.'],
    'a title that is too long' => ['editor', ['title' => str_repeat('a', 300)], 'at most 255 characters'],
])->with([true, false]);

it('says that an entry could not be created when Craft answers with a page', function() {
    $result = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'json' => false, 'user' => 'editor', 'createAnswersWithPage' => true, 'body' => ['workflow-action' => 'save-submission']]);
    expect($result['exception']['class'] ?? null)->toBe(yii\web\BadRequestHttpException::class);
    expect($result['exception']['message'])->toBe('Unable to create draft entry.');
    // The error page is sent with this response, so it can't still be set to render Craft's page.
    expect($result['responseFormat'])->toBe('html');
});

it('leaves other entries alone when Craft does not create a draft', function() {
    $query = fn() => craft\elements\Entry::find()->select(['elements.id', 'elements_sites.title'])->siteId('*')->status(null)->drafts(null)->orderBy(['elements.id' => SORT_ASC, 'elements_sites.siteId' => SORT_ASC])->asArray()->all();
    $before = $query();
    expect($before)->not->toBeEmpty();
    $result = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'user' => 'publisher', 'cancelCreate' => true, 'body' => ['workflow-action' => 'save-submission', 'title' => 'Not for another entry']]);
    expect($result['exception']['class'] ?? null)->toBe(yii\web\BadRequestHttpException::class);
    expect($result['exception']['message'])->toBe('Unable to create draft entry.');
    expect($query())->toBe($before);
});

it('stores the status of a disabled site when submitting from the front end', function() {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $result = workflowRequest(['route' => 'workflow/elements/save-entry', 'cp' => false, 'user' => 'editor', 'disabledSite' => $f['sites'][1], 'body' => ['workflow-action' => 'save-submission']]);
    workflowAssertSuccess($result);
    expect(array_keys($result['history'][0]['data']['siteStatuses']))->toEqualCanonicalizing(array_column(Craft::$app->getSites()->getAllSites(true), 'uid'));
});
