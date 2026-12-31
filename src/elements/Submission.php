<?php
namespace verbb\workflow\elements;

use verbb\workflow\Workflow;
use verbb\workflow\elements\actions\SetStatus;
use verbb\workflow\elements\conditions\SubmissionCondition;
use verbb\workflow\elements\db\SubmissionQuery;
use verbb\workflow\models\Review;
use verbb\workflow\records\Submission as SubmissionRecord;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\elements\Entry;
use craft\elements\User;
use craft\elements\conditions\ElementConditionInterface;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\Cp;
use craft\helpers\ElementHelper;
use craft\helpers\Html;
use craft\helpers\Template;
use craft\helpers\UrlHelper;
use craft\i18n\Locale;
use craft\models\Site;
use craft\web\twig\AllowedInSandbox;

use DateTime;

use Exception;
use Throwable;

class Submission extends Element
{
    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        return Craft::t('workflow', 'Submission');
    }

    public static function refHandle(): ?string
    {
        return 'submission';
    }

    public static function hasStatuses(): bool
    {
        return true;
    }

    public static function isLocalized(): bool
    {
        return true;
    }

    public static function statuses(): array
    {
        return Review::statuses();
    }

    public static function find(): SubmissionQuery
    {
        return new SubmissionQuery(static::class);
    }

    protected static function defineSources(?string $context = null): array
    {
        return [
            '*' => [
                'key' => '*',
                'label' => Craft::t('workflow', 'All submissions'),
                'defaultSort' => ['lastReviewDate', 'desc'],
            ],
        ];
    }

    public static function createCondition(): ElementConditionInterface
    {
        return Craft::createObject(SubmissionCondition::class, [static::class]);
    }

    protected static function defineActions(?string $source = null): array
    {
        $user = Craft::$app->getUser()->getIdentity();

        if (!$user || !$user->can('workflow-overview') || !$user->can('accessPlugin-workflow')) {
            return [];
        }

        return [SetStatus::class];
    }

    protected static function indexElements(ElementQueryInterface $elementQuery, ?string $sourceKey): array
    {
        $submissions = parent::indexElements($elementQuery, $sourceKey);

        // Only for a page of an index. Other queries can return every submission, whose reviews could be very large.
        Workflow::$plugin->getSubmissions()->eagerLoadSubmissions($submissions);

        return $submissions;
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'ownerId' => ['label' => Craft::t('workflow', 'Entry')],
            'siteId' => ['label' => Craft::t('workflow', 'Site')],
            'editor' => ['label' => Craft::t('workflow', 'Editor')],
            'reviewer' => ['label' => Craft::t('workflow', 'Last Reviewed By')],
            'publisher' => ['label' => Craft::t('workflow', 'Publisher')],
            'lastReviewDate' => ['label' => Craft::t('workflow', 'Last Reviewed')],
            'dateCreated' => ['label' => Craft::t('workflow', 'Date Submitted')],
            'status' => ['label' => Craft::t('workflow', 'Status')],
            'notes' => ['label' => Craft::t('workflow', 'Notes')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        return [
            'ownerId',
            'editor',
            'reviewer',
            'publisher',
            'lastReviewDate',
            'dateCreated',
        ];
    }

    protected static function defineSortOptions(): array
    {
        return [
            'id' => Craft::t('workflow', 'Submission'),
            'ownerId' => Craft::t('workflow', 'Entry'),
            'lastReviewDate' => Craft::t('workflow', 'Last Reviewed'),
            'dateCreated' => Craft::t('workflow', 'Date Submitted'),
        ];
    }

    protected static function defineSearchableAttributes(): array
    {
        return ['ownerTitle', 'editorName', 'publisherName'];
    }

    public static function gqlTypeNameByContext(mixed $context): string
    {
        return 'Submission';
    }


    // Properties
    // =========================================================================

    public ?int $ownerId = null;
    public ?int $ownerSiteId = null;
    public ?bool $isComplete = null;
    public ?bool $isPending = null;

    private ?array $_reviews = null;
    private ?ElementInterface $_owner = null;
    private ?ElementInterface $_draft = null;
    private ?string $_ownerLabel = null;


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        $this->_setTitle();
    }

    public function canView(User $user): bool
    {
        if (!$user->can('workflow-overview') || !$user->can('accessPlugin-workflow')) {
            return false;
        }

        return true;
    }

    public function canSave(User $user): bool
    {
        return Workflow::$plugin->getSubmissionPermissions()->canManageSubmission($user, $this);
    }

    public function canDuplicate(User $user): bool
    {
        if (!$user->can('workflow-overview') || !$user->can('accessPlugin-workflow')) {
            return false;
        }

        return false;
    }

    public function canDelete(User $user): bool
    {
        return Workflow::$plugin->getSubmissionPermissions()->canDeleteSubmission($user, $this);
    }

    public function canCreateDrafts(User $user): bool
    {
        if (!$user->can('workflow-overview') || !$user->can('accessPlugin-workflow')) {
            return false;
        }

        return false;
    }

    public function getSupportedSites(): array
    {
        if ($owner = $this->getOwner()) {
            return $owner->getSupportedSites();
        }

        return Craft::$app->getSites()->getAllSiteIds();
    }

    public function setOwner(Entry $owner): void
    {
        $this->_owner = $owner;
        $this->ownerId = $owner->id;
        $this->ownerSiteId = $owner->siteId;
    }

    #[AllowedInSandbox]
    public function getOwner(): ?Entry
    {
        if ($this->_owner !== null) {
            return $this->_owner;
        }

        if ($this->ownerId !== null) {
            return $this->_owner = Craft::$app->getEntries()->getEntryById($this->ownerId, $this->ownerSiteId);
        }

        return null;
    }

    // System messages render in Craft's Twig sandbox when `enableTwigSandbox` is on, so anything
    // the default messages read has to be allowed explicitly.
    #[AllowedInSandbox]
    public function getOwnerTitle(): string
    {
        $owner = $this->_getAnyOwner();

        if (!$owner || $owner->title) {
            return $owner->title ?? '';
        }

        // Entries without a title still have a name in Craft, such as their section's name for a single
        try {
            $this->_ownerLabel = $owner->getUiLabel();
        } catch (Throwable) {
            // The label format can fail, or use something that isn't allowed in the Twig sandbox that emails can render in
        }

        return $this->_ownerLabel ?? '';
    }

    #[AllowedInSandbox]
    public function getOwnerSite(): Site
    {
        if ($owner = $this->getOwner()) {
            return $owner->getSite();
        }

        return Craft::$app->getSites()->getSiteById($this->ownerSiteId)
            ?? Craft::$app->getSites()->getPrimarySite();
    }

    public function isStatusChange(string $status): bool
    {
        // The status comes from the latest review, so a reviewer's approval reads as approved while the submission
        // still waits for a publisher.
        $currentStatus = $this->isPending ? Review::STATUS_PENDING : (string)$this->getStatus();

        return $status !== $currentStatus;
    }

    public function getDraft(): ?Entry
    {
        if ($this->_draft !== null) {
            return $this->_draft;
        }

        if ($lastReview = $this->getLastReview()) {
            if ($element = $lastReview->getElement()) {
                if (ElementHelper::isDraftOrRevision($element)) {
                    return $this->_draft = $element;
                }
            }
        }

        return null;
    }

    public function getReviewableEntry(): ?Entry
    {
        // Resolve the review's actual target. A missing draft must not fall back to the owner entry.
        $review = $this->getLastReview();

        // A deleted draft must not become an approval of its canonical entry.
        if ($review && !empty($review->data['draftId']) && !$review->draftId) {
            return null;
        }

        $entry = $review?->getElement();

        if (!$entry instanceof Entry || $entry->getIsRevision()) {
            return null;
        }

        return $entry;
    }

    #[AllowedInSandbox]
    public function getOwnerCpUrl(bool $includeDraft = true): ?string
    {
        if ($includeDraft && $draft = $this->getDraft()) {
            return $draft->getCpEditUrl();
        }

        if ($entry = $this->getOwner()) {
            return $entry->getCpEditUrl();
        }

        return null;
    }

    /**
     * Returns this submission for the site it was made on. Submissions exist on all of their entry's sites, but can
     * only be acted on from that one.
     */
    public function getOwnerSiteSubmission(): self
    {
        if (!$this->ownerSiteId || $this->ownerSiteId === $this->siteId) {
            return $this;
        }

        return self::find()->id($this->id)->siteId($this->ownerSiteId)->status(null)->one() ?? $this;
    }

    public function getReviews(): array
    {
        if (!isset($this->_reviews)) {
            $this->setReviews(Workflow::$plugin->getReviews()->getReviewsBySubmissionId($this->id));
        }

        return $this->_reviews;
    }

    public function setReviews(array $reviews): void
    {
        foreach ($reviews as $review) {
            $review->setSubmission($this);
        }

        $this->_reviews = $reviews;
    }

    public function clearReviews(): void
    {
        $this->_reviews = null;
    }

    public function clearDraft(): void
    {
        $this->_draft = null;
    }

    public function clearOwner(): void
    {
        // The entry is loaded with the submission, so it has to be read again once a draft has been applied to it.
        $this->_owner = null;
        $this->_setTitle();
    }

    public function getLastReview(): ?Review
    {
        // Sorted by latest first be default
        $reviews = array_values($this->getReviews());

        return $reviews[0] ?? null;
    }

    public function getLastReviewDate(): ?DateTime
    {
        if ($lastReview = $this->getLastReview()) {
            return $lastReview->dateCreated;
        }

        return null;
    }

    #[AllowedInSandbox]
    public function getEditor(): ?User
    {
        $revokedReview = null;

        // The editor is whoever submitted the entry. Revoking is an editor's review too, but publishers can do it.
        foreach ($this->getReviews() as $review) {
            if ($review->role === Review::ROLE_EDITOR) {
                if ($review->status !== Review::STATUS_REVOKED) {
                    return $review->getUser();
                }

                $revokedReview ??= $review;
            }
        }

        // Submissions from before Workflow 2 only have their last review
        return $revokedReview?->getUser();
    }

    public function getReviewer(): ?User
    {
        if (($lastReview = $this->getLastReview()) && $lastReview->role === Review::ROLE_REVIEWER) {
            return $lastReview->getUser();
        }

        return null;
    }

    public function getPublisher(): ?User
    {
        if (($lastReview = $this->getLastReview()) && $lastReview->role === Review::ROLE_PUBLISHER) {
            return $lastReview->getUser();
        }

        return null;
    }

    public function getEditorId(): ?int
    {
        return $this->getEditor()->id ?? null;
    }

    public function getReviewerId(): ?int
    {
        return $this->getReviewer()->id ?? null;
    }

    public function getPublisherId(): ?int
    {
        return $this->getPublisher()->id ?? null;
    }

    public function getEditorName(): ?string
    {
        return $this->getEditor()->fullName ?? null;
    }

    public function getReviewerName(): ?string
    {
        return $this->getReviewer()->fullName ?? null;
    }

    public function getPublisherName(): ?string
    {
        return $this->getPublisher()->fullName ?? null;
    }

    public function getNotes(): ?string
    {
        if (($lastReview = $this->getLastReview())) {
            return $lastReview->getNotes();
        }

        return null;
    }

    public function getStatus(): ?string
    {
        if (($lastReview = $this->getLastReview())) {
            return $lastReview->status;
        }

        return null;
    }

    public function getRole(): ?string
    {
        if (($lastReview = $this->getLastReview())) {
            return $lastReview->role;
        }

        return null;
    }

    public function getUserStatuses(User $user, $site): array
    {
        return Workflow::$plugin->getSubmissionPermissions()->getAllowedStatuses($user, $this);
    }

    /**
     * Returns whether a user is allowed to review this submission.
     */
    public function canUserReview(User $user, $site): bool
    {
        return Workflow::$plugin->getSubmissionPermissions()->isNextReviewer($user, $this, $site);
    }

    public function canUserPublish(User $user, $site): bool
    {
        $settings = Workflow::$plugin->getSettings();

        return $user->isInGroup($settings->getPublisherUserGroup($site));
    }

    public function afterSave(bool $isNew): void
    {
        if (!$isNew) {
            $record = SubmissionRecord::findOne($this->id);

            if (!$record) {
                throw new Exception('Invalid submission ID: ' . $this->id);
            }
        } else {
            $record = new SubmissionRecord();
            $record->id = $this->id;
        }

        $record->ownerId = $this->ownerId;
        $record->ownerSiteId = $this->ownerSiteId;
        $record->isComplete = $this->isComplete;
        $record->isPending = $this->isPending;

        $record->save(false);

        $this->id = $record->id;

        if ($isNew) {
            // Ends the first-run checklist for good, even once this submission is deleted.
            Workflow::$plugin->getSubmissions()->recordFirstSubmission();
        }

        parent::afterSave($isNew);
    }


    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        // The title is made from the entry's title and is never stored, so Craft's limit for stored titles doesn't apply to it.
        return array_filter(parent::defineRules(), fn(array $rule) => (array)$rule[0] !== ['title']);
    }

    protected function attributeHtml(string $attribute): string
    {
        if ($attribute == 'publisher') {
            $user = $this->getPublisher();

            return $user ? Cp::elementChipHtml($user, [
                'hyperlink' => true,
            ]) : '-';
        } elseif ($attribute == 'editor') {
            $user = $this->getEditor();

            return $user ? Cp::elementChipHtml($user, [
                'hyperlink' => true,
            ]) : '-';
        } elseif ($attribute == 'notes') {
            $notes = $this->getNotes();

            return $notes ? Template::raw($notes) : '';
        } elseif ($attribute == 'reviewer') {
            $user = $this->getReviewer();

            return $user ? Cp::elementChipHtml($user, [
                'hyperlink' => true,
            ]) : '-';
        } elseif ($attribute == 'lastReviewDate') {
            if ($lastReview = $this->getLastReview()) {
                $formatter = Craft::$app->getFormatter();

                return Html::tag('span', $formatter->asTimestamp($lastReview->dateCreated, Locale::LENGTH_SHORT), [
                    'title' => $formatter->asDatetime($lastReview->dateCreated, Locale::LENGTH_SHORT),
                ]);
            }

            return '-';
        } elseif ($attribute == 'siteId') {
            if ($this->ownerSiteId && $site = Craft::$app->getSites()->getSiteById($this->ownerSiteId)) {
                return $site->name;
            }

            return '';
        } elseif ($attribute == 'ownerId') {
            // Get the draft for the last review
            if ($element = $this->getDraft()) {
                return Cp::elementChipHtml($element, [
                    'hyperlink' => true,
                ]);
            }

            if ($element = $this->getOwner()) {
                return Cp::elementChipHtml($element, [
                    'hyperlink' => true,
                ]);
            }

            return '-';
        } elseif ($attribute == 'status') {
            $status = $this->getStatus();
            $statusDef = self::statuses()[$status] ?? null;
            $icon = Html::tag('span', '', ['class' => ['status', $statusDef['color'] ?? $status]]);
            $label = $statusDef['label'] ?? $statusDef ?? ucfirst($status);

            return $icon . Html::tag('span', $label);
        } else {
            return parent::attributeHtml($attribute);
        }
    }

    protected function cpEditUrl(): ?string
    {
        return UrlHelper::cpUrl('workflow/submissions/edit/' . $this->id);
    }


    // Private Methods
    // =========================================================================

    private function _setTitle(): void
    {
        $this->title = Craft::t('workflow', '[Deleted element]');

        if ($this->_getAnyOwner()) {
            $this->title = Craft::t('workflow', 'Submission for “{title}” on {date}', [
                'title' => $this->getOwnerTitle(),
                'date' => Craft::$app->formatter->asDateTime($this->dateCreated, Locale::LENGTH_SHORT),
            ]);
        }
    }

    private function _getAnyOwner(): ?Entry
    {
        // A draft can be submitted from a site that the live entry isn't on yet
        return $this->getOwner() ?? ($this->ownerId ? Craft::$app->getEntries()->getEntryById($this->ownerId, '*') : null);
    }
}
