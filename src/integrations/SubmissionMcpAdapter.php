<?php
namespace verbb\workflow\integrations;

use verbb\workflow\elements\Submission;

use Craft;
use craft\base\ElementInterface;
use craft\elements\User;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\DateTimeHelper;
use craft\mcp\ElementQueryCriteria;
use craft\mcp\elements\BaseElementAdapter;

use Mcp\Exception\ToolCallException;

/**
 * Exposes submissions through Craft's `elements_*` MCP tools (Craft 5.12+), read-only. Decisions go through
 * SubmissionMcpTools, which uses the same code path as the control panel.
 */
class SubmissionMcpAdapter extends BaseElementAdapter
{
    // Static Methods
    // =========================================================================

    public static function handle(): string
    {
        return 'workflow-submissions';
    }

    public static function elementType(): string
    {
        return Submission::class;
    }


    // Public Methods
    // =========================================================================

    public function schema(): array
    {
        // Submission has no plural display name of its own, so Craft would call these "Elements".
        return [...parent::schema(), 'name' => Craft::t('workflow', 'Submissions')];
    }

    public function listQuery(User $actor): ElementQueryInterface
    {
        return Submission::find()->status(null)->orderBy(['elements.id' => SORT_ASC]);
    }

    public function canDelete(User $actor, ElementInterface $element): bool
    {
        return false;
    }

    public function serialize(ElementInterface $element, ?array $fields = null, bool $summary = false): array
    {
        /* @var Submission $element */
        return $this->elementSerializer->serialize($element, data: [
            'type' => $element::class,
            ...$element->toArray($element->attributes()),
            'status' => $element->getStatus(),
            'editorId' => $element->getEditorId(),
            'lastReviewDate' => DateTimeHelper::toIso8601($element->getLastReviewDate()) ?: null,
        ], fields: $fields);
    }

    public function fieldSchemaElement(?ElementInterface $element, array $context, User $actor): ElementInterface
    {
        throw $this->_readOnly();
    }

    public function update(ElementInterface $element, array $attributes, array $fields, User $actor): array
    {
        throw $this->_readOnly();
    }

    public function prepareValidation(ElementInterface $element, array $attributes, array $fields, User $actor): void
    {
        throw $this->_readOnly();
    }


    // Protected Methods
    // =========================================================================

    protected function updateAttributesSchema(): array
    {
        return [
            'type' => 'object',
            // An object, so the schema stays valid JSON Schema when it has no properties.
            'properties' => (object)[],
            'additionalProperties' => false,
        ];
    }

    protected function criteriaProperties(): array
    {
        return [
            'ownerId' => [...ElementQueryCriteria::IntegerOrIntegersSchema, 'description' => 'Submitted entry ID or IDs.'],
            'ownerSiteId' => [...ElementQueryCriteria::IntegerOrIntegersSchema, 'description' => 'Site ID or IDs of the submitted entry.'],
            'isPending' => ['type' => 'boolean', 'description' => 'Whether the submission is waiting for a review or approval.'],
            'isComplete' => ['type' => 'boolean', 'description' => 'Whether the submission was approved or revoked.'],
            'editorId' => [...ElementQueryCriteria::IntegerOrIntegersSchema, 'description' => 'ID or IDs of the editor who submitted it.'],
            'reviewerId' => [...ElementQueryCriteria::IntegerOrIntegersSchema, 'description' => 'ID or IDs of a reviewer who reviewed it.'],
            'publisherId' => [...ElementQueryCriteria::IntegerOrIntegersSchema, 'description' => 'ID or IDs of a publisher who approved or rejected it.'],
        ];
    }

    protected function notes(): array
    {
        return [
            'Submissions are read-only here. Use workflow_submissions_list to find submissions waiting for the user, workflow_submissions_get to read one with its draft and notes, and workflow_submissions_approve or workflow_submissions_reject to decide.',
            'status is the latest review’s status: pending, approved, rejected or revoked.',
            'Listing and reading need Workflow’s Submissions and Access Workflow permissions. The workflow_submissions_* tools also work for reviewers without them.',
        ];
    }

    protected function findQuery(): ElementQueryInterface
    {
        return Submission::find()->status(null);
    }


    // Private Methods
    // =========================================================================

    private function _readOnly(): ToolCallException
    {
        return new ToolCallException('Workflow submissions are read-only through the elements tools. Use workflow_submissions_approve or workflow_submissions_reject to decide on one.');
    }
}
