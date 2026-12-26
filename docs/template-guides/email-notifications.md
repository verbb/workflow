# Email Notifications
Workflow has a number of email notifications, sent off at different events. Craft provides an easy way to manage these notifications, directly in the control panel, through System Messages. These templates are edited in the control panel, and can be different for each language your sites use (for multi-site Craft sites). The added bonus is that you can use specific variables in your templates.

Workflow provides example email content as part of the plugin, but you of course can change these to suit your needs.

To access these, visit Utilities → System Messages.

On a multi-site install, choose a language from the menu at the top of a message when you edit it. An email's language depends on who receives it, so a submission on your French site doesn't always send the French message. Each person gets the **Language** chosen in their Craft preferences. If they haven't chosen one, emails sent from the control panel use the language of their affiliated site, or of the primary site if they don't have one. Emails sent from the front end, such as from a [front-end submission](docs:template-guides/front-end-submission), use the language of the site the form was sent to.

If you haven't edited a message in the recipient's language, the default content is sent, so make your changes in each language the menu lists. To say something different for one site, check the submission's site in the message:

```twig
{% if submission.ownerSite.handle == 'french' %}This entry is for our French site.{% endif %}
```

::: tip
When Craft’s `enableTwigSandbox` setting is on, these messages can only read the values used in the examples below, plus what Craft allows on its own elements. Print a site or user through a property such as `submission.ownerSite.name` or `review.user.name`, not on its own. You can allow more through `config/twig-sandbox.php`.
:::

## When an Editor Submits Entry for Approval

Variable | Description
--- | ---
`submission` | A [Submission](docs:reference/submission) element.
`review` | A [Review](docs:reference/review) model.
`user` | A [User](https://docs.craftcms.com/api/v5/craft-elements-user.html) element.

### Example Subject

```twig
"{{ submission.ownerTitle }}" has been submitted for approval on {{ submission.ownerSite.name }}.
```

### Example Body

```twig
Hey {{ user.friendlyName }},

{{ review.user.name }} has submitted the entry "{{ submission.ownerTitle }}" for approval on {{ submission.ownerSite.name }}.

{% if review.notes %}{{ review.roleName }} Notes: "{{ review.notes|raw }}"

{% endif %}To review it please log into your control panel.

{{ submission.ownerCpUrl|raw }}
```

## When a Reviewer Approves or Rejects an Editor Submission

Variable | Description
--- | ---
`submission` | A [Submission](docs:reference/submission) element.
`review` | A [Review](docs:reference/review) model.
`user` | A [User](https://docs.craftcms.com/api/v5/craft-elements-user.html) element.

### Example Subject

```twig
Your submission for "{{ submission.ownerTitle }}" has been {{ review.status }} on {{ submission.ownerSite.name }}.
```

### Example Body

```twig
Hey {{ user.friendlyName }},

Your submission for {{ submission.ownerTitle }} has been {{ review.status }} {{ review.dateCreated | date }} on {{ submission.ownerSite.name }}.

{% if review.notes %}{{ review.roleName }} Notes: "{{ review.notes|raw }}"

{% endif %}View your submission by logging into your control panel.

{{ submission.ownerCpUrl|raw }}
```

## When a Publisher Approves or Rejects an Editor Submission

Variable | Description
--- | ---
`submission` | A [Submission](docs:reference/submission) element.
`review` | A [Review](docs:reference/review) model.
`user` | A [User](https://docs.craftcms.com/api/v5/craft-elements-user.html) element.

### Example Subject

```twig
Your submission for "{{ submission.ownerTitle }}" has been {{ review.status }} on {{ submission.ownerSite.name }}.
```

### Example Body

```twig
Hey {{ user.friendlyName }},

Your submission for {{ submission.ownerTitle }} has been {{ review.status }} {{ review.dateCreated | date }} on {{ submission.ownerSite.name }}.

{% if review.notes %}{{ review.roleName }} Notes: "{{ review.notes|raw }}"

{% endif %}View your submission by logging into your control panel.

{{ submission.ownerCpUrl|raw }}
```
