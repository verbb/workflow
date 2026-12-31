<?php
namespace verbb\workflow\services;

use verbb\workflow\Workflow;
use verbb\workflow\elements\Submission;
use verbb\workflow\events\DefinePublisherSelfApprovalEvent;
use verbb\workflow\events\ReviewerUserGroupsEvent;
use verbb\workflow\models\Review;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\errors\InvalidElementException;
use craft\helpers\ElementHelper;
use craft\helpers\Sequence;
use craft\models\UserGroup;

use yii\web\ConflictHttpException;

use DateTime;
use DateTimeZone;
use Throwable;

class Submissions extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_AFTER_GET_REVIEWER_USER_GROUPS = 'afterGetReviewerUserGroups';
    public const EVENT_DEFINE_PUBLISHER_SELF_APPROVAL = 'definePublisherSelfApproval';
    public const TRANSITION_LOCK_TIMEOUT = 5;
    public const FIRST_SUBMISSION_SEQUENCE = 'workflow:firstSubmission';

    // Installs made before this date are existing sites, which never see the setup checklist.
    public const SETUP_CHECKLIST_SINCE = '2026-11-23';


    // Properties
    // =========================================================================

    public ?Submission $submission = null;
    public ?int $expectedReviewId = null;

    // Notes for reviews created without an entry form to read them from, such as decisions made through MCP.
    public ?string $reviewNotes = null;

    private ?int $_approvingDraftId = null;


    // Public Methods
    // =========================================================================

    public function getSubmissionById(int $id, ?int $siteId = null): ?Submission
    {
        /* @noinspection PhpIncompatibleReturnTypeInspection */
        return Craft::$app->getElements()->getElementById($id, Submission::class, $siteId);
    }

    /**
     * Loads the reviews, users and drafts for a list of submissions together, rather than one submission at a time.
     */
    public function eagerLoadSubmissions(array $submissions): void
    {
        $submissions = array_filter($submissions, fn($submission) => $submission instanceof Submission);

        if (!$submissions) {
            return;
        }

        $reviews = Workflow::$plugin->getReviews()->getReviewsBySubmissionIds(array_column($submissions, 'id'));
        $userIds = [];
        $draftIds = [];

        foreach ($submissions as $submission) {
            $submission->setReviews($reviews[$submission->id] ?? []);

            foreach ($submission->getReviews() as $review) {
                $userIds[$review->userId] = $review->userId;
            }

            if ($draftId = $submission->getLastReview()?->draftId) {
                $draftIds[$submission->getLastReview()->elementSiteId][$draftId] = $draftId;
            }
        }

        $users = User::find()->id(array_filter($userIds) ?: [0])->status(null)->indexBy('id')->all();
        $drafts = [];

        foreach ($draftIds as $siteId => $ids) {
            $drafts[$siteId] = Entry::find()->drafts()->andWhere(['elements.draftId' => $ids])->siteId($siteId)->status(null)->indexBy('draftId')->all();
        }

        // Anything that isn't found here is left to load as it normally would
        foreach ($submissions as $submission) {
            foreach ($submission->getReviews() as $review) {
                if (isset($users[$review->userId])) {
                    $review->setUser($users[$review->userId]);
                }
            }

            $review = $submission->getLastReview();
            $draft = $review?->draftId ? ($drafts[$review->elementSiteId][$review->draftId] ?? null) : null;

            // Match the checks when a review loads its own element
            if ($draft && $draft->getCanonicalId() === $review->elementId && Craft::$app->getEntries()->getSectionById((int)$draft->sectionId)) {
                $review->setElement($draft);
            }
        }
    }

    /**
     * Returns what the Submissions page's first-run checklist needs, or null once a submission has ever been made. It
     * shows only on installs made since the checklist was added, so sites that update Workflow never see it.
     *
     * Each role reports whether any site has its group, the distinct group names and how many sites have one. Workflow
     * only runs on a site that has both groups, so one site is enough to move on to the first submission.
     */
    public function getSetupSteps(): ?array
    {
        $installDate = Craft::$app->getPlugins()->getStoredPluginInfo('workflow')['installDate'] ?? null;

        // Craft stores the install date in UTC. A missing date is treated as an existing install.
        if (!$installDate instanceof DateTime || $installDate < new DateTime(self::SETUP_CHECKLIST_SINCE, new DateTimeZone('UTC'))) {
            return null;
        }

        if ($this->hasHadSubmission()) {
            return null;
        }

        $settings = Workflow::$plugin->getSettings();
        $sites = Craft::$app->getSites()->getAllSites();
        $roles = ['editor' => [], 'publisher' => []];

        foreach ($sites as $site) {
            // A group deleted since it was chosen comes back as null, so the step shows as not done again.
            $roles['editor'][] = $settings->getEditorUserGroup($site);
            $roles['publisher'][] = $settings->getPublisherUserGroup($site);
        }

        $steps = [
            'siteCount' => count($sites),
            'hasUserGroups' => (bool)Craft::$app->getUserGroups()->getAllGroups(),
            'canCreateUserGroups' => Craft::$app->edition->value >= CmsEdition::Pro->value,
        ];

        foreach ($roles as $role => $groups) {
            $groups = array_filter($groups);

            $steps[$role] = [
                'done' => (bool)$groups,
                'siteCount' => count($groups),
                'groupNames' => array_values(array_unique(array_map(fn(UserGroup $group) => $group->name, $groups))),
            ];
        }

        return $steps;
    }

    public function hasHadSubmission(): bool
    {
        // Trashed submissions keep their rows, but garbage collection removes them later, so the first one is also counted.
        return (int)Sequence::current(self::FIRST_SUBMISSION_SEQUENCE) > 0
            || (new Query())->from('{{%workflow_submissions}}')->exists();
    }

    public function recordFirstSubmission(): void
    {
        try {
            if ((int)Sequence::current(self::FIRST_SUBMISSION_SEQUENCE) === 0) {
                Sequence::next(self::FIRST_SUBMISSION_SEQUENCE);
            }
        } catch (Throwable $e) {
            // Only the first-run checklist reads this, and the submission itself is already saved.
            Workflow::error('Could not record the first submission: ' . $e->getMessage());
        }
    }

    public function getLatestReviewId(Submission $submission): ?int
    {
        return $this->_latestReview($submission)?->id;
    }

    public function getTransitionLockName(Submission $submission, ElementInterface $entry): string
    {
        $ownerId = $submission->ownerId ?? $entry->getCanonicalId();
        $siteId = $submission->ownerSiteId ?? $entry->siteId;
        $draftId = $entry->draftId ?? ($submission->id ? $this->_latestReview($submission)?->draftId : null) ?? 0;

        return sprintf('workflow:transition:%d:%d:%d', $ownerId, $siteId, $draftId);
    }

    /**
     * Returns the reviewer user groups for the given submission.
     *
     * @param Submission|null $submission
     * @return UserGroup[]
     */
    public function getReviewerUserGroups($site, ?Submission $submission = null): array
    {
        $userGroups = Workflow::$plugin->getSettings()->getReviewerUserGroups($site);

        // Fire an 'afterGetReviewerUserGroups' event
        if ($this->hasEventHandlers(self::EVENT_AFTER_GET_REVIEWER_USER_GROUPS)) {
            $event = new ReviewerUserGroupsEvent([
                'submission' => $submission,
                'userGroups' => $userGroups,
            ]);

            $this->trigger(self::EVENT_AFTER_GET_REVIEWER_USER_GROUPS, $event);

            return $event->userGroups ?? [];
        }

        return $userGroups;
    }

    public function canUserApproveOwnSubmission(User $user, Submission $submission): bool
    {
        if ($submission->getEditorId() !== $user->id) {
            return true;
        }

        $site = Craft::$app->getSites()->getSiteById($submission->ownerSiteId)
            ?? Craft::$app->getSites()->getPrimarySite();

        $settings = Workflow::$plugin->getSettings();

        $allow = false;

        if ($user->can('workflow-approve-own-submissions')) {
            $allow = true;
        }

        if ($settings->userMatchesPublisherSelfApprovalBypassGroups($user, $site)) {
            $allow = true;
        }

        $event = new DefinePublisherSelfApprovalEvent([
            'user' => $user,
            'submission' => $submission,
            'site' => $site,
            'allowSelfApproval' => $allow,
        ]);
        $this->trigger(self::EVENT_DEFINE_PUBLISHER_SELF_APPROVAL, $event);

        return $event->allowSelfApproval;
    }

    /**
     * Returns the next reviewer user group for the given submission.
     */
    public function getNextReviewerUserGroup(Submission $submission, $entry): ?UserGroup
    {
        $reviewerUserGroups = $this->getReviewerUserGroups($entry->site, $submission);

        // Review progress belongs to the recorded stage, not the reviewer's current group memberships.
        $completedGroups = [];

        foreach (array_reverse($submission->getReviews()) as $review) {
            if ($review->role === Review::ROLE_EDITOR) {
                $completedGroups = [];

                continue;
            }

            if ($review->role !== Review::ROLE_REVIEWER || $review->status !== Review::STATUS_APPROVED) {
                continue;
            }

            $groupUid = $review->data['reviewerGroupUid'] ?? null;

            // Older reviews lack stage metadata; replay their approvals in configured stage order.
            if (!$groupUid) {
                foreach ($reviewerUserGroups as $group) {
                    if (!isset($completedGroups[$group->uid])) {
                        $groupUid = $group->uid;

                        break;
                    }
                }
            }

            if ($groupUid) {
                $completedGroups[$groupUid] = true;
            }
        }

        foreach ($reviewerUserGroups as $group) {
            if (!isset($completedGroups[$group->uid])) {
                return $group;
            }
        }

        return null;
    }

    public function saveSubmission(ElementInterface $entry, ?Submission $submission = null, ?int $expectedReviewId = null): bool
    {
        $settings = Workflow::$plugin->getSettings();

        $submission = $this->_getSubmission($submission);
        $expectedReviewId = $this->_consumeExpectedReviewId($expectedReviewId);
        $review = null;

        if (!$this->_withTransitionLock($submission, $entry, $expectedReviewId, function(Submission $currentSubmission) use ($entry, &$review): bool {
            $review = $this->createReview($currentSubmission, $entry);
            $review->role = Review::ROLE_EDITOR;
            $review->status = Review::STATUS_PENDING;

            return $this->_saveTransition($currentSubmission, $review, [
                'siteId' => $entry->siteId,
                'ownerId' => $entry->getCanonicalId(),
                'ownerSiteId' => $entry->siteId,
                'isComplete' => false,
                'isPending' => true,
            ], 'Could not submit for approval.');
        })) {
            return false;
        }

        // Trigger notification to reviewer
        if ($settings->reviewerNotifications) {
            Workflow::$plugin->getEmails()->sendReviewerNotificationEmail($submission, $review, $entry);
        } elseif ($settings->publisherNotifications) {
            Workflow::$plugin->getEmails()->sendPublisherNotificationEmail($submission, $review, $entry);
        }

        $this->_setNotice(Craft::t('workflow', 'Entry submitted for approval.'));

        return true;
    }

    public function revokeSubmission(ElementInterface $entry, ?Submission $submission = null, ?int $expectedReviewId = null): bool
    {
        $submission = $this->_getSubmission($submission);
        $expectedReviewId = $this->_consumeExpectedReviewId($expectedReviewId);

        if (!$this->_withTransitionLock($submission, $entry, $expectedReviewId, function(Submission $currentSubmission) use ($entry): bool {
            $review = $this->createReview($currentSubmission, $entry);
            $review->role = Review::ROLE_EDITOR;
            $review->status = Review::STATUS_REVOKED;

            return $this->_saveTransition($currentSubmission, $review, [
                'isComplete' => true,
                'isPending' => false,
            ], 'Could not revoke submission.');
        })) {
            return false;
        }

        $this->_setNotice(Craft::t('workflow', 'Submission revoked.'));

        return true;
    }

    public function approveReview(ElementInterface $entry, ?Submission $submission = null, ?int $expectedReviewId = null): bool
    {
        $settings = Workflow::$plugin->getSettings();

        $submission = $this->_getSubmission($submission);
        $expectedReviewId = $this->_consumeExpectedReviewId($expectedReviewId);
        $review = null;

        if (!$this->_withTransitionLock($submission, $entry, $expectedReviewId, function(Submission $currentSubmission) use ($entry, &$review): bool {
            $review = $this->createReview($currentSubmission, $entry);
            $review->role = Review::ROLE_REVIEWER;
            $review->status = Review::STATUS_APPROVED;
            $review->data['reviewerGroupUid'] = $this->getNextReviewerUserGroup($currentSubmission, $entry)?->uid;

            if (!Workflow::$plugin->getReviews()->saveReview($review)) {
                $this->_setReviewFailure($currentSubmission, $review);

                return false;
            }

            $currentSubmission->clearReviews();

            return true;
        })) {
            return false;
        }

        // Trigger notification to the next reviewer, if there is one
        if ($settings->reviewerNotifications) {
            Workflow::$plugin->getEmails()->sendReviewerNotificationEmail($submission, $review, $entry);
        }

        // Trigger notification to editor - if configured to do so
        if ($settings->editorNotifications && $settings->reviewerApprovalNotifications) {
            Workflow::$plugin->getEmails()->sendEditorReviewNotificationEmail($submission, $review, $entry);
        }

        $this->_setNotice(Craft::t('workflow', 'Submission approved.'));

        return true;
    }

    public function rejectReview(ElementInterface $entry, ?Submission $submission = null, ?int $expectedReviewId = null): bool
    {
        $settings = Workflow::$plugin->getSettings();

        $submission = $this->_getSubmission($submission);
        $expectedReviewId = $this->_consumeExpectedReviewId($expectedReviewId);
        $review = null;

        if (!$this->_withTransitionLock($submission, $entry, $expectedReviewId, function(Submission $currentSubmission) use ($entry, &$review): bool {
            $review = $this->createReview($currentSubmission, $entry);
            $review->role = Review::ROLE_REVIEWER;
            $review->status = Review::STATUS_REJECTED;

            return $this->_saveTransition($currentSubmission, $review, [
                'isPending' => false,
            ], 'Could not reject submission.');
        })) {
            return false;
        }

        // Trigger notification to editor
        if ($settings->editorNotifications) {
            Workflow::$plugin->getEmails()->sendEditorReviewNotificationEmail($submission, $review, $entry);
        }

        $this->_setNotice(Craft::t('workflow', 'Submission rejected.'));

        return true;
    }

    public function approveSubmission(ElementInterface $entry, bool $published = true, ?Submission $submission = null, ?int $expectedReviewId = null)
    {
        $submission = $this->_getSubmission($submission);
        $expectedReviewId = $this->_consumeExpectedReviewId($expectedReviewId);
        $review = null;

        if (!$this->_withTransitionLock($submission, $entry, $expectedReviewId, function(Submission $currentSubmission) use ($entry, &$review): bool {
            $review = $this->createReview($currentSubmission, $entry);

            return $this->_approveSubmission($entry, $currentSubmission, $review);
        })) {
            return false;
        }

        $this->_sendApprovalNotifications($entry, $submission, $review, $published);

        return true;
    }

    public function approveSubmissionForApplication(ElementInterface $entry, Submission $submission, Review $review, ?int $expectedReviewId = null): bool
    {
        return $this->_withTransitionLock($submission, $entry, $expectedReviewId, function(Submission $currentSubmission) use ($entry, $review): bool {
            $review->elementId = $entry->getCanonicalId();
            $review->elementSiteId = $entry->siteId;
            $review->draftId = null;
            $review->data = Workflow::$plugin->getContent()->getAppliedRevisionData($entry);

            // The live entry isn't on the submitted site until Craft has finished saving it, so use the draft's content.
            if ($currentSubmission->ownerSiteId !== $entry->siteId && $submittedDraft = $currentSubmission->getReviewableEntry()) {
                $review->elementSiteId = $currentSubmission->ownerSiteId;
                $review->data = array_merge(Workflow::$plugin->getContent()->getRevisionData($submittedDraft), ['draftId' => null]);
            }

            return $this->_approveSubmission($entry, $currentSubmission, $review);
        });
    }

    public function finalizeAppliedSubmission(ElementInterface $entry, Submission $submission, Review $review): void
    {
        $submission->clearReviews();
        $submission->clearDraft();

        $this->_sendApprovalNotifications($entry, $submission, $review, true);
    }

    /**
     * Approves another site's submission for a draft that's being applied, because Craft publishes the draft there too. The review
     * says which site it was approved on. Returns null if it's no longer waiting for approval.
     */
    public function approveSubmissionForOtherSite(Entry $entry, Submission $submission, Submission $approvedSubmission, int $draftElementId): ?Review
    {
        $submission = Submission::find()->id($submission->id)->siteId($submission->ownerSiteId)->status(null)->isComplete(false)->isPending(true)->one();

        if (!$submission) {
            return null;
        }

        // It might have been deleted for that site since it was submitted, so there's only the submitted content to record.
        $draft = Entry::find()->id($draftElementId)->siteId($submission->ownerSiteId)->drafts(null)->provisionalDrafts(null)->status(null)->one();
        $data = $draft ? Workflow::$plugin->getContent()->getRevisionData($draft) : ($submission->getLastReview()?->data ?? []);
        unset($data['reviewerGroupUid']);

        $reviewNotes = $this->reviewNotes;
        $this->reviewNotes = Craft::t('workflow', 'The same draft was approved on {site}.', [
            'site' => Craft::t('site', $approvedSubmission->getOwnerSite()->getName()),
        ]);

        try {
            $review = $this->createReview($submission, $entry);
        } finally {
            $this->reviewNotes = $reviewNotes;
        }

        $review->elementSiteId = $submission->ownerSiteId;
        $review->draftId = null;
        $review->data = array_merge($data, ['draftId' => null]);

        if (!$this->_approveSubmission($entry, $submission, $review)) {
            // The page goes back to the submission that was being approved, and not this one
            Craft::$app->getUrlManager()->setRouteParams(['submission' => null, 'review' => null]);

            throw new InvalidElementException($entry, Craft::t('workflow', 'Could not approve and publish.'));
        }

        $review->setSubmission($submission);

        return $review;
    }

    public function finalizeOtherSiteSubmission(Entry $entry, Review $review): void
    {
        $submission = $review->getSubmission();
        $submission->clearReviews();
        $submission->clearDraft();
        $submission->clearOwner();

        // The published author email and the notice are for the whole entry, so they've already been sent.
        if (Workflow::$plugin->getSettings()->editorNotifications) {
            Workflow::$plugin->getEmails()->sendEditorNotificationEmail($submission, $review, $submission->getOwner() ?? $entry);
        }
    }

    public function createReview(Submission $submission, ElementInterface $entry): Review
    {
        $currentUser = Craft::$app->getUser()->getIdentity();
        $request = Craft::$app->getRequest();

        $review = new Review();
        $review->submissionId = $submission->id;
        $review->elementId = $entry->getCanonicalId();
        $review->elementSiteId = $entry->siteId;
        $review->draftId = $entry->draftId;
        $review->userId = $currentUser->id;
        $review->setNotes($this->reviewNotes ?? (string)$request->getParam('workflowNotes'));
        $review->data = Workflow::$plugin->getContent()->getRevisionData($entry);

        return $review;
    }

    public function rejectSubmission(ElementInterface $entry, ?Submission $submission = null, ?int $expectedReviewId = null): bool
    {
        $settings = Workflow::$plugin->getSettings();

        $submission = $this->_getSubmission($submission);
        $expectedReviewId = $this->_consumeExpectedReviewId($expectedReviewId);
        $review = null;

        if (!$this->_withTransitionLock($submission, $entry, $expectedReviewId, function(Submission $currentSubmission) use ($entry, &$review): bool {
            $review = $this->createReview($currentSubmission, $entry);
            $review->role = Review::ROLE_PUBLISHER;
            $review->status = Review::STATUS_REJECTED;

            return $this->_saveTransition($currentSubmission, $review, [
                'isPending' => false,
            ], 'Could not reject submission.');
        })) {
            return false;
        }

        // Trigger notification to editor
        if ($settings->editorNotifications) {
            Workflow::$plugin->getEmails()->sendEditorNotificationEmail($submission, $review, $entry);
        }

        $this->_setNotice(Craft::t('workflow', 'Submission rejected.'));

        return true;
    }

    public function setDefaultPostDate(Entry $entry): void
    {
        $entry->postDate ??= $this->getDefaultPostDate($entry);
    }

    public function getDefaultPostDate(Entry $entry): DateTime
    {
        // This is the date Craft gives an entry that's already enabled when it's saved, including for one that has expired.
        $postDate = new DateTime();
        $postDate->setTimestamp($postDate->getTimestamp() - ($postDate->getTimestamp() % 60));

        if ($entry->expiryDate && $postDate >= $entry->expiryDate) {
            $postDate = (clone $entry->expiryDate)->modify('-1 day');
        }

        return $postDate;
    }

    /**
     * Returns whether a draft is being saved as part of its approval, rather than with changes someone made to it.
     */
    public function isApprovingDraft(Entry $entry): bool
    {
        return $entry->draftId !== null && $entry->draftId === $this->_approvingDraftId;
    }

    public function triggerSubmissionStatus(string $status, Submission $submission, ?int $expectedReviewId = null): bool
    {
        $entry = $submission->getReviewableEntry();

        if (!$entry) {
            return false;
        }

        if ($status === Review::STATUS_APPROVED) {
            if (!$entry->getIsDraft()) {
                return $this->_publishEntrySubmission($entry, $submission, $expectedReviewId);
            }

            // Approving a new entry publishes it. A draft of an existing entry keeps its own status, as it may be a request
            // to disable that entry.
            if ($entry->getIsUnpublishedDraft()) {
                $entry->enabled = true;
                $entry->enabledForSite = true;
            }

            $previousSubmission = $this->submission;
            $this->submission = $submission;

            try {
                $this->_saveDraftForSites($entry, $submission);
                Craft::$app->getDrafts()->applyDraft($entry);
            } finally {
                $this->submission = $previousSubmission;
            }

            $savedSubmission = $this->getSubmissionById($submission->id, $submission->siteId);

            if (!$savedSubmission || !$savedSubmission->isComplete || $savedSubmission->isPending) {
                return false;
            }

            // Keep the caller's instance in sync with the copy loaded during draft application.
            $submission->isComplete = $savedSubmission->isComplete;
            $submission->isPending = $savedSubmission->isPending;
            $submission->clearReviews();
            $submission->clearDraft();
            $submission->clearOwner();

            return true;
        } elseif ($status === Review::STATUS_REJECTED) {
            return $this->rejectSubmission($entry, $submission, $expectedReviewId);
        } elseif ($status === Review::STATUS_REVOKED) {
            return $this->revokeSubmission($entry, $submission, $expectedReviewId);
        }

        return false;
    }


    // Private Methods
    // =========================================================================

    /**
     * Saves a draft before it's applied, the way Craft's edit page does. For a new entry, that fills in required fields that are
     * blank on its other sites. For a draft of an existing entry, it checks what the draft changed on them.
     */
    private function _saveDraftForSites(Entry $draft, Submission $submission): void
    {
        if (count($draft->getSupportedSites()) < 2) {
            return;
        }

        $mutex = Craft::$app->getMutex();
        $lockName = $this->getTransitionLockName($submission, $draft);

        // Another request could be applying this draft, and it can't be saved once that's done.
        if (!$mutex->acquire($lockName, self::TRANSITION_LOCK_TIMEOUT)) {
            throw new ConflictHttpException('This Workflow submission is already being updated.');
        }

        try {
            if (!Submission::find()->id($submission->id)->siteId($submission->siteId)->status(null)->isComplete(false)->isPending(true)->exists()) {
                throw new ConflictHttpException('This Workflow submission changed before the draft could be applied.');
            }

            $this->_saveDraft($draft);
        } finally {
            $mutex->release($lockName);
        }
    }

    private function _saveDraft(Entry $draft): void
    {
        $elementsService = Craft::$app->getElements();
        $dateLastMerged = $draft->dateLastMerged;
        // Craft before 5.9 doesn't fill in required fields, so they're left as they are on a new entry's other sites.
        $hasDraftOptions = property_exists($draft, 'propagateRequired') && property_exists($draft, 'applyingDraft');
        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            // Newer changes to the live entry have to be there before the draft is checked. Craft would merge them next anyway.
            if (ElementHelper::isOutdated($draft)) {
                $elementsService->mergeCanonicalChanges($draft);
            }

            if ($draft->enabled && $draft->getEnabledForSite()) {
                $draft->setScenario(Element::SCENARIO_LIVE);
            }

            if ($hasDraftOptions) {
                $draft->propagateRequired = $draft->getIsUnpublishedDraft();
                $draft->applyingDraft = true;
            }

            $this->_approvingDraftId = $draft->draftId;

            // Craft 5.9.14 and earlier return true when another site is refused, and only add the error to the draft.
            if (!$elementsService->saveElement($draft, crossSiteValidate: true) || $draft->hasErrors()) {
                // Craft adds a link to the other site and marks up field names, but messages here are plain text.
                throw new InvalidElementException($draft, str_replace('*', '', strip_tags(implode(' ', $draft->getFirstErrors()))) ?: null);
            }

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();
            // Craft has to merge it again if the same draft is applied later in the request.
            $draft->dateLastMerged = $dateLastMerged;

            throw $e;
        } finally {
            $this->_approvingDraftId = null;

            if ($hasDraftOptions) {
                $draft->propagateRequired = false;
                $draft->applyingDraft = false;
            }
        }
    }

    private function _publishEntrySubmission(Entry $entry, Submission $submission, ?int $expectedReviewId): bool
    {
        $review = null;
        $success = $this->_withTransitionLock($submission, $entry, $expectedReviewId, function(Submission $currentSubmission) use ($entry, &$review): bool {
            // Publishing the entry and recording approval must succeed together.
            $transaction = Craft::$app->getDb()->beginTransaction();

            try {
                $isDisabled = !$entry->enabled || !$entry->getEnabledForSite();

                if (!$isDisabled || !$this->_isTakenOffline($entry, $currentSubmission)) {
                    $entry->enabled = true;
                    $entry->enabledForSite = true;
                    $isDisabled = false;
                }

                $entry->setScenario(Element::SCENARIO_LIVE);

                if (!$isDisabled && !Craft::$app->getElements()->saveElement($entry)) {
                    $transaction->rollBack();

                    return false;
                }

                $review = $this->createReview($currentSubmission, $entry);

                if (!$this->_approveSubmission($entry, $currentSubmission, $review)) {
                    $transaction->rollBack();

                    return false;
                }

                $transaction->commit();

                return true;
            } catch (Throwable $e) {
                $transaction->rollBack();

                throw $e;
            }
        });

        if ($success) {
            $this->_sendApprovalNotifications($entry, $submission, $review, true);
        }

        return $success;
    }

    /**
     * Returns whether a disabled entry has been live before, for a submission that doesn't say if it was for the entry or for a
     * draft. Submissions from before Workflow 3.0.22 lost that when their draft was deleted, and approving one of those can't put
     * an entry back online.
     */
    private function _isTakenOffline(Entry $entry, Submission $submission): bool
    {
        $reviews = $submission->getReviews();
        $submitted = end($reviews) ?: null;

        foreach ($reviews as $review) {
            // Later reviews are for whatever was there to review, so go by what was submitted
            if ($review->role === Review::ROLE_EDITOR && $review->status !== Review::STATUS_REVOKED) {
                $submitted = $review;

                break;
            }
        }

        $data = $submitted?->data ?? [];

        if (!$submitted || array_key_exists('draftId', $data)) {
            return false;
        }

        // The submitted status could be a deleted draft's, or from before the entry was first published
        return ($data['enabled'] ?? true) || Entry::find()
            ->revisionOf($entry->id)
            ->siteId($entry->siteId)
            ->status(null)
            ->andWhere(['elements.enabled' => true, 'elements_sites.enabled' => true])
            ->exists();
    }

    private function _approveSubmission(ElementInterface $entry, Submission $submission, Review $review): bool
    {
        $review->role = Review::ROLE_PUBLISHER;
        $review->status = Review::STATUS_APPROVED;

        if (!$this->_saveTransition($submission, $review, [
            'isComplete' => true,
            'isPending' => false,
        ], 'Could not approve and publish.')) {
            return false;
        }

        return true;
    }

    private function _sendApprovalNotifications(ElementInterface $entry, Submission $submission, Review $review, bool $published): void
    {
        $settings = Workflow::$plugin->getSettings();

        // The submission's entry was loaded before it was approved, which can change its status and address as well as its content.
        $submission->clearOwner();

        if ($settings->editorNotifications) {
            Workflow::$plugin->getEmails()->sendEditorNotificationEmail($submission, $review, $entry);
        }

        // An approved change can also take the entry offline, or leave it to go live later. A custom action can approve a
        // draft and publish it itself.
        $status = $entry->getIsDraft() ? Entry::STATUS_LIVE : $entry->getStatus();

        if ($settings->publishedAuthorNotifications && $published && !in_array($status, [Element::STATUS_DISABLED, Entry::STATUS_EXPIRED], true)) {
            Workflow::$plugin->getEmails()->sendPublishedAuthorNotificationEmail($submission, $review, $entry);
        }

        $isLive = $published && $status === Entry::STATUS_LIVE;

        $this->_setNotice($isLive ? Craft::t('workflow', 'Entry approved and published.') : Craft::t('workflow', 'Submission approved.'));
    }

    private function _withTransitionLock(Submission $submission, ElementInterface $entry, ?int $expectedReviewId, callable $callback): bool
    {
        $expectedState = [
            'isComplete' => (bool)$submission->isComplete,
            'isPending' => (bool)$submission->isPending,
            'reviewId' => $submission->id === null ? null : ($expectedReviewId ?? $this->getLatestReviewId($submission)),
        ];
        $lockName = $this->getTransitionLockName($submission, $entry);
        $mutex = Craft::$app->getMutex();
        $ownsLock = !$mutex->isAcquired($lockName);

        if ($ownsLock && !$mutex->acquire($lockName, self::TRANSITION_LOCK_TIMEOUT)) {
            $this->_setTransitionConflict($submission);

            return false;
        }

        try {
            $currentSubmission = $this->_currentTransitionSubmission($submission, $entry, $expectedState);

            if ($currentSubmission === null) {
                $this->_setTransitionConflict($submission);

                return false;
            }

            if (!$callback($currentSubmission)) {
                return false;
            }

            $this->_syncTransitionSubmission($submission, $currentSubmission);

            return true;
        } finally {
            if ($ownsLock) {
                $mutex->release($lockName);
            }
        }
    }

    private function _currentTransitionSubmission(Submission $submission, ElementInterface $entry, array $expectedState): ?Submission
    {
        if ($submission->id === null) {
            // Craft may already have started a repeatable-read transaction before the mutex was acquired.
            // Locking reads see decisions committed by a competing request, rather than that older snapshot.
            $db = Craft::$app->getDb();
            $existingIds = $db->createCommand('SELECT [[submissions.id]] FROM {{%workflow_submissions}} [[submissions]] INNER JOIN {{%elements}} [[elements]] ON [[elements.id]] = [[submissions.id]] WHERE [[submissions.ownerId]] = :ownerId AND [[submissions.ownerSiteId]] = :siteId AND [[submissions.isComplete]] = :complete AND [[elements.dateDeleted]] IS NULL FOR UPDATE', [
                ':ownerId' => $entry->getCanonicalId(),
                ':siteId' => $entry->siteId,
                ':complete' => false,
            ])->queryColumn();

            foreach ($existingIds as $id) {
                $latestReview = $db->createCommand('SELECT [[draftId]] FROM {{%workflow_reviews}} WHERE [[submissionId]] = :id ORDER BY [[id]] DESC LIMIT 1 FOR UPDATE', [':id' => $id])->queryOne();

                if ($latestReview && ($latestReview['draftId'] === null ? null : (int)$latestReview['draftId']) === $entry->draftId) {
                    return null;
                }
            }

            return $submission;
        }

        $currentSubmission = Submission::find()
            ->id($submission->id)
            ->siteId($entry->siteId)
            ->status(null)
            ->one();

        if ($currentSubmission === null) {
            return null;
        }

        $db = Craft::$app->getDb();
        $row = $db->createCommand('SELECT [[isComplete]], [[isPending]] FROM {{%workflow_submissions}} WHERE [[id]] = :id FOR UPDATE', [':id' => $submission->id])->queryOne();
        $reviewId = $db->createCommand('SELECT [[id]] FROM {{%workflow_reviews}} WHERE [[submissionId]] = :id ORDER BY [[id]] DESC LIMIT 1 FOR UPDATE', [':id' => $submission->id])->queryScalar();

        if (!$row) {
            return null;
        }

        $currentState = [
            'isComplete' => (bool)$row['isComplete'],
            'isPending' => (bool)$row['isPending'],
            'reviewId' => $reviewId === false ? null : (int)$reviewId,
        ];

        return $currentState === $expectedState ? $currentSubmission : null;
    }

    private function _latestReview(Submission $submission): ?Review
    {
        $latestReview = null;

        foreach ($submission->getReviews() as $review) {
            if ($review->id !== null && ($latestReview === null || $review->id > $latestReview->id)) {
                $latestReview = $review;
            }
        }

        return $latestReview;
    }

    private function _consumeExpectedReviewId(?int $expectedReviewId): ?int
    {
        $expectedReviewId ??= $this->expectedReviewId;
        $this->expectedReviewId = null;

        return $expectedReviewId;
    }

    private function _syncTransitionSubmission(Submission $submission, Submission $currentSubmission): void
    {
        if ($submission === $currentSubmission) {
            return;
        }

        $submission->id = $currentSubmission->id;
        $submission->uid = $currentSubmission->uid;
        $submission->isComplete = $currentSubmission->isComplete;
        $submission->isPending = $currentSubmission->isPending;
        $submission->clearReviews();
        $submission->clearDraft();
    }

    private function _saveTransition(Submission $submission, Review $review, array $attributes, string $submissionError): bool
    {
        if (!$review->validate()) {
            $this->_setReviewFailure($submission, $review);

            return false;
        }

        $originalAttributes = [];

        foreach ($attributes as $attribute => $value) {
            $originalAttributes[$attribute] = $submission->$attribute;
            $submission->$attribute = $value;
        }

        $originalSubmissionId = $submission->id;
        $originalSubmissionUid = $submission->uid;
        $originalReviewId = $review->id;
        $originalReviewSubmissionId = $review->submissionId;
        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            if (!Craft::$app->getElements()->saveElement($submission)) {
                $transaction->rollBack();
                $this->_restoreTransition($submission, $review, $originalAttributes, $originalSubmissionId, $originalSubmissionUid, $originalReviewId, $originalReviewSubmissionId);
                $this->_setSubmissionFailure($submission, $submissionError);

                return false;
            }

            $review->submissionId = $submission->id;

            if (!Workflow::$plugin->getReviews()->saveReview($review)) {
                $transaction->rollBack();
                $this->_restoreTransition($submission, $review, $originalAttributes, $originalSubmissionId, $originalSubmissionUid, $originalReviewId, $originalReviewSubmissionId);
                $this->_setReviewFailure($submission, $review);

                return false;
            }

            $transaction->commit();
        } catch (Throwable $e) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }

            $this->_restoreTransition($submission, $review, $originalAttributes, $originalSubmissionId, $originalSubmissionUid, $originalReviewId, $originalReviewSubmissionId);

            throw $e;
        }

        $submission->clearReviews();

        return true;
    }

    private function _restoreTransition(Submission $submission, Review $review, array $attributes, ?int $submissionId, ?string $submissionUid, ?int $reviewId, ?int $reviewSubmissionId): void
    {
        foreach ($attributes as $attribute => $value) {
            $submission->$attribute = $value;
        }

        $submission->id = $submissionId;
        $submission->uid = $submissionUid;
        $submission->clearReviews();
        $review->id = $reviewId;
        $review->submissionId = $reviewSubmissionId;
    }

    private function _setNotice(string $message): void
    {
        $session = Craft::$app->getSession();
        $session->setNotice($message);

        // Slideouts and the Submissions index show the message in their response, so this one would only appear on the next page.
        // Reading it stops it being kept for that page, and anything else in this request can still get it.
        if ($this->_isCpJsonRequest()) {
            $session->getNotice();
        }
    }

    private function _setError(string $message): void
    {
        $session = Craft::$app->getSession();
        $session->setError($message);

        if ($this->_isCpJsonRequest()) {
            $session->getError();
        }
    }

    private function _isCpJsonRequest(): bool
    {
        $request = Craft::$app->getRequest();

        return $request->getIsCpRequest() && $request->getAcceptsJson();
    }

    private function _setSubmissionFailure(Submission $submission, string $message): void
    {
        $this->_setError(Craft::t('workflow', $message));

        Craft::$app->getUrlManager()->setRouteParams([
            'submission' => $submission,
        ]);
    }

    private function _setReviewFailure(Submission $submission, Review $review): void
    {
        $this->_setError(Craft::t('workflow', 'Could not save review.'));

        Craft::$app->getUrlManager()->setRouteParams([
            'submission' => $submission,
            'review' => $review,
        ]);
    }

    private function _setTransitionConflict(Submission $submission): void
    {
        $this->_setError(Craft::t('workflow', 'This submission changed before the action could be completed. Please reload and try again.'));

        Craft::$app->getUrlManager()->setRouteParams([
            'submission' => $submission,
        ]);
    }

    private function _getSubmission(?Submission $submission = null): Submission
    {
        if ($submission !== null) {
            return $submission;
        }

        // Preserve the existing programmatic context override as a one-shot fallback.
        if ($this->submission !== null) {
            $submission = $this->submission;
            $this->submission = null;

            return $submission;
        }

        return new Submission();
    }

}
