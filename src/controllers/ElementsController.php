<?php
namespace verbb\workflow\controllers;

use verbb\workflow\Workflow;

use Craft;
use craft\elements\Entry;
use craft\helpers\ArrayHelper;
use craft\helpers\Cp;
use craft\helpers\DateTimeHelper;
use craft\helpers\Json;
use craft\models\Section;
use craft\web\Controller;

use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

class ElementsController extends Controller
{
    // Public Methods
    // =========================================================================

    public function actionSaveEntry(): Response
    {
        $this->requirePostRequest();

        // Create a draft entry for the section
        $sectionId = $this->request->getRequiredParam('sectionId');
        $section = Craft::$app->getEntries()->getSectionById($sectionId);

        if (!$section) {
            throw new BadRequestHttpException('Section invalid.');
        }

        $siteId = $this->request->getParam('siteId') ?? $this->_getDefaultSiteId($section);

        // Craft's action reads the same dates from the request, but doesn't allow for blank ones. They're set on the draft below.
        $bodyParams = $this->request->getBodyParams();
        $blankDates = array_filter(['postDate', 'expiryDate'], fn(string $name) => isset($bodyParams[$name]) && $this->_isBlankDate($bodyParams[$name]));

        if ($blankDates) {
            $this->_setBodyParams(array_diff_key($bodyParams, array_flip($blankDates)));
        }

        try {
            $response = Craft::$app->runAction('entries/create', ['section' => $section->handle, 'siteId' => $siteId]);
        } finally {
            if ($blankDates) {
                $this->_setBodyParams($bodyParams);
            }
        }

        if ($errors = $this->_getErrorsFromResponse($response)) {
            throw new BadRequestHttpException('Unable to create draft entry: ' . Json::encode($errors) . '.');
        }

        // We have to get the saved draft from the redirect url - gross
        $entry = $this->_getEntryFromResponse($response, $siteId);

        if (!$entry) {
            // Craft can answer with a page, such as its site picker, which would be rendered in place of the error
            $this->response->format = Response::FORMAT_HTML;

            throw new BadRequestHttpException('Unable to create draft entry.');
        }

        // The draft was only just created, so copy its content to every site, as Craft does for new entries
        $entry->setIsFresh();
        $entry->propagateAll = true;

        $this->_populateEntryModel($entry);

        // Otherwise a field that was sent blank gets its default value on the other sites
        $entry->setIsFresh(false);

        if (!Craft::$app->getElements()->canSave($entry, static::currentUser())) {
            throw new ForbiddenHttpException('User not authorized to save this draft.');
        }

        // Other entries can have been saved while the draft was created
        Workflow::$plugin->getService()->setActionEntry($entry);

        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new BadRequestHttpException('Unable to save entry: ' . Json::encode($entry->getErrors()) . '.');
        }

        return $this->asModelSuccess($entry, Craft::t('app', '{type} saved.', ['type' => Entry::displayName()]));
    }


    // Private Methods
    // =========================================================================

    private function _setBodyParams(array $params): void
    {
        // Craft takes the params out of the posted namespace again after they've been set
        if ($namespace = $this->request->getHeaders()->get('X-Craft-Namespace')) {
            $namespacedParams = [];
            // The header can use square brackets, such as `form[entry]`
            ArrayHelper::setValue($namespacedParams, rtrim(preg_replace('/[\[\]]+/', '.', $namespace), '.'), $params);
            $params = $namespacedParams;
        }

        $this->request->setBodyParams($params);
    }

    private function _isBlankDate(mixed $value): bool
    {
        // Craft's date inputs post the date and time separately
        return is_array($value) ? empty($value['date']) && empty($value['time']) && empty($value['datetime']) : empty($value);
    }

    private function _getDefaultSiteId(Section $section): int
    {
        $sitesService = Craft::$app->getSites();
        $currentSiteId = $sitesService->getCurrentSite()->id;

        // Entries can only be created on a site that the section is on and the user can edit
        if (in_array($currentSiteId, $section->getSiteIds()) && in_array($currentSiteId, $sitesService->getEditableSiteIds())) {
            return $currentSiteId;
        }

        return $sitesService->getPrimarySite()->id;
    }

    private function _populateEntryModel(Entry $entry): void
    {
        // Set the entry attributes, defaulting to the existing values for whatever is missing from the post data
        $entry->typeId = $this->request->getBodyParam('typeId', $entry->typeId);
        $entry->slug = $this->request->getBodyParam('slug', $entry->slug);

        if (($postDate = $this->request->getBodyParam('postDate')) !== null) {
            $entry->postDate = DateTimeHelper::toDateTime($postDate) ?: null;
        }

        if (($expiryDate = $this->request->getBodyParam('expiryDate')) !== null) {
            $entry->expiryDate = DateTimeHelper::toDateTime($expiryDate) ?: null;
        }

        $entry->enabled = (bool)$this->request->getBodyParam('enabled', $entry->enabled);
        $entry->title = $this->request->getBodyParam('title', $entry->title);

        if (!$entry->typeId) {
            // Default to the section's first entry type
            $entry->typeId = $entry->getAvailableEntryTypes()[0]->id;
        }

        // Prevent the last entry type's field layout from being used
        $entry->fieldLayoutId = null;

        $fieldsLocation = $this->request->getParam('fieldsLocation', 'fields');
        $entry->setFieldValuesFromRequest($fieldsLocation);

        // Author
        $authorId = $this->request->getBodyParam('author', ($entry->authorId ?: static::currentUser()->id));

        if (is_array($authorId)) {
            $authorId = $authorId[0] ?? null;
        }

        $entry->setAttributesFromRequest([
            'authorId' => $authorId,
        ]);

        // Parent
        if (($parentId = $this->request->getBodyParam('parentId')) !== null) {
            $entry->setParentId($parentId);
        }

        // Is fresh?
        if ($this->request->getBodyParam('isFresh')) {
            $entry->setIsFresh();
        }

        // Revision notes
        $entry->setRevisionNotes($this->request->getBodyParam('notes'));
    }

    private function _getErrorsFromResponse(?Response $response): array
    {
        if ($response) {
            return $response->data['errors'] ?? [];
        }

        // Without a JSON response, Craft passes the entry it couldn't save back to the page
        $entry = Craft::$app->getUrlManager()->getRouteParams()['entry'] ?? null;

        return $entry instanceof Entry ? $entry->getErrors() : [];
    }

    private function _getEntryFromResponse($response, $siteId)
    {
        if ($this->request->getAcceptsJson()) {
            $elementId = $response->data['entry']['id'] ?? null;
            $draftId = $response->data['entry']['draftId'] ?? null;
            $siteId = $response->data['entry']['siteId'] ?? null;

            // Craft can answer without an entry, and a query without an ID finds any entry
            if (!$elementId) {
                return null;
            }

            return Entry::find()
                ->id($elementId)
                ->siteId($siteId)
                ->draftId($draftId)
                ->status(null)
                ->one();
        }

        $redirectUrl = $response?->getHeaders()['location'] ?? null;

        if ($redirectUrl) {
            $urlParams = parse_url($redirectUrl);
            parse_str($urlParams['query'] ?? '', $queryParams);
            // Craft can place the CP route in its path parameter instead of the URL path.
            $pathParam = Craft::$app->getConfig()->getGeneral()->pathParam;
            $path = $queryParams[$pathParam] ?? ($urlParams['path'] ?? '');
            $elementIdSlug = basename($path);
            $elementId = explode('-', $elementIdSlug)[0] ?? null;
            $draftId = $queryParams['draftId'] ?? null;

            if (!ctype_digit((string)$elementId) || !ctype_digit((string)$draftId)) {
                return null;
            }

            return Entry::find()
                ->id($elementId)
                ->siteId($siteId)
                ->draftId($draftId)
                ->status(null)
                ->one();
        }

        return null;
    }
}
