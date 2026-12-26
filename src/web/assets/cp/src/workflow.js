// ==========================================================================

// Workflow Plugin for Craft CMS
// Author: Verbb - https://verbb.io/

// ==========================================================================

if (typeof Craft.Workflow === typeof undefined) {
    Craft.Workflow = {};
}

(function($) {

// This file is only loaded once per page, so listen for links in slideouts opened later as well
$(document).on('click', '[data-workflow-view-changes]', function(e) {
    e.preventDefault();

    new Craft.Workflow.ViewChangesModal($(this).data('review-id'));
});

// Craft keeps the inputs a button adds to a slideout's form. If the action is refused, the slideout stays open and the next
// autosave or save would repeat it.
function getActionInputs(editor) {
    if (editor.isFullPage) {
        return $();
    }

    var names = ['workflow-action', 'action', 'redirect', 'dropProvisional'].map(function(name) {
        return editor.namespaceInputName(name);
    });
    var $inputs = editor.$container.children('input[type="hidden"]').not('.action-input').filter(function() {
        return names.indexOf(this.name) !== -1;
    });

    // Only when one of our own buttons was used
    return $inputs.filter('[name="' + names[0] + '"]').length ? $inputs : $();
}

Garnish.on(Craft.ElementEditor, 'beforeSubmit', function(e) {
    var $inputs = getActionInputs(e.target);

    // Craft reads the form right after this event
    setTimeout(function() {
        $inputs.remove();
    }, 0);
});

// Choosing a button again while Craft is still submitting adds another set. Craft before 5.2 doesn't have this event.
Garnish.on(Craft.ElementEditor, 'afterSubmit', function(e) {
    getActionInputs(e.target).remove();
});

// Craft only marks a link as opened or closed with a class, so pass that on to screen readers
$(document).on('click keydown keyup', '.workflow-pane a.fieldtoggle', function() {
    $(this).attr('aria-expanded', $(this).hasClass('expanded') ? 'true' : 'false');
});

// Craft's Preview has the entry's fields in a form of its own, without the sidebar. When its button is used, send what the panel on
// the page behind it holds, so notes aren't lost and a decision made since that page was loaded is still noticed. Craft reads the
// form right after both of these events, the second time to ask why the button was refused.
Garnish.on(Craft.ElementEditor, 'beforeSubmit afterSubmit', function(e) {
    var editor = e.target;
    var page = $('#main-form').data('elementEditor');

    if (!page || editor === page || editor.slideout || !page.isPreviewActive() || editor.settings.draftId !== page.settings.draftId) {
        return;
    }

    var $inputs = $();

    ['submissionId', 'workflowReviewId', 'workflowNotes'].forEach(function(name) {
        var $panelInput = page.$container.find('.workflow-pane [name="' + name + '"]').last();

        if ($panelInput.length) {
            $inputs = $inputs.add($('<input>', { type: 'hidden', name: editor.namespaceInputName(name) }).val($panelInput.val()));
        }
    });

    $inputs.appendTo(editor.$container);

    // If they stayed, Craft would autosave the draft because of them, or make a new one if the entry has gone live.
    setTimeout(function() {
        $inputs.remove();
    }, 0);
});

Craft.Workflow.ViewChangesModal = Garnish.Modal.extend({
    init: function(reviewId) {
        this.reviewId = reviewId;

        var $container = $('<div class="modal workflow-review-compare-modal"></div>').appendTo(Garnish.$bod),
            $body = $('<div class="body"><div class="spinner big"></div></div>').appendTo($container),
            $footer = $('<div class="footer"/>').appendTo($container);

        this.base($container, this.settings);

        this.$buttons = $('<div class="buttons right"/>').appendTo($footer);
        this.$cancelBtn = $('<div class="btn">' + Craft.t('workflow', 'Close') + '</div>').appendTo(this.$buttons);
        this.$body = $body;

        this.addListener(this.$cancelBtn, 'activate', 'onFadeOut');
    },

    onFadeIn: function() {
        var data = {
            reviewId: this.reviewId,
        };

        Craft.sendActionRequest('POST', 'workflow/reviews/get-compare-modal-body', { data })
            .then((response) => {
                this.$body.html(response.data.html);

                Craft.appendHeadHtml(response.data.headHtml);
                Craft.appendBodyHtml(response.data.footHtml);

                Craft.initUiElements(this.$body);
            });
        this.base();
    },

    onFadeOut: function() {
        this.hide();
        this.destroy();
        this.$shade.remove();
        this.$container.remove();

        this.removeListener(this.$cancelBtn, 'click');
    },

    show: function() {
        this.base();
    }
});

})(jQuery);
