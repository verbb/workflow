<?php
namespace verbb\workflow\elements\db;

use verbb\workflow\elements\Submission;
use verbb\workflow\helpers\McpBoundary;
use verbb\workflow\models\Review;

use craft\db\Query;
use craft\db\Table;
use craft\elements\db\ElementQuery;
use craft\helpers\Db;

class SubmissionQuery extends ElementQuery
{
    // Properties
    // =========================================================================

    public mixed $ownerId = null;
    public mixed $ownerSiteId = null;
    public mixed $ownerTypeId = null;
    public mixed $isComplete = null;
    public mixed $isPending = null;

    public mixed $ownerDraftId = null;
    public mixed $role = null;
    public mixed $editorId = null;
    public mixed $reviewerId = null;
    public mixed $publisherId = null;


    // Public Methods
    // =========================================================================

    public function ownerId($value): static
    {
        $this->ownerId = $value;

        return $this;
    }

    public function ownerSiteId($value): static
    {
        $this->ownerSiteId = $value;

        return $this;
    }

    public function ownerTypeId($value): static
    {
        $this->ownerTypeId = $value;

        return $this;
    }

    public function isComplete($value): static
    {
        $this->isComplete = $value;

        return $this;
    }

    public function isPending($value): static
    {
        $this->isPending = $value;

        return $this;
    }

    public function ownerDraftId($value): static
    {
        $this->ownerDraftId = $value;

        return $this;
    }

    public function role($value): static
    {
        $this->role = $value;

        return $this;
    }

    public function editorId($value): static
    {
        $this->editorId = $value;

        return $this;
    }

    public function reviewerId($value): static
    {
        $this->reviewerId = $value;

        return $this;
    }

    public function publisherId($value): static
    {
        $this->publisherId = $value;

        return $this;
    }

    protected function beforePrepare(): bool
    {
        $this->joinElementTable('workflow_submissions');

        // Users who can't view submissions match none through Craft's MCP tools, so pagination can't count them.
        if (McpBoundary::restrictsSubmissionQueries()) {
            $this->subQuery->andWhere('0 = 1');
        }

        $this->query->select([
            'workflow_submissions.id',
            'workflow_submissions.ownerId',
            'workflow_submissions.ownerSiteId',
            'workflow_submissions.isComplete',
            'workflow_submissions.isPending',
            'workflow_submissions.dateCreated',
            'workflow_submissions.dateUpdated',
        ]);

        $reviewQuery = (new Query())
            ->select(['MAX(workflow_reviews.id)'])
            ->from('{{%workflow_reviews}} workflow_reviews')
            ->where('[[workflow_reviews.submissionId]] = [[elements.id]]');

        // Join the latest review along with each submission, we want to often query on that info
        $this->subQuery->leftJoin(['lastReview' => '{{%workflow_reviews}}'], '[[lastReview.id]] = (' . $reviewQuery->getRawSql() . ')');

        if ($this->ownerId) {
            $this->subQuery->andWhere(Db::parseParam('workflow_submissions.ownerId', $this->ownerId));
        }

        if ($this->ownerSiteId) {
            $this->subQuery->andWhere(Db::parseParam('workflow_submissions.ownerSiteId', $this->ownerSiteId));
        }

        if ($this->ownerTypeId) {
            // The owner is the canonical entry, so a type changed in a draft only counts once the draft is applied.
            $this->subQuery->andWhere(['workflow_submissions.ownerId' => (new Query())
                ->select(['id'])
                ->from([Table::ENTRIES])
                ->where(Db::parseNumericParam('typeId', $this->ownerTypeId)),
            ]);
        }

        if ($this->isComplete !== null) {
            $this->subQuery->andWhere(Db::parseParam('workflow_submissions.isComplete', $this->isComplete));
        }

        if ($this->isPending !== null) {
            $this->subQuery->andWhere(Db::parseParam('workflow_submissions.isPending', $this->isPending));
        }

        if ($this->ownerDraftId) {
            $this->subQuery->andWhere(Db::parseParam('lastReview.draftId', $this->ownerDraftId));
        }

        if ($this->role) {
            $this->subQuery->andWhere(Db::parseParam('lastReview.role', $this->role));
        }

        if ($this->editorId) {
            // Someone who revokes a submission isn't its editor, unless that's the only review it has from one
            $submittedQuery = (new Query())
                ->from('{{%workflow_reviews}} submittedReviews')
                ->where('[[submittedReviews.submissionId]] = [[workflow_reviews.submissionId]]')
                ->andWhere(['submittedReviews.role' => Review::ROLE_EDITOR])
                ->andWhere(['not', ['submittedReviews.status' => Review::STATUS_REVOKED]]);

            $roleReviewQuery = (clone $reviewQuery)
                ->andWhere(Db::parseParam('workflow_reviews.role', Review::ROLE_EDITOR))
                ->andWhere([
                    'or',
                    ['not', ['workflow_reviews.status' => Review::STATUS_REVOKED]],
                    ['not exists', $submittedQuery],
                ])
                ->andWhere(Db::parseParam('workflow_reviews.userId', $this->editorId));

            $this->subQuery->innerJoin(['editorReview' => '{{%workflow_reviews}}'], '[[editorReview.id]] = (' . $roleReviewQuery->getRawSql() . ')');
        }

        if ($this->reviewerId) {
            $roleReviewQuery = (clone $reviewQuery)
                ->andWhere(Db::parseParam('workflow_reviews.role', Review::ROLE_REVIEWER))
                ->andWhere(Db::parseParam('workflow_reviews.userId', $this->reviewerId));

            $this->subQuery->innerJoin(['reviewerReview' => '{{%workflow_reviews}}'], '[[reviewerReview.id]] = (' . $roleReviewQuery->getRawSql() . ')');
        }

        if ($this->publisherId) {
            $roleReviewQuery = (clone $reviewQuery)
                ->andWhere(Db::parseParam('workflow_reviews.role', Review::ROLE_PUBLISHER))
                ->andWhere(Db::parseParam('workflow_reviews.userId', $this->publisherId));

            $this->subQuery->innerJoin(['publisherReview' => '{{%workflow_reviews}}'], '[[publisherReview.id]] = (' . $roleReviewQuery->getRawSql() . ')');
        }

        if ($this->_orderByLastReviewDate()) {
            $this->subQuery->addSelect(['lastReviewDate' => 'lastReview.dateCreated']);
        }

        return parent::beforePrepare();
    }

    public function exists($db = null): bool
    {
        $orderBy = $this->orderBy;

        // Craft drops the selected columns for this check, including the one we sort by, and the order doesn't matter
        if ($this->_orderByLastReviewDate() && $this->getCachedResult() === null) {
            $this->orderBy = [];
        }

        try {
            return parent::exists($db);
        } finally {
            $this->orderBy = $orderBy;
        }
    }


    // Protected Methods
    // =========================================================================

    protected function statusCondition(string $status): mixed
    {
        return match ($status) {
            Review::STATUS_APPROVED => [
                'lastReview.status' => Review::STATUS_APPROVED,
            ],
            // A reviewer's approval becomes the latest review while the submission still waits for the next stage.
            Review::STATUS_PENDING => [
                'or',
                ['lastReview.status' => Review::STATUS_PENDING],
                ['workflow_submissions.isPending' => true],
            ],
            Review::STATUS_REJECTED => [
                'lastReview.status' => Review::STATUS_REJECTED,
            ],
            Review::STATUS_REVOKED => [
                'lastReview.status' => Review::STATUS_REVOKED,
            ],
            default => parent::statusCondition($status),
        };
    }


    // Private Methods
    // =========================================================================

    private function _orderByLastReviewDate(): bool|string
    {
        if ($this->orderBy) {
            if (is_string($this->orderBy)) {
                return strstr($this->orderBy, 'lastReviewDate');
            }

            if (is_array($this->orderBy)) {
                return isset($this->orderBy['lastReviewDate']);
            }
        }

        return false;
    }
}
