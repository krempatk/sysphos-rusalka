/**
 * Initializes auto-submit functionality for a form.
 * The form must have the class 'form-autosubmit'.
 *
 * - Submits on select change.
 * - Submits on text input after a 500ms delay (debounce).
 * - Shows a spinner and disables inputs during the AJAX request for visual feedback.
 *
 * @param {string} formSelector The CSS selector for the form to be initialized.
 */
function initializeFormAutosubmit(formSelector) {
    const $form = $(formSelector);
    if (!$form.length) return;

    // The submit button is used to trigger the form submission programmatically.
    // It can be hidden via CSS.
    const $submitButton = $form.find('input[type=submit][name=send]');
    if (!$submitButton.length) {
        console.warn('Form-autosubmit: Submit button with name "send" not found in form:', formSelector);
        return;
    }

    $form.find('select').on('change', () => $submitButton.click());

    let timeoutId;
    $form.find('input[type=text]').on('input', () => {
        clearTimeout(timeoutId);
        timeoutId = setTimeout(() => $submitButton.click(), 500);
    });

    // Register a Nette AJAX extension for visual feedback.
    // A unique name is created to avoid conflicts if used multiple times on a page.
    const extensionName = 'formAutosubmitFeedback-' + formSelector.replace(/[^a-zA-Z0-9]/g, '');
    $.nette.ext(extensionName, {
        before: (xhr, settings) => {
            if (settings.nette && settings.nette.form && settings.nette.form[0] === $form[0]) {
                $form.find('.spinner-border').removeClass('d-none');
            }
        },
        complete: (xhr, status, settings) => {
            if (settings.nette && settings.nette.form && settings.nette.form[0] === $form[0]) {
                $form.find('.spinner-border').addClass('d-none');
            }
        }
    });
}