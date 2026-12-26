<?php

// Each variation owns a section; other fixtures retain their original layout and propagation policy.
$handle = 'variant' . bin2hex(random_bytes(5));
$section = new craft\models\Section([
    'name' => $handle, 'handle' => $handle,
    'type' => $context['sectionType'] ?? craft\models\Section::TYPE_CHANNEL,
    'propagationMethod' => craft\enums\PropagationMethod::from($context['propagation'] ?? 'all'),
    'enableVersioning' => true,
    'maxAuthors' => $context['maxAuthors'] ?? 1,
]);
if ($context['nestedContent'] ?? false) {
    // An entry type with a Content Block, and a Matrix field inside a Matrix block. Its fields are kept for later runs.
    if (!$app->getFields()->getFieldByHandle('callout')) {
        $save = function(bool $saved, $model) {
            if (!$saved) {
                throw new RuntimeException(json_encode($model->getErrors()));
            }
        };
        $layoutFor = function(string $elementType, array $elements) {
            $layout = new craft\models\FieldLayout(['type' => $elementType]);
            $tab = new craft\models\FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
            $tab->setElements($elements);
            $layout->setTabs([$tab]);
            return $layout;
        };
        $custom = fn(string $handle) => new craft\fieldlayoutelements\CustomField($app->getFields()->getFieldByHandle($handle));
        $title = fn() => new craft\fieldlayoutelements\entries\EntryTitleField();

        $callout = new craft\fields\ContentBlock(['name' => 'Callout', 'handle' => 'callout']);
        $callout->setFieldLayout($layoutFor(craft\elements\ContentBlock::class, [$custom('summary')]));
        $save($app->getFields()->saveField($callout), $callout);
        $sectionType = new craft\models\EntryType(['name' => 'Section block', 'handle' => 'sectionBlock', 'hasTitleField' => true]);
        $sectionType->setFieldLayout($layoutFor(craft\elements\Entry::class, [$title(), $custom('body')]));
        $save($app->getEntries()->saveEntryType($sectionType), $sectionType);
        $sections = new craft\fields\Matrix(['name' => 'Sections', 'handle' => 'sections', 'viewMode' => craft\fields\Matrix::VIEW_MODE_BLOCKS]);
        $sections->setEntryTypes([$sectionType]);
        $save($app->getFields()->saveField($sections), $sections);
        $nestedType = new craft\models\EntryType(['name' => 'Nested entry', 'handle' => 'nestedEntry', 'hasTitleField' => true]);
        $nestedType->setFieldLayout($layoutFor(craft\elements\Entry::class, [$title(), $custom('summary'), $custom('localizedSummary'), $custom('callout'), $custom('sections')]));
        $save($app->getEntries()->saveEntryType($nestedType), $nestedType);
    }
    $f['typeId'] = $app->getEntries()->getEntryTypeByHandle('nestedEntry')->id;
}
$section->setEntryTypes([$app->getEntries()->getEntryTypeById($f['typeId'])]);
$section->setSiteSettings(array_map(fn($site) => new craft\models\Section_SiteSettings(['siteId' => $site->id, 'enabledByDefault' => false, 'hasUrls' => false]), $app->getSites()->getAllSites()));
if (!$app->getEntries()->saveSection($section)) {
    throw new RuntimeException(json_encode($section->getErrors()));
}
foreach ($app->getUserGroups()->getAllGroups() as $group) {
    $permissions = $app->getUserPermissions()->getPermissionsByGroupId($group->id);
    $additional = [];
    foreach ($permissions as $permission) {
        if (str_contains($permission, ':' . $f['sectionUid'])) {
            $additional[] = str_replace($f['sectionUid'], $section->uid, $permission);
        }
    }
    $app->getUserPermissions()->saveGroupPermissions($group->id, array_merge($permissions, $additional));
}
$sectionId = $section->id;

$app->getProjectConfig()->saveModifiedConfigData();
