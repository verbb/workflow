const {test, expect} = require('playwright/test');
const {request, login, draft} = require('./helpers.cjs');

async function openDraft(page, fixture, user) {
    await login(page, user);
    const url = new URL(fixture.cpUrl);
    await page.goto(url.pathname + url.search);
}

async function approve(page) {
    await page.locator('.workflow-submission-footer').getByRole('button', {name: 'Actions', exact: true}).click();
    await page.getByRole('button', {name: 'Approve and Publish', exact: true}).click();
}

const inspect = fixture => request({target: fixture.target});

function resubmit(fixture) {
    const {id, reviewId} = fixture.submission;
    const rejected = request({route: 'elements/save-draft', user: 'publisher', target: fixture.target, body: {submissionId: id, workflowReviewId: reviewId, 'workflow-action': 'reject-submission'}});
    const result = request({route: 'elements/save-draft', user: 'editor', target: fixture.target, body: {submissionId: id, workflowReviewId: rejected.submission.reviewId, 'workflow-action': 'save-submission', fields: {summary: 'Corrected submission'}}});
    expect(result.submission.reviewCount).toBe(3);
}

async function openSlideout(page, fixture) {
    await page.getByRole('searchbox').or(page.getByRole('textbox', {name: 'Search', exact: true})).first().fill(fixture.entry.title);
    const row = page.locator(`tr[data-id="${fixture.target.elementId}"]`);
    await row.locator('td').nth(1).dblclick();
    const slideout = page.locator('.slideout:visible').last();
    // Craft tucks the sidebar away in narrower windows.
    const sidebarBtn = slideout.getByRole('button', {name: /^(Show|Hide) sidebar$/});
    await expect(sidebarBtn).toBeVisible();
    const showBtn = slideout.getByRole('button', {name: 'Show sidebar', exact: true});
    if (await showBtn.isVisible()) await showBtn.click();
    await expect(slideout.locator('.workflow-pane, .workflow-submission').first()).toBeVisible();
    return slideout;
}

async function openDraftsIndex(page) {
    await page.goto('/admin/content/entries/articles');
    await page.locator('.statusmenubtn:visible').click();
    await page.locator('.menu:visible').getByText('Drafts', {exact: true}).click();
}

test('editor submits and revokes a draft through the sidebar', async ({page}) => {
    const fixture = draft();
    await openDraft(page, fixture, 'editor');
    await page.getByRole('textbox', {name: 'Summary Required', exact: true}).fill('Browser-reviewed content');
    await page.getByPlaceholder('Notes about your submission', {exact: true}).fill('Ready for review');
    await page.getByText('Save draft and submit for review', {exact: true}).click();
    await expect(page.getByText('Awaiting approval', {exact: true})).toBeVisible();
    await expect(page.getByRole('button', {name: 'Save draft', exact: true})).toBeHidden();
    expect(inspect(fixture).submission.pending).toBe(true);
    await page.getByText('Revoke submission', {exact: true}).click();
    await expect(page.getByText('Save draft and submit for review', {exact: true})).toBeVisible();
    const result = inspect(fixture);
    expect(result.submission.status).toBe('revoked');
    expect(result.entry.summary).toBe('Browser-reviewed content');
});

test('viewing a submitted draft in a slideout leaves the entries index alone', async ({page}) => {
    const fixture = draft(true);
    await login(page, 'canonicalEditor');
    await openDraftsIndex(page);
    const newEntry = page.locator('#action-buttons .btn.submit').first();
    await expect(newEntry).toBeVisible();
    const slideout = await openSlideout(page, fixture);
    await slideout.getByRole('button', {name: 'Cancel', exact: true}).or(slideout.getByRole('button', {name: 'Close', exact: true})).first().click();
    await expect(slideout).toBeHidden();
    await expect(newEntry).toBeVisible();
});

test('publisher approves through the Workflow action menu', async ({page}) => {
    const fixture = draft(true);
    await openDraft(page, fixture, 'publisher');
    await page.getByPlaceholder('Notes about your response', {exact: true}).fill('Reviewed in browser');
    await approve(page);
    await expect.poll(() => inspect(fixture).submission.complete).toBe(true);
    const result = inspect(fixture);
    expect(result.canonical.summary).toBe('Revised summary');
    expect(result.submission.reviewCount).toBe(2);
    expect(result.draftExists).toBe(false);
});

test('View changes opens in every slideout on the same page', async ({page}) => {
    const fixtures = [1, 2].map(() => {
        const fixture = draft(true);
        resubmit(fixture);
        return inspect(fixture);
    });
    await login(page, 'publisher');
    await openDraftsIndex(page);
    for (const fixture of fixtures) {
        const slideout = await openSlideout(page, fixture);
        // The link sits in a collapsed part of the history, which isn't what's being tested.
        await slideout.locator('[data-workflow-view-changes]').first().dispatchEvent('click');
        const modal = page.locator('.workflow-review-compare-modal:visible');
        await expect(modal.locator('.workflow-compare-review-content')).toBeVisible();
        await modal.getByText('Close', {exact: true}).click();
        await expect(modal).toBeHidden();
        await slideout.getByRole('button', {name: 'Cancel', exact: true}).or(slideout.getByRole('button', {name: 'Close', exact: true})).first().click();
        await expect(slideout).toBeHidden();
    }
});

test('View changes can be reached and opened with the keyboard', async ({page}) => {
    const fixture = draft(true);
    resubmit(fixture);
    await openDraft(page, fixture, 'editor');
    const history = page.locator('.workflow-history', {has: page.locator('[data-workflow-view-changes]')}).first();
    await history.locator('.fieldtoggle').focus();
    await page.keyboard.press('Enter');
    await page.keyboard.press('Tab');
    await expect(history.locator('[data-workflow-view-changes]')).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page.locator('.workflow-review-compare-modal:visible .workflow-compare-review-content')).toBeVisible();
});

test('required publisher notes are enforced before publishing', async ({page}) => {
    const fixture = draft(true);
    request({persistNotesRequirement: true});
    try {
        await openDraft(page, fixture, 'publisher');
        await approve(page);
        await expect(page.getByText('Error: Notes are required', {exact: true}).first()).toBeVisible();
        expect(inspect(fixture).submission.pending).toBe(true);
        await page.getByPlaceholder('Notes about your response (required)', {exact: true}).fill('Required response');
        await approve(page);
        await expect.poll(() => inspect(fixture).submission.complete).toBe(true);
    } finally {
        request({persistNotesRequirement: false});
    }
});

test('native Apply draft completes the pending Workflow submission', async ({page}) => {
    const fixture = draft(true);
    await openDraft(page, fixture, 'publisher');
    page.on('dialog', dialog => dialog.accept());
    await page.getByRole('button', {name: 'Apply draft', exact: true}).click();
    await expect.poll(() => inspect(fixture).submission.complete).toBe(true);
    expect(inspect(fixture).submission.reviewCount).toBe(2);
});

test('editor can delete a submitted draft from its page', async ({page}) => {
    const fixture = draft(true);
    await openDraft(page, fixture, 'editor');
    page.on('dialog', dialog => dialog.accept());
    await page.locator('#action-btn').click();
    await page.getByRole('button', {name: 'Delete draft', exact: true}).click();
    await expect.poll(() => inspect(fixture).draftExists).toBe(false);
});

test('another editor can copy a submitted draft to a new entry', async ({page}) => {
    const fixture = draft(true);
    await openDraft(page, fixture, 'editorTwo');
    const url = page.url();
    await page.getByRole('button', {name: 'Save as a new entry', exact: true}).click();
    await page.waitForURL(newUrl => newUrl.href !== url && newUrl.searchParams.has('draftId'));
    await expect(page.locator('[name="fields[summary]"]')).toHaveValue(fixture.entry.summary);
    const result = inspect(fixture);
    expect(result.submission.pending).toBe(true);
    expect(result.draftExists).toBe(true);
    expect(result.entry.summary).toBe(fixture.entry.summary);
});

for (const key of ['Enter', 'Space']) {
    test(`editor revokes a submission by pressing ${key}`, async ({page}) => {
        const fixture = draft(true);
        await openDraft(page, fixture, 'editor');
        await page.getByText('Revoke submission', {exact: true}).focus();
        await page.keyboard.press(key);
        await expect.poll(() => inspect(fixture).submission.status).toBe('revoked');
    });
}

for (const shortcut of ['ControlOrMeta+s', 'ControlOrMeta+Shift+s']) {
    test(`editor can still revoke a new entry after a blocked ${shortcut}`, async ({page}) => {
        // Craft autosaves drafts of live entries, and only submits the page for new ones.
        const created = request({route: 'entries/create', user: 'editor'});
        const fixture = request({route: 'elements/save-draft', user: 'editor', target: created.target, body: {'workflow-action': 'save-submission', title: 'New article', fields: {summary: 'Submitted content'}}});
        await openDraft(page, fixture, 'editor');
        await page.keyboard.press(shortcut);
        await page.getByText('Revoke submission', {exact: true}).click();
        await expect.poll(() => inspect(fixture).submission.status).toBe('revoked');
        await expect(page.locator('#title')).toHaveValue('New article');
    });
}

test('submitter can still revoke after a blocked Apply draft', async ({page}) => {
    const created = request({fixture: 'draft', author: 'canonicalEditor'});
    const fixture = request({route: 'elements/save-draft', user: 'canonicalEditor', target: created.target, body: {'workflow-action': 'save-submission', enabled: true, enabledForSite: true}});
    await openDraft(page, fixture, 'canonicalEditor');
    page.on('dialog', dialog => dialog.accept());
    await page.getByRole('button', {name: 'Apply draft', exact: true}).click();
    await page.getByText('Revoke submission', {exact: true}).click();
    await expect(page.getByText('Save draft and submit for review', {exact: true})).toBeVisible();
    const result = inspect(fixture);
    expect(result.submission.status).toBe('revoked');
    expect(result.draftExists).toBe(true);
});

test('Craft can renew the session more than once on a submitted draft', async ({page}) => {
    const fixture = draft(true);
    await openDraft(page, fixture, 'editor');
    for (let i = 0; i < 2; i++) {
        await page.evaluate(() => (Craft.authManager ?? Craft.cp.authManager).showLogoutWarningModal());
        await page.locator('#logoutwarningmodal button[type=submit]').click();
        await expect(page.locator('#logoutwarningmodal')).toBeHidden();
        await expect(page.locator('.logoutwarningmodalshade')).toBeHidden();
    }
});

test('front-end HTML form submits with real login and CSRF validation', async ({page}) => {
    await login(page, 'editor');
    await page.goto('/');
    const title = `Browser submission ${Date.now()}`;
    await page.getByRole('textbox', {name: 'Title', exact: true}).fill(title);
    await page.getByRole('textbox', {name: 'Summary', exact: true}).fill('Front-end browser content');
    await page.getByRole('button', {name: 'Submit for review', exact: true}).click();
    await expect(page.getByRole('heading', {name: 'Submission received'})).toBeVisible();
    const result = request({findTitle: title});
    expect(result.submission.pending).toBe(true);
    expect(result.submission.reviewCount).toBe(1);
    expect(result.entry.summary).toBe('Front-end browser content');
});

test('canonical editing creates a private provisional autosave', async ({page}) => {
    const fixture = request({fixture: 'canonical', author: 'canonicalEditor'});
    await openDraft(page, fixture, 'canonicalEditor');
    const autosave = page.waitForResponse(response => response.request().method() === 'POST' && decodeURIComponent(response.url()).includes('elements/save-draft'));
    await page.getByRole('textbox', {name: 'Summary Required', exact: true}).fill('Private browser autosave');
    await page.getByRole('heading', {level: 1}).click();
    await autosave;
    const privateDraft = request({findProvisionalOf: fixture.target.canonicalId, user: 'canonicalEditor'});
    expect(privateDraft.entry.provisional).toBe(true);
    expect(privateDraft.entry.summary).toBe('Private browser autosave');
    expect(privateDraft.canonical.summary).toBe('Original summary');
    expect(privateDraft.submissionCount).toBe(0);
});

test('a suspended publisher cannot approve from an already open editor', async ({page}) => {
    const fixture = draft(true);
    await openDraft(page, fixture, 'publisher');
    const changed = request({mutateUsers: {publisher: {suspended: true}}});
    try {
        const decision = page.waitForResponse(response => response.request().method() === 'POST' && (response.request().postData() || '').includes('approve-submission'));
        await approve(page);
        const response = await decision;
        expect([302, 401, 403]).toContain(response.status());
        const result = request({target: fixture.target, user: 'admin'});
        expect(result.submission.pending).toBe(true);
        expect(result.submission.reviewCount).toBe(1);
        expect(result.canonical.summary).toBe('Original summary');
    } finally {
        request({mutateUsers: changed.restoreUsers, user: 'admin'});
    }
});

for (const twice of [false, true]) {
    test(`a refused submission in a slideout is not sent again by autosave${twice ? ' after choosing the button twice' : ''}`, async ({page}) => {
        const fixture = draft();
        await login(page, 'editor');
        await openDraftsIndex(page);
        const slideout = await openSlideout(page, fixture);
        const summary = slideout.getByRole('textbox', {name: 'Summary Required', exact: true});
        await summary.fill('');
        const submit = slideout.getByText('Save draft and submit for review', {exact: true});
        await (twice ? submit.dblclick() : submit.click());
        await expect(slideout.getByText('Summary cannot be blank.').first()).toBeVisible();
        const autosave = page.waitForResponse(response => response.url().includes('save-draft') && response.ok());
        await summary.fill('Corrected summary');
        await autosave;
        const result = inspect(fixture);
        expect(result.submission).toBeFalsy();
        expect(result.entry.summary).toBe('Corrected summary');
    });
}
