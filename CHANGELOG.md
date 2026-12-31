# Changelog

## Unreleased

### Fixed
- Fixed code that’s deprecated in PHP 8.4 and later.

## 3.3.0 - 2026-12-28

### Added
- Added an Entry Type condition for submissions, so the Submissions page and custom sources can be filtered by the type of the entry that was submitted. ([#824](https://github.com/verbb/workflow/issues/824))
- Added a Pending condition for submissions, so a custom source can list only the submissions waiting on a reviewer or publisher. ([#824](https://github.com/verbb/workflow/issues/824))
- Added the `ownerTypeId` parameter to submission queries. ([#824](https://github.com/verbb/workflow/issues/824))
- Added a notes field to the submission edit page.

### Changed
- Changed the notes field in the entry sidebar to grow as editors, reviewers and publishers type. ([#825](https://github.com/verbb/workflow/issues/825))
- Updated Plugin Kit to 2.6.2 and the frontend build toolchain to Vite 8.4.6.
- Changed drafts awaiting approval on one site to no longer be publishable from another site until they’re approved.
- Changed **Lock Draft Submissions** to also lock nested entries, and content that other sites share with a submitted entry. Content that’s translated separately for each site can still be edited.
- Changed approving a new entry from the Submissions index, its edit page or MCP to always publish it, as approving from the entry already does. An entry that was submitted disabled previously stayed disabled.
- Changed approvals from the Submissions index, a submission’s edit page and MCP to be refused when the entry has invalid content on another site, as they are from the entry’s own page.
- Changed front-end submissions without a `siteId` to save to the site the form is on, instead of the primary site. Add a `siteId` input to choose another site.
- Changed front-end submissions to fill in translated fields on the entry’s other sites, as Craft does for new entries. They were previously left blank.
- Changed the Pending status for submission queries to include submissions that a reviewer has approved and that are waiting for the next approval.
- Changed editors to receive the reviewer notification when a reviewer rejects their submission, instead of the publisher one. If you’ve customised the publisher message, check the reviewer message too.
- Changed the `workflowNotes` template variable to hold notes as they were typed after a front-end entry fails to save. Remove the `raw` filter from templates that print it.
- Changed the published author notification to no longer be sent when an entry is disabled or expired after its approval.
- Changed approving multiple submissions for the same entry at once to approve one at a time, so that earlier changes aren’t lost.
- Changed approving a draft to also approve its pending submissions on other sites, because Craft publishes a draft on every site. Their history says which site it was approved on. They were previously left pending for good.
- Changed rejected submissions so that another editor who can save the draft can resubmit them, once the original editor’s account has been deleted.
- Changed the Workflow Submissions widget to show every submission when its limit is blank. If a widget’s limit was cleared before this update, clear it again.
- Changed the setup checklist to say that user groups come with Craft Pro, on editions without them.
- Improved the performance of the Submissions index and the Workflow panel for entries with a long review history.
- Improved the performance of editing entries with many Matrix blocks.

### Fixed
- Fixed submitting or revoking from an entry’s sidebar failing, or publishing the entry, for users who can also save entries in the section.
- Fixed front-end JSON requests being able to overwrite another entry when Craft couldn’t create a new one.
- Fixed approving a draft replacing a newer email address on the live entry, when the draft hadn’t changed it.
- Fixed an issue where approving or submitting an entry could affect other entries saved in the same request.
- Fixed approving a submission from the Submissions index or its edit page doing nothing after a reviewer had approved it.
- Fixed an error when saving a submission’s edit page without changing its status.
- Fixed submissions made on a secondary site not being able to be approved, rejected or revoked from the Submissions index or edit page.
- Fixed changing the status of multiple submissions stopping at the first one that couldn’t be approved.
- Fixed an error when approving a submission from the Submissions index or edit page with “Publisher Submission Notes Required” on.
- Fixed an error page when a submission’s draft couldn’t be approved because of invalid content.
- Fixed drafts being refused approval over content that had since been corrected in the live entry.
- Fixed approving a draft overwriting newer live edits, when the draft had been opened on another site while it was locked.
- Fixed an error when approving a draft that was submitted from a site its live entry wasn’t on yet.
- Fixed drafts submitted before Workflow 3.0.6 not being able to be approved, revoked or resubmitted.
- Fixed entries that had been taken offline being published again when approving a submission from before Workflow 3.0.22 whose draft had been deleted. The entry now stays disabled.
- Fixed Approve and Publish ignoring changes to an entry’s status for other sites.
- Fixed entries being left pending when they were approved without a post date.
- Fixed entries with the same title getting the same URL on other sites when approved from the Submissions index or edit page.
- Fixed submissions that couldn’t be approved, rejected or revoked when their entry has a long title.
- Fixed the Submissions index failing after a section with a submitted draft was deleted.
- Fixed the Submissions index offering the primary site’s status options when showing another site.
- Fixed the live entry becoming read-only, or losing its Save button, after a submitted draft was deleted while “Lock Draft Submissions” was on.
- Fixed an error when saving a live entry after a rejected draft of it was deleted or published without being approved.
- Fixed an error when publishing a rejected draft with Craft’s own button.
- Fixed drafts not being able to be submitted again after their submission was deleted.
- Fixed a pending submission no longer locking its entry, or showing on it, after it was disabled for its site.
- Fixed submitted drafts staying locked after their section was disabled in Workflow’s settings.
- Fixed submitted drafts staying locked after their site’s editor or publisher group was cleared in Workflow’s settings.
- Fixed the Workflow panel saying an entry is locked when “Lock Draft Submissions” is off.
- Fixed submitted drafts being skipped when Craft replaces relations or resaves entries from its queue.
- Fixed users who are both editors and publishers, or editors and reviewers, not seeing their approval actions on an entry after an earlier reviewer had approved it.
- Fixed editors being shown actions they can’t use on another editor’s draft or submission.
- Fixed the Workflow panel showing for nested entries, where it couldn’t be used.
- Fixed “Delete draft” and “Save as a new entry” doing nothing on a submitted draft.
- Fixed “Revoke submission” not working with the keyboard on an entry’s edit page.
- Fixed “Editor Submission Notes Required” using the primary site’s setting for entries on other sites.
- Fixed an entry not saying that notes are required when submitting or approving it from a slideout, or when applying its draft.
- Fixed a refused submission in a slideout being submitted by the next autosave.
- Fixed creating a submitted entry from Preview ignoring a decision that someone else had made since.
- Fixed publisher notes not being saved when a submitted entry is created from Preview.
- Fixed a missing error message when Workflow refuses a change made in Preview.
- Fixed messages for actions in slideouts and the Submissions index appearing on the next page.
- Fixed an error when submitting a front-end form with a blank post or expiry date.
- Fixed refused front-end submissions ending in a server error instead of saying why.
- Fixed “View changes” not working after opening another entry in a slideout.
- Fixed “View changes” not being reachable with the keyboard.
- Fixed changed fields not being marked when viewing changes from an entry’s submission history.
- Fixed Matrix blocks being moved, duplicated or added more than once after viewing changes from an entry’s submission history.
- Fixed viewing a submission’s changes creating unused copies of nested entries.
- Fixed approvals storing the previous Content Block content in a submission’s history.
- Fixed changed Link and Content Block fields not being marked when comparing reviews.
- Fixed reordered Matrix, relation and table content not being shown as a change between reviews.
- Fixed nested Matrix content not showing when comparing reviews.
- Fixed an error when comparing reviews after a field in their nested content is renamed or deleted.
- Fixed reviews not being comparable when the entry’s previous section or entry type had been deleted.
- Fixed Total Changes on a submission’s edit page counting too few changes.
- Fixed disabled Matrix blocks and blank Content Blocks being counted as a change when a submission is approved or rejected.
- Fixed content being counted as changed between reviews when a nested field layout was changed.
- Fixed unchanged dates showing as changes when reviews were made in different time zones.
- Fixed older reviews showing an entry’s current content for fields that were added or renamed since.
- Fixed “Compare” being offered for submissions whose entry has been deleted.
- Fixed the MCP submission summary listing newer edits to the live entry as changes.
- Fixed changes to an entry’s status on a site, its parent and its additional authors not being recorded for submissions.
- Fixed a submission’s editor changing to the publisher or admin who revoked it.
- Fixed Norwegian notification emails leaving out review notes, or not being sent.
- Fixed notification emails and submission names being blank for entries without a title.
- Fixed approval notifications using an entry’s title, content and address from before it was approved.
- Fixed the approval notice, and the MCP approval tool, saying that an entry was published when it wasn’t live after the approval.
- Fixed special characters in review notes being encoded again when a saved review is saved by custom code.
- Fixed GraphQL queries returning a submission’s previous status after a review was deleted, or a reviewer approved it through MCP.
- Fixed an error when calling `exists()` on a submission query ordered by `lastReviewDate`.
- Fixed the Submissions widget listing a submission more than once when showing all sites.
- Fixed slow performance on PostgreSQL when sorting or filtering a large number of submissions.
- Fixed section names showing HTML entities in the permissions settings.
- Fixed the New entry button disappearing from the entries index after opening a submitted draft in a slideout.
- Fixed the setup checklist not linking to creating a user group on Craft Enterprise.
- Fixed an error or a blank menu item when a custom action didn’t return a menu item.
- Fixed the toggles in the Workflow panel having no name or state for screen readers.
- Fixed the Role condition for submissions not matching anything when set to Reviewer. Custom sources already saved with it now work without being saved again.

## 3.2.1 - 2026-12-10

### Fixed
- Fixed “Lock Draft Submissions” not locking a submitted draft for entries that only exist on a secondary site. ([#823](https://github.com/verbb/workflow/issues/823))

## 3.2.0 - 2026-12-02

### Added
- Added support for Craft’s MCP server (Craft 5.12+), so AI clients can list the submissions waiting for the signed-in user, read a submission with its draft, changes and notes, and approve or reject it with the same permissions, review stages and notifications as the control panel. See the [MCP docs](https://verbb.io/craft-plugins/workflow/docs/v3/integrations/mcp).

### Fixed
- Fixed review notes showing HTML entities, and links to a draft not working, in notification emails on Craft 5.12.4 and later. Saved system messages are updated to print both with `raw`.

## 3.1.0 - 2026-11-24

### Added
- Added a setup checklist to the Submissions page on new installs, shown until the first submission, which ticks off choosing the editor and publisher groups and links to where each is set.

## 3.0.28 - 2026-11-21

### Fixed
- Fixed the live entry becoming read-only for everyone, including admins, while one of its drafts had a pending submission and “Lock Draft Submissions” was on. ([#819](https://github.com/verbb/workflow/issues/819))

## 3.0.27 - 2026-11-05

### Fixed
- Fixed notification emails failing to send when Craft’s `enableTwigSandbox` setting is on. Customised messages that print `submission.ownerSite`, `review.user` or `submission.editor` directly are updated automatically.
- Fixed an error when publishing a submission for an entry with no author.

## 3.0.26 - 2026-11-01

### Fixed
- Fixed an error when a submission couldn’t be deleted from the control panel.
- Fixed failed rejections showing “Could not revoke submission.” instead of a rejection error.
- Fixed deleting a submission from its edit page redirecting to a 404.
- Fixed `afterGetReviewerUserGroups` event handlers being unable to change the reviewer user groups.

## 3.0.25 - 2026-10-22

### Changed
- Updated the frontend build toolchain to Vite 8.3.4.

## 3.0.24 - 2026-10-17

### Fixed
- Fixed line breaks in review notes not being preserved in submission history and entry sidebars. ([#817](https://github.com/verbb/workflow/issues/817))

## 3.0.23 - 2026-10-15

### Changed
- Updated Craft API usage to avoid deprecated calls.

### Fixed
- Fixed approving and publishing drafts on secondary sites. ([#816](https://github.com/verbb/workflow/issues/816))

## 3.0.22 - 2026-10-08

### Fixed
- Fixed submission statuses and approval actions for entries submitted without a draft. ([#815](https://github.com/verbb/workflow/issues/815))
- Fixed Workflow approval actions failing when Craft applies drafts, including entries propagated across multiple sites. ([#815](https://github.com/verbb/workflow/issues/815))
- Fixed required publisher notes not being validated when approving through submission statuses or native draft application.
- Fixed deleted submitted drafts being treated as submissions of their canonical entries.
- Fixed HTML front-end submissions when Craft URLs include `index.php`.
- Fixed review and revoke actions for submissions attached directly to entries.
- Fixed review stages getting stuck or being skipped when reviewers belonged to multiple groups or changed group membership.
- Fixed completed submissions preventing editors from submitting again.
- Fixed concurrent decisions creating duplicate reviews and notifications.
- Fixed entries remaining enabled when saving an approval review failed.
- Fixed combining editor, reviewer, and publisher filters in submission queries.
- Fixed Workflow control-panel permissions not being available on fresh installs.

## 3.0.21 - 2026-10-07

### Changed
- Require Verbb Base 3.0.20 or later so shared control-panel layouts use the current asset bundle namespace. ([verbb-base#3](https://github.com/verbb/verbb-base/issues/3))

### Fixed
- Fixed drafts of published entries being unable to be applied when entry versioning is enabled. ([#815](https://github.com/verbb/workflow/issues/815))
- Fixed submission statuses being unavailable for new entries saved as unpublished drafts. ([#814](https://github.com/verbb/workflow/issues/814))

## 3.0.20 - 2026-10-05

### Changed
- Updated the required version of `verbb/base` to 3.0.19.
- Replaced the CodeKit asset build with Vite and moved web assets to `src/web`.

### Fixed
- Fixed a medium-severity improper exception handling vulnerability.
- Fixed a low-severity information disclosure vulnerability.
- Fixed a low-severity race condition vulnerability.
- Fixed a high-severity server-side template injection vulnerability.
- Fixed multiple moderate-severity authorization bypass vulnerabilities.
- Fixed multiple moderate-severity information disclosure vulnerabilities.
- Fixed a low-severity stored cross-site scripting vulnerability.

## 3.0.19 - 2026-09-30

### Changed
- Route plugin settings through the plugin’s authorized settings controller.
- Enforce configured Workflow roles and Craft element permissions for submission transitions, draft application, editing and deletion.

### Fixed
- Fixed authorization gaps that allowed control panel users to act on unrelated submissions and element IDs.
- Fixed a high-severity control-panel rendering vulnerability.

## 3.0.18 - 2026-09-14

### Changed
- Align documentation filenames with page titles and update internal links.
- Updated documentation for clearer, more consistent guidance.

## 3.0.17 - 2026-09-13

### Changed
- Normalize plugin settings.

## 3.0.16 - 2026-05-14

### Fixed
- Fix syntax error in `SubmissionsController::actionSaveSubmission`.

## 3.0.15 - 2026-04-29

### Added
- Added plugin settings to control the ability to self-approve submissions.

## 3.0.14 - 2026-03-03

### Changed
- Update Submission element edit page to use hyperlinked element relation chips.

## 3.0.13 - 2026-02-13

### Changed
- Update Submission element index table to use hyperlinked element fields.

## 3.0.12 - 2025-11-06

### Fixed
- Fix user permissions for editors and status, if they have access to editing submissions.

## 3.0.11 - 2025-09-02

### Changed
- Change the Submissions dashboard widget to only show submissions the current user has permission on.

### Fixed
- Fix visual display of Submissions dashboard widget.
- Fix permissions checks for Submission element.

## 3.0.10 - 2025-08-13

### Changed
- When locking an entry for a pending submission for editors, the entry field layout is now rendered statically.

## 3.0.9 - 2025-07-18

### Added
- Add Submission conditions for Role and Entry.

### Changed
- Update English translations.

### Fixed
- Fix submission behaviour to work with Craft 5.8+.

## 3.0.8 - 2025-05-01

### Added
- Add the ability to register your own editor/reviewer/publisher actions to handle submissions.

### Changed
- The “Submissions” sub-nav item in the control panel menu now only appears when the “Settings” menu item also does.
- Replaced “Approve” action witth “Approve and Apply”.
- Refactor editor/reviewer/publisher actions into specific classes to control behaviour.
- Refactor settings screens to fit `verbb-base` for consistency.
- Update GraphQL resolvers to use `ElementCollection` correctly.

### Fixed
- Fix review owner element not including disabled or non-live status items.
- Fix UI for submissions edit and the collapsable sidebar.
- Fix compare screen not showing change indicator for complex fields.
- Fix compare view not working correctly with field instances.
- Fix an error with the compare interface for some fields.

## 3.0.7 - 2025-03-04

### Fixed
- Fix an error when trying to resolve the owner element of a review when it’s a draft.
- Fix an error when using the “Publisher Notifications User Group” setting.

## 3.0.6 - 2025-02-02

### Added
- Add “Publisher Notifications User Group” to optionally specify a user group just for publisher notifications.

### Changed
- Change apply-draft behaviour to use onBeforeApplyDraft to handle applying drafts on existing entries, before the draft is deleted.
- When applying a draft entry, and a pending submission is found, and the current user is a publisher, the submission is now automatically approved.

### Fixed
- Fix an error when editors make a submission on a new draft for an existing entry.

### Removed
- Remove “Editor” and “Publisher” sort options for submission index.

## 3.0.5 - 2024-11-28

### Fixed
- Fix when deleting a Craft User that owned a review, would also delete that review.
- Fix an error when approving a submission. (thanks @iainsaxon).

## 3.0.4 - 2024-10-09

### Fixed
- Add the ability to filter submissions for specific sites on the Recent Submissions dashboard widget.

## 3.0.3 - 2024-09-07

### Fixed
- Fix an issue where draft Matrix blocks (entries) were being used for submissions.

## 3.0.2 - 2024-08-09

### Fixed
- Fix email messages translations.

## 3.0.1 - 2024-07-21

### Added
- Add editor name to submission dashboard widget items.
- Add error handling when trying to set a non-pending submission to pending.
- Add the “Overview” subnav item to the Workflow menu.
- Add Craft Teams support for permissions.

### Changed
- Update non-English translations.
- Update English translations.
- “Overview” has been changed to “Submissions”.

### Fixed
- Fix an error when comparing reviews with no data.
- Fix submission edit breadcrumb.
- Fix submission edit save button alignment.
- Fix permissions check for viewing submissions.
- Fix viewing a submission when the element was deleted.
- Fix a PHP 8.3 error.
- Fix summary number alignments.

## 3.0.0 - 2024-05-18

### Changed
- Now requires PHP `8.2.0+`.
- Now requires Craft `5.0.0+`.

## 2.0.19 - 2026-04-29

### Added
- Added plugin settings to control the ability to self-approve submissions.

## 2.0.18 - 2025-11-06

### Fixed
- Fix user permissions for editors and status, if they have access to editing submissions.

## 2.0.17 - 2025-09-02

### Changed
- Change the Submissions dashboard widget to only show submissions the current user has permission on.

### Fixed
- Fix visual display of Submissions dashboard widget.
- Fix permissions checks for Submission element.

## 2.0.16 - 2025-07-18

### Changed
- Update English translations.

## 2.0.15 - 2025-03-04

### Fixed
- Fix an error when trying to resolve the owner element of a review when it’s a draft.
- Fix an error when using the “Publisher Notifications User Group” setting.

## 2.0.14 - 2025-02-02

### Added
- Add “Publisher Notifications User Group” to optionally specify a user group just for publisher notifications.

### Changed
- Change apply-draft behaviour to use onBeforeApplyDraft to handle applying drafts on existing entries, before the draft is deleted.
- When applying a draft entry, and a pending submission is found, and the current user is a publisher, the submission is now automatically approved.

### Fixed
- Fix an error when editors make a submission on a new draft for an existing entry.

### Removed
- Remove “Editor” and “Publisher” sort options for submission index.

## 2.0.13 - 2024-11-28

### Fixed
- Fix when deleting a Craft User that owned a review, would also delete that review.
- Fix an error when approving a submission. (thanks @iainsaxon).

## 2.0.12 - 2024-10-09

### Fixed
- Add the ability to filter submissions for specific sites on the Recent Submissions dashboard widget.

## 2.0.11 - 2024-07-21

### Added
- Add editor name to submission dashboard widget items.

### Changed
- Update non-English translations.
- Update English translations.

### Fixed
- Fix an error when comparing reviews with no data.

## 2.0.10 - 2024-05-18

### Changed
- Update non-English translations.
- Update English translations.

### Fixed
- Fix an error when trying to resolve an entry from front-end submissions.

## 2.0.9 - 2024-03-04

### Fixed
- Fix an incorrect URL for draft submissions in email notifications.
- Fix performance issues with review memoization due to performance issues for large installs.
- Fix settings dropdown showing for reviews when editing a submission.

## 2.0.8 - 2024-01-30

### Fixed
- Fix dashboard widget icon.
- Fix an error when saving submissions in the control panel for multi-sites.
- Fix an error when showing submission notes in the element index.
- Fix an error when determining the last review for a submission.
- Fix "Element query executed before Craft is fully initialized" warning.
- Fix submissions pane showing for non-draft, published entries when it should only show for drafts.

## 2.0.7 - 2023-12-08

### Added
- Add read-only state for submission detail pages for editors to view submission detail.
- Add output for reviews when comparing and their owner or submission can’t be found.
- Add several translations. (thanks @watarutmnh).

### Changed
- The Workflow control panel menu item now will only show if the user has “Overview” permission.

### Fixed
- Fix comparing reviews not working on specific multi-site setups.
- Fix an error when trying to determine whether a review’s element is a draft.

## 2.0.6 - 2023-10-25

### Added
- Add support for editor + reviewer dual role.

### Fixed
- Fix an error when comparing reviews.
- Fix required notes not being enforced.
- Fix special characters in submission notes not working correctly.

## 2.0.5 - 2023-04-28

### Added
- Add type checks for sanitize/unsanitize notes.
- Add handling for migrating to Reviews on invalid review data (coming from old installs and submission data).

### Fixed
- Fix Emoji support for notes in Craft 4.4+.

## 2.0.4 - 2023-02-11

### Changed
- Update front-end controller to use `workflow/elements/save-entry`.
- Only admins are now allowed to access Workflow settings.

### Fixed
- Fix an error with sending published author notification emails.
- Fix special characters in submission notes not working correctly.
- Fix front-end submissions not working for Ajax.
- Fix site-based submission email notification.
- Fix an error when trying to approve/publish submissions made from the front-end.

### Removed
- Removed `Settings` Workflow user permission.

## 2.0.3 - 2022-12-25

### Added
- Add fallback for `getDraft()` to `getOwner()`.

### Fixed
- Fix an error when comparing a review on a completed and approved submission.
- Fix an error when comparing reviews for a deleted element.
- Fix an error when comparing content changes for some drafts.
- Fix dashboard widget not linking to submission element detail pages.

## 2.0.2 - 2022-11-24

### Added
- Add `Submission::getOwnerCpUrl()` to easily refer to the owner entry or draft’s `cpEditUrl` in emails.
- Add some error-handling checks to `Review::getSubmission()`,  `Review::getElement()`,  `Review::getUser()`.
- Add `Submission::getDraft()`.

### Changed
- References to the owner entry for a submission now refer to the draft (if it still exists).

### Fixed
- Fix an issue where status couldn’t be updated when editing a submission in the control panel.

## 2.0.1 - 2022-11-23

### Fixed
- Fix submissions not being correctly multi-site aware in some instances.
- Fix an error when sending reviewer notifications.
- Fix PHP errors that could occur when executing GraphQL queries..

## 2.0.0 - 2022-11-07

### Added
- Add detail template for Submissions for stats and more detail on each review.
- Add entry “diff” functionality to easily see what’s been added/changed/removed (if any) on each submission review.
- Add “Published Author Notifications” notification.
- Add emoji support for submission notes.
- Add “status” column to submissions index.
- Add GraphQL support for querying submissions.
- Add missing English Translations.
- Add resave console command for elements.
- Add checks for registering events for performance.
- Add `archiveTableIfExists()` to install migration.

### Changed
- Now requires PHP `^8.0.2`.
- Now requires Craft `^4.0.0`.
- Revamped Submissions and Reviews. Now captures information each time an action is performed on an entry for better review tracking. Refer to [upgrade docs](docs/get-started/upgrading-from-v1) for a more thorough explanation.
- **Breaking Change** Update email templates to handle reviews. Refer to [upgrade docs](docs/get-started/upgrading-from-v1).
- **Breaking Change** Move email functions to own service. Refer to [upgrade docs](docs/get-started/upgrading-from-v1).
- Revamped submission process for more reliably and simplified handling with Craft 4+ updates.
- Switch `Entry::class, Entry::EVENT_AFTER_SAVE` to `Elements::EVENT_AFTER_SAVE_ELEMENT` to handle some edge-cases.
- Changed default title of a submission to `Submission for “{entry.title}” on {date}`.
- Rename base plugin methods.
- Now requires Workflow `1.7.0` in order to update from Craft 3.

### Fixed
- Fix submissions made on published entry drafts and the “[Deleted Element]” because once applied the drafts are deleted
- Fix numerous UI issues.
- Fix widget for an editor on a published entry showing, before a draft has been created.
- Fix being able to save a submitted draft when it should be locked.

### Removed
- Removed `SubmissionsController` as no longer needed.

## 1.7.6 - 2022-10-25

### Fixed
- Fix special characters in submission notes not working correctly.

## 1.7.5 - 2022-09-23

### Changed
- Submission notes are now sanitized when containing HTML.

## 1.7.4 - 2022-07-01

### Fixed
- Fix behaviour of “Approve only” for publishers, to not publish a draft, instead only save it.
- Fix reviewer groups not saving correctly.

## 1.7.3 - 2022-05-23

### Fixed
- Fix an error with reviewer user groups stored in the deprecated format (pre 1.7.0).
- Fix required fields validation error leading to "Entry draft not found" when saving draft for review.
- Fix an error when creating a new submission on an existing entry, when required field validation fails.
- Fix reviewer notes not populating email notifications.
- Fix reviewer submissions triggering multiple times when containing Preparse fields.
- Fix entering in reviewer notes updating the entry draft notes.
- Fix an error overriding the action for controllers, when other plugins rely on `Controller::beforeAction()`.
- Fix an error when trying to fetch the next reviewer group.
- Fix front-end entry form creating multiple submissions.

## 1.7.2 - 2022-03-24

### Fixed
- Fix an error when trying to submit for review on a non-multi-site install.

## 1.7.1 - 2022-03-18

### Added
- Add deprecation notices for old settings, if you are using a configuration file. These will need to be updated before Craft 4.

### Fixed
- Fix backward compatibility handling of settings not working correctly.
- Fix an error when trying to submit for review on a non-multi-site install.
- Fix settings for Reviewers not being populated correctly in settings.

### Deprecated
- `editorNotifications` has been updated to be multi-site compatible. Refer to [docs](https://verbb.io/craft-plugins/workflow/docs/get-started/configuration) if you are using a configuration file.
- `editorNotificationsOptions` has been updated to be multi-site compatible. Refer to [docs](https://verbb.io/craft-plugins/workflow/docs/get-started/configuration) if you are using a configuration file.
- `reviewerNotifications` has been updated to be multi-site compatible. Refer to [docs](https://verbb.io/craft-plugins/workflow/docs/get-started/configuration) if you are using a configuration file.
- `reviewerApprovalNotifications` has been updated to be multi-site compatible. Refer to [docs](https://verbb.io/craft-plugins/workflow/docs/get-started/configuration) if you are using a configuration file.
- `publisherNotifications` has been updated to be multi-site compatible. Refer to [docs](https://verbb.io/craft-plugins/workflow/docs/get-started/configuration) if you are using a configuration file.

## 1.7.0 - 2022-03-17

### Added
- Add multi-site support for plugin settings for editor/reviewer/publisher groups.
- Add `EVENT_PREPARE_EDITOR_EMAIL`, `EVENT_PREPARE_REVIEWER_EMAIL`, and `EVENT_PREPARE_PUBLISHER_EMAIL` events.
- Add `submission` param to `EVENT_BEFORE_SEND_` email events.

### Changed
- Allow `mail` param in `EVENT_BEFORE_SEND_` events to be modified by events.
- Change `EVENT_BEFORE_SEND_` email events to be cancelable.

## 1.6.6 - 2021-11-26

### Fixed
- Fix submissions being created multiple times, if an entry contained a Preparse field.

## 1.6.5 - 2021-11-06

### Fixed
- Fix editor/publisher notes not being kept after a failed validation attempt.
- Fix required fields not validating when submitting for review.

## 1.6.4 - 2021-10-01

### Fixed
- Fix all date text not showing date and time (just date).
- Fix missing translation for 'Notes about your submission' text.

## 1.6.3 - 2021-09-24

### Changed
- Update dashboard widget formatting.
- Update status colours to Craft standard.
- Set `publisherId` and `dateApproved` when setting the status to approved in the element status index.

### Fixed
- Fix all date text not using locale-aware formatting.
- Fix notes placeholder text not being fully translatable.
- Fix rejected submissions' status not working with user border accessibility options.
- Fix when a user is both editor and publisher, not showing the approval widget for other editors submissions.

## 1.6.2 - 2021-08-29

### Fixed
- Fix editors (who have access to the Workflow index) being allowed to approve their own submissions.

## 1.6.1 - 2021-07-30

### Fixed
- Fixed Craft 3.7+ compatibility.

## 1.6.0 - 2021-07-16

### Changed
- Now requires Craft 3.7+.

### Fixed
- Fixed Craft 3.7+ compatibility.

## 1.5.9 - 2021-01-24

### Added
- Add `reviewerApprovalNotifications` plugin setting to control sending email notifications to each the editor upon each reviewer’s approval.

### Fixed
- Fix reviewer emails not setting the correct “Review” model.

## 1.5.8 - 2021-01-16

### Fixed
- Fix toggle arrow alignment for entry widgets.
- Fix publisher receiving notifications incorrectly, when multiple reviewers are enabled.

## 1.5.7 - 2020-11-28

### Added
- Add `lockDraftSubmissions` plugin setting to control whether entries should be locked when submitted or not.

## 1.5.6 - 2020-08-31

### Fixed
- Fix user receiving an error when trying to edit a submitted entry.

## 1.5.5 - 2020-08-21

### Fixed
- Fix editors being able to continue editing their draft once submitted (through auto-save).

## 1.5.4 - 2020-06-18

### Fixed
- Fix email notifications for editor approvals.

## 1.5.3 - 2020-06-10

### Fixed
- Add more logging to email notifications.
- Fix emails not sending unless Reviewer Notifications is checked.

## 1.5.2 - 2020-06-09

### Fixed
- Fix XSS vulnerability with permissions settings.
- Fix error when `reviewerUserGroups` plugin settings is not an array.

## 1.5.1 - 2020-05-18

### Fixed
- Fix missing migration for review, introduced in 1.5.0.

## 1.5.0 - 2020-05-15

### Added
- Added multi-step review process. This introduces an optional middle step between editor submissions and publisher approvals. This can be used for multiple review steps, by various parties. Big thanks to @bencroker from @putyourlightson.

## 1.4.8 - 2020-05-13

### Fixed
- Fix multi-site entries and their approval overriding the status of other-site entries.
- Approving new entries respects section default status settings.
- Fix date attributes for submissions not being localised.

## 1.4.7 - 2020-05-12

### Fixed
- Fix incorrect response sent for some actions, causing `send()` errors.
- Improve handling of `enabledForSite` when approving and publishing submissions.

## 1.4.6 - 2020-04-28

### Fixed
- Prevent access to settings when `allowAdminChanges` is false

## 1.4.5 - 2020-04-16

### Fixed
- Fix logging error `Call to undefined method setFileLogging()`.

## 1.4.4 - 2020-04-15

### Changed
- File logging now checks if the overall Craft app uses file logging.
- Log files now only include `GET` and `POST` additional variables.

## 1.4.3 - 2020-04-03

### Fixed
- Fix draft changes not being saved when notes validation fails.

## 1.4.2 - 2020-02-15

### Fixed
- Fix error when trying to submit on a single-type section.
- Fix error in index screen for Craft 2 upgrades, where a site may not have been set.

## 1.4.1 - 2020-01-31

### Fixed
- Fix multiple approvals firing for draft submissions.

## 1.4.0 - 2020-01-29

### Added
- Craft 3.4 compatibility.

## 1.3.4 - 2020-01-20

### Fixed
- Fix editor/publisher notes enforcement.
- Fix being unable to approve front-end submissions.
- Fix being unable to approve submissions in some circumstances.

## 1.3.3 - 2020-01-20

### Fixed
- Fix error when trying to approve submissions with element actions.

## 1.3.2 - 2020-01-19

### Fixed
- Fix front-end submissions throwing errors.

## 1.3.1 - 2020-01-05

### Added
- Add submission notes and site to submission element index.

## 1.3.0 - 2020-01-05

### Added
- Add approve-only option for publishers.
- Ensure publishers can't approve their own entries.

### Changed
- Remove Drafts - now that its handled in Craft core. Use the element index to look for draft entries.
- Remove submissions controller and actions, refactoring to service. These shouldn't have been used (not documented), but this removes all `workflow/submissions/*` actions.
- Refactor and cleanup workflow flow. Particularly for new, unsaved drafts, fixing a few issues.
- Now requires Craft 3.3.0+.

### Fixed
- Fix some incorrect translations (thanks @Alxmerino and @watarutmnh).
- Fix before-send notification events not working.
- Disable auto-saving when entry has been submitted for review.
- Fix/improve front-end submissions.

### Security
- Protect against potential XSS.

## 1.2.3 - 2019-08-16

### Fixed
- Fix incorrect redirect URL after workflow actions. (thanks @mattrothenberg).
- Fix draft’s not showing correctly when no title has been set.
- Fix lack of publishing when approving submission from Overview.

## 1.2.2.1 - 2019-08-15

### Fixed
- Fix issue for new Workflow installs having incorrect foreign key constraints.

## 1.2.2 - 2019-08-06

### Changed
- Now requires Craft 3.2.8+.

### Fixed
- Fix issues with submitting and approving on latest Craft 3.2.x changes.
- Fix error when approving a brand new entry submission.
- Fix errors with drafts index.
- Fix editor emails not sending when no `Additional Options` were checked.

## 1.2.1 - 2019-07-13

### Fixed
- Fix offload warning when submitting actions.
- Fix integrity error for drafts when trying to submit an entry.

## 1.2.0 - 2019-07-11

### Added
- Add support for Craft 3.2.0+.
- Fix incorrect element table attributes.

## 1.1.12 - 2019-06-28

### Fixed
- Fix incorrect element table attributes.

## 1.1.11 - 2019-06-27

### Fixed
- Don’t redirect from submissions unless we have to.
- Add search attributes for submissions.
- Fix submission propagation before saving.

## 1.1.10 - 2019-06-18

### Fixed
- Fix dashboard widget link for submission drafts.
- Fix redirect error when trying to approve a submission. (thanks @brandonkelly)

## 1.1.9 - 2019-03-23

### Added
- Add override notice for settings fields, when using config file.

### Fixed
- Fix validation not triggering when saving drafts.

## 1.1.8 - 2019-03-13

### Added
- Add email events `beforeSendEditorEmail` and `beforeSendPublisherEmail`.
- Add editor notification options for reply-to and cc-ing publisher's email.

### Changed
- Refactor settings into multiple pages.

## 1.1.7 - 2019-03-10

### Fixed
- Fix errors thrown when calling controller actions from site requests and not from POST submissions.

## 1.1.6 - 2019-03-06

### Added
- Allow non-admins to save plugin settings.
- Add more permissions to pages in plugin.

### Fixed
- Add checks around the owner entry and whether it exists.
- Add missing migration for `ownerSiteId` for Craft 2 > 3 upgrades.

## 1.1.5 - 2019-03-01

### Fixed
- Fix potential error on widget when submitted element is missing.
- Fix redirects for submissions, particularly on the front-end.

## 1.1.4 - 2019-02-28

### Fixed
- Fix approved entries not being published correctly in some instances.

## 1.1.3 - 2019-02-27

### Fixed
- Fix editor/publisher links.
- Fix errors that can occur when installing via cli.

## 1.1.2 - 2019-02-27

### Added
- Added editor/publisher submission notes required setting

### Changed
- Ensure editor/publisher URLs are only shown if the current user has permission.

### Fixed
- Ensure publishers in settings use User Group UID.

## 1.1.1 - 2019-02-26

### Fixed
- Fix error in Norwegian translation (thanks @phoob).
- Fix query error when viewing drafts.

## 1.1.0 - 2019-02-25

### Added
- Added editor notes, to send along with a submission.
- Submissions now listed on entry events, to improve submission workflow.
- Submit brand-new entries for review (provided they pass validation).
- Translation to norwegian. (thanks @phoob).
- Add serialised data to submissions to prepare for entry comparison diffs.

### Changed
- Updated widget styles to be more compact for entry sidebars.
- Update min requirement to Craft 3.1.x.
- Updated plugin settings to use UIDs for Craft 3.1.x.
- 'Submit for review' now saves entry content, then submits for review. No more clicking 'Save' then 'Submit'.
- 'Submit for review' now validates entry content before submission.
- Changed controller action from `workflow/submissions/send` to `workflow/submissions/save-submission`.
- Changed controller action from `workflow/submissions/revoke` to `workflow/submissions/revoke-submission`.
- Changed controller action from `workflow/submissions/approve` to `workflow/submissions/approve-submission`.
- Changed controller action from `workflow/submissions/reject` to `workflow/submissions/reject-submission`.

### Fixed 
- Fix draft submissions not being retained after approval.
- Submissions now trigger entry validation, ensuring only 'valid' entries are submitted for review.
- Fix dateApproved/dateRejected not showing their value.
- Fix error when sorting by Editor or Publisher in CP.
- Fix error when no sections are selected.
- Fix not publishing a submission when approving.

## 1.0.3 - 2018-11-10

### Fixed
- Show the entry title on submissions index, rather than the Submission ID.

## 1.0.2 - 2018-07-24

### Fixed
- Fix Verbb logo reference (for real this time)

## 1.0.1 - 2018-07-24

### Fixed
- Fix elementType typo
- Fix Verbb logo reference

## 1.0.0 - 2018-07-23

- Craft 3 release

## 0.9.6 - 2017-11-04

### Fixed
- Minor fix for sidebar icon.

## 0.9.5 - 2017-10-17

### Added
- Verbb marketing (new plugin icon, readme, etc).

## 0.9.4 - 2016-10-15

### Added
- Added ability to enabled/disable email notifications for editors or publishers.
- Added ability to select all, or individual publishers to be notified via email on submissions.

### Fixed
- Only individual editors receive approval/rejection email notifications - not each user in the editor group.

## 0.9.3 - 2016-09-24

### Added
- Added ability to set notes on an approval/rejection from a publisher.
- Added submission rejection option integrating notes (as above).
- Added new email message for when editors are notified on their submission.
- Added ability for editors to revoke their submission.
- Added widget for submissions.

### Changed
- Editors now receive emails when their submission is approved/rejected.
- Improved entry widget to combine multiple submissions into a single pane.

### Fixed
- Fixed missing attributes for element type.
- Fixed typo in element action.
- Fixed status indicators on element index.

## 0.9.2 - 2016-07-08

### Added
- Added Draft overview screen - shows all available drafts site-wide.

## 0.9.1 - 2016-07-08

### Fixed
- Fixed approval link in email not including draft.
- Fixed where a Draft entry was approved, its state was not set to public.

## 0.9.0 - 2016-06-26

### Added
- Initial release.
