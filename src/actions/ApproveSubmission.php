<?php
namespace verbb\workflow\actions;

use verbb\workflow\Workflow;
use verbb\workflow\base\Action;
use verbb\workflow\elements\Submission;
use verbb\workflow\models\Review;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\events\ElementEvent;
use craft\events\ModelEvent;
use craft\helpers\DateTimeHelper;

class ApproveSubmission extends Action
{
    // Static Methods
    // =========================================================================

    public static function id(): string
    {
        return 'approve-submission';
    }

    public static function displayName(): string
    {
        return Craft::t('workflow', 'Approve and Publish');
    }


    // Public Methods
    // =========================================================================

    public function onBeforeSaveEntry(ModelEvent $event): void
    {
        $settings = Workflow::$plugin->getSettings();
        $request = Craft::$app->getRequest();
        $currentSite = $event->sender->site;

        $workflowNotes = (string)$request->getBodyParam('workflowNotes');

        // Automatically set the entry "live", saving users from having to enable and set a post date manually.
        $event->sender->enabled = true;
        $event->sender->enabledForSite = $this->_getEnabledForSite($event->sender);
        $event->sender->setScenario(Element::SCENARIO_LIVE);

        if (($postDate = $request->getBodyParam('postDate')) !== null) {
            $event->sender->postDate = DateTimeHelper::toDateTime($postDate) ?: null;
        }

        // Craft has already done this for entries that were enabled before now.
        Workflow::$plugin->getSubmissions()->setDefaultPostDate($event->sender);

        // We also need to validate notes fields, if required before we save the entry
        if ($settings->getPublisherNotesRequired($currentSite) && !trim($workflowNotes)) {
            Craft::$app->getUrlManager()->setRouteParams([
                'workflowNotesErrors' => [Craft::t('workflow', 'Notes are required')],
            ]);
            $event->sender->addError('workflowNotes', Craft::t('workflow', 'Notes are required'));

            $event->isValid = false;
        }
    }

    public function onAfterSaveElement(ElementEvent $event): void
    {
        // Draft approvals are completed by the application hooks after Craft saves the canonical entry.
        if (!$event->element->getIsDraft() && !$event->element->getIsRevision()) {
            $this->requireTransition(Workflow::$plugin->getSubmissions()->approveSubmission($event->element), $event->element);
        }
    }


    // Protected Methods
    // =========================================================================

    protected function defineMenuItem(ElementInterface $element, Submission $submission, Review $review): array
    {
        return [
            'action' => $element->getIsDraft() ? 'elements/apply-draft' : 'elements/save',
            'redirect' => '{cpEditUrl}',
        ];
    }


    // Private Methods
    // =========================================================================

    private function _getEnabledForSite(ElementInterface $element): array
    {
        $enabledForSite = [];

        // Craft has already set any statuses that were posted for the entry's other sites
        foreach (Craft::$app->getSites()->getAllSiteIds(true) as $siteId) {
            $enabledForSite[$siteId] = $element->getEnabledForSite($siteId);
        }

        // The ones that weren't posted have to stay as they are
        return array_replace(array_filter($enabledForSite, fn(?bool $enabled) => $enabled !== null), [$element->siteId => true]);
    }
}
