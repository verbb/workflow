<?php

use verbb\workflow\elements\Submission;
use verbb\workflow\elements\conditions\OwnerTypeConditionRule;
use verbb\workflow\elements\conditions\PendingConditionRule;
use verbb\workflow\elements\conditions\RoleConditionRule;

it('filters completed and pending flags independently including false values', function() {
    $pending = workflowSubmission('draft');
    $rejected = workflowAction(workflowSubmission('draft'), 'reject-submission');
    $revoked = workflowAction(workflowSubmission('draft'), 'revoke-submission', 'editor');
    $approved = workflowApprove(workflowSubmission('draft'));
    foreach ([$rejected, $revoked, $approved] as $result) {
        workflowAssertSuccess($result);
    }
    $ids = array_map(fn($fixture) => $fixture['submission']['id'], [$pending, $rejected, $revoked, $approved]);
    $query = fn() => Submission::find()->id($ids)->siteId($pending['target']['siteId'])->status(null)->orderBy(['id' => SORT_ASC]);
    expect($query()->isComplete(false)->ids())->toBe([$ids[0], $ids[1]]);
    expect($query()->isComplete(true)->ids())->toBe([$ids[2], $ids[3]]);
    expect($query()->isPending(false)->ids())->toBe([$ids[1], $ids[2], $ids[3]]);
    expect($query()->isPending(true)->ids())->toBe([$ids[0]]);
    expect($query()->isComplete(false)->isPending(false)->ids())->toBe([$ids[1]]);
    expect($query()->status('rejected')->ids())->toBe([$ids[1]]);
});

it('finds submissions waiting for a publisher as pending', function() {
    $reviewed = workflowAction(workflowSubmission('draft', context: ['reviewStages' => 1]), 'approve-review', 'reviewerOne');
    workflowAssertSuccess($reviewed);
    $published = workflowApprove(workflowSubmission('draft'));
    workflowAssertSuccess($published);
    $ids = [$reviewed['submission']['id'], $published['submission']['id']];
    expect(Submission::find()->id($ids)->siteId($reviewed['target']['siteId'])->status('pending')->ids())->toBe([$ids[0]]);
});

it('combines editor reviewer and publisher filters', function() {
    $fixture = workflowSubmission('draft', context: ['reviewStages' => 1]);
    $reviewed = workflowAction($fixture, 'approve-review', 'reviewerOne');
    workflowAssertSuccess($reviewed);
    $published = workflowApprove($reviewed);
    workflowAssertSuccess($published);
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $query = Submission::find()->id($fixture['submission']['id'])->siteId($fixture['target']['siteId'])->editorId($f['users']['editor'])->reviewerId($f['users']['reviewerOne'])->publisherId($f['users']['publisher']);
    expect($query->ids())->toBe([$fixture['submission']['id']]);
});

it('finds a submission on the site it was made on', function() {
    $fixture = workflowSubmission('draft', 1);
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $primary = Submission::find()->id($fixture['submission']['id'])->siteId($f['sites'][0])->status(null)->one();
    expect($primary->getOwnerSiteSubmission()->siteId)->toBe($f['sites'][1]);
    expect($primary->getOwnerSiteSubmission()->id)->toBe($primary->id);
});

it('lists each submission once in the widget for all sites', function() {
    $fixture = workflowSubmission('draft');
    $id = $fixture['submission']['id'];
    expect((int)Submission::find()->id($id)->siteId('*')->status(null)->count())->toBe(2);
    Craft::$app->getUser()->setIdentity(craft\elements\User::find()->admin()->one());
    $widget = new verbb\workflow\widgets\Submissions(['siteId' => '*', 'limit' => 1000]);
    expect(preg_match_all("~submissions/edit/{$id}\\b~", $widget->getBodyHtml()))->toBe(1);
});

it('keeps the editor who submitted an entry when it is revoked', function(string $user) {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $fixture = workflowSubmission('draft');
    $id = $fixture['submission']['id'];
    $siteId = $fixture['target']['siteId'];
    workflowAssertSuccess($user === 'publisher' ? workflowStatus($fixture, 'revoked') : workflowAction($fixture, 'revoke-submission', $user));
    $submission = Submission::find()->id($id)->siteId($siteId)->status('revoked')->one();
    expect($submission->getEditorId())->toBe($f['users']['editor']);
    expect($submission->getLastReview()->getUser()->id)->toBe($f['users'][$user]);
    expect(Submission::find()->id($id)->siteId($siteId)->editorId($f['users']['editor'])->ids())->toBe([$id]);
    expect(Submission::find()->id($id)->siteId($siteId)->editorId($f['users']['publisher'])->ids())->toBe([]);
})->with(['editor', 'publisher']);

it('keeps the editor of an older submission that only has its revoked review', function() {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $fixture = workflowSubmission('draft');
    $id = $fixture['submission']['id'];
    $siteId = $fixture['target']['siteId'];
    workflowAssertSuccess(workflowAction($fixture, 'revoke-submission', 'editor'));
    // Upgrading from Workflow 1 made one review for each submission, with its last status.
    Craft::$app->getDb()->createCommand()->delete('{{%workflow_reviews}}', ['submissionId' => $id, 'status' => 'pending'])->execute();
    expect(Submission::find()->id($id)->siteId($siteId)->status(null)->one()->getEditorId())->toBe($f['users']['editor']);
    expect(Submission::find()->id($id)->siteId($siteId)->status(null)->editorId($f['users']['editor'])->ids())->toBe([$id]);
});

it('shows every submission in the widget when its limit is blank', function() {
    workflowSubmission('draft');
    workflowSubmission('draft');
    Craft::$app->getUser()->setIdentity(craft\elements\User::find()->admin()->one());
    $count = function(mixed $limit) {
        $config = ['type' => verbb\workflow\widgets\Submissions::class, 'settings' => ['siteId' => '*', 'limit' => $limit]];
        $widget = Craft::$app->getDashboard()->createWidget($config);
        expect($widget->validate())->toBeTrue();
        return substr_count((string)$widget->getBodyHtml(), 'class="workflow-block"');
    };
    $total = (int)Submission::find()->siteId('*')->unique()->status('pending')->count();
    expect($total)->toBeGreaterThan(1);
    expect($count(''))->toBe($total);
    expect($count('1'))->toBe(1);
    expect($count('0'))->toBe(0);
});

it('keeps template query criteria consistent with element queries', function() {
    $fixture = workflowSubmission('draft');
    $variable = new verbb\workflow\variables\WorkflowVariable();
    $query = $variable->submissions(['ownerId' => $fixture['target']['canonicalId'], 'ownerSiteId' => $fixture['target']['siteId'], 'ownerDraftId' => $fixture['target']['draftId'], 'isPending' => true, 'isComplete' => false]);
    expect($query->ids())->toBe([$fixture['submission']['id']]);
});

it('filters submissions by the type of the entry they were made on', function() {
    $f = json_decode(file_get_contents(CRAFT_BASE_PATH . '/../fixtures.json'), true);
    $entries = Craft::$app->getEntries();
    $articleType = $entries->getEntryTypeById($f['typeId']);
    $otherType = $entries->getEntryTypeById($f['blockTypeId']);

    $article = workflowSubmission('draft');
    $other = workflowSubmission('draft');
    craft\helpers\Db::update(craft\db\Table::ENTRIES, ['typeId' => $otherType->id], ['id' => $other['target']['canonicalId']]);

    $ids = [$article['submission']['id'], $other['submission']['id']];
    $query = fn() => Submission::find()->id($ids)->siteId($article['target']['siteId'])->status(null)->orderBy(['id' => SORT_ASC]);
    expect($query()->ownerTypeId($articleType->id)->ids())->toBe([$ids[0]]);
    expect($query()->ownerTypeId([$articleType->id, $otherType->id])->ids())->toBe($ids);
    expect($query()->ownerTypeId(['not', $articleType->id])->ids())->toBe([$ids[1]]);

    // Go through a saved config, as custom sources do, and check both halves of the rule agree.
    $cases = [
        ['in', [$articleType->uid], [$ids[0]]],
        ['in', [$articleType->uid, $otherType->uid], $ids],
        ['ni', [$articleType->uid], [$ids[1]]],
        ['in', [], $ids],
    ];

    foreach ($cases as [$operator, $values, $expected]) {
        $condition = Submission::createCondition();
        $rule = Craft::$app->getConditions()->createConditionRule(['class' => OwnerTypeConditionRule::class, 'operator' => $operator, 'values' => $values]);
        $condition->addConditionRule($rule);
        $condition = Craft::$app->getConditions()->createCondition($condition->getConfig());
        expect($condition->getConditionRules())->toHaveCount(1);

        $filtered = $query();
        $condition->modifyQuery($filtered);
        expect($filtered->ids())->toBe($expected);

        $matched = array_values(array_filter($query()->all(), fn($submission) => $condition->matchElement($submission)));
        expect(array_map(fn($submission) => $submission->id, $matched))->toBe($expected);
    }
});

it('filters submissions waiting on someone, including between review stages', function() {
    $pending = workflowSubmission('draft');
    $betweenStages = workflowAction(workflowSubmission('draft', context: ['reviewStages' => 1]), 'approve-review', 'reviewerOne');
    $rejected = workflowAction(workflowSubmission('draft'), 'reject-submission');

    foreach ([$betweenStages, $rejected] as $result) {
        workflowAssertSuccess($result);
    }

    $ids = array_map(fn($fixture) => $fixture['submission']['id'], [$pending, $betweenStages, $rejected]);
    $query = fn() => Submission::find()->id($ids)->siteId($pending['target']['siteId'])->status(null)->orderBy(['id' => SORT_ASC]);

    // The status finds the same ones as the condition.
    expect($query()->status('pending')->ids())->toBe([$ids[0], $ids[1]]);

    foreach ([[true, [$ids[0], $ids[1]]], [false, [$ids[2]]]] as [$value, $expected]) {
        $condition = Submission::createCondition();
        $condition->addConditionRule(Craft::$app->getConditions()->createConditionRule(['class' => PendingConditionRule::class, 'value' => $value]));
        $condition = Craft::$app->getConditions()->createCondition($condition->getConfig());
        expect($condition->getConditionRules())->toHaveCount(1);

        $filtered = $query();
        $condition->modifyQuery($filtered);
        expect($filtered->ids())->toBe($expected);

        $matched = array_values(array_filter($query()->all(), fn($submission) => $condition->matchElement($submission)));
        expect(array_map(fn($submission) => $submission->id, $matched))->toBe($expected);
    }
});

it('filters submissions last reviewed by a reviewer, including from rules saved with the old value', function() {
    $submitted = workflowSubmission('draft');
    $reviewed = workflowAction(workflowSubmission('draft', context: ['reviewStages' => 1]), 'approve-review', 'reviewerOne');
    workflowAssertSuccess($reviewed);

    $ids = [$submitted['submission']['id'], $reviewed['submission']['id']];
    $query = fn() => Submission::find()->id($ids)->siteId($submitted['target']['siteId'])->status(null)->orderBy(['id' => SORT_ASC]);

    foreach (['reviewer', 'Rreviewer'] as $value) {
        foreach (['in' => [$ids[1]], 'ni' => [$ids[0]]] as $operator => $expected) {
            $condition = Submission::createCondition();
            $condition->addConditionRule(Craft::$app->getConditions()->createConditionRule(['class' => RoleConditionRule::class, 'operator' => $operator, 'values' => [$value]]));
            $rule = $condition->getConditionRules()[0];
            expect($rule->getValues())->toBe(['reviewer'])
                ->and($rule->getHtml())->toContain('value="reviewer"')->not->toContain('Rreviewer');

            $filtered = $query();
            $condition->modifyQuery($filtered);
            expect($filtered->ids())->toBe($expected);

            $matched = array_values(array_filter($query()->all(), fn($submission) => $condition->matchElement($submission)));
            expect(array_map(fn($submission) => $submission->id, $matched))->toBe($expected);
        }
    }
});

function workflowQueries(callable $run): array
{
    $db = Craft::$app->getDb();
    $profiling = $db->enableProfiling;
    $db->enableProfiling = true;
    $logger = Craft::getLogger();
    $logger->flushInterval = PHP_INT_MAX;
    $before = count($logger->messages);
    $run();
    $messages = array_filter(array_slice($logger->messages, $before), fn($message) => $message[1] === yii\log\Logger::LEVEL_PROFILE_BEGIN && str_starts_with($message[2], 'yii\db\Command'));
    $db->enableProfiling = $profiling;
    return array_column($messages, 0);
}

it('loads the reviews, users and drafts for an index of submissions together', function() {
    $ids = array_map(fn() => workflowSubmission('draft')['submission']['id'], range(1, 3));
    $query = verbb\workflow\elements\Submission::find()->id($ids)->status(null);
    $submissions = Closure::bind(fn() => static::indexElements($query, '*'), null, verbb\workflow\elements\Submission::class)();
    expect($submissions)->toHaveCount(3);

    $queries = workflowQueries(function() use ($submissions) {
        foreach ($submissions as $submission) {
            expect($submission->getStatus())->toBe('pending');
            expect($submission->getEditor()?->username)->toBe('editor');
            expect($submission->getReviewableEntry()?->getIsDraft())->toBeTrue();

            foreach ($submission->getReviews() as $review) {
                $review->getUser();
                $review->hasChanges();
            }
        }
    });
    expect($queries)->toBeEmpty();
});

it('loads the reviews for the entry sidebar once', function() {
    // An entry's sidebar shows every submission it has had
    $fixture = workflowSubmission('draft');
    workflowAssertSuccess(workflowApprove($fixture));
    $entry = craft\elements\Entry::find()->id($fixture['target']['canonicalId'])->siteId($fixture['target']['siteId'])->status(null)->one();
    $view = Craft::$app->getView();
    $mode = $view->getTemplateMode();
    $user = Craft::$app->getUser();
    $identity = $user->getIdentity();
    $view->setTemplateMode(craft\web\View::TEMPLATE_MODE_CP);
    $user->setIdentity(craft\elements\User::find()->admin()->one());
    $html = null;

    try {
        $queries = workflowQueries(function() use ($entry, &$html) {
            $html = Closure::bind(fn() => $this->_renderEntrySidebarPanel($entry, 'publisher-pane'), verbb\workflow\Workflow::$plugin->getService(), verbb\workflow\services\Service::class)();
        });
    } finally {
        $view->setTemplateMode($mode);
        $user->setIdentity($identity);
    }

    expect($html)->toContain('Approved');
    expect(array_filter($queries, fn(string $sql) => str_contains($sql, '`data`') && str_contains($sql, 'FROM `workflow_reviews`')))->toHaveCount(1);
});

it('checks for submissions when ordering by the last review date', function(string|array $orderBy) {
    $id = workflowSubmission('draft')['submission']['id'];
    $query = fn() => verbb\workflow\elements\Submission::find()->id($id)->status(null)->orderBy($orderBy);
    expect($query()->exists())->toBeTrue();
    expect($query()->isComplete(true)->exists())->toBeFalse();
    expect($query()->one()?->id)->toBe($id);
})->with(['lastReviewDate desc', [['lastReviewDate' => SORT_DESC]]]);
