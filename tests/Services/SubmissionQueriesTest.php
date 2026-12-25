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

    // The status alone misses a submission a reviewer has approved but a publisher hasn't.
    expect($query()->status('pending')->ids())->toBe([$ids[0]]);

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
