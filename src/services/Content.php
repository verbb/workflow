<?php
namespace verbb\workflow\services;

use verbb\workflow\elements\Submission;

use Craft;
use craft\base\FieldInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\ContentBlock as ContentBlockElement;
use craft\elements\Entry;
use craft\fields\Addresses;
use craft\fields\ContentBlock;
use craft\fields\Date;
use craft\fields\Lightswitch;
use craft\fields\Matrix;
use craft\helpers\ArrayHelper;
use craft\helpers\DateTimeHelper;
use craft\models\FieldLayout;

use yii\base\Component;

use Diff\Differ\MapDiffer;
use Diff\DiffOp\DiffOpAdd;
use Diff\DiffOp\DiffOpChange;
use Diff\DiffOp\DiffOpRemove;
use Diff\DiffOp\Diff\Diff;

use DateTime;
use DateTimeInterface;
use DateTimeZone;

class Content extends Component
{
    // Public Methods
    // =========================================================================

    public function getContentChangesTotalCount(Submission $submission): int
    {
        return (int)$this->_arrayMultisum($this->getContentChangesCounts($submission));
    }

    public function getContentChangesCounts(Submission $submission): array
    {
        $content = [];

        $reviews = $submission->getReviews();
        $differ = new MapDiffer(true);

        foreach ($reviews as $key => $review) {
            $nextReview = $reviews[$key + 1] ?? [];

            if ($nextReview) {
                [$oldData, $newData] = $this->_getComparableData($nextReview->data ?? [], $review->data ?? []);
                $diff = $differ->doDiff($oldData, $newData);
                $counts = $this->_convertDiffToCount($diff);

                if ($reordered = $this->_getReorderedFields($oldData, $newData, $diff)) {
                    $counts['change'] = ($counts['change'] ?? 0) + count($reordered);
                }

                $content[] = $counts;
            }
        }

        $content = array_filter($content);

        return $content;
    }

    public function getDiff(array $oldArray, array $newArray): array
    {
        [$oldArray, $newArray] = $this->_getComparableData($oldArray, $newArray);
        $differ = new MapDiffer(true);
        $diff = $differ->doDiff($oldArray, $newArray);
        $reordered = $this->_getReorderedFields($oldArray, $newArray, $diff);

        // Simply complex fields like Table, Element, Matrix, etc to just show the top-level change
        $diff = $this->_convertDiffToArray($diff);
        $fields = $diff['fields'] ?? [];

        foreach ($fields as $fieldKey => $field) {
            if (isset($field[0])) {
                // Swap the diff to just be a change (retain the diff data though)
                $diffChange = $field[0];
                $diffChange['type'] = 'change';

                $diff['fields'][$fieldKey] = $diffChange;
            } elseif (!is_string($field['type'] ?? null)) {
                // Fields like Link and Content Block store named values, so there's no first item to use
                $diff['fields'][$fieldKey] = ['type' => 'change'];
            }
        }

        foreach ($reordered as $fieldKey) {
            $diff['fields'][$fieldKey] = ['type' => 'change'];
        }

        return $diff;
    }

    public function getRevisionData(Entry $revision): array
    {
        // When a draft is being applied, Craft hasn't saved the live entry's other sites or its position yet
        $source = $revision->getIsCanonical() && $revision->duplicateOf?->getIsDraft() ? $revision->duplicateOf : $revision;

        $revisionData = [
            // Preserve the target when Craft clears the draft foreign key after deletion.
            'draftId' => $revision->draftId,
            'sectionId' => $revision->sectionId,
            'typeId' => $revision->typeId,
            'authorId' => $revision->authorId,
            'otherAuthorIds' => array_slice($revision->getAuthorIds(), 1),
            'parentId' => $source->getParentId(),
            'title' => $revision->title,
            'slug' => $revision->slug,
            'postDate' => $revision->postDate ? $revision->postDate->getTimestamp() : null,
            'expiryDate' => $revision->expiryDate ? $revision->expiryDate->getTimestamp() : null,
            'enabled' => $revision->enabled,
            'siteStatuses' => $this->_getSiteStatuses($revision, $source),
            'fields' => [],
        ];

        $content = $revision->getSerializedFieldValues();

        // We need to check against field instances, not just the individual fields
        if ($fieldLayout = $revision->getFieldLayout()) {
            foreach ($fieldLayout->getCustomFields() as $field) {
                if (isset($content[$field->handle]) && $content[$field->handle] !== null) {
                    // Craft includes disabled entries only when the field was part of the request, so leave them out every time
                    $revisionData['fields'][$field->handle . ':' . $field->id] = $this->_withoutDisabledEntries($field, $content[$field->handle]);
                }
            }
        }

        return $revisionData;
    }

    public function getAppliedRevisionData(Entry $entry): array
    {
        $revisionData = $this->getRevisionData($entry);
        $contentBlocks = array_filter($entry->getFieldLayout()?->getCustomFields() ?? [], fn($field) => $field instanceof ContentBlock);

        if (!$contentBlocks || !$entry->duplicateOf) {
            return $revisionData;
        }

        // Craft moves a draft's Content Block content across after the entry is saved, so it's still only on the draft
        $draft = Entry::find()->id($entry->duplicateOf->id)->siteId($entry->siteId)->drafts(null)->provisionalDrafts(null)->status(null)->one();

        if (!$draft) {
            return $revisionData;
        }

        $draftFields = $this->getRevisionData($draft)['fields'];

        foreach ($contentBlocks as $field) {
            $fieldKey = $field->handle . ':' . $field->id;

            if (isset($draftFields[$fieldKey])) {
                $revisionData['fields'][$fieldKey] = $draftFields[$fieldKey];
            }
        }

        return $revisionData;
    }


    // Private Methods
    // =========================================================================

    private function _withoutDisabledEntries(FieldInterface $field, mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if ($field instanceof ContentBlock) {
            foreach ($field->getFieldLayout()->getCustomFields() as $nestedField) {
                if (isset($value['fields'][$nestedField->handle])) {
                    $value['fields'][$nestedField->handle] = $this->_withoutDisabledEntries($nestedField, $value['fields'][$nestedField->handle]);
                }
            }
        } elseif ($field instanceof Matrix) {
            $entryTypes = ArrayHelper::index($field->getEntryTypes(), 'handle');
            $value = array_filter($value, fn($entry) => $entry['enabled'] ?? true);

            foreach ($value as $key => $entry) {
                foreach (($entryTypes[$entry['type']] ?? null)?->getFieldLayout()->getCustomFields() ?? [] as $nestedField) {
                    if (isset($entry['fields'][$nestedField->handle])) {
                        $value[$key]['fields'][$nestedField->handle] = $this->_withoutDisabledEntries($nestedField, $entry['fields'][$nestedField->handle]);
                    }
                }
            }
        }

        return $value;
    }

    private function _getReorderedFields(array $oldData, array $newData, array $diff): array
    {
        $oldFields = $oldData['fields'] ?? [];
        $newFields = $newData['fields'] ?? [];
        $changedFields = isset($diff['fields']) ? $diff['fields']->getOperations() : [];
        $reordered = [];

        // The differ ignores the order of nested entries, relations and table rows
        foreach (array_intersect_key($newFields, $oldFields) as $fieldKey => $newValue) {
            if (!isset($changedFields[$fieldKey]) && $this->_isReordered($oldFields[$fieldKey], $newValue)) {
                $reordered[] = $fieldKey;
            }
        }

        return $reordered;
    }

    private function _isReordered(mixed $oldValue, mixed $newValue): bool
    {
        if (!is_array($oldValue) || !is_array($newValue)) {
            return false;
        }

        $isNamed = (bool)array_filter(array_keys($oldValue + $newValue), 'is_string');

        // The differ found no other difference, so items that don't line up have moved
        if (!$isNamed) {
            return array_values($oldValue) !== array_values($newValue);
        }

        // Named values have no order of their own, but can hold values that do
        foreach (array_intersect_key($newValue, $oldValue) as $key => $value) {
            if ($this->_isReordered($oldValue[$key], $value)) {
                return true;
            }
        }

        return false;
    }

    private function _getSiteStatuses(Entry $entry, Entry $source): array
    {
        $storedStatuses = (new Query())
            ->select(['siteId', 'enabled'])
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $source->id])
            ->pairs();

        $statuses = [];

        foreach (Craft::$app->getSites()->getAllSites(true) as $site) {
            $status = $entry->getEnabledForSite($site->id) ?? $storedStatuses[$site->id] ?? null;

            if ($status !== null) {
                $statuses[$site->uid] = (bool)$status;
            }
        }

        return $statuses;
    }

    private function _getComparableData(array $oldData, array $newData): array
    {
        unset($oldData['draftId'], $newData['draftId'], $oldData['reviewerGroupUid'], $newData['reviewerGroupUid']);

        // Older reviews didn't store these, which doesn't mean they've changed
        foreach (['otherAuthorIds', 'parentId', 'siteStatuses'] as $attribute) {
            if ($oldData && $newData && array_key_exists($attribute, $oldData) !== array_key_exists($attribute, $newData)) {
                unset($oldData[$attribute], $newData[$attribute]);
            }
        }

        // A review has nothing for a Content Block that Craft hadn't saved yet, so compare it as a blank one
        if (isset($oldData['fields'], $newData['fields'])) {
            foreach (array_keys($oldData['fields'] + $newData['fields']) as $fieldKey) {
                $field = Craft::$app->getFields()->getFieldById((int)(explode(':', $fieldKey)[1] ?? 0));

                // The same goes for a switch that was added between the two, which is never blank
                if ($field instanceof ContentBlock || $field instanceof Lightswitch) {
                    $blankValue = $field instanceof Lightswitch ? $field->default : null;
                    $oldData['fields'][$fieldKey] ??= $blankValue;
                    $newData['fields'][$fieldKey] ??= $blankValue;
                }
            }
        }

        // The differ ignores the order of a list, but the order of an entry's authors is saved with it
        return array_map(function(array $data): array {
            $otherAuthorIds = implode(', ', $data['otherAuthorIds'] ?? []);
            unset($data['otherAuthorIds']);

            // Shown by handle, without any sites that have been deleted since
            if (isset($data['siteStatuses'])) {
                $handles = ArrayHelper::map(Craft::$app->getSites()->getAllSites(true), 'uid', 'handle');
                $statuses = array_intersect_key($data['siteStatuses'], $handles);
                $data['siteStatuses'] = array_combine(array_map(fn(string $uid): string => $handles[$uid], array_keys($statuses)), $statuses);
            }

            foreach ($data['fields'] ?? [] as $fieldKey => $value) {
                // Fields are stored by their handle and ID
                $field = Craft::$app->getFields()->getFieldById((int)(explode(':', $fieldKey)[1] ?? 0));
                $data['fields'][$fieldKey] = $this->_getComparableValue($value, $field);
            }

            return $data + ($otherAuthorIds ? ['otherAuthorIds' => $otherAuthorIds] : []);
        }, [$oldData, $newData]);
    }

    private function _getComparableValue(mixed $value, ?FieldInterface $field = null): mixed
    {
        // Someone chose the time zone for these, so a different one is a change
        if ($field instanceof Date && $field->showTimeZone) {
            return $value;
        }

        if ($field instanceof Matrix && is_array($value)) {
            foreach ($value as $entryId => $entry) {
                $entryType = ArrayHelper::firstWhere($field->getEntryTypes(), 'handle', $entry['type'] ?? null);

                // The field may have had another type when the review was stored
                if (is_array($entry['fields'] ?? null)) {
                    $value[$entryId]['fields'] = $this->_getComparableFields($entry['fields'], $entryType?->getFieldLayout());
                }
            }

            return $value;
        }

        if ($field instanceof Addresses && is_array($value)) {
            foreach ($value as $addressId => $address) {
                if (is_array($address['fields'] ?? null)) {
                    $value[$addressId]['fields'] = $this->_getComparableFields($address['fields'], Craft::$app->getAddresses()->getFieldLayout());
                }
            }

            return $value;
        }

        if ($field instanceof ContentBlock) {
            // Craft saves a Content Block the first time it's shown or filled in, so having none is the same as a blank one
            $value ??= $this->_getBlankContentBlock($field);

            if (is_array($value['fields'] ?? null)) {
                $value['fields'] = $this->_getComparableFields($value['fields'], $field->getFieldLayout());
            }

            return $value;
        }

        if (is_array($value)) {
            return array_map(fn(mixed $item): mixed => $this->_getComparableValue($item), $value);
        }

        // Dates are stored in the time zone of whoever saved the review, so the same date can look different
        if (DateTimeHelper::isIso8601($value) && $date = DateTime::createFromFormat(DateTimeInterface::ATOM, $value)) {
            return $date->setTimezone(new DateTimeZone(Craft::$app->getTimeZone()))->format(DateTimeInterface::ATOM);
        }

        return $value;
    }

    private function _getComparableFields(array $values, ?FieldLayout $fieldLayout): array
    {
        // An admin can add, move or remove fields between two reviews, which doesn't change anyone's content
        foreach ($fieldLayout?->getCustomFields() ?? [] as $field) {
            $values[$field->handle] ??= null;
        }

        foreach ($values as $handle => $value) {
            $field = $fieldLayout?->getFieldByHandle($handle);

            // A switch is never blank, so having its default is the same as not having one. It may have been removed since
            $switch = $field ?? (is_bool($value) ? Craft::$app->getFields()->getFieldByHandle($handle) : null);
            $isDefault = $switch instanceof Lightswitch && $value === $switch->default;

            $values[$handle] = $isDefault ? null : $this->_getComparableValue($value, $field);
        }

        $values = array_filter($values, fn(mixed $value): bool => $value !== null && $value !== []);
        ksort($values);

        return $values;
    }

    private function _getBlankContentBlock(ContentBlock $field): array
    {
        $contentBlock = new ContentBlockElement();
        $contentBlock->fieldId = $field->id;
        $contentBlock->siteId = Craft::$app->getSites()->getPrimarySite()->id;

        return ['fields' => $contentBlock->getSerializedFieldValues()];
    }

    private function _convertDiffToArray(array $array)
    {
        $newArray = [];

        foreach ($array as $attribute => $value) {
            if ($value instanceof Diff) {
                $newArray[$attribute] = $this->_convertDiffToArray($value->getOperations());
            } else {
                $newArray[$attribute] = $value->toArray();
            }
        }

        return $newArray;
    }

    private function _convertDiffToTypedArray(array $array)
    {
        $newArray = [];

        foreach ($array as $attribute => $value) {
            if ($value instanceof DiffOpAdd) {
                $newArray['add'][$attribute] = $value->toArray();
            } elseif ($value instanceof DiffOpChange) {
                $newArray['change'][$attribute] = $value->toArray();
            } elseif ($value instanceof DiffOpRemove) {
                $newArray['remove'][$attribute] = $value->toArray();
            } elseif ($value instanceof Diff) {
                $items = $this->_convertDiffToTypedArray($value->getOperations());

                foreach ($items as $action => $item) {
                    $items[$action][$attribute] = ArrayHelper::remove($items, $action);
                }

                $newArray = array_merge($newArray, $items);
            }
        }

        return $newArray;
    }

    private function _convertDiffToCount(array $array)
    {
        $newArray = [];

        foreach ($array as $attribute => $value) {
            if ($value instanceof DiffOpAdd) {
                $newArray['add'] = ($newArray['add'] ?? 0) + 1;
            } elseif ($value instanceof DiffOpChange) {
                $newArray['change'] = ($newArray['change'] ?? 0) + 1;
            } elseif ($value instanceof DiffOpRemove) {
                $newArray['remove'] = ($newArray['remove'] ?? 0) + 1;
            } elseif ($value instanceof Diff) {
                $items = $this->_convertDiffToCount($value->getOperations());

                foreach ($items as $action => $item) {
                    $newArray[$action] = ($newArray[$action] ?? 0) + $item;
                }
            }
        }

        return $newArray;
    }

    private function _arrayMultisum(array $arr): float
    {
        $sum = 0;

        foreach ($arr as $child) {
            $sum += is_array($child) ? $this->_arrayMultisum($child) : $child;
        }

        return $sum;
    }
}
