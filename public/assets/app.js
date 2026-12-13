/*
 * AI Contribution: 36%
 * Independent Contribution: 64%
 *
 * AI-assisted sections:
 * - Suggestions for the small menu, dropdown and drag-and-drop handlers.
 *
 * Independently developed:
 * - The decision to use plain vanilla JavaScript with no CDN or framework.
 * - Which interactions the interface needs and how each one behaves.
 */

'use strict';

document.documentElement.classList.add('js');

const menuButton = document.querySelector('.menu-toggle');
const menu = document.getElementById('public-nav');
if (menuButton && menu) {
    const closeMenu = () => {
        menuButton.setAttribute('aria-expanded', 'false');
        menu.classList.remove('is-open');
    };
    menuButton.addEventListener('click', () => {
        const open = menuButton.getAttribute('aria-expanded') !== 'true';
        menuButton.setAttribute('aria-expanded', String(open));
        menu.classList.toggle('is-open', open);
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && menuButton.getAttribute('aria-expanded') === 'true') {
            closeMenu();
            menuButton.focus();
        }
    });
}

for (const button of document.querySelectorAll('[data-print]')) {
    button.addEventListener('click', () => window.print());
}
for (const button of document.querySelectorAll('[data-confirm]')) {
    button.addEventListener('click', event => {
        if (!window.confirm(button.dataset.confirm)) event.preventDefault();
    });
}

const postForms = [...document.querySelectorAll('form[method]')]
    .filter(form => form.method.toLowerCase() === 'post');

for (const form of postForms) {
    const confirmations = [
        ['password', 'password_confirm'],
        ['new_password', 'confirm_password'],
    ].map(([passwordName, confirmationName]) => [
        form.elements.namedItem(passwordName),
        form.elements.namedItem(confirmationName),
    ]).filter(([password, confirmation]) => password && confirmation);

    for (const [password, confirmation] of confirmations) {
        const validate = () => {
            confirmation.setCustomValidity(confirmation.value === password.value ? '' : 'Passwords do not match.');
        };
        password.addEventListener('input', validate);
        confirmation.addEventListener('input', validate);
    }

    form.addEventListener('submit', event => {
        for (const [, confirmation] of confirmations) {
            if (!confirmation.checkValidity()) {
                event.preventDefault();
                confirmation.reportValidity();
                return;
            }
        }
        if (form.dataset.submitting === 'true') {
            event.preventDefault();
            return;
        }
        form.dataset.submitting = 'true';
        const button = event.submitter || form.querySelector('button[type="submit"], button:not([type])');
        if (button) {
            const label = button.querySelector('[data-submit-label]');
            button.dataset.originalLabel = label ? label.textContent : button.textContent;
            button.setAttribute('aria-disabled', 'true');
            button.classList.add('is-pending');
            if (label) label.textContent = form.dataset.pending || 'Please wait...';
            else button.textContent = form.dataset.pending || 'Please wait...';
        }
    });
}

for (const button of document.querySelectorAll('[data-password-toggle]')) {
    const input = button.parentElement.querySelector('input');
    if (!input) continue;
    button.addEventListener('click', () => {
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        if (button.hasAttribute('data-password-toggle-icon')) {
            button.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        } else {
            button.textContent = show ? 'Hide' : 'Show';
        }
        button.setAttribute('aria-pressed', String(show));
    });
}

for (const input of document.querySelectorAll('[data-strength-target]')) {
    const meter = document.getElementById(input.dataset.strengthTarget);
    if (!meter) continue;
    const hint = meter.querySelector('small');
    if (!hint) continue;
    const hintText = hint.querySelector('[data-password-hint-text]') || hint;
    const defaultLabel = hintText.textContent.trim();
    const update = () => {
        const value = input.value;
        const checks = [
            value.length >= 8,
            /[A-Z]/.test(value),
            /[a-z]/.test(value),
            /[0-9]/.test(value),
            /[^A-Za-z0-9\s]/.test(value),
        ];
        const score = checks.filter(Boolean).length;
        meter.classList.remove('score-0', 'score-1', 'score-2', 'score-3', 'score-4', 'score-5');
        meter.classList.add(`score-${score}`);
        const labels = [defaultLabel, 'Weak', 'Fair', 'Good', 'Strong', 'Very strong'];
        hintText.textContent = labels[score];
    };
    input.addEventListener('input', update);
    update();
}

for (const upload of document.querySelectorAll('[data-document-upload]')) {
    const input = upload.querySelector('input[type="file"]');
    const label = upload.querySelector('.document-upload-label');
    const title = upload.querySelector('[data-document-upload-title]');
    const subtitle = upload.querySelector('[data-document-upload-subtitle]');
    const error = upload.querySelector('[data-document-upload-error]');
    if (!input || !label || !title || !subtitle || !error) continue;

    const allowedTypes = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
    const maxFileSize = 5 * 1024 * 1024;
    const defaultTitle = title.textContent;
    const defaultSubtitle = subtitle.textContent;
    let dragDepth = 0;

    const reset = message => {
        input.setCustomValidity(message);
        error.textContent = message;
        error.hidden = message === '';
        upload.classList.remove('is-selected');
        title.textContent = defaultTitle;
        subtitle.textContent = defaultSubtitle;
    };

    const validate = file => {
        if (!file) {
            reset('');
            return true;
        }
        if (!allowedTypes.includes(file.type)) {
            input.value = '';
            reset('Unsupported file type. Choose a JPEG, PNG, WebP or PDF document.');
            return false;
        }
        if (file.size > maxFileSize) {
            input.value = '';
            reset('File is too large. Choose a document up to 5 MB.');
            return false;
        }
        input.setCustomValidity('');
        error.textContent = '';
        error.hidden = true;
        upload.classList.add('is-selected');
        title.textContent = file.name;
        subtitle.textContent = 'Selected · Choose another file to replace';
        return true;
    };

    input.addEventListener('change', () => validate(input.files[0]));
    for (const eventName of ['dragenter', 'dragover']) {
        label.addEventListener(eventName, event => {
            event.preventDefault();
            if (eventName === 'dragenter') dragDepth += 1;
            upload.classList.add('is-dragover');
        });
    }
    label.addEventListener('dragleave', () => {
        dragDepth = Math.max(0, dragDepth - 1);
        if (dragDepth === 0) upload.classList.remove('is-dragover');
    });
    label.addEventListener('drop', event => {
        event.preventDefault();
        dragDepth = 0;
        upload.classList.remove('is-dragover');
        const file = event.dataTransfer?.files?.[0];
        if (!file) return;
        try {
            const transfer = new DataTransfer();
            transfer.items.add(file);
            input.files = transfer.files;
        } catch {
            reset('Drag and drop is not supported in this browser. Choose a file instead.');
            return;
        }
        validate(file);
    });
}

window.addEventListener('pageshow', () => {
    for (const form of postForms) {
        delete form.dataset.submitting;
        for (const button of form.querySelectorAll('button[data-original-label]')) {
            const label = button.querySelector('[data-submit-label]');
            button.removeAttribute('aria-disabled');
            button.classList.remove('is-pending');
            if (label) label.textContent = button.dataset.originalLabel;
            else button.textContent = button.dataset.originalLabel;
            delete button.dataset.originalLabel;
        }
    }
});
