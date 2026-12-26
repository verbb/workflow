<?php
namespace verbb\workflow;

use verbb\workflow\base\PluginTrait;
use verbb\workflow\elements\Submission;
use verbb\workflow\gql\interfaces\SubmissionInterface;
use verbb\workflow\gql\queries\SubmissionQuery;
use verbb\workflow\integrations\SubmissionMcpAdapter;
use verbb\workflow\integrations\SubmissionMcpTools;
use verbb\workflow\models\Settings;
use verbb\workflow\variables\WorkflowVariable;
use verbb\workflow\widgets\Submissions as SubmissionsWidget;

use Craft;
use craft\base\Element;
use craft\base\Model;
use craft\base\Plugin;
use craft\console\Application as ConsoleApplication;
use craft\console\Controller as ConsoleController;
use craft\console\controllers\ResaveController;
use craft\controllers\AppController;
use craft\controllers\ElementIndexesController;
use craft\controllers\ElementsController;
use craft\controllers\ElementSearchController;
use craft\controllers\ElementSelectorModalsController;
use craft\controllers\RelationalFieldsController;
use craft\elements\Entry;
use craft\events\DefineConsoleActionsEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterEmailMessagesEvent;
use craft\events\RegisterGqlQueriesEvent;
use craft\events\RegisterGqlSchemaComponentsEvent;
use craft\events\RegisterGqlTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\enums\CmsEdition;
use craft\helpers\UrlHelper;
use craft\mcp\elements\ElementAdapterRegistry;
use craft\models\FieldLayout;
use craft\services\Dashboard;
use craft\services\Drafts;
use craft\services\Elements;
use craft\services\Gql;
use craft\services\Mcp;
use craft\services\SystemMessages;
use craft\services\UserPermissions;
use craft\web\UrlManager;
use craft\web\twig\variables\CraftVariable;

use yii\base\ActionEvent;
use yii\base\Event;

class Workflow extends Plugin
{
    // Properties
    // =========================================================================

    public bool $hasCpSettings = true;
    public bool $hasCpSection = true;
    public string $schemaVersion = '2.6.4';
    public string $minVersionRequired = '1.7.0';


    // Traits
    // =========================================================================

    use PluginTrait;


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        parent::init();

        self::$plugin = $this;

        $this->_registerEmailMessages();
        $this->_registerVariables();
        $this->_registerEventHandlers();
        $this->_registerElementTypes();
        $this->_registerElementPermissions();
        $this->_registerGraphQl();
        $this->_registerMcpSupport();

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            $this->_registerCpRoutes();
            $this->_registerWidgets();
        }

        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->_registerResaveCommand();
        }

        if (Craft::$app->edition !== CmsEdition::Solo) {
            $this->_registerPermissions();
        }
    }

    public function getPluginName(): string
    {
        return Craft::t('workflow', $this->getSettings()->pluginName);
    }

    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('workflow/settings'));
    }

    public function getCpNavItem(): ?array
    {
        $user = Craft::$app->getUser()->getIdentity();

        // Keep the CP permission registered even when navigation is hidden for the current user.
        if (!$user || !$user->can('workflow-overview') || !$user->can('accessPlugin-workflow')) {
            return null;
        }

        $nav = parent::getCpNavItem();

        $nav['label'] = $this->getPluginName();

        $currentUser = Craft::$app->getUser()->getIdentity();

        if (Craft::$app->getUser()->getIsAdmin() && Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            // Only show the Submissions page if the settings are also shown, otherwise just show the top-level menu item
            if ($currentUser->can('workflow-overview') && $currentUser->can('accessPlugin-workflow')) {
                $nav['subnav']['overview'] = [
                    'label' => Craft::t('workflow', 'Submissions'),
                    'url' => 'workflow',
                ];
            }

            $nav['subnav']['settings'] = [
                'label' => Craft::t('workflow', 'Settings'),
                'url' => 'workflow/settings',
            ];
        }

        return $nav;
    }


    // Protected Methods
    // =========================================================================

    protected function createSettingsModel(): Settings
    {
        return new Settings();
    }


    // Private Methods
    // =========================================================================

    private function _registerCpRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $event): void {
            $event->rules['workflow/submissions/edit/<submissionId:\d+>'] = 'workflow/submissions/edit';
            $event->rules['workflow/reviews/compare/<newReviewId:\d+>:<oldReviewId:\d+>'] = 'workflow/reviews/compare';

            $event->rules['workflow/settings'] = 'workflow/settings/index';
            $event->rules['workflow/settings/general'] = 'workflow/settings/index';
            $event->rules['workflow/settings/notifications'] = 'workflow/settings/notifications';
            $event->rules['workflow/settings/permissions'] = 'workflow/settings/permissions';
        });
    }

    private function _registerEmailMessages(): void
    {
        Event::on(SystemMessages::class, SystemMessages::EVENT_REGISTER_MESSAGES, function(RegisterEmailMessagesEvent $event): void {
            $event->messages[] = [
                'key' => 'workflow_publisher_notification',
                'heading' => Craft::t('workflow', 'workflow_publisher_notification_heading'),
                'subject' => Craft::t('workflow', 'workflow_publisher_notification_subject'),
                'body' => Craft::t('workflow', 'workflow_publisher_notification_body'),
            ];

            $event->messages[] = [
                'key' => 'workflow_editor_review_notification',
                'heading' => Craft::t('workflow', 'workflow_editor_review_notification_heading'),
                'subject' => Craft::t('workflow', 'workflow_editor_review_notification_subject'),
                'body' => Craft::t('workflow', 'workflow_editor_review_notification_body'),
            ];

            $event->messages[] = [
                'key' => 'workflow_editor_notification',
                'heading' => Craft::t('workflow', 'workflow_editor_notification_heading'),
                'subject' => Craft::t('workflow', 'workflow_editor_notification_subject'),
                'body' => Craft::t('workflow', 'workflow_editor_notification_body'),
            ];

            $event->messages[] = [
                'key' => 'workflow_published_author_notification',
                'heading' => Craft::t('workflow', 'workflow_published_author_notification_heading'),
                'subject' => Craft::t('workflow', 'workflow_published_author_notification_subject'),
                'body' => Craft::t('workflow', 'workflow_published_author_notification_body'),
            ];
        });
    }

    private function _registerWidgets(): void
    {
        Event::on(Dashboard::class, Dashboard::EVENT_REGISTER_WIDGET_TYPES, function(RegisterComponentTypesEvent $event): void {
            $event->types[] = SubmissionsWidget::class;
        });
    }

    private function _registerVariables(): void
    {
        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, function(Event $event): void {
            $event->sender->set('workflow', WorkflowVariable::class);
        });
    }

    private function _registerElementTypes(): void
    {
        Event::on(Elements::class, Elements::EVENT_REGISTER_ELEMENT_TYPES, function(RegisterComponentTypesEvent $event): void {
            $event->types[] = Submission::class;
        });
    }

    private function _registerElementPermissions(): void
    {
        $requireSubmissionPermission = function(ActionEvent $event): void {
            $elementType = $event->sender->request->getParam('elementType');

            if (is_string($elementType) && is_a($elementType, Submission::class, true)) {
                $event->sender->requireCpRequest();
                $event->sender->requirePermission('workflow-overview');
                $event->sender->requirePermission('accessPlugin-workflow');
            }
        };

        $controllerClasses = [
            ElementIndexesController::class,
            ElementSelectorModalsController::class,
            RelationalFieldsController::class,
        ];

        // Element search was added after Craft 5.0, so keep the plugin's existing minimum intact.
        if (class_exists(ElementSearchController::class)) {
            $controllerClasses[] = ElementSearchController::class;
        }

        foreach ($controllerClasses as $controllerClass) {
            Event::on($controllerClass, ElementIndexesController::EVENT_BEFORE_ACTION, $requireSubmissionPermission);
        }

        Event::on(AppController::class, AppController::EVENT_BEFORE_ACTION, function(ActionEvent $event): void {
            if ($event->action->id !== 'render-elements') {
                return;
            }

            foreach ($event->sender->request->getBodyParam('elements', []) as $element) {
                $elementType = $element['type'] ?? null;

                if (is_string($elementType) && is_a($elementType, Submission::class, true)) {
                    $event->sender->requireCpRequest();
                    $event->sender->requirePermission('workflow-overview');
                    $event->sender->requirePermission('accessPlugin-workflow');

                    return;
                }
            }
        });
    }

    private function _registerEventHandlers(): void
    {
        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            return;
        }

        // Prepare pending Workflow approvals before Craft starts applying a draft, save them inside Craft's transaction,
        // and only notify users after the application has committed.
        Event::on(Drafts::class, Drafts::EVENT_BEFORE_APPLY_DRAFT, [$this->getService(), 'onBeforeApplyDraft']);
        Event::on(Elements::class, Elements::EVENT_AFTER_MERGE_CANONICAL_CHANGES, [$this->getService(), 'onAfterMergeCanonicalChanges']);
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, [$this->getService(), 'onAfterSaveAppliedDraft']);
        Event::on(Drafts::class, Drafts::EVENT_AFTER_APPLY_DRAFT, [$this->getService(), 'onAfterApplyDraft']);

        // Use `Entry::EVENT_BEFORE_SAVE` in order to add validation errors. `Elements::EVENT_BEFORE_SAVE_ELEMENT` doesn't work
        Event::on(Entry::class, Entry::EVENT_BEFORE_SAVE, [$this->getService(), 'onBeforeSaveEntry']);
        Event::on(Entry::class, Entry::EVENT_AFTER_SAVE, [$this->getService(), 'onAfterSaveEntry']);

        // Use `Element` for nested entries, Content Blocks and addresses too
        Event::on(Element::class, Element::EVENT_BEFORE_VALIDATE, [$this->getService(), 'onBeforeValidateElement']);
        Event::on(Element::class, Element::EVENT_AFTER_VALIDATE, [$this->getService(), 'onAfterValidateElement']);

        // Use `Elements::EVENT_AFTER_SAVE_ELEMENT` so that the element is fully finished with propagating, etc.
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, [$this->getService(), 'onAfterSaveElement']);

        Event::on(Entry::class, Entry::EVENT_DEFINE_SIDEBAR_HTML, [$this->getService(), 'renderEntrySidebar']);
        Event::on(ElementsController::class, ElementsController::EVENT_DEFINE_EDITOR_CONTENT, [$this->getService(), 'onDefineEditorContent']);

        Event::on(Elements::class, Elements::EVENT_AUTHORIZE_SAVE, [$this->getService(), 'onAuthorizeNestedEntry']);
        Event::on(Elements::class, Elements::EVENT_AUTHORIZE_DELETE, [$this->getService(), 'onAuthorizeNestedEntry']);

        Event::on(FieldLayout::class, FieldLayout::EVENT_CREATE_FORM, [$this->getService(), 'onCreateFieldLayoutForm']);
    }

    private function _registerPermissions(): void
    {
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, function(RegisterUserPermissionsEvent $event): void {
            $event->permissions[] = [
                'heading' => Craft::t('workflow', 'Workflow'),
                'permissions' => [
                    'workflow-overview' => ['label' => Craft::t('workflow', 'Submissions')],
                    'workflow-approve-own-submissions' => ['label' => Craft::t('workflow', 'Approve own submissions')],
                ],
            ];
        });
    }

    private function _registerMcpSupport(): void
    {
        // Craft's MCP server arrived in 5.12, after Workflow's minimum Craft version.
        if (!class_exists(ElementAdapterRegistry::class)) {
            return;
        }

        Event::on(ElementAdapterRegistry::class, ElementAdapterRegistry::EVENT_REGISTER_ADAPTERS, function(RegisterComponentTypesEvent $event) {
            $event->types[] = SubmissionMcpAdapter::class;
        });

        Event::on(Mcp::class, Mcp::EVENT_REGISTER_CAPABILITY_TYPES, function(RegisterComponentTypesEvent $event) {
            $event->types[] = SubmissionMcpTools::class;
        });
    }

    private function _registerResaveCommand(): void
    {
        if (!Craft::$app instanceof ConsoleApplication) {
            return;
        }

        Event::on(ResaveController::class, ConsoleController::EVENT_DEFINE_ACTIONS, function(DefineConsoleActionsEvent $event) {
            $event->actions['workflow-submissions'] = [
                'action' => function(): int {
                    $controller = Craft::$app->controller;

                    return $controller->resaveElements(Submission::class);
                },
                'options' => [],
                'helpSummary' => 'Re-saves Workflow submissions.',
            ];
        });
    }

    private function _registerGraphQl(): void
    {
        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_TYPES, function(RegisterGqlTypesEvent $event) {
            $event->types[] = SubmissionInterface::class;
        });

        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_QUERIES, function(RegisterGqlQueriesEvent $event) {
            foreach (SubmissionQuery::getQueries() as $key => $value) {
                $event->queries[$key] = $value;
            }
        });

        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_SCHEMA_COMPONENTS, function(RegisterGqlSchemaComponentsEvent $event) {
            $label = Craft::t('workflow', 'Workflow');

            $event->queries[$label] = [
                'workflowSubmissions:read' => ['label' => Craft::t('workflow', 'View submissions')],
            ];
        });
    }
}
