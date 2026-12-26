<?php
namespace verbb\workflow\widgets;

use verbb\workflow\elements\Submission;

use Craft;
use craft\base\Widget;

class Submissions extends Widget
{
    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        return Craft::t('workflow', 'Workflow Submissions');
    }

    public static function icon(): string
    {
        return Craft::getAlias('@verbb/workflow/icon-mask.svg');
    }



    // Properties
    // =========================================================================

    public int|string|null $siteId = null;
    public ?int $limit = 10;
    public string $status = 'pending';


    // Public Methods
    // =========================================================================

    public function getBodyHtml(): ?string
    {
        $query = Submission::find()
            ->status($this->status)
            ->limit($this->limit);

        if ($this->siteId) {
            $query->siteId($this->siteId);
        }

        // Submissions exist on every site their entry does, so only show each of them once.
        if ($this->siteId === '*') {
            $query->unique();
        }

        $submissions = $query->all();

        // Return only submissions that are viewable for the current user
        $currentUser = Craft::$app->getUser()->getIdentity();

        foreach ($submissions as $key => $submission) {
            if (!$submission->canView($currentUser)) {
                unset($submissions[$key]);
            }
        }

        return Craft::$app->getView()->renderTemplate('workflow/_widget/body', [
            'submissions' => array_values($submissions),
        ]);
    }

    public function getSettingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('workflow/_widget/settings', [
            'widget' => $this,
        ]);
    }

}
