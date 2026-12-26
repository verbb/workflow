# Front-End Submission
Workflow submissions can also be triggered for entries created through the front-end. You'll need to adjust your templates to include a special tag that tells Workflow to check the incoming entry and send it as a submission to be approved. You'll also need to direct it to the `workflow/elements/save-entry` action.

```twig
<form method="post" accept-charset="UTF-8">
    <input type="hidden" name="action" value="workflow/elements/save-entry">
    <input type="hidden" name="sectionId" value="1">
    <input type="hidden" name="typeId" value="2">
    <input type="hidden" name="enabled" value="0">
    {{ redirectInput('viewentry/{slug}') }}
    {{ csrfInput() }}

    {# Add our 'hook' for the entry to be submitted for review #}
    <input type="hidden" name="workflow-action" value="save-submission">

    {# Optionally, include some notes #}
    <input type="hidden" name="workflowNotes" value="This is an amazing post">

    {# Enter your entry fields as normal... #}
    <input type="text" name="title" value="Some Title">
    <input type="text" name="fields[requiredField]" value="Some Text">

    <input type="submit" value="Submit">
</form>
```

When triggered by a user that's an [Editor](docs:feature-tour/editors), this entry will be created in your section (as disabled), a new submission will be created, and automatically submitted for review by the [Publisher](docs:feature-tour/publishers). If notifications are set up, publishers will receive a notification to action this submission.

Post new entries to `workflow/elements/save-entry`, as above, so that the submission is for a draft. Forms that post to Craft's own `entries/save-entry` action can still submit the entry itself, for people who can save entries in the section, but we don't recommend it. If a publisher changes one of those entries before approving it, they have to save it and then approve it.

The entry is created on the current site, or on the primary site if the section isn't on the current one or the user can't edit it. To choose the site yourself, or if the section isn't on either site, add a `siteId` input with the site's ID.

There are also a number of other values you can give your `workflow-action` input, to do various tasks, should you like to build out more front-end functionality. These act on an existing submission, so their forms post to one of Craft's own element actions rather than `workflow/elements/save-entry`, which always creates a new entry.

Value | Form action | Description
--- | --- | ---
`revoke-submission` | `elements/save-draft` | For an editor to revoke their submission, only once submitted.
`approve-submission` | `elements/apply-draft` | For a publisher to approve and publish a submission. This always enables the entry.
`approve-apply-submission` | `elements/apply-draft` | For a publisher to approve and apply a submission, keeping the draft's own status.
`reject-submission` | `elements/save-draft` | For a publisher to reject a submission.

For publishers, you can optionally include a notes' field in your form submission:

```twig
<input type="hidden" name="workflowNotes" value="I agree, this post is amazing">
```

For example, we can set up forms to revoke a submission, by first fetching any pending submissions in Workflow and constructing similar forms for each action.

```twig
{# Find any pending Workflow submissions #}
{% set submissions = craft.workflow.submissions.status('pending').all() %}

{% for submission in submissions %}
    {# Get the draft that was submitted for review #}
    {% set draft = submission.getDraft() %}

    {% if draft %}
        <form method="post" accept-charset="UTF-8">
            <input type="hidden" name="action" value="elements/save-draft">
            <input type="hidden" name="elementType" value="{{ className(draft) }}">
            <input type="hidden" name="elementId" value="{{ draft.canonicalId }}">
            <input type="hidden" name="draftId" value="{{ draft.draftId }}">
            <input type="hidden" name="siteId" value="{{ draft.siteId }}">
            <input type="hidden" name="submissionId" value="{{ submission.id }}">

            {# Keep the draft's own status, as Craft enables it otherwise #}
            <input type="hidden" name="enabled" value="{{ draft.enabled ? 1 : 0 }}">

            {{ redirectInput('viewentry/{slug}') }}
            {{ csrfInput() }}

            <input type="hidden" name="workflow-action" value="revoke-submission">

            <input type="submit" value="Submit">
        </form>
    {% endif %}
{% endfor %}
```

Or, of course - being able to approve a submission for the publisher users, which is the same form as above, with the `action` and `workflow-action` modified:

```twig
<input type="hidden" name="action" value="elements/apply-draft">
<input type="hidden" name="workflow-action" value="approve-submission">
```
