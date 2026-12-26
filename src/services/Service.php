<?php
namespace verbb\workflow\services;

use verbb\workflow\Workflow;
use verbb\workflow\elements\Submission;
use verbb\workflow\helpers\StringHelper;
use verbb\workflow\models\Review;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\base\NestedElementInterface;
use craft\controllers\ElementsController;
use craft\controllers\EntriesController;
use craft\controllers\QueueController;
use craft\elements\Entry;
use craft\elements\User;
use craft\errors\InvalidElementException;
use craft\events\AuthorizationCheckEvent;
use craft\events\CreateFieldLayoutFormEvent;
use craft\events\DefineElementEditorHtmlEvent;
use craft\events\DefineHtmlEvent;
use craft\events\DraftEvent;
use craft\events\ElementEvent;
use craft\events\ModelEvent;
use craft\helpers\ArrayHelper;
use craft\helpers\ElementHelper;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\models\Site;

use yii\base\Event;
use yii\web\ConflictHttpException;
use yii\web\ForbiddenHttpException;

use Throwable;
use WeakMap;

class Service extends Component
{
    // Properties
    // =========================================================================

    public bool $afterSaveRun = false;

    private ?Entry $_actionEntry = null;
    private bool $_isActionEntrySet = false;
    private ?array $_draftApproval = null;
    private ?string $_entryActionLockName = null;
    private ?int $_expectedReviewId = null;
    private array $_pendingSubmissions = [];
    private ?bool $_postedDraftExists = null;
    private ?WeakMap $_unchangedFieldValues = null;


    // Public Methods
    // =========================================================================

    public function onBeforeSaveEntry(ModelEvent $event): void
    {
        $settings = Workflow::$plugin->getSettings();
        $request = Craft::$app->getRequest();
        $action = $request->getBodyParam('workflow-action');
        $currentUser = Craft::$app->getUser()->getIdentity();

        // Propagation and revision snapshots must not repeat the requested Workflow action.
        if ($event->sender->propagating || $event->sender->getIsRevision()) {
            return;
        }

        // Craft merges live edits into a draft one site at a time, and ignores a refused save. Locking only the submitted
        // site would leave its content outdated on a draft that Craft considers merged.
        if ($event->sender->mergingCanonicalChanges) {
            return;
        }

        // Don't trigger for Matrix/etc which are entries
        if ($event->sender->fieldId) {
            return;
        }

        // Craft saves the canonical entry and other site drafts while applying an already-authorized draft.
        if ($this->_isApplyingSubmissionEntry($event->sender)) {
            return;
        }

        // A site's own code can save other entries in the same request, and the action isn't for those.
        if ($action && !$this->_isActionEntry($event->sender)) {
            $action = null;
        }

        $currentSite = $event->sender->getSite();

        // Sanitize notes first
        $workflowNotes = StringHelper::sanitizeNotes((string)$request->getBodyParam('workflowNotes'));

        // Save the notes for later, due to a number of different events triggering
        Craft::$app->getUrlManager()->setRouteParams([
            // The notes field encodes this itself.
            'workflowNotes' => (string)$request->getBodyParam('workflowNotes'),
        ]);

        $submissionId = (int)$request->getBodyParam('submissionId');
        $submission = $action && $submissionId ? Workflow::$plugin->getSubmissions()->getSubmissionById($submissionId, $event->sender->siteId) : null;
        $customAction = $action ? Workflow::$plugin->getActions()->getActionById($action) : null;
        $actionAllowed = false;

        if ($action) {
            $this->_expectedReviewId = $this->_getExpectedReviewId($submission);

            if (!$currentUser || ($submissionId && !$submission)) {
                $this->_denyEntrySave($event, Craft::t('workflow', 'Unable to perform this Workflow action.'));

                return;
            }

            $submissionsService = Workflow::$plugin->getSubmissions();
            $lockSubmission = $submission ?? new Submission();
            $lockName = $submissionsService->getTransitionLockName($lockSubmission, $event->sender);
            $appliesDraft = $event->sender->getIsDraft() && in_array($action, ['approve-submission', 'approve-apply-submission'], true);

            if (!$appliesDraft && !$this->_acquireEntryActionLock($lockName)) {
                $this->_denyEntrySave($event, Craft::t('workflow', 'This submission is already being updated. Please reload and try again.'));

                return;
            }

            if ($submissionId) {
                $submission = Submission::find()
                    ->id($submissionId)
                    ->siteId($event->sender->siteId)
                    ->status(null)
                    ->one();

                if (!$submission) {
                    $this->_denyEntrySave($event, Craft::t('workflow', 'Unable to perform this Workflow action.'));

                    return;
                }
            } elseif ($action === 'save-submission' && $event->sender->getCanonicalId()) {
                $activeSubmission = Submission::find()
                    ->ownerId($event->sender->getCanonicalId())
                    ->ownerSiteId($event->sender->siteId)
                    ->ownerDraftId($event->sender->draftId ?? ':empty:')
                    ->siteId($event->sender->siteId)
                    ->status(null)
                    ->isComplete(false)
                    ->one();

                if ($activeSubmission) {
                    $this->_denyEntrySave($event, Craft::t('workflow', 'This submission changed before the action could be completed. Please reload and try again.'));

                    return;
                }
            }

            if ($submission && Workflow::$plugin->getSubmissions()->getLatestReviewId($submission) !== $this->_expectedReviewId) {
                $this->_denyEntrySave($event, Craft::t('workflow', 'This submission changed before the action could be completed. Please reload and try again.'));

                return;
            }

            if ($action === 'save-submission') {
                $actionAllowed = Workflow::$plugin->getSubmissionPermissions()->canSubmit($currentUser, $event->sender, $submission);
            } elseif ($customAction && $submission) {
                $actionAllowed = Workflow::$plugin->getSubmissionPermissions()->canPerformAction($currentUser, $event->sender, $submission, $action);
            }

            if (!$actionAllowed) {
                $this->_denyEntrySave($event, Craft::t('workflow', 'You are not allowed to perform this Workflow action.'));

                return;
            }
        }

        // Disable auto-save for an entry that has been submitted. Only real way to do this.
        // A request action only bypasses the lock after the same server-side authorization used for the action itself.
        // Craft's queue saves drafts as whoever has the control panel open, and that isn't someone editing them.
        $isSystemSave = Craft::$app->controller instanceof QueueController;

        if (!$actionAllowed && !$isSystemSave && $event->sender->getIsDraft() && $this->_isEntryLocked($event->sender)) {
            $this->_denyEntrySave($event, Craft::t('workflow', 'Unable to edit entry once it has been submitted for review.'));
        } elseif (!$isSystemSave && !Workflow::$plugin->getSubmissions()->isApprovingDraft($event->sender) && ($site = $this->_getSharedContentLockSite($event->sender))) {
            $this->_denyEntrySave($event, Craft::t('workflow', 'Unable to edit content shared with {site} once it has been submitted for review there.', [
                'site' => Craft::t('site', $site->getName()),
            ]));
        }

        if ($action === 'save-submission') {
            // If this is a front-end request, and if this is a draft, don't trigger live mode yet.
            // This is because we need to create the draft first, then save that
            if (Craft::$app->getRequest()->getIsSiteRequest() && $event->sender->getIsDraft() && !$event->sender->id) {
                return;
            }

            // Content validation won't trigger unless its set to 'live' - but that won't happen because an editor
            // can't publish. We quickly switch it on to make sure the entry validates correctly.
            $event->sender->setScenario(Element::SCENARIO_LIVE);
            $event->sender->validate();

            // We also need to validate notes fields, if required before we save the entry
            if ($settings->getEditorNotesRequired($currentSite) && !trim($workflowNotes)) {
                Craft::$app->getUrlManager()->setRouteParams([
                    'workflowNotesErrors' => [Craft::t('workflow', 'Notes are required')],
                ]);
                $event->sender->addError('workflowNotes', Craft::t('workflow', 'Notes are required'));

                $event->isValid = false;
            }
        }

        // Check for any actions registered for this actionId
        if ($actionAllowed && $customAction) {
            $submissionsService = Workflow::$plugin->getSubmissions();
            $submissionsService->submission = $submission;
            $submissionsService->expectedReviewId = $this->_expectedReviewId;

            try {
                $customAction->onBeforeSaveEntry($event);
            } finally {
                $submissionsService->submission = null;
                $submissionsService->expectedReviewId = null;
            }
        }

        // Craft refuses this one next, so the action is still for an entry that's saved after it, unless it's known to be for this one
        if (!$this->_isActionEntrySet && $event->sender === $this->_actionEntry && (!$event->isValid || $event->sender->hasErrors())) {
            $this->_actionEntry = null;
        }

        if (!$event->isValid) {
            $this->_releaseEntryActionLock();
        }
    }

    public function onBeforeValidateElement(Event $event): void
    {
        $element = $event->sender;
        $isWorkflowRequest = Craft::$app->getRequest()->getBodyParam('workflow-action') !== null || Workflow::$plugin->getSubmissions()->submission !== null;

        if (!$isWorkflowRequest || $element->getScenario() !== Element::SCENARIO_LIVE) {
            return;
        }

        $dirtyFields = $element->getDirtyFields();
        $values = [];

        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if (!in_array($field->handle, $dirtyFields, true)) {
                $values[$field->handle] = $element->getFieldValue($field->handle);
            }
        }

        $this->_unchangedFieldValues ??= new WeakMap();
        $this->_unchangedFieldValues[$element] = $values;
    }

    public function onAfterValidateElement(Event $event): void
    {
        $element = $event->sender;
        $values = $this->_unchangedFieldValues[$element] ?? null;
        unset($this->_unchangedFieldValues[$element]);

        if (!$values) {
            return;
        }

        // Validating as live can set a field to the value it already has, such as when Craft trims an email address. That
        // counts as a change to the draft, which would replace any newer value on the live entry when it's approved.
        $dirtyFields = $element->getDirtyFields();
        $changedFields = array_filter($dirtyFields, fn(string $handle) => !array_key_exists($handle, $values) || $element->getFieldValue($handle) !== $values[$handle]);

        if (count($changedFields) !== count($dirtyFields)) {
            $element->setDirtyFields($changedFields, false);
        }
    }

    public function onAfterSaveEntry(ModelEvent $event): void
    {
        $entry = $event->sender;
        $action = Craft::$app->getRequest()->getBodyParam('workflow-action');

        // Canonical approvals must persist their review before Craft commits the entry save.
        if (!$entry->getIsDraft() && in_array($action, ['approve-submission', 'approve-apply-submission'], true)) {
            $this->onAfterSaveElement(new ElementEvent(['element' => $entry]));
        }
    }

    public function onAfterSaveElement(ElementEvent $event): void
    {
        $this->_pendingSubmissions = [];

        if (!($event->element instanceof Entry)) {
            return;
        }

        // Don't trigger for Matrix/etc which are entries
        if ($event->element->fieldId) {
            return;
        }

        $request = Craft::$app->getRequest();
        $action = $request->getBodyParam('workflow-action');
        $currentUser = Craft::$app->getUser()->getIdentity();

        // Draft application has its own completion hook; other actions run once after the entry is saved.
        if (!$action || $event->element->getIsRevision() || $event->element->propagating || $this->afterSaveRun || $this->_isApplyingSubmissionEntry($event->element) || !$this->_isActionEntry($event->element)) {
            return;
        }

        // This helps us maintain whether the after-save event has already been triggered for this
        // request, and not to have it run again. This is most commonly caused by Preparse fields
        // which re-save the element again, straight after it's first save. Then we end up with multiple
        // submissions, created each time it's called.
        $this->afterSaveRun = true;

        $submissionId = (int)$request->getBodyParam('submissionId');
        $submission = $submissionId ? Workflow::$plugin->getSubmissions()->getSubmissionById($submissionId, $event->element->siteId) : null;

        // Check if we're submitting a new submission
        if ($action == 'save-submission') {
            // If this is a front-end request, and if this is a draft, don't trigger live mode yet.
            // This is because we need to create the draft first, then save that
            if (Craft::$app->getRequest()->getIsSiteRequest() && $event->element->scenario === Element::SCENARIO_ESSENTIALS) {
                // This is when the draft entry is saved, we want to process this again next time
                $this->afterSaveRun = false;

                return;
            }

            if (!$currentUser || !Workflow::$plugin->getSubmissionPermissions()->canSubmit($currentUser, $event->element, $submission)) {
                $this->_releaseEntryActionLock();

                return;
            }

            if (!Workflow::$plugin->getSubmissions()->saveSubmission($event->element, $submission, $this->_expectedReviewId)) {
                $this->_releaseEntryActionLock();

                throw new InvalidElementException($event->element, Craft::t('workflow', 'Could not submit for approval.'));
            }

            $this->_expectedReviewId = null;
        }

        // Check for any actions registered for this actionId
        if ($action && $customAction = Workflow::$plugin->getActions()->getActionById($action)) {
            if (
                $currentUser &&
                $submission &&
                Workflow::$plugin->getSubmissionPermissions()->canPerformAction($currentUser, $event->element, $submission, $action)
            ) {
                $submissionsService = Workflow::$plugin->getSubmissions();
                $submissionsService->submission = $submission;
                $submissionsService->expectedReviewId = $this->_expectedReviewId;

                try {
                    $customAction->onAfterSaveElement($event);
                } finally {
                    $submissionsService->submission = null;
                    $submissionsService->expectedReviewId = null;
                    $this->_expectedReviewId = null;
                    $this->_releaseEntryActionLock();
                }
            }
        }

        $this->_releaseEntryActionLock();
    }

    public function onBeforeApplyDraft(DraftEvent $event): void
    {
        $this->_draftApproval = null;

        if (!($event->draft instanceof Entry)) {
            return;
        }

        $this->_actionEntry = $event->draft;
        $this->_postedDraftExists = true;

        $request = Craft::$app->getRequest();
        $submission = $this->_getDraftSubmission($event->draft);

        // The page can post a submission that was rejected, while another one is pending on a site that the live entry isn't on yet.
        $postedSubmissionId = (int)$request->getBodyParam('submissionId');
        $isOtherSubmission = $submission && $postedSubmissionId && $postedSubmissionId !== $submission->id;

        // The draft is published on every site, so it can't skip the approval it's waiting for on another one. Once a section is
        // turned off, its drafts are Craft's to apply.
        if (!$submission && Workflow::$plugin->getSubmissionPermissions()->isSectionEnabled($event->draft)) {
            $this->_requireNoPendingSubmission($event->draft);
        }

        if (!$submission || $isOtherSubmission) {
            $postedReviewId = $request->getBodyParam('workflowReviewId');
            $isStale = false;

            // A rejected draft's page posts its latest review too, which only matters if there's been another since.
            if ($postedReviewId !== null) {
                $submissionsService = Workflow::$plugin->getSubmissions();
                $postedSubmission = $submissionsService->getSubmissionById((int)$request->getBodyParam('submissionId'), $event->draft->siteId);
                $latestReviewId = $postedSubmission ? $submissionsService->getLatestReviewId($postedSubmission) : null;

                // A site's own code can apply other drafts in the same request, and the posted submission isn't for those.
                $isOtherEntry = $postedSubmission && $postedSubmission->ownerId !== $event->draft->getCanonicalId();
                $isStale = !$isOtherEntry && (!$postedSubmission || $postedSubmission->isComplete || $latestReviewId !== (int)$postedReviewId);
            }

            if ($request->getBodyParam('workflow-action') !== null || $isStale) {
                throw new ConflictHttpException('This Workflow submission changed before the draft could be applied.');
            }
        }

        if (!$submission) {
            return;
        }

        $permissions = Workflow::$plugin->getSubmissionPermissions();

        // Once a section is turned off its drafts are Craft's to apply, but a publisher still completes the submission.
        // There's no panel to type notes in, so it's left pending when they're required. Approvals go through the usual checks.
        $isApproval = Craft::$app->getRequest()->getBodyParam('workflow-action') !== null || Workflow::$plugin->getSubmissions()->submission !== null;

        if (!$isApproval && !$permissions->isSectionEnabled($event->draft)) {
            $user = Craft::$app->getUser()->getIdentity();
            $needsNotes = Workflow::$plugin->getSettings()->getPublisherNotesRequired($submission->getOwnerSite()) && !trim((string)Craft::$app->getRequest()->getBodyParam('workflowNotes'));

            if (!$user || $needsNotes || !$permissions->canChangeStatus($user, $submission, Review::STATUS_APPROVED)) {
                return;
            }
        }

        $submissionsService = Workflow::$plugin->getSubmissions();
        $expectedReviewId = $isOtherSubmission ? $submissionsService->getLatestReviewId($submission) : $this->_getExpectedReviewId($submission);
        $lockName = $submissionsService->getTransitionLockName($submission, $event->draft);
        $getLockName = fn(Submission $pending) => $submissionsService->getTransitionLockName($pending, $event->draft);
        $lockNames = [];
        $mutex = Craft::$app->getMutex();

        // Craft publishes the draft on every site, which also completes what was submitted for it on the others. A site can have more
        // than one, which share a lock. Two people approving it on different sites have to take them in the same order, or they'd
        // wait for each other.
        $neededLockNames = array_unique([$lockName, ...array_map($getLockName, $this->_getOtherPendingSubmissions($event->draft, $submission))]);
        sort($neededLockNames);

        try {
            foreach ($neededLockNames as $name) {
                if (!$mutex->acquire($name, Submissions::TRANSITION_LOCK_TIMEOUT)) {
                    throw new ConflictHttpException('This Workflow submission is already being updated.');
                }

                $lockNames[] = $name;
            }

            // Re-read after serialization so a concurrent transition cannot apply the same stage twice.
            $submission = $this->_getDraftSubmission($event->draft);
            $otherSubmissions = $submission ? $this->_getOtherPendingSubmissions($event->draft, $submission) : [];

            // It could also have been submitted on another site while this was waiting.
            $isLocked = !array_diff(array_map($getLockName, $otherSubmissions), $lockNames);

            if (!$submission || !$isLocked || $submissionsService->getLatestReviewId($submission) !== $expectedReviewId) {
                throw new ConflictHttpException('This Workflow submission changed before the draft could be applied.');
            }

            $currentUser = Craft::$app->getUser()->getIdentity();

            // Direct draft application must obey the same publisher, self-approval, target and Craft permission checks.
            if (!$currentUser || !Workflow::$plugin->getSubmissionPermissions()->canChangeStatus($currentUser, $submission, Review::STATUS_APPROVED)) {
                throw new ForbiddenHttpException('You are not allowed to apply this submitted draft.');
            }

            // Craft applies some drafts using a less strict scenario, so submitted drafts must fail closed here.
            $event->draft->setScenario(Element::SCENARIO_LIVE);

            // Craft only sets this when it saves an enabled entry from its own page, so applying the draft from anywhere else
            // would leave the entry pending. This is the copy that Craft applies, which can be on another site.
            if ($event->draft->enabled) {
                $submissionsService->setDefaultPostDate($event->draft);
            }

            // Craft merges newer changes from the live entry next, so an outdated draft is checked once that's done.
            $isOutdated = ElementHelper::isOutdated($event->draft);

            if (!$isOutdated && !$event->draft->validate()) {
                throw new InvalidElementException($event->draft);
            }

            $submittedDraft = $event->draft;

            // The content to review and record is the submitted site's, which isn't always the one Craft applies.
            if ($submission->ownerSiteId !== $event->draft->siteId) {
                $submittedDraft = $submission->getReviewableEntry();
                $submittedDraft->setScenario(Element::SCENARIO_LIVE);

                if (!$isOutdated && !$submittedDraft->validate()) {
                    throw new InvalidElementException($submittedDraft);
                }
            }

            $review = $submissionsService->createReview($submission, $submittedDraft);
            $review->role = Review::ROLE_PUBLISHER;
            $review->status = Review::STATUS_APPROVED;

            if (!$review->validate()) {
                Craft::$app->getUrlManager()->setRouteParams([
                    'submission' => $submission,
                    'review' => $review,
                    'workflowNotesErrors' => $review->getErrors('notes'),
                ]);
                $event->draft->addErrors(['workflowNotes' => $review->getErrors('notes')]);

                throw new InvalidElementException($event->draft, Craft::t('workflow', 'Could not save review.'));
            }

            $this->_draftApproval = [
                'submission' => $submission,
                'review' => $review,
                'ownerId' => $event->draft->getCanonicalId(),
                'siteId' => $event->draft->siteId,
                'draftElementId' => $event->draft->id,
                'draftId' => $event->draft->draftId,
                'dateLastMerged' => $event->draft->dateLastMerged,
                'expectedReviewId' => $expectedReviewId,
                'lockName' => $lockName,
                'lockNames' => $lockNames,
                'otherSubmissions' => $otherSubmissions,
                'otherReviews' => [],
                'approved' => false,
            ];
        } catch (Throwable $e) {
            foreach ($lockNames as $name) {
                $mutex->release($name);
            }

            throw $e;
        }
    }

    public function onAfterMergeCanonicalChanges(ElementEvent $event): void
    {
        $context = $this->_draftApproval;

        if ($context === null || $context['approved'] || $event->element->id !== $context['draftElementId']) {
            return;
        }

        // This is inside Craft's transaction, so the merge isn't kept when the draft is refused.
        try {
            $drafts = [$event->element];

            // The submitted site's content has been merged too, when it isn't the one Craft applies.
            if ($context['submission']->ownerSiteId !== $event->element->siteId) {
                // The reviews hold the draft as it was before the merge.
                $context['submission']->clearReviews();
                $context['submission']->clearDraft();
                $drafts[] = $context['submission']->getReviewableEntry();
            }

            foreach ($drafts as $draft) {
                $draft->setScenario(Element::SCENARIO_LIVE);

                if (!$draft->validate()) {
                    throw new InvalidElementException($draft);
                }
            }
        } catch (Throwable $e) {
            // Craft has to merge it again if the same draft is applied later in the request.
            $event->element->dateLastMerged = $context['dateLastMerged'];
            $this->_releaseDraftApprovalLock($context);
            $this->_draftApproval = null;

            throw $e;
        }
    }

    public function onAfterSaveAppliedDraft(ElementEvent $event): void
    {
        $context = $this->_draftApproval;

        // Applying a versioned entry also saves a revision with the same canonical ID.
        if (
            $context === null ||
            $context['approved'] ||
            !($event->element instanceof Entry) ||
            $event->element->getIsDraft() ||
            $event->element->getIsRevision() ||
            $event->element->getCanonicalId() !== $context['ownerId'] ||
            $event->element->siteId !== $context['siteId']
        ) {
            return;
        }

        $submissionsService = Workflow::$plugin->getSubmissions();

        try {
            $approved = $submissionsService->approveSubmissionForApplication(
                $event->element,
                $context['submission'],
                $context['review'],
                $context['expectedReviewId'],
            );

            if ($approved) {
                foreach ($context['otherSubmissions'] as $otherSubmission) {
                    $this->_draftApproval['otherReviews'][] = $submissionsService->approveSubmissionForOtherSite($event->element, $otherSubmission, $context['submission'], $context['draftElementId']);
                }
            }
        } catch (Throwable $e) {
            $this->_releaseDraftApprovalLock($context);
            $this->_draftApproval = null;

            throw $e;
        }

        if (!$approved) {
            $this->_releaseDraftApprovalLock($context);
            $this->_draftApproval = null;

            throw new InvalidElementException($event->element, Craft::t('workflow', 'Could not approve and publish.'));
        }

        $this->_draftApproval['approved'] = true;
    }

    public function onAfterApplyDraft(DraftEvent $event): void
    {
        $context = $this->_draftApproval;
        $this->_draftApproval = null;

        if ($context === null) {
            return;
        }

        try {
            if (
                !$context['approved'] ||
                !($event->canonical instanceof Entry) ||
                $event->canonical->getCanonicalId() !== $context['ownerId'] ||
                $event->canonical->siteId !== $context['siteId'] ||
                $event->draft->id !== $context['draftElementId']
            ) {
                return;
            }

            $submission = $context['submission'];

            Workflow::$plugin->getSubmissions()->finalizeAppliedSubmission(
                // The entry is now on the submitted site, even if Craft applied the draft on another one.
                $submission->ownerSiteId !== $event->canonical->siteId ? ($submission->getOwner() ?? $event->canonical) : $event->canonical,
                $context['submission'],
                $context['review'],
            );

            foreach (array_filter($context['otherReviews']) as $otherReview) {
                Workflow::$plugin->getSubmissions()->finalizeOtherSiteSubmission($event->canonical, $otherReview);
            }
        } finally {
            $this->_releaseDraftApprovalLock($context);
        }
    }

    public function onAuthorizeNestedEntry(AuthorizationCheckEvent $event): void
    {
        $entry = $event->element;

        if (!($entry instanceof Entry) || !$entry->fieldId) {
            return;
        }

        // The request says which draft it's being edited in, and can leave that out
        $roots = [];

        foreach ([$entry->getOwner(), $entry->getPrimaryOwner()] as $owner) {
            while ($owner instanceof NestedElementInterface && $owner->getOwner()) {
                $owner = $owner->getOwner();
            }

            if ($owner instanceof Entry && $owner->getIsDraft()) {
                $roots[$owner->id] = $owner;
            }
        }

        foreach ($roots as $root) {
            if ($this->_isEntryLocked($root, $event->user) || $this->_getSharedContentLockSite($entry, $root, $event->user)) {
                $event->authorized = false;
                $event->handled = true;

                return;
            }
        }
    }

    public function onCreateFieldLayoutForm(CreateFieldLayoutFormEvent $event)
    {
        if ($event->element instanceof Entry && !$event->element->fieldId) {
            $this->_showPreviewRefusal($event->element);
        }

        // Craft builds a form for each inline Matrix block, and those are never submitted on their own
        if ($event->element instanceof Entry && !$event->element->fieldId && $this->_isEntryLocked($event->element)) {
            $event->static = true;
        }
    }

    public function onDefineEditorContent(DefineElementEditorHtmlEvent $event): void
    {
        $entry = $event->element;

        if (!($entry instanceof Entry) || $entry->fieldId || !$entry->getIsDraft()) {
            return;
        }

        $submission = ArrayHelper::firstWhere($this->_getPendingSubmissions($entry), 'ownerSiteId', $entry->siteId);

        // Craft's Preview has the entry's fields but not its sidebar, so without these its button can't tell that someone else has
        // made a decision since. Where there's a panel too, its own inputs come later in the form and are the ones used. A submission
        // from another site is left out, because this site's panel can still offer to submit the draft.
        if ($submission) {
            $event->html .= Html::hiddenInput('submissionId', (string)$submission->id);
            $event->html .= Html::hiddenInput('workflowReviewId', (string)Workflow::$plugin->getSubmissions()->getLatestReviewId($submission));
        }
    }

    public function renderEntrySidebar(DefineHtmlEvent $event): void
    {
        $entry = $event->sender;

        // Nested entries are submitted with the entry they belong to
        if ($entry->fieldId) {
            return;
        }

        $settings = Workflow::$plugin->getSettings();
        $currentUser = Craft::$app->getUser()->getIdentity();

        $editorGroup = $settings->getEditorUserGroup($entry->site);
        $publisherGroup = $settings->getPublisherUserGroup($entry->site);

        if (!$editorGroup || !$publisherGroup) {
            Workflow::info('Editor and Publisher groups not set in settings.');

            return;
        }

        if (!$currentUser) {
            Workflow::info('No current user.');

            return;
        }

        // If the user is in _both_ editor and publisher groups, work it out.
        if ($currentUser->isInGroup($editorGroup) && $currentUser->isInGroup($publisherGroup)) {
            $submissions = $this->_getSubmissionsFromContext($entry);

            $pendingSubmissionsFromOthers = ArrayHelper::where($submissions, function($submission) use ($currentUser) {
                return $submission->isPending && $submission->editorId != $currentUser->id;
            }, true, true, false);

            $pendingOwnAllowed = false;

            foreach ($submissions as $submission) {
                if ($submission->isPending && $submission->editorId == $currentUser->id) {
                    if (Workflow::$plugin->getSubmissions()->canUserApproveOwnSubmission($currentUser, $submission)) {
                        $pendingOwnAllowed = true;

                        break;
                    }
                }
            }

            if ($pendingSubmissionsFromOthers || $pendingOwnAllowed) {
                $event->html .= $this->_renderEntrySidebarPanel($entry, 'publisher-pane');

                return;
            }

            $event->html .= $this->_renderEntrySidebarPanel($entry, 'editor-pane');

            return;
        }

        // If the user is in _both_ editor and reviewer groups, work it out.
        if ($currentUser->isInGroup($editorGroup)) {
            $inReviewerGroup = false;

            // As there are multiple reviewer groups, check the next one.
            $submissions = $this->_getSubmissionsFromContext($entry);
            $lastSubmission = empty($submissions) ? null : end($submissions);

            foreach (Workflow::$plugin->getSubmissions()->getReviewerUserGroups($entry->site, $lastSubmission) as $userGroup) {
                if ($currentUser->isInGroup($userGroup)) {
                    $inReviewerGroup = true;
                }
            }

            if ($inReviewerGroup) {
                $pendingSubmissions = ArrayHelper::where($submissions, function($submission) use ($currentUser, $entry) {
                    // Lack of same-user check, to allow editor+reviewers to review their own work. An earlier reviewer's
                    // approval changes the status, so check whether it's now this user's turn.
                    return $submission->status === 'pending' || ($submission->isPending && Workflow::$plugin->getSubmissionPermissions()->isNextReviewer($currentUser, $submission, $entry->site));
                }, true, true, false);

                if ($pendingSubmissions) {
                    $event->html .= $this->_renderEntrySidebarPanel($entry, 'reviewer-pane');

                    return;
                }

                $event->html .= $this->_renderEntrySidebarPanel($entry, 'editor-pane');

                return;
            }
        }

        // Show the sidebar submission button for editors
        if ($currentUser->isInGroup($editorGroup)) {
            $event->html .= $this->_renderEntrySidebarPanel($entry, 'editor-pane');

            return;
        }

        // Show another information panel for publishers (if there's submission info)
        if ($currentUser->isInGroup($publisherGroup)) {
            $event->html .= $this->_renderEntrySidebarPanel($entry, 'publisher-pane');

            return;
        }

        // Show the sidebar submission button for reviewers
        $submissions = $this->_getSubmissionsFromContext($entry);
        $lastSubmission = empty($submissions) ? null : end($submissions);

        foreach (Workflow::$plugin->getSubmissions()->getReviewerUserGroups($entry->site, $lastSubmission) as $userGroup) {
            if ($currentUser->isInGroup($userGroup)) {
                $event->html .= $this->_renderEntrySidebarPanel($entry, 'reviewer-pane');

                return;
            }
        }
    }


    /**
     * Sets the entry that the request's action is for, when the request can't say which one it is.
     */
    public function setActionEntry(Entry $entry): void
    {
        $this->_actionEntry = $entry;
        $this->_isActionEntrySet = true;
    }


    // Private Methods
    // =========================================================================

    private function _isActionEntry(Entry $entry): bool
    {
        $request = Craft::$app->getRequest();
        $controller = Craft::$app->controller;
        $postedId = (int)($request->getBodyParam('elementId') ?? $request->getBodyParam('entryId'));

        // Craft posts the entry's ID, except for a new one. A site's own controller can post an ID for something else.
        if ($postedId && ($controller instanceof ElementsController || $controller instanceof EntriesController)) {
            $draftId = $controller instanceof ElementsController ? (int)$request->getBodyParam('draftId') : 0;

            // Craft uses the live entry when it can't find the draft, such as after someone else has applied it. The action is still checked for that.
            if ($draftId) {
                $this->_postedDraftExists ??= Entry::find()
                    ->draftId($draftId)
                    ->provisionalDrafts((bool)$request->getParam('provisional'))
                    ->siteId($request->getParam('siteId') ?: '*')
                    ->status(null)
                    ->exists();
            }

            // The live entry and its other drafts share the posted ID
            return $draftId && $this->_postedDraftExists ? $entry->draftId === $draftId : in_array($postedId, [$entry->id, $entry->getCanonicalId()], true);
        }

        // Otherwise it's the first entry saved, unless that was new and is being tried again
        if ($this->_actionEntry === null || ($this->_actionEntry->id === null && $entry->id === null)) {
            $this->_actionEntry = $entry;
        }

        return $entry === $this->_actionEntry || ($entry->getCanonicalId() !== null && $entry->getCanonicalId() === $this->_actionEntry->getCanonicalId());
    }

    private function _getDraftSubmission(Entry $draft): ?Submission
    {
        $submissions = Submission::find()
            ->ownerId($draft->getCanonicalId())
            ->ownerDraftId($draft->draftId)
            ->siteId(Craft::$app->getSites()->getAllSiteIds(true))
            ->status(null)
            ->isComplete(false)
            ->isPending(true)
            ->collect()
            ->filter(fn(Submission $submission) => $submission->siteId === $submission->ownerSiteId);

        $isAwaitingLiveSite = false;

        // Craft can't apply a draft on a site that the live entry isn't on yet, so it switches to one that it is on.
        // Its submission is still for the site it was submitted from.
        if ($submissions->contains(fn(Submission $submission) => $submission->siteId !== $draft->siteId)) {
            $liveSiteIds = Entry::find()->id($draft->getCanonicalId())->drafts(null)->siteId(Craft::$app->getSites()->getAllSiteIds(true))->status(null)->collect()->map(fn(Entry $entry) => $entry->siteId)->all();
            $isAwaitingLiveSite = $submissions->contains(fn(Submission $submission) => $submission->siteId !== $draft->siteId && in_array($submission->siteId, $liveSiteIds, true));
            $submissions = $submissions->filter(fn(Submission $submission) => $submission->siteId === $draft->siteId || !in_array($submission->siteId, $liveSiteIds, true));
        }

        $submissionId = Workflow::$plugin->getSubmissions()->submission?->id ?? (int)Craft::$app->getRequest()->getBodyParam('submissionId');

        return $submissions->firstWhere('id', $submissionId)
            ?? $submissions->firstWhere('siteId', $draft->siteId)
            // Nobody has chosen this one, so it can't stand in for an approval that's still needed on a site the live entry is on.
            ?? ($isAwaitingLiveSite ? null : $submissions->first());
    }

    private function _isApplyingSubmissionEntry(Entry $entry): bool
    {
        $context = $this->_draftApproval;

        if ($context === null || $entry->getCanonicalId() !== $context['ownerId'] || !Craft::$app->getMutex()->isAcquired($context['lockName'])) {
            return false;
        }

        if ($entry->getIsDraft()) {
            // Craft merges canonical changes into the same draft on its other sites before applying it.
            return $entry->id === $context['draftElementId'] && $entry->draftId === $context['draftId'];
        }

        return $entry->siteId === $context['siteId'];
    }

    private function _requireNoPendingSubmission(Entry $draft): void
    {
        $this->_pendingSubmissions = [];

        if ($this->_getPendingSubmissions($draft)) {
            throw new ConflictHttpException(Craft::t('workflow', '“{title}” is still awaiting approval, so it can’t be published.', [
                'title' => $draft->getUiLabel(),
            ]));
        }
    }

    private function _isEntryLocked(Entry $entry, ?User $user = null): bool
    {
        if (!Workflow::$plugin->getSettings()->lockDraftSubmissions) {
            return false;
        }

        $submissions = $this->_getPendingSubmissions($entry);

        if (!$submissions || !Workflow::$plugin->getSubmissionPermissions()->isSectionEnabled($entry) || !Workflow::$plugin->getSubmissionPermissions()->hasUserGroups($entry->getSite())) {
            return false;
        }

        $user ??= Craft::$app->getUser()->getIdentity();

        foreach ($submissions as $submission) {
            // Deleting a draft leaves its submission without one, which must not lock the live entry instead
            if ($submission->ownerSiteId === $entry->siteId && ($entry->getIsDraft() || $submission->getReviewableEntry() !== null)) {
                return !$user || !Workflow::$plugin->getSubmissionPermissions()->canEditDraft($user, $entry, $submission);
            }
        }

        return false;
    }

    /**
     * Returns the site where a draft is awaiting approval, when saving it (or an entry nested in it) on its current site
     * would change what was submitted there. Content that's translated separately can still be edited.
     */
    private function _getSharedContentLockSite(Entry $entry, ?Entry $draft = null, ?User $user = null): ?Site
    {
        $draft ??= $entry;

        if (!Workflow::$plugin->getSettings()->lockDraftSubmissions || !$draft->getIsDraft() || $entry->mergingCanonicalChanges) {
            return null;
        }

        $submissions = $this->_getPendingSubmissions($draft);

        if (!$submissions || !Workflow::$plugin->getSubmissionPermissions()->isSectionEnabled($draft)) {
            return null;
        }

        $user ??= Craft::$app->getUser()->getIdentity();

        foreach ($submissions as $submission) {
            if ($submission->ownerSiteId === $draft->siteId || !Workflow::$plugin->getSubmissionPermissions()->hasUserGroups($submission->getOwnerSite())) {
                continue;
            }

            $submitted = $this->_getStoredEntry($draft, $submission->ownerSiteId);

            if (!$submitted || ($user && Workflow::$plugin->getSubmissionPermissions()->canEditDraft($user, $submitted, $submission))) {
                continue;
            }

            if ($this->_changesSharedContent($entry, $submission->ownerSiteId)) {
                return $submitted->getSite();
            }
        }

        return null;
    }

    /**
     * Returns whether an entry's blank post date was filled in by Craft, which it does before anything can check the save.
     */
    private function _isDefaultPostDate(Entry $entry, Entry $stored): bool
    {
        // Before 5.10, Craft gives a new entry the time it was created instead, and treats that as blank until it's published
        $isBlank = !$stored->postDate || ($stored->getIsUnpublishedDraft() && $stored->postDate == $stored->dateCreated);

        if (!$isBlank || !$entry->postDate) {
            return false;
        }

        // A new minute can start between Craft setting the date and this check
        $difference = Workflow::$plugin->getSubmissions()->getDefaultPostDate($entry)->getTimestamp() - $entry->postDate->getTimestamp();

        return in_array($difference, [0, 60], true);
    }

    private function _changesSharedContent(Entry $entry, int $siteId): bool
    {
        $other = $this->_getStoredEntry($entry, $siteId);
        $stored = $this->_getStoredEntry($entry, $entry->siteId);

        if (!$other || !$stored) {
            // A new nested entry is only shared when it's going to be added to the other site as well
            return !$stored && in_array($siteId, array_column(ElementHelper::supportedSitesForElement($entry), 'siteId'), false);
        }

        foreach (['typeId', 'authorIds', 'postDate', 'expiryDate', 'enabled'] as $attribute) {
            if ($entry->$attribute != $stored->$attribute && !($attribute === 'postDate' && $this->_isDefaultPostDate($entry, $stored))) {
                return true;
            }
        }

        if ($entry->title !== $stored->title && $entry->getTitleTranslationKey() === $other->getTitleTranslationKey()) {
            return true;
        }

        if ($entry->slug !== $stored->slug && $entry->getSlugTranslationKey() === $other->getSlugTranslationKey()) {
            return true;
        }

        foreach ($entry->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if (
                $entry->isFieldDirty($field->handle) &&
                $field->getTranslationKey($entry) === $field->getTranslationKey($other) &&
                $field->serializeValue($entry->getFieldValue($field->handle), $entry) != $field->serializeValue($stored->getFieldValue($field->handle), $stored)
            ) {
                return true;
            }
        }

        return false;
    }

    private function _getStoredEntry(Entry $entry, int $siteId): ?Entry
    {
        if (!$entry->id) {
            return null;
        }

        return Entry::find()
            ->id($entry->id)
            ->siteId($siteId)
            ->drafts(null)
            ->provisionalDrafts(null)
            ->status(null)
            ->one();
    }

    /**
     * Returns the submissions for an entry (or its draft) that are awaiting approval, on every site.
     */
    private function _getPendingSubmissions(Entry $entry): array
    {
        $key = $entry->getCanonicalId() . ':' . $entry->draftId;

        // Each nested entry in the editor is checked, so look them up once. `*` would leave out disabled sites on the front end.
        if (!isset($this->_pendingSubmissions[$key])) {
            $submissions = Submission::find()
                ->ownerId($entry->getCanonicalId())
                ->ownerDraftId($entry->draftId ?? ':empty:')
                ->siteId(Craft::$app->getSites()->getAllSiteIds(true))
                ->status(null)
                ->isComplete(false)
                ->isPending(true)
                ->all();

            // Craft copies a submission to its entry's other sites, but it can only be acted on where it was made
            $this->_pendingSubmissions[$key] = array_values(array_filter($submissions, fn(Submission $submission) => $submission->siteId === $submission->ownerSiteId));
        }

        return $this->_pendingSubmissions[$key];
    }

    private function _getOtherPendingSubmissions(Entry $draft, Submission $submission): array
    {
        // These can be decided by someone else at any time.
        $this->_pendingSubmissions = [];

        return array_values(array_filter($this->_getPendingSubmissions($draft), fn(Submission $other) => $other->id !== $submission->id));
    }

    private function _renderEntrySidebarPanel($entry, $template): ?string
    {
        $settings = Workflow::$plugin->getSettings();

        if (!Workflow::$plugin->getSubmissionPermissions()->isSectionEnabled($entry)) {
            Workflow::info('New enabled sections.');

            return null;
        }

        // Get existing submissions
        $submissions = $this->_getSubmissionsFromContext($entry, true);

        // An entry keeps every submission it has ever had
        Workflow::$plugin->getSubmissions()->eagerLoadSubmissions($submissions);

        // Merge any additional route params
        $routeParams = Craft::$app->getUrlManager()->getRouteParams();
        unset($routeParams['template'], $routeParams['template']);

        return Craft::$app->getView()->renderTemplate('workflow/_sidebar/' . $template, array_merge([
            'entry' => $entry,
            'submissions' => $submissions,
            'settings' => $settings,
        ], $routeParams));
    }

    private function _getSubmissionsFromContext($entry, bool $includeLeftovers = false): array
    {
        // Get existing submissions
        $ownerId = $entry->getCanonicalId() ?? ':empty:';
        $draftId = $entry->draftId ?? ':empty:';
        $siteId = $entry->siteId ?? Craft::$app->getSites()->getCurrentSite()->id;

        // Always refer to the canonical entry (the entry itself if non-draft, or the draft's parent)
        $submissions = Submission::find()
            ->ownerId($ownerId)
            ->siteId($siteId)
            ->ownerSiteId($siteId)
            ->ownerDraftId($draftId)
            ->status(null)
            ->all();

        // The panel shows these as history
        if ($includeLeftovers) {
            return $submissions;
        }

        // Deleting a draft leaves its submission without one, and so does publishing a rejected one. While it's unfinished, nobody can
        // act on it from the live entry.
        return array_values(array_filter($submissions, fn(Submission $submission) => $submission->isComplete || $submission->getReviewableEntry() !== null));
    }

    private function _showPreviewRefusal(Entry $entry): void
    {
        $request = Craft::$app->getRequest();

        // Craft's Preview only shows errors that belong to a field, so it doesn't say why Workflow refused its button. It asks
        // for the fields again with `prevalidate` straight after a refusal, and nothing else does.
        if ($request->getActionSegments() !== ['elements', 'update-field-layout'] || !$request->getBodyParam('prevalidate')) {
            return;
        }

        $postedReviewId = $request->getBodyParam('workflowReviewId');

        if ($postedReviewId) {
            $submissionsService = Workflow::$plugin->getSubmissions();
            $postedSubmission = $submissionsService->getSubmissionById((int)$request->getBodyParam('submissionId'), $entry->siteId);

            if (!$postedSubmission || $submissionsService->getLatestReviewId($postedSubmission) !== (int)$postedReviewId) {
                $message = Craft::t('workflow', 'This submission changed before the action could be completed. Please reload and try again.');
                Craft::$app->getView()->registerJs('Craft.cp.displayError(' . Json::encode($message) . ');');

                return;
            }
        }

        // Craft uses the live entry when it can't find the draft, such as after someone else has applied it
        if (!$entry->getIsDraft()) {
            return;
        }

        $permissions = Workflow::$plugin->getSubmissionPermissions();
        $currentUser = Craft::$app->getUser()->getIdentity();
        $submission = $permissions->isSectionEnabled($entry) ? $this->_getDraftSubmission($entry) : null;

        if (!$currentUser) {
            return;
        }

        $message = null;

        if ($this->_isEntryLocked($entry, $currentUser)) {
            $message = Craft::t('workflow', 'Unable to edit entry once it has been submitted for review.');
        } elseif ($site = $this->_getSharedContentLockSite($entry, null, $currentUser)) {
            $message = Craft::t('workflow', 'Unable to edit content shared with {site} once it has been submitted for review there.', [
                'site' => Craft::t('site', $site->getName()),
            ]);
        } elseif ($submission && $entry->getIsUnpublishedDraft() && $permissions->canSaveCanonical($currentUser, $entry)) {
            // Preview only applies a new entry's draft, and only for someone who can create the entry. For anyone else its button saves the draft.
            if (!$permissions->canChangeStatus($currentUser, $submission, Review::STATUS_APPROVED)) {
                $message = Craft::t('workflow', 'You are not allowed to perform this Workflow action.');
            } elseif (Workflow::$plugin->getSettings()->getPublisherNotesRequired($submission->getOwnerSite()) && !trim((string)$request->getBodyParam('workflowNotes'))) {
                $message = Craft::t('workflow', 'Notes are required to approve. Close Preview to add them.');
            }
        }

        if ($message) {
            Craft::$app->getView()->registerJs('Craft.cp.displayError(' . Json::encode($message) . ');');
        }
    }

    private function _denyEntrySave(ModelEvent $event, string $message): void
    {
        $this->_releaseEntryActionLock();

        // Another entry can be saved before the one that was posted, which still needs its turn.
        if (!$this->_isActionEntrySet && $event->sender === $this->_actionEntry) {
            $this->_actionEntry = null;
        }

        $event->isValid = false;
        $event->sender->addError('error', $message);
    }

    private function _acquireEntryActionLock(string $lockName): bool
    {
        $mutex = Craft::$app->getMutex();

        if ($this->_entryActionLockName === $lockName && $mutex->isAcquired($lockName)) {
            return true;
        }

        $this->_releaseEntryActionLock();

        if (!$mutex->acquire($lockName, Submissions::TRANSITION_LOCK_TIMEOUT)) {
            return false;
        }

        $this->_entryActionLockName = $lockName;

        return true;
    }

    private function _releaseEntryActionLock(): void
    {
        if ($this->_entryActionLockName === null) {
            return;
        }

        $lockName = $this->_entryActionLockName;
        $this->_entryActionLockName = null;
        $mutex = Craft::$app->getMutex();

        if ($mutex->isAcquired($lockName)) {
            $mutex->release($lockName);
        }
    }

    private function _getExpectedReviewId(?Submission $submission): ?int
    {
        $reviewId = Craft::$app->getRequest()->getBodyParam('workflowReviewId');

        if (is_numeric($reviewId) && (int)$reviewId > 0) {
            return (int)$reviewId;
        }

        return $submission ? Workflow::$plugin->getSubmissions()->getLatestReviewId($submission) : null;
    }

    private function _releaseDraftApprovalLock(array $context): void
    {
        $mutex = Craft::$app->getMutex();

        foreach ($context['lockNames'] as $lockName) {
            if ($mutex->isAcquired($lockName)) {
                $mutex->release($lockName);
            }
        }
    }
}
