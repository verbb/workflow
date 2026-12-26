<?php
namespace verbb\workflow\integrations;

use verbb\workflow\Workflow;
use verbb\workflow\actions\ApproveReview;
use verbb\workflow\actions\RejectReview;
use verbb\workflow\elements\Submission;
use verbb\workflow\helpers\McpBoundary;
use verbb\workflow\models\Review;

use Craft;
use craft\elements\Entry;
use craft\elements\User;
use craft\errors\InvalidElementException;
use craft\helpers\DateTimeHelper;
use craft\mcp\Authorization;
use craft\mcp\McpActor;
use craft\mcp\attributes\RequiresHttp;
use craft\mcp\serializers\ElementSerializer;

use yii\web\HttpException;

use Throwable;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

/**
 * Workflow tools for Craft's MCP server (Craft 5.12+). Submissions themselves can also be read through the
 * `elements_*` tools via SubmissionMcpAdapter.
 *
 * Decisions go through the same permission checks and services as the control panel. Publishers use the submission
 * page's status change, which applies a submitted draft through Craft and Workflow's draft hooks. Reviewers use the
 * service methods behind the entry sidebar's review actions. Both send Workflow's usual notifications.
 */
class SubmissionMcpTools
{
    // Constants
    // =========================================================================

    private const ROLE_PUBLISHER = 'publisher';
    private const ROLE_REVIEWER = 'reviewer';


    // Public Methods
    // =========================================================================

    public function __construct(
        private McpActor $_actor,
        private ElementSerializer $_elementSerializer,
    ) {
    }

    #[McpTool(
        name: 'workflow_submissions_list',
        description: 'Lists pending Workflow submissions the user can approve or reject now, as a reviewer or publisher, oldest first.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function listSubmissions(
        #[Schema(description: 'Only list submissions for entries on this site.')]
        ?int $siteId = null,
        #[Schema(minimum: 1, maximum: 100, description: 'Maximum number of submissions to return. Defaults to 25.')]
        int $limit = 25,
    ): array {
        $user = $this->_actor->user();
        $limit = max(1, min($limit, 100));

        return McpBoundary::authorizeSubmissions(function() use ($user, $siteId, $limit): array {
            $query = Submission::find()
                ->siteId('*')
                ->isComplete(false)
                ->isPending(true)
                ->status(null)
                ->orderBy(['elements.dateCreated' => SORT_ASC, 'elements.id' => SORT_ASC]);

            if ($siteId !== null) {
                $query->ownerSiteId($siteId);
            }

            $submissions = [];

            // Permissions depend on each submission's stage and entry, so the limit applies after filtering. Nothing
            // about submissions the user can't act on reaches the result, including whether more exist.
            foreach ($query->each() as $submission) {
                /* @var Submission $submission */
                if (!$this->_isOwnSite($submission) || !($decisions = $this->_decisions($user, $submission))) {
                    continue;
                }

                // A publisher who can't approve their own submission is waiting on someone else, not reviewing it.
                if (!$decisions['approve'] && $submission->getEditorId() === $user->id) {
                    continue;
                }

                $submissions[] = $this->_summary($submission, $decisions);

                if (count($submissions) >= $limit) {
                    break;
                }
            }

            return [
                'count' => count($submissions),
                'submissions' => $submissions,
            ];
        });
    }

    #[McpTool(
        name: 'workflow_submissions_get',
        description: 'Gets a Workflow submission with its entry or draft, a summary of what approving it would change on the live entry, and every review with its notes.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function getSubmission(
        #[Schema(description: 'Submission ID, from workflow_submissions_list.')]
        int $submissionId,
    ): array {
        $user = $this->_actor->user();

        return McpBoundary::authorizeSubmissions(function() use ($user, $submissionId): array {
            $submission = $this->_submission($submissionId);
            $decisions = $submission ? $this->_decisions($user, $submission) : null;

            // Anyone who could open the submission page, or who is asked to decide on it, can read it.
            if (!$submission || (!$decisions && !Craft::$app->getElements()->canView($submission, $user))) {
                throw new ToolCallException("No submission {$submissionId} you can view exists.");
            }

            $entry = $submission->getReviewableEntry() ?? $submission->getOwner();
            $canViewEntry = $entry && Authorization::allows($user, 'view', $entry);

            return [
                'submission' => $this->_summary($submission, $decisions),
                'entry' => $canViewEntry ? $this->_elementSerializer->serialize($entry) : null,
                'changes' => $canViewEntry ? $this->_changes($submission, $entry, $user) : null,
                'reviews' => array_map(fn(Review $review) => $this->_review($review), array_reverse($submission->getReviews())),
            ];
        });
    }

    #[McpTool(
        name: 'workflow_submissions_approve',
        description: 'Approves a pending Workflow submission. A reviewer’s approval passes it to the next review stage or the publishers. A publisher’s approval publishes the entry, applying its submitted draft.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    #[RequiresHttp]
    public function approve(
        #[Schema(description: 'Submission ID, from workflow_submissions_list.')]
        int $submissionId,
        #[Schema(description: 'Notes for the editor, saved with the review. Required for publisher approvals when the site requires notes.')]
        ?string $notes = null,
        #[Schema(description: 'latestReviewId from workflow_submissions_get. The approval is refused if the submission has changed since.')]
        ?int $expectedReviewId = null,
    ): array {
        return $this->_decide($submissionId, Review::STATUS_APPROVED, $notes, $expectedReviewId);
    }

    #[McpTool(
        name: 'workflow_submissions_reject',
        description: 'Rejects a pending Workflow submission and sends it back to its editor for changes, with notes explaining what to change.',
        annotations: new ToolAnnotations(destructiveHint: false),
    )]
    #[RequiresHttp]
    public function reject(
        #[Schema(description: 'Submission ID, from workflow_submissions_list.')]
        int $submissionId,
        #[Schema(description: 'What the editor should change, saved with the review and included in Workflow’s notification.')]
        ?string $notes = null,
        #[Schema(description: 'latestReviewId from workflow_submissions_get. The rejection is refused if the submission has changed since.')]
        ?int $expectedReviewId = null,
    ): array {
        return $this->_decide($submissionId, Review::STATUS_REJECTED, $notes, $expectedReviewId);
    }


    // Private Methods
    // =========================================================================

    private function _decide(int $submissionId, string $status, ?string $notes, ?int $expectedReviewId): array
    {
        $user = $this->_actor->user();
        $approving = $status === Review::STATUS_APPROVED;

        return McpBoundary::authorizeSubmissions(function() use ($user, $submissionId, $status, $approving, $notes, $expectedReviewId): array {
            $submissionsService = Workflow::$plugin->getSubmissions();
            $submission = $this->_submission($submissionId);
            $decisions = $submission ? $this->_decisions($user, $submission) : null;

            if (!$decisions || !$decisions[$approving ? 'approve' : 'reject']) {
                $action = $approving ? 'approve' : 'reject';

                throw new ToolCallException("Submission {$submissionId} isn’t waiting for you to {$action} it.");
            }

            $latestReviewId = $submissionsService->getLatestReviewId($submission);

            // The control panel posts the review it showed, so a decision never lands on a newer submission.
            if ($expectedReviewId !== null && $expectedReviewId !== $latestReviewId) {
                throw new ToolCallException('This submission changed since it was read. Read it again before deciding.');
            }

            // Approving saves the draft first, so it has to be refused before that.
            if ($approving && $decisions['role'] === self::ROLE_PUBLISHER && Workflow::$plugin->getSettings()->getPublisherNotesRequired($submission->getOwnerSite()) && !trim((string)$notes)) {
                throw new ToolCallException(Craft::t('workflow', 'Notes are required'));
            }

            $entry = $submission->getReviewableEntry();
            $submissionsService->reviewNotes = (string)$notes;

            try {
                if ($decisions['role'] === self::ROLE_PUBLISHER) {
                    $success = $submissionsService->triggerSubmissionStatus($status, $submission, $latestReviewId);
                } elseif ($approving) {
                    $success = $submissionsService->approveReview($entry, $submission, $latestReviewId);
                } else {
                    $success = $submissionsService->rejectReview($entry, $submission, $latestReviewId);
                }
            } catch (HttpException|InvalidElementException $e) {
                throw new ToolCallException($this->_failureMessage($e->getMessage()));
            } finally {
                $submissionsService->reviewNotes = null;
            }

            if (!$success) {
                throw new ToolCallException($this->_failureMessage(
                    $approving ? 'Couldn’t approve the submission.' : 'Couldn’t reject the submission.',
                ));
            }

            $submission = $this->_submission($submissionId);

            return [
                'role' => $decisions['role'],
                'status' => $submission?->getStatus(),
                'published' => $approving && $decisions['role'] === self::ROLE_PUBLISHER && $submission?->getOwner()?->getStatus() === Entry::STATUS_LIVE,
                'submission' => $submission ? $this->_summary($submission, $this->_decisions($user, $submission)) : null,
            ];
        });
    }

    /**
     * Returns the role a user decides on a submission in, and which decisions they can make, or null if none.
     *
     * Publishers decide as on the submission page, and take precedence over reviewer stages as in the entry sidebar.
     * Reviewers decide through the sidebar's review actions, which sites can remove with Workflow's actions event.
     */
    private function _decisions(User $user, Submission $submission): ?array
    {
        $entry = $submission->getReviewableEntry();

        if (!$entry || $submission->isComplete || !$submission->isPending) {
            return null;
        }

        $permissions = Workflow::$plugin->getSubmissionPermissions();
        $approve = $permissions->canChangeStatus($user, $submission, Review::STATUS_APPROVED);
        $reject = $permissions->canChangeStatus($user, $submission, Review::STATUS_REJECTED);

        if ($approve || $reject) {
            return ['role' => self::ROLE_PUBLISHER, 'approve' => $approve, 'reject' => $reject];
        }

        $approve = $permissions->canPerformAction($user, $entry, $submission, ApproveReview::id());
        $reject = $permissions->canPerformAction($user, $entry, $submission, RejectReview::id());

        if ($approve || $reject) {
            return ['role' => self::ROLE_REVIEWER, 'approve' => $approve, 'reject' => $reject];
        }

        return null;
    }

    private function _summary(Submission $submission, ?array $decisions): array
    {
        $entry = $submission->getReviewableEntry() ?? $submission->getOwner();
        $editor = $submission->getEditor();

        return [
            'id' => $submission->id,
            'status' => $submission->getStatus(),
            'isPending' => (bool)$submission->isPending,
            'isComplete' => (bool)$submission->isComplete,
            'entryId' => $submission->ownerId,
            'draftId' => $entry?->draftId,
            'siteId' => $submission->ownerSiteId,
            'title' => $this->_entryName($entry),
            'section' => $entry?->getSection()?->handle,
            'editor' => $editor ? ['id' => $editor->id, 'name' => $editor->getName()] : null,
            'dateSubmitted' => DateTimeHelper::toIso8601($submission->dateCreated) ?: null,
            'latestReviewId' => Workflow::$plugin->getSubmissions()->getLatestReviewId($submission),
            'role' => $decisions['role'] ?? null,
            'canApprove' => $decisions['approve'] ?? false,
            'canReject' => $decisions['reject'] ?? false,
            'cpEditUrl' => $entry?->getCpEditUrl(),
        ];
    }

    private function _entryName(?Entry $entry): ?string
    {
        if (!$entry || $entry->title) {
            return $entry?->title;
        }

        // A label format with an error shouldn't stop the submission, or the rest of the list, being read
        try {
            return $entry->getUiLabel();
        } catch (Throwable) {
            return null;
        }
    }

    private function _review(Review $review): array
    {
        $user = $review->getUser();
        $notes = $review->getNotes(false);

        return [
            'id' => $review->id,
            'role' => $review->role,
            'status' => $review->status,
            'user' => $user ? ['id' => $user->id, 'name' => $user->getName()] : null,
            'dateCreated' => DateTimeHelper::toIso8601($review->dateCreated) ?: null,
            // Notes are stored HTML-encoded for the control panel, and older notes may be raw.
            'notes' => $notes !== null && $notes !== '' ? html_entity_decode($notes, ENT_QUOTES | ENT_HTML5, 'UTF-8') : null,
        ];
    }

    /**
     * Summarises what approving would change on the live entry, using the comparison behind Workflow's review history.
     */
    private function _changes(Submission $submission, Entry $entry, User $user): ?array
    {
        if ($submission->isComplete || !$entry->getIsDraft()) {
            return null;
        }

        $content = Workflow::$plugin->getContent();
        $live = null;

        if (!$entry->getIsUnpublishedDraft()) {
            $live = $entry->getCanonical(true);

            if (!$live instanceof Entry || !Authorization::allows($user, 'view', $live)) {
                return null;
            }
        }

        $diff = $content->getDiff($live ? $content->getRevisionData($live) : [], $content->getRevisionData($entry));
        $changes = [];

        // Craft keeps newer edits to the live entry when it applies a draft that didn't change the same thing.
        foreach ($diff as $name => $change) {
            // Craft tracks an entry's authors under one name
            $trackedName = in_array($name, ['authorId', 'otherAuthorIds'], true) ? 'authorIds' : $name;

            if ($name === 'fields' || ($entry->isAttributeOutdated($trackedName) && !$entry->isAttributeModified($trackedName))) {
                continue;
            }

            // Name the sites that changed
            if ($name === 'siteStatuses') {
                foreach ($change as $siteHandle => $siteChange) {
                    // Applying a draft doesn't take the live entry off a site that the draft isn't on
                    if ($siteChange['type'] !== 'remove' && !$this->_keepsLiveSiteStatus($entry, $siteHandle)) {
                        $changes[] = $this->_change("$name:$siteHandle", 'attribute', $siteChange);
                    }
                }

                continue;
            }

            $changes[] = $this->_change($name, 'attribute', $change);
        }

        foreach ($diff['fields'] ?? [] as $key => $change) {
            // Field values are keyed by handle and ID, so a renamed handle still compares.
            $handle = explode(':', (string)$key)[0];

            if ($entry->isFieldOutdated($handle) && !$entry->isFieldModified($handle)) {
                continue;
            }

            $changes[] = $this->_change($handle, 'field', $change);
        }

        return $changes;
    }

    private function _keepsLiveSiteStatus(Entry $entry, string $siteHandle): bool
    {
        // Craft tracks the status of each site against the draft's copy for that site
        $siteId = Craft::$app->getSites()->getSiteByHandle($siteHandle, true)?->id;
        $siteEntry = $siteId === $entry->siteId ? $entry : Entry::find()->id($entry->id)->drafts()->provisionalDrafts(null)->siteId($siteId)->status(null)->one();

        return $siteEntry && $siteEntry->isAttributeOutdated('enabledForSite') && !$siteEntry->isAttributeModified('enabledForSite');
    }

    private function _change(string $name, string $kind, array $change): array
    {
        $old = $change['oldvalue'] ?? null;
        $new = $change['newvalue'] ?? null;

        // Complex values, such as nested entries or relations, are better read from the entry itself.
        return [
            'name' => $name,
            'kind' => $kind,
            'type' => $change['type'] ?? 'change',
            'old' => is_scalar($old) ? $old : null,
            'new' => is_scalar($new) ? $new : null,
        ];
    }

    private function _submission(int $id): ?Submission
    {
        // Submissions exist on every site their entry supports, but act on their entry's own site.
        foreach (Submission::find()->id($id)->siteId('*')->status(null)->all() as $submission) {
            if ($this->_isOwnSite($submission)) {
                return $submission;
            }
        }

        return null;
    }

    private function _isOwnSite(Submission $submission): bool
    {
        return $submission->siteId === $submission->ownerSiteId;
    }

    private function _failureMessage(string $fallback): string
    {
        $routeParams = Craft::$app->getUrlManager()->getRouteParams();
        $review = $routeParams['review'] ?? null;

        // Workflow reports review validation, such as required notes, the way the entry form shows it.
        if ($review instanceof Review && ($errors = $review->getFirstErrors())) {
            return reset($errors);
        }

        return Craft::$app->getSession()->getError() ?: $fallback;
    }
}
