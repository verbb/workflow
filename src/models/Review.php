<?php
namespace verbb\workflow\models;

use verbb\workflow\Workflow;
use verbb\workflow\elements\Submission;
use verbb\workflow\helpers\StringHelper;

use Craft;
use craft\base\ElementContainerFieldInterface;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\base\Model;
use craft\behaviors\CustomFieldBehavior;
use craft\elements\Entry;
use craft\elements\User;
use craft\elements\db\ElementQueryInterface;
use craft\fields\Addresses;
use craft\fields\BaseRelationField;
use craft\fields\ContentBlock;
use craft\fields\Matrix;
use craft\helpers\ArrayHelper;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\Template;
use craft\models\FieldLayout;
use craft\web\twig\AllowedInSandbox;

use DateTime;
use Throwable;

use Twig\Markup;

class Review extends Model
{
    // Constants
    // =========================================================================

    public const ROLE_EDITOR = 'editor';
    public const ROLE_REVIEWER = 'reviewer';
    public const ROLE_PUBLISHER = 'publisher';

    public const STATUS_APPROVED = 'approved';
    public const STATUS_PENDING = 'pending';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_REVOKED = 'revoked';

    private const MAX_NOTES_BYTES = 65535;
    private const MAX_DATA_BYTES = 16777215;


    // Static Methods
    // =========================================================================

    public static function statuses(): array
    {
        return [
            self::STATUS_APPROVED => Craft::t('workflow', 'Approved'),
            self::STATUS_PENDING => Craft::t('workflow', 'Pending'),
            self::STATUS_REJECTED => Craft::t('workflow', 'Rejected'),
            self::STATUS_REVOKED => Craft::t('workflow', 'Revoked'),
        ];
    }

    public static function roles(): array
    {
        return [
            self::ROLE_EDITOR => Craft::t('workflow', 'Editor'),
            self::ROLE_REVIEWER => Craft::t('workflow', 'Reviewer'),
            self::ROLE_PUBLISHER => Craft::t('workflow', 'Publisher'),
        ];
    }


    // Properties
    // =========================================================================

    public ?int $id = null;
    public ?int $submissionId = null;
    public ?int $elementId = null;
    public ?int $elementSiteId = null;
    public ?int $draftId = null;
    public ?int $userId = null;
    public ?string $role = null;

    // Read by the default system messages, which can render in Craft's Twig sandbox.
    #[AllowedInSandbox]
    public ?string $status = null;

    public ?array $data = null;

    #[AllowedInSandbox]
    public ?DateTime $dateCreated = null;

    public ?DateTime $dateUpdated = null;
    public ?string $uid = null;

    private ?string $_notes = null;
    private bool $_notesEncoded = false;
    private ?Submission $_submission = null;
    private ?ElementInterface $_element = null;
    private ?ElementInterface $_user = null;


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        parent::init();

        // Notes are encoded when they're stored.
        $this->_notesEncoded = $this->uid !== null && (string)$this->_notes !== '';
    }

    public function attributes(): array
    {
        $attributes = parent::attributes();
        $attributes[] = 'notes';

        return $attributes;
    }

    public function setNotes($value): void
    {
        // Changes to existing notes are usually made to what `getNotes()` returns, which is encoded. Text set over a blank note isn't.
        $this->_notesEncoded = $this->_notesEncoded || (string)$this->_notes !== '';
        $this->_notes = $value;
    }

    #[AllowedInSandbox]
    public function getNotes(bool $sanitize = true): ?string
    {
        return $sanitize ? StringHelper::normalizeNotesForOutput($this->_notes) : $this->_notes;
    }

    /**
     * Returns the notes to store, encoded once.
     */
    public function getEncodedNotes(): string
    {
        return (string)($this->_notesEncoded ? $this->getNotes() : StringHelper::sanitizeNotes($this->_notes));
    }

    public function setSubmission(Submission $submission): void
    {
        $this->_submission = $submission;
    }

    public function getSubmission(): ?Submission
    {
        if ($this->_submission !== null) {
            return $this->_submission;
        }

        if ($this->submissionId !== null) {
            return $this->_submission = Workflow::$plugin->getSubmissions()->getSubmissionById($this->submissionId, $this->elementSiteId);
        }

        return null;
    }

    public function setElement(ElementInterface $element): void
    {
        $this->_element = $element;
    }

    public function getElement(): ?ElementInterface
    {
        if ($this->_element !== null) {
            return $this->_element;
        }

        if ($this->elementId !== null) {
            // Ensure that we fetch the correct entry based on whether a draft or not. Note that ID will be different for draft or not.
            // Using an element query is also easier than `getElementById()` for drafts.
            $elementType = Craft::$app->getElements()->getElementTypeById($this->elementId);

            $elementQuery = Craft::$app->getElements()->createElementQuery($elementType)
                ->siteId($this->elementSiteId)
                ->status(null);

            if (!$this->draftId) {
                return $this->_element = $elementQuery->id($this->elementId)->one();
            }

            // Unpublished drafts are their own canonical element, so draftOf() excludes them.
            $element = $elementQuery->draftId($this->draftId)->one();

            if ($element?->getCanonicalId() !== $this->elementId) {
                return null;
            }

            // Craft leaves drafts behind when their section is deleted, and they can't be used without it.
            if ($element instanceof Entry && $element->sectionId && !Craft::$app->getEntries()->getSectionById($element->sectionId)) {
                return null;
            }

            return $this->_element = $element;
        }

        return null;
    }

    public function setUser(User $user): void
    {
        $this->_user = $user;
    }

    #[AllowedInSandbox]
    public function getUser(): ?User
    {
        if ($this->_user !== null) {
            return $this->_user;
        }

        if ($this->userId !== null) {
            return $this->_user = Craft::$app->getUsers()->getUserById($this->userId);
        }

        return null;
    }

    public function getElementRevision(): ?ElementInterface
    {
        $element = $this->getElement();
        $attributes = $this->data ?? [];
        unset($attributes['draftId'], $attributes['reviewerGroupUid']);
        $fieldContent = ArrayHelper::remove($attributes, 'fields') ?? [];

        // The element/draft on the review might've been deleted (applied)
        if (!$element) {
            if ($submission = $this->getSubmission()) {
                $element = $submission->getOwner();
            }
        }

        if ($element) {
            // Craft copies a draft's shared nested entries as soon as their content is set. This is only for display, so
            // use a copy that isn't treated as a draft.
            $element = clone $element;
            $element->draftId = null;
            $element->isProvisionalDraft = false;
            $element->setCanonicalId(null);

            // The section or entry type could've been deleted since, so use what the entry has now
            if (!Craft::$app->getEntries()->getSectionById((int)($attributes['sectionId'] ?? 0))) {
                unset($attributes['sectionId']);
            }

            if (!Craft::$app->getEntries()->getEntryTypeById((int)($attributes['typeId'] ?? 0), true)) {
                unset($attributes['typeId']);
            }

            $element->setAttributes($attributes, false);

            if ($fieldLayout = $element->getFieldLayout()) {
                foreach ($fieldLayout->getCustomFields() as $field) {
                    $fieldKey = $field->handle . ':' . $field->id;
                    // Workflow 1 stored these by the field's ID only
                    $fieldContent[$fieldKey] = $this->_getFieldValue($field, $fieldContent[$fieldKey] ?? $fieldContent[$field->id] ?? null, $element);

                    $element->setFieldValue($field->handle, $fieldContent[$fieldKey]);
                }

                $this->_detachNestedElements($element);

                $this->_identifyNestedElements($element, $fieldContent);
            }
        }

        return $element;
    }

    public function getUserUrl(): ?Markup
    {
        $currentUser = Craft::$app->getUser()->getIdentity();

        if ($user = $this->getUser()) {
            $userName = Html::encode((string)$user);

            if ($currentUser->can('editUsers')) {
                return Template::raw(Html::a($userName, $user->getCpEditUrl()));
            }

            return Template::raw($userName);
        }

        return Template::raw(Html::encode(Craft::t('workflow', '[Deleted User]')));
    }

    public function getStatusName(): ?string
    {
        return self::statuses()[$this->status] ?? ucfirst($this->status);
    }

    #[AllowedInSandbox]
    public function getRoleName(): ?string
    {
        return self::roles()[$this->role] ?? ucfirst($this->role);
    }

    public function hasChanges(): bool
    {
        // Use the submission's reviews when we have them, rather than loading them all again for each review
        $reviews = array_values($this->_submission?->getReviews() ?? []);
        $position = array_search($this->id, array_column($reviews, 'id'));

        if ($position !== false) {
            $oldReview = $reviews[$position + 1] ?? null;
        } else {
            $oldReview = Workflow::$plugin->getReviews()->getPreviousReviewById($this->id);
        }

        if ($oldReview) {
            return (bool)Workflow::$plugin->getContent()->getDiff(($oldReview->data ?? []), ($this->data ?? []));
        }

        return false;
    }


    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['notes'], function(string $attribute): void {
            $notes = $this->getEncodedNotes();
            $site = $this->elementSiteId ? Craft::$app->getSites()->getSiteById($this->elementSiteId) : null;

            // Native draft application and status changes must validate the same notes as the entry form.
            if ($this->role === self::ROLE_PUBLISHER && $this->status === self::STATUS_APPROVED && $site && Workflow::$plugin->getSettings()->getPublisherNotesRequired($site) && !trim($notes)) {
                $this->addError($attribute, Craft::t('workflow', 'Notes are required'));
            }

            if (strlen($notes) > self::MAX_NOTES_BYTES) {
                $this->addError($attribute, Craft::t('workflow', 'Review notes are too large to save.'));
            }
        }, 'skipOnEmpty' => false];

        $rules[] = [['data'], function(string $attribute): void {
            if ($this->data === null) {
                return;
            }

            try {
                $data = Json::encode($this->data);
            } catch (Throwable) {
                $this->addError($attribute, Craft::t('workflow', 'Review content could not be saved.'));

                return;
            }

            if (strlen($data) > self::MAX_DATA_BYTES) {
                $this->addError($attribute, Craft::t('workflow', 'Review content is too large to save.'));
            }
        }];

        return $rules;
    }


    // Private Methods
    // =========================================================================

    private function _identifyNestedElements(ElementInterface $element, array $fieldContent): void
    {
        // A stored block that's no longer part of the entry becomes a new, unsaved one, and Craft won't show any
        // nested entries for those. It's only used for display, so give it the ID it was stored with.
        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            $content = $fieldContent[$field->handle . ':' . $field->id] ?? $fieldContent[$field->handle] ?? null;

            if (!is_array($content)) {
                continue;
            }

            $value = $element->getFieldValue($field->handle);

            if ($field instanceof Matrix && $value instanceof ElementQueryInterface) {
                $nestedElements = $value->getCachedResult() ?? [];
                $matchesContent = count($nestedElements) === count($content);

                foreach ($nestedElements as $key => $nestedElement) {
                    $storedId = $matchesContent ? (int)array_keys($content)[$key] : 0;
                    $nestedElement->id ??= $storedId ?: $element->id;

                    $this->_identifyNestedElements($nestedElement, array_values($content)[$key]['fields'] ?? []);
                }
            } elseif ($field instanceof ContentBlock && $value instanceof ElementInterface) {
                $value->id ??= $element->id;

                $this->_identifyNestedElements($value, $content['fields'] ?? []);
            }
        }
    }

    private function _detachNestedElements(ElementInterface $element): void
    {
        // Nested elements that the draft has changed would have their own nested content copied in the same way. Craft doesn't
        // set that until it's read, so do this for each level before reading the next.
        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if (!$field instanceof ElementContainerFieldInterface) {
                continue;
            }

            $value = $element->getFieldValue($field->handle);
            $nestedElements = $value instanceof ElementQueryInterface ? ($value->getCachedResult() ?? []) : [$value];

            foreach ($nestedElements as $nestedElement) {
                if ($nestedElement instanceof ElementInterface) {
                    $nestedElement->draftId = null;
                    $nestedElement->setCanonicalId(null);

                    $this->_detachNestedElements($nestedElement);
                }
            }
        }
    }

    private function _getFieldValue(FieldInterface $field, mixed $value, ?ElementInterface $element = null): mixed
    {
        // The field could've been another type when the review was stored, so leave out anything that isn't nested content
        if ($field instanceof Matrix || $field instanceof Addresses) {
            $value = is_array($value) ? array_filter($value, 'is_array') : null;
        } elseif ($field instanceof ContentBlock && !is_array($value)) {
            $value = null;
        } elseif (is_array($value) && !$field instanceof ElementContainerFieldInterface) {
            // The same goes for nested content, once its field is another type that can't read it
            try {
                $field->normalizeValue($value, $element);
            } catch (Throwable) {
                $value = null;
            }
        }

        // Craft reads `null` as "what the element has now" for these, so give them no content instead
        if ($value === null) {
            if ($field instanceof ContentBlock) {
                // Craft saves a new Content Block when it displays an empty one, so blank the fields of the current one
                $value = ['fields' => []];
            } elseif ($field instanceof ElementContainerFieldInterface || $field instanceof BaseRelationField) {
                return '';
            }
        }

        if (!is_array($value)) {
            return $value;
        }

        if ($field instanceof ContentBlock) {
            $value['fields'] = $this->_getNestedFieldValues($field->getFieldLayout(), $value['fields'] ?? []);
        } elseif ($field instanceof Addresses) {
            foreach ($value as $key => $address) {
                $value[$key]['fields'] = $this->_getNestedFieldValues(Craft::$app->getAddresses()->getFieldLayout(), $address['fields'] ?? []);
            }
        } elseif ($field instanceof Matrix) {
            $entryTypes = ArrayHelper::index($field->getEntryTypes(), 'handle');

            foreach ($value as $key => $entry) {
                $fieldLayout = ($entryTypes[$entry['type'] ?? ''] ?? null)?->getFieldLayout();
                $value[$key]['fields'] = $this->_getNestedFieldValues($fieldLayout, $entry['fields'] ?? []);
            }
        }

        return $value;
    }

    private function _getNestedFieldValues(?FieldLayout $fieldLayout, array $content): array
    {
        $values = [];

        // Craft throws an error for a stored field that has since been renamed or deleted
        if (!$fieldLayout) {
            foreach (array_intersect_key($content, CustomFieldBehavior::$fieldHandles) as $handle => $value) {
                $field = Craft::$app->getFields()->getFieldByHandle($handle);
                $values[$handle] = $field ? $this->_getFieldValue($field, $value) : $value;
            }

            return $values;
        }

        foreach ($fieldLayout->getCustomFields() as $field) {
            $values[$field->handle] = $this->_getFieldValue($field, $content[$field->handle] ?? null);
        }

        return $values;
    }
}
