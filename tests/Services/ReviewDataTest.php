<?php

it('renders raw and previously encoded notes safely', function(string $notes) {
    $review = new verbb\workflow\models\Review();
    $review->setNotes($notes);
    expect($review->getNotes())->toBe('&lt;strong&gt;Review &amp; feedback&lt;/strong&gt; 😀');
})->with(['<strong>Review & feedback</strong> 😀', '&lt;strong&gt;Review &amp; feedback&lt;/strong&gt; 😀']);

it('validates the stored byte length of review notes', function(string $notes, bool $valid) {
    $review = new verbb\workflow\models\Review();
    $review->setNotes($notes);
    expect($review->validate())->toBe($valid);
})->with([
    'boundary' => [str_repeat('a', 65535), true],
    'overflow' => [str_repeat('a', 65536), false],
    'encoded overflow' => [str_repeat('&', 14000), false],
    'multibyte overflow' => [str_repeat('😀', 17000), false],
]);

it('refuses malformed review snapshot encoding', function() {
    $review = new verbb\workflow\models\Review(['data' => ['title' => "\xB1\x31"]]);
    expect($review->validate())->toBeFalse();
    expect($review->hasErrors('data'))->toBeTrue();
});

it('tracks additions removals and changed field values', function() {
    $content = verbb\workflow\Workflow::$plugin->getContent();
    $diff = $content->getDiff(['title' => 'Before', 'slug' => 'removed', 'fields' => ['summary:1' => 'Original']], ['title' => 'After', 'enabled' => true, 'fields' => ['summary:1' => 'Revised']]);
    expect($diff['title']['type'])->toBe('change');
    expect($diff['slug']['type'])->toBe('remove');
    expect($diff['enabled']['type'])->toBe('add');
    expect($diff['fields']['summary:1']['type'])->toBe('change');
});

it('counts every change of the same kind', function() {
    $rejected = workflowAction(workflowSubmission('draft'), 'reject-submission');
    $resubmitted = workflowResubmit($rejected, overrides: ['body' => ['title' => 'Corrected title', 'fields' => ['summary' => 'Corrected submission', 'localizedSummary' => 'Corrected localized content']]]);
    workflowAssertSuccess($resubmitted);
    $submission = verbb\workflow\Workflow::$plugin->getSubmissions()->getSubmissionById($resubmitted['submission']['id'], $resubmitted['target']['siteId']);
    expect((int)verbb\workflow\Workflow::$plugin->getContent()->getContentChangesTotalCount($submission))->toBe(3);
});

it('compares dates by their moment rather than their time zone', function(mixed $before, mixed $after, bool $changed) {
    $content = verbb\workflow\Workflow::$plugin->getContent();
    $diff = $content->getDiff(['fields' => ['date:1' => $before]], ['fields' => ['date:1' => $after]]);
    expect($diff !== [])->toBe($changed);

    $submission = new class extends verbb\workflow\elements\Submission {
        public array $testReviews = [];

        public function getReviews(): array
        {
            return $this->testReviews;
        }
    };
    $submission->testReviews = array_map(fn(mixed $value) => new verbb\workflow\models\Review(['data' => ['fields' => ['date:1' => $value]]]), [$after, $before]);
    expect($content->getContentChangesTotalCount($submission))->toBe($changed ? 1 : 0);
})->with([
    'another time zone' => ['2027-02-10T10:00:00-08:00', '2027-02-10T19:00:00+01:00', false],
    'another date' => ['2027-02-10T10:00:00-08:00', '2027-02-10T19:30:00+01:00', true],
    'a table' => [[['col1' => '2027-02-10T10:00:00-08:00']], [['col1' => '2027-02-10T19:00:00+01:00']], false],
    'a nested entry' => [['uid' => ['type' => 'event', 'fields' => ['date' => '2027-02-10T10:00:00-08:00']]], ['uid' => ['type' => 'event', 'fields' => ['date' => '2027-02-10T19:00:00+01:00']]], false],
    'text' => ['10 February', '11 February', true],
    'text with a null byte' => ["10\0February", "11\0February", true],
]);

it('shows a change of zone on dates that keep their own', function(bool $showTimeZone) {
    $fields = Craft::$app->getFields();
    $service = new class extends craft\services\Fields {
        public bool $showTimeZone = false;

        public function getFieldById(int $fieldId): ?craft\base\FieldInterface
        {
            return new craft\fields\Date(['id' => $fieldId, 'handle' => 'date', 'showTime' => true, 'showTimeZone' => $this->showTimeZone]);
        }
    };
    $service->showTimeZone = $showTimeZone;
    Craft::$app->set('fields', $service);

    try {
        // Craft stores these the same way as other dates, so only the field can tell them apart
        $diff = verbb\workflow\Workflow::$plugin->getContent()->getDiff(['fields' => ['date:1' => '2027-02-10T10:00:00-08:00']], ['fields' => ['date:1' => '2027-02-10T19:00:00+01:00']]);
        expect($diff !== [])->toBe($showTimeZone);
    } finally {
        Craft::$app->set('fields', $fields);
    }
})->with(['its own time zone' => true, 'the time zone of whoever saved it' => false]);

it('ignores values that older reviews did not store', function() {
    $content = verbb\workflow\Workflow::$plugin->getContent();
    $stored = ['title' => 'Same', 'parentId' => 5, 'otherAuthorIds' => [7], 'siteStatuses' => [Craft::$app->getSites()->getPrimarySite()->uid => true]];
    expect($content->getDiff(['title' => 'Same'], $stored))->toBe([]);
    expect(array_keys($content->getDiff([], $stored)))->toEqualCanonicalizing(array_keys($stored));
});

it('compares the status of sites that still exist', function() {
    $content = verbb\workflow\Workflow::$plugin->getContent();
    $site = Craft::$app->getSites()->getPrimarySite();
    expect($content->getDiff(['siteStatuses' => [$site->uid => true, 'deleted-site' => true]], ['siteStatuses' => [$site->uid => true]]))->toBe([]);
    expect($content->getDiff(['siteStatuses' => [$site->uid => true]], ['siteStatuses' => [$site->uid => false]])['siteStatuses'])->toHaveKey($site->handle);
});

it('tracks the order of additional authors', function() {
    $content = verbb\workflow\Workflow::$plugin->getContent();
    expect($content->getDiff(['otherAuthorIds' => [7, 9]], ['otherAuthorIds' => [7, 9]]))->toBe([]);
    expect($content->getDiff([], ['otherAuthorIds' => []]))->toBe([]);
    expect($content->getDiff(['otherAuthorIds' => [7, 9]], ['otherAuthorIds' => [9, 7]]))->toEqual(['otherAuthorIds' => ['type' => 'change', 'oldvalue' => '7, 9', 'newvalue' => '9, 7']]);
});

it('excludes reviewer stage metadata from content differences and revision attributes', function() {
    $content = verbb\workflow\Workflow::$plugin->getContent();
    expect($content->getDiff(['title' => 'Same'], ['title' => 'Same', 'reviewerGroupUid' => 'stage-uid']))->toBe([]);
    $fixture = workflowSubmission('draft', context: ['reviewStages' => 1]);
    $reviewed = workflowAction($fixture, 'approve-review', 'reviewerOne');
    workflowAssertSuccess($reviewed);
    $result = workflowRequest(['route' => 'workflow/reviews/get-compare-modal-body', 'body' => ['reviewId' => $reviewed['submission']['reviewId']]]);
    workflowAssertSuccess($result);
    expect($result['html'])->not->toContain('reviewerGroupUid');
});

it('finds content that only changed order', function(array $old, array $new) {
    $content = verbb\workflow\Workflow::$plugin->getContent();
    $old = ['title' => 'Same', 'fields' => ['content:1' => $old]];
    $new = ['title' => 'Same', 'fields' => ['content:1' => $new]];
    expect($content->getDiff($old, $new)['fields']['content:1']['type'] ?? null)->toBe('change');
    expect($content->getDiff($new, $new))->toBe([]);

    $submission = new verbb\workflow\elements\Submission();
    $reviews = [new verbb\workflow\models\Review(['data' => $new]), new verbb\workflow\models\Review(['data' => $old])];
    (fn() => $this->_reviews = $reviews)->call($submission);
    expect($content->getContentChangesTotalCount($submission))->toBe(1);
})->with([
    'nested entries' => [[10 => ['title' => 'One'], 11 => ['title' => 'Two']], [11 => ['title' => 'Two'], 10 => ['title' => 'One']]],
    'relations' => [[10, 11], [11, 10]],
    'table rows' => [[['col1' => 'One'], ['col1' => 'Two']], [['col1' => 'Two'], ['col1' => 'One']]],
    'inside a content block' => [['fields' => ['related' => [10, 11]]], ['fields' => ['related' => [11, 10]]]],
]);

it('gives fields with named values a change type', function(array $old, array $new) {
    $diff = verbb\workflow\Workflow::$plugin->getContent()->getDiff(['fields' => ['content:1' => $old]], ['fields' => ['content:1' => $new]]);
    expect($diff['fields']['content:1']['type'] ?? null)->toBe('change');
})->with([
    'link' => [['value' => 'https://old.example.test', 'type' => 'url'], ['value' => 'https://new.example.test', 'type' => 'email']],
    'content block' => [['fields' => ['summary' => 'Old']], ['fields' => ['summary' => 'New']]],
]);

it('indexes reviews by submission once when upgrading', function() {
    ob_start();
    expect((new verbb\workflow\migrations\m261225_000000_reviews_submission_index())->safeUp())->toBeTrue();
    ob_end_clean();
    $schema = Craft::$app->getDb()->getSchema();
    $indexes = $schema->getTableIndexes($schema->getRawTableName(verbb\workflow\records\Review::tableName()), true);
    expect(array_filter($indexes, fn($index) => $index->columnNames === ['submissionId']))->toHaveCount(1);
});
