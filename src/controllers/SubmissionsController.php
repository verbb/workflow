<?php
namespace verbb\workflow\controllers;

use verbb\workflow\Workflow;
use verbb\workflow\elements\Submission;
use verbb\workflow\models\Review;

use Craft;
use craft\errors\InvalidElementException;
use craft\web\Controller;

use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class SubmissionsController extends Controller
{
    // Public Methods
    // =========================================================================

    public function actionEdit(?Submission $submission, ?int $submissionId = null): Response
    {
        $this->requireCpRequest();
        $this->requirePermission('workflow-overview');

        $settings = Workflow::$plugin->getSettings();
        $currentUser = Craft::$app->getUser()->getIdentity();

        if ($submission === null) {
            // Its copy for another site can be disabled, depending on the section's default status there
            $submission = Submission::find()->id($submissionId)->siteId('*')->status(null)->orderBy(['elements_sites.siteId' => SORT_ASC])->one();

            if (!$submission) {
                throw new NotFoundHttpException('Submission not found');
            }

            // It can only be acted on from the site it was made on, but not everyone can see that site
            $ownerSiteSubmission = $submission->getOwnerSiteSubmission();

            if ($currentUser && Craft::$app->getElements()->canView($ownerSiteSubmission, $currentUser)) {
                $submission = $ownerSiteSubmission;
            }
        }

        if (!$currentUser || !Craft::$app->getElements()->canView($submission, $currentUser)) {
            throw new ForbiddenHttpException('You are not allowed to view this submission.');
        }

        $canEdit = Workflow::$plugin->getSubmissionPermissions()->canManageSubmission($currentUser, $submission);

        $variables = [
            'submission' => $submission,
            'title' => $submission->title,
            'settings' => $settings,
            'canEdit' => $canEdit,
        ];

        // Saving can come back here with an error, so show what was entered.
        $routeParams = Craft::$app->getUrlManager()->getRouteParams();

        foreach (['workflowStatus', 'workflowNotes', 'workflowNotesErrors'] as $param) {
            $variables[$param] = $routeParams[$param] ?? null;
        }

        $variables['changesCount'] = Workflow::$plugin->getContent()->getContentChangesTotalCount($submission);

        return $this->renderTemplate('workflow/submissions/_edit', $variables);
    }

    public function actionSaveSubmission(): ?Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('workflow-overview');

        $settings = Workflow::$plugin->getSettings();
        $session = Craft::$app->getSession();
        $currentUser = Craft::$app->getUser()->getIdentity();

        $submissionId = (int)$this->request->getParam('submissionId');
        $siteId = (int)$this->request->getParam('siteId');
        $submission = Workflow::$plugin->getSubmissions()->getSubmissionById($submissionId, $siteId);
        $status = (string)$this->request->getRequiredBodyParam('status');

        if (!$submission) {
            $session->setError(Craft::t('workflow', 'Unable to find submission.'));

            return null;
        }

        if (!$submission->isStatusChange($status)) {
            return $this->redirectToPostedUrl($submission);
        }

        if (!$currentUser || !Workflow::$plugin->getSubmissionPermissions()->canChangeStatus($currentUser, $submission, $status)) {
            throw new ForbiddenHttpException('You are not allowed to change this submission status.');
        }

        $workflowNotes = (string)$this->request->getBodyParam('workflowNotes');

        Craft::$app->getUrlManager()->setRouteParams([
            'workflowNotes' => $workflowNotes,
        ]);

        if ($status === Review::STATUS_APPROVED && $settings->getPublisherNotesRequired($submission->getOwnerSite()) && !trim($workflowNotes)) {
            $session->setError(Craft::t('workflow', 'Notes are required'));

            Craft::$app->getUrlManager()->setRouteParams([
                'workflowStatus' => $status,
                'workflowNotesErrors' => [Craft::t('workflow', 'Notes are required')],
            ]);

            return null;
        }

        $expectedReviewId = $this->request->getBodyParam('workflowReviewId');
        $expectedReviewId = is_numeric($expectedReviewId) && (int)$expectedReviewId > 0 ? (int)$expectedReviewId : null;

        try {
            $statusChanged = Workflow::$plugin->getSubmissions()->triggerSubmissionStatus($status, $submission, $expectedReviewId);
        } catch (InvalidElementException $e) {
            $session->setError($e->getMessage());

            return null;
        }

        if (!$statusChanged) {
            $session->setError(Craft::t('workflow', 'Unable to change submission status.'));

            return null;
        }

        $session->setNotice(Craft::t('workflow', 'Submission saved successfully.'));

        return $this->redirectToPostedUrl($submission);
    }

    public function actionDeleteSubmission(): ?Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('workflow-overview');

        $session = Craft::$app->getSession();
        $currentUser = Craft::$app->getUser()->getIdentity();

        $submissionId = (int)$this->request->getRequiredBodyParam('submissionId');
        $submission = Submission::find()
            ->id($submissionId)
            ->siteId('*')
            ->status(null)
            ->one();

        if (!$submission) {
            throw new NotFoundHttpException('Submission not found');
        }

        if (!$currentUser || !Craft::$app->getElements()->canDelete($submission, $currentUser)) {
            throw new ForbiddenHttpException('You are not allowed to delete this submission.');
        }

        if (!Craft::$app->getElements()->deleteElement($submission)) {
            $session->setError(Craft::t('workflow', 'Unable to delete submission.'));

            return null;
        }

        $session->setNotice(Craft::t('workflow', 'Submission deleted.'));

        return $this->redirectToPostedUrl();
    }
}
