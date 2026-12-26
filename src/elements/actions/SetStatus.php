<?php
namespace verbb\workflow\elements\actions;

use verbb\workflow\Workflow;
use verbb\workflow\models\Review;

use Craft;
use craft\controllers\ElementIndexesController;
use craft\elements\actions\SetStatus as BaseSetStatus;
use craft\elements\db\ElementQueryInterface;
use craft\errors\InvalidElementException;

use yii\web\HttpException;

class SetStatus extends BaseSetStatus
{
    // Properties
    // =========================================================================

    public ?string $status = null;


    // Public Methods
    // =========================================================================

    public function getTriggerLabel(): string
    {
        return Craft::t('app', 'Set Status');
    }

    public function getTriggerHtml(): ?string
    {
        $currentUser = Craft::$app->getUser()->getIdentity();
        $controller = Craft::$app->controller;

        // The current site is always the primary one in the control panel, so use the site the index is showing.
        $siteId = $controller instanceof ElementIndexesController ? $controller->getElementQuery()->siteId : null;
        $site = is_numeric($siteId) ? Craft::$app->getSites()->getSiteById((int)$siteId) : null;

        if (!$site) {
            $site = Craft::$app->getSites()->getCurrentSite();
        }

        return Craft::$app->getView()->renderTemplate('workflow/_elementactions/status', [
            'statuses' => Workflow::$plugin->getSubmissionPermissions()->getAllowedBulkStatuses($currentUser, $site),
        ]);
    }

    public function performAction(ElementQueryInterface $query): bool
    {
        $submissionsService = Workflow::$plugin->getSubmissions();

        $submissions = $query->all();
        $failCount = 0;
        $notesRequired = false;
        $approvedOwnerIds = [];
        $hasOtherSubmissions = false;

        $currentUser = Craft::$app->getUser()->getIdentity();

        foreach ($submissions as $submission) {
            $submission = $submission->getOwnerSiteSubmission();

            // Skip if there's nothing to change
            if (!$submission->isStatusChange($this->status)) {
                continue;
            }

            if (!Workflow::$plugin->getSubmissionPermissions()->canChangeStatus($currentUser, $submission, $this->status)) {
                $failCount++;

                continue;
            }

            // There's nowhere to add notes here, so these have to be approved from the submission or entry.
            if ($this->status === Review::STATUS_APPROVED && Workflow::$plugin->getSettings()->getPublisherNotesRequired($submission->getOwnerSite())) {
                $notesRequired = true;
                $failCount++;

                continue;
            }

            // Craft records what a draft changed on its entry once the request has ended. Applying another draft of that entry
            // before then would put back the old content.
            if ($this->status === Review::STATUS_APPROVED && in_array($submission->ownerId, $approvedOwnerIds, true)) {
                $hasOtherSubmissions = true;
                $failCount++;

                continue;
            }

            try {
                $success = $submissionsService->triggerSubmissionStatus($this->status, $submission);
            } catch (InvalidElementException|HttpException $e) {
                // Approving applies the draft, which throws when it's refused. Carry on with the other submissions.
                Workflow::error("Unable to set submission {$submission->id} to {$this->status}: {$e->getMessage()}");

                $success = false;
            }

            if (!$success) {
                $failCount++;

                continue;
            }

            $approvedOwnerIds[] = $submission->ownerId;

            // Update it to reflect it back in the table
            $submission->clearReviews();
        }

        if ($notesRequired) {
            $this->setMessage(Craft::t('workflow', 'Notes are required to approve. Open each submission to add them.'));

            return $failCount !== count($submissions);
        }

        // Did all of them fail?
        if ($failCount === count($submissions)) {
            if (count($submissions) === 1) {
                $this->setMessage(Craft::t('workflow', 'Could not update status due to a validation error.'));
            } else {
                $this->setMessage(Craft::t('workflow', 'Could not update statuses due to validation errors.'));
            }

            return false;
        }

        if ($hasOtherSubmissions) {
            $this->setMessage(Craft::t('workflow', 'Some entries have more than one submission. Approve again to publish the next one.'));
        } elseif ($failCount !== 0) {
            $this->setMessage(Craft::t('workflow', 'Status updated, with some failures due to validation errors.'));
        } elseif (count($submissions) === 1) {
            $this->setMessage(Craft::t('workflow', 'Status updated.'));
        } else {
            $this->setMessage(Craft::t('workflow', 'Statuses updated.'));
        }

        return true;
    }


    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        // Overwrite the parent rules
        $rules = [];

        $rules[] = [['status'], 'required'];
        $rules[] = [['status'], 'in', 'range' => [
            Review::STATUS_APPROVED,
            Review::STATUS_REJECTED,
            Review::STATUS_REVOKED,
        ]];

        return $rules;
    }
}
