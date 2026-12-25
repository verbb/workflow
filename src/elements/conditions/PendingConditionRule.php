<?php
namespace verbb\workflow\elements\conditions;

use verbb\workflow\elements\Submission;
use verbb\workflow\elements\db\SubmissionQuery;

use Craft;
use craft\base\ElementInterface;
use craft\base\conditions\BaseLightswitchConditionRule;
use craft\elements\conditions\ElementConditionRuleInterface;
use craft\elements\db\ElementQueryInterface;

/**
 * Whether a submission is waiting on a reviewer or publisher. Craft doesn't allow its Status rule in custom sources,
 * and the status is “approved” between review stages, while the submission is still pending.
 */
class PendingConditionRule extends BaseLightswitchConditionRule implements ElementConditionRuleInterface
{
    // Public Methods
    // =========================================================================

    public function getLabel(): string
    {
        return Craft::t('workflow', 'Pending');
    }

    public function getExclusiveQueryParams(): array
    {
        return ['isPending'];
    }

    public function modifyQuery(ElementQueryInterface $query): void
    {
        /* @var SubmissionQuery $query */
        $query->isPending($this->value);
    }

    public function matchElement(ElementInterface $element): bool
    {
        /* @var Submission $element */
        return $this->matchValue((bool)$element->isPending);
    }
}
