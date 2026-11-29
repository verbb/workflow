<?php
namespace verbb\workflow\controllers;

use verbb\workflow\Workflow;

use Craft;
use craft\db\Table;
use craft\elements\User;
use craft\helpers\Db;
use craft\web\Controller;

use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class BaseController extends Controller
{
    // Public Methods
    // =========================================================================

    public function actionSettings(): Response
    {
        $settings = Workflow::$plugin->getSettings();

        $userGroups = [
            ['label' => Craft::t('workflow', 'All Publishers'), 'value' => ''],
        ];

        foreach (Craft::$app->getUserGroups()->getAllGroups() as $userGroup) {
            $userGroups[] = ['label' => $userGroup->name, 'value' => $userGroup->uid];
        }

        $userGroups = array_unique($userGroups, SORT_REGULAR);

        return $this->renderTemplate('workflow/settings', [
            'settings' => $settings,
            'userGroups' => $userGroups,
        ]);
    }

    public function actionSavePluginSettings(): ?Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requireAdmin();

        // Only ever save Workflow's own settings, regardless of any posted plugin handle
        $settings = Craft::$app->getRequest()->getBodyParam('settings', []);
        $plugin = Workflow::$plugin;

        if (!Craft::$app->getPlugins()->savePluginSettings($plugin, $settings)) {
            Craft::$app->getSession()->setError(Craft::t('app', "Couldn't save plugin settings."));

            // Send the plugin back to the template
            Craft::$app->getUrlManager()->setRouteParams([
                'plugin' => $plugin,
            ]);

            return null;
        }

        Craft::$app->getSession()->setNotice(Craft::t('app', 'Plugin settings saved.'));

        return $this->redirectToPostedUrl();
    }
}
