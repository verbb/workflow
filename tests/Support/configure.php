<?php

// Request-local settings exercise production services without leaking configuration into another test.
$context = $input['context'] ?? [];
$settings = $p->getSettings();
$siteUid = $app->getSites()->getCurrentSite()->uid;
foreach (['lockDraftSubmissions', 'enabledSections', 'editorNotificationsOptions', 'reviewerApprovalNotifications'] as $key) {
    if (array_key_exists($key, $context)) {
        $settings->$key = $context[$key];
    }
}
foreach (['editorNotesRequired', 'publisherNotesRequired'] as $key) {
    if (array_key_exists($key, $context)) {
        $settings->$key = [$siteUid => $context[$key]];
    }
}
if (array_key_exists('reviewStages', $context)) {
    $settings->reviewerUserGroups[$siteUid] = array_map(fn($handle) => [$f['groups'][$handle]], array_slice(['reviewersOne', 'reviewersTwo'], 0, $context['reviewStages']));
}
if (isset($context['reviewGroups'])) {
    $settings->reviewerUserGroups[$siteUid] = array_map(fn($handle) => [$f['groups'][$handle]], $context['reviewGroups']);
}
if (isset($context['refusedSubmission'])) {
    yii\base\Event::on(verbb\workflow\elements\Submission::class, craft\base\Element::EVENT_BEFORE_SAVE, function($event) use ($context) {
        $event->isValid = $event->sender->id !== $context['refusedSubmission'];
    });
}
if ($context['createdPostDate'] ?? false) {
    // Before 5.10, Craft treated a new entry's post date as blank while it was the time it was created, and filled it in when saving.
    yii\base\Event::on(craft\elements\Entry::class, craft\elements\Entry::EVENT_BEFORE_SAVE, function($event) {
        $entry = $event->sender;
        if ($entry->getIsUnpublishedDraft() && $entry->postDate && $entry->postDate == $entry->dateCreated && in_array($entry->getScenario(), [craft\base\Element::SCENARIO_LIVE, craft\base\Element::SCENARIO_DEFAULT], true)) {
            $entry->postDate = new DateTime('@' . (time() - time() % 60));
        }
    }, append: false);
}
if (isset($context['clearedGroup'])) {
    [$clearedRole, $clearedSite] = $context['clearedGroup'];
    $settings->{$clearedRole . 'UserGroup'}[$app->getSites()->getSiteById($f['sites'][$clearedSite])->uid] = null;
}
if ($context['separateSitePublisher'] ?? false) {
    $secondary = $app->getSites()->getSiteById($f['sites'][1]);
    $settings->publisherUserGroup[$secondary->uid] = $f['groups']['secondaryPublishers'];
}
if ($context['selfApprovalGroup'] ?? false) {
    $settings->publisherSelfApprovalUserGroups[$siteUid] = [[$f['groups']['publishers']]];
}
if ($context['selfApprovalEvent'] ?? false) {
    $p->getSubmissions()->on(verbb\workflow\services\Submissions::EVENT_DEFINE_PUBLISHER_SELF_APPROVAL, fn($event) => $event->allowSelfApproval = true);
}
if ($context['hiddenAction'] ?? false) {
    // Registered before the next one, so that it isn't last
    $p->getActions()->on(verbb\workflow\services\Actions::EVENT_REGISTER_PUBLISHER_ACTIONS, function($event) {
        $event->actions[] = get_class(new class extends verbb\workflow\base\Action {
            public static function id(): string
            {
                return 'hidden-action';
            }

            public static function displayName(): string
            {
                return 'Hidden action';
            }
        });
    });
}

if ($context['withoutTitles'] ?? false) {
    foreach ($app->getEntries()->getAllEntryTypes() as $entryType) {
        $entryType->hasTitleField = false;
        $entryType->titleFormat = null;
        $entryType->uiLabelFormat = $context['uiLabelFormat'] ?? '{title}';
    }
}

if (($context['removedSwitch'] ?? false) && !$app->getFields()->getFieldByHandle('removedSwitch')) {
    // Kept for later runs, and never in a layout.
    $app->getConfig()->getGeneral()->allowAdminChanges = true;
    $switch = new craft\fields\Lightswitch(['name' => 'Removed switch', 'handle' => 'removedSwitch']);
    if (!$app->getFields()->saveField($switch)) {
        throw new RuntimeException(json_encode($switch->getErrors()));
    }
    $app->getProjectConfig()->saveModifiedConfigData();
}
if ($context['approveOnly'] ?? false) {
    $p->getActions()->on(verbb\workflow\services\Actions::EVENT_REGISTER_PUBLISHER_ACTIONS, function($event) {
        $event->actions[] = verbb\workflow\actions\ApproveOnlySubmission::class;
    });
}
if ($appliesWith = $context['appliesWith'] ?? null) {
    // A site's own code that applies another entry's draft after this one.
    $app->getDrafts()->on(craft\services\Drafts::EVENT_AFTER_APPLY_DRAFT, function() use ($app, &$appliesWith) {
        if ($target = $appliesWith) {
            $appliesWith = null;
            $app->getDrafts()->applyDraft(craft\elements\Entry::find()->draftId($target['draftId'])->siteId($target['siteId'])->status(null)->one());
        }
    });
}
if ($context['failReviewSave'] ?? false) {
    $p->getReviews()->on(verbb\workflow\services\Reviews::EVENT_BEFORE_SAVE_REVIEW, function($event) {
        throw new RuntimeException('Injected review persistence failure');
    });
}
// All messages use the real Craft mail composition, with delivery restricted to local files.
$mailer = $app->getMailer();
$mailer->useFileTransport = true;
$mailer->fileTransportPath = CRAFT_STORAGE_PATH . '/test-mail';
$mailer->on(yii\mail\BaseMailer::EVENT_AFTER_SEND, function($event) use (&$out) {
    $out['mail'][] = ['to' => $event->message->getTo(), 'cc' => $event->message->getCc(), 'replyTo' => $event->message->getReplyTo(), 'subject' => $event->message->getSubject(), 'sent' => $event->isSuccessful];
});
$p->getEmails()->on('beforeSendEditorEmail', function($event) use (&$out) {
    $out['ownerStatuses'][] = $event->submission->getOwner()?->getStatus();
});
if ($context['twigSandbox'] ?? false) {
    Craft::$app->getConfig()->getGeneral()->enableTwigSandbox = true;
}
if ($context['notifications'] ?? false) {
    foreach (['editorNotifications', 'reviewerNotifications', 'publisherNotifications', 'publishedAuthorNotifications'] as $key) {
        $settings->$key = ($context['notifications'][$key] ?? true);
    }
}
if (isset($context['requiredField'])) {
    foreach ($app->getEntries()->getEntryTypeById($f['typeId'])->getFieldLayout()->getCustomFieldElements() as $layoutElement) {
        if ($layoutElement->getField()->handle === $context['requiredField']) {
            $layoutElement->required = true;
        }
    }
}

if ($context['numberField'] ?? false) {
    // The field is kept for later runs, and is only on the entry type for this request.
    if (!$app->getFields()->getFieldByHandle('quantity')) {
        $app->getConfig()->getGeneral()->allowAdminChanges = true;
        $quantity = new craft\fields\Number(['name' => 'Quantity', 'handle' => 'quantity', 'defaultValue' => 5]);
        if (!$app->getFields()->saveField($quantity)) {
            throw new RuntimeException(json_encode($quantity->getErrors()));
        }
        $app->getProjectConfig()->saveModifiedConfigData();
    }
    $numberTab = $app->getEntries()->getEntryTypeById($f['typeId'])->getFieldLayout()->getTabs()[0];
    $numberTab->setElements(array_merge($numberTab->getElements(), [new craft\fieldlayoutelements\CustomField($app->getFields()->getFieldByHandle('quantity'), ['uid' => $context['numberField']])]));
}
if ($context['cancelMail'] ?? false) {
    foreach (['beforeSendEditorEmail', 'beforeSendReviewerEmail', 'beforeSendPublisherEmail'] as $eventName) {
        $p->getEmails()->on($eventName, fn($event) => $event->isValid = false);
    }
}

if ($context['primarySiteOnly'] ?? false) {
    $section = $app->getEntries()->getSectionById($f['sectionId']);
    $section->setSiteSettings([$section->getSiteSettings()[$f['sites'][0]]]);
}
if (array_key_exists('versioning', $context)) {
    $app->getEntries()->getSectionById($f['sectionId'])->enableVersioning = $context['versioning'];
}
if (isset($context['sectionName'])) {
    $app->getEntries()->getSectionById($f['sectionId'])->name = $context['sectionName'];
}
if (array_key_exists('persistNotesRequirement', $input)) {
    $settings->publisherNotesRequired[$siteUid] = $input['persistNotesRequirement'];
    if (!$app->getPlugins()->savePluginSettings($p, $settings->toArray())) {
        throw new RuntimeException('Cannot configure browser notes fixture.');
    }
    $app->getProjectConfig()->saveModifiedConfigData();
}
