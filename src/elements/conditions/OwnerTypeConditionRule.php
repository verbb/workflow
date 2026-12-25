<?php
namespace verbb\workflow\elements\conditions;

use verbb\workflow\elements\Submission;
use verbb\workflow\elements\db\SubmissionQuery;

use Craft;
use craft\base\ElementInterface;
use craft\elements\conditions\entries\TypeConditionRule;
use craft\elements\db\ElementQueryInterface;

/**
 * Craft's own Entry Type rule, applied to the entry a submission was made on.
 */
class OwnerTypeConditionRule extends TypeConditionRule
{
    // Public Methods
    // =========================================================================

    public function getExclusiveQueryParams(): array
    {
        return ['ownerTypeId'];
    }

    public function modifyQuery(ElementQueryInterface $query): void
    {
        /* @var SubmissionQuery $query */
        $entriesService = Craft::$app->getEntries();

        $query->ownerTypeId($this->paramValue(fn($uid) => $entriesService->getEntryTypeByUid($uid)->id ?? null));
    }

    public function matchElement(ElementInterface $element): bool
    {
        /* @var Submission $element */
        return $this->matchValue($element->getOwner()?->getType()->uid);
    }
}
