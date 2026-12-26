# Publishers
After an editor submits an entry for review, publishers will receive an email notification for this submission. They'll be prompted to log in directly to the entry and review.

At this stage, publishers should edit content, add notes, and do anything else you normally would with an entry. As the entry is disabled, your entry will not be publicly visible. If ready to publish live, click the _Approve & publish entry_ button. This will automatically enable the entry - making it live - and mark the entry as approved. A small note will be visible on the entry for both the editor and publisher as a reminder.

## Finding Submissions
The Submissions page and the Workflow Submissions dashboard widget list submissions for each site that their entry is on. Choosing a site also shows submissions that were made on another site, when the entry is on both.

Searching the Submissions page uses each entry's title from when its submission was last saved. If entries have been renamed since, update the search index with this command:

```shell
php craft resave/workflow-submissions --site='*' --update-search-index
```
