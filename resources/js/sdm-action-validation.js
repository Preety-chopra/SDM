const validationMessages = new WeakMap();

const clearValidation = (field) => {
    const message = validationMessages.get(field);
    if (message && (field.validationMessage === message || field.willValidate === false)) field.setCustomValidity('');
    validationMessages.delete(field);
};

const invalidate = (field, message) => {
    if (field.validationMessage) return;
    field.setCustomValidity(message);
    validationMessages.set(field, message);
};

const validateUpload = (field) => {
    const files = Array.from(field.files || []);
    const maximum = Number(field.dataset.maxFiles);
    const existing = Number(field.dataset.existingAttachments || 0);
    const maxSize = Number(field.dataset.maxFileSize);
    const accepted = (field.accept || '').toLowerCase().split(',').map((type) => type.trim()).filter(Boolean);

    if (field.dataset.maxFiles !== undefined && files.length + existing > maximum) {
        invalidate(field, `Select no more than ${maximum} files, including existing attachments.`);
    } else if (maxSize && files.some((file) => file.size > maxSize)) {
        invalidate(field, `Each file must be ${maxSize / 1048576} MB or smaller.`);
    } else if (accepted.length && files.some((file) => !accepted.some((type) => (
        type.startsWith('.') ? file.name.toLowerCase().endsWith(type)
            : type.endsWith('/*') ? file.type?.startsWith(type.slice(0, -1)) : file.type === type
    )))) {
        invalidate(field, `Select a supported file type: ${field.accept}.`);
    }
};

export const showSdmValidationError = (form, message, field = null) => {
    form.dispatchEvent(new CustomEvent('sdm-validation-error', {
        bubbles: true, detail: { messages: [message], field },
    }));
};

const validatePreparedSdmAction = (form, action, allowIncomplete) => {
    const fields = Array.from(form.elements || []);
    for (const field of form.querySelectorAll?.('[data-required-actions]') || []) {
        field.required = field.dataset.requiredActions.split(/\s+/).includes(action);
    }

    for (const field of fields) {
        if (typeof field.setCustomValidity !== 'function') continue;
        clearValidation(field);
        if (field.disabled || field.matches?.(':disabled')) continue;

        if (field.dataset?.requiredActions !== undefined && !field.required && field.value === '') {
            field.setCustomValidity('');
        }

        if (field.dataset?.requiredWith) {
            const other = form.elements.namedItem(field.dataset.requiredWith);
            field.required = Boolean(other && !other.disabled && String(other.value).trim());
        }

        if (field.required && ['text', 'textarea', 'search', 'email', 'tel', 'url', 'hidden'].includes(field.type)
            && !String(field.value).trim()) {
            invalidate(field, 'Enter a value; spaces alone are not accepted.');
        }

        const employee = field.type === 'text' ? field.closest?.('[data-employee-autocomplete]') : null;
        if (employee && field.value.trim()) {
            const candidates = JSON.parse(employee.dataset.candidates || '[]');
            if (!candidates.some((candidate) => candidate.employee_number === field.value.trim())) {
                invalidate(field, 'Select an eligible active employee from the suggestions.');
            }
        }
        if (field.type === 'file') validateUpload(field);
        if (field.dataset?.integer === 'true' && field.value !== ''
            && !/^[+-]?(?:0|[1-9]\d*)$/.test(field.value)) {
            invalidate(field, 'Enter a whole number without decimals or exponent notation.');
        }
        if (field.value !== '' && (field.dataset?.min !== undefined || field.dataset?.wholeRupees === 'true')) {
            const amount = Number(field.value);
            if (!Number.isFinite(amount)) {
                invalidate(field, 'Enter a numeric value.');
            } else if (field.dataset.min !== undefined && amount < Number(field.dataset.min)) {
                invalidate(field, `The value must be at least ${field.dataset.min}.`);
            } else if (field.dataset.wholeRupees === 'true' && !Number.isInteger(amount)) {
                invalidate(field, 'Enter the amount in whole rupees.');
            }
        }
        if (field.value !== '' && field.dataset?.equals !== undefined
            && Number(field.value) !== Number(field.dataset.equals)) {
            invalidate(field, 'The amount must match the approved amount.');
        }
        if (field.dataset?.shiftStart && field.value) {
            const start = form.elements.namedItem(field.dataset.shiftStart)?.value;
            const end = form.elements.namedItem(field.dataset.shiftEnd)?.value;
            if (start && end && !(start <= end
                ? field.value >= start && field.value <= end
                : field.value >= start || field.value <= end)) {
                invalidate(field, 'Actual reporting time must be between the shift start and end times.');
            }
        }
    }

    if (!form.reportValidity()) return false;

    const derivedError = fields.find((field) => field.willValidate === false && validationMessages.has(field));
    if (derivedError) {
        showSdmValidationError(form, `${derivedError.name}: ${validationMessages.get(derivedError)}`,
            derivedError.type === 'hidden' ? form.querySelector('[data-add-assessment-clause]') : derivedError);
        return false;
    }

    for (const [attribute, name, message, focus] of [
        ['sdmRequiresSelection', 'memo_ids[]', 'Select at least one SDM before continuing.', '[type="submit"]'],
        ['sdmRequiresDeficiencies', 'deficiencies[]', 'Select at least one deficiency before continuing.', '#deficiencies-control'],
    ]) {
        if (form.dataset?.[attribute] === 'true'
            && !(allowIncomplete && attribute === 'sdmRequiresDeficiencies')
            && !fields.some((field) => field.name === name && (field.checked || (attribute === 'sdmRequiresSelection' && field.type === 'hidden' && field.value))
                && !field.disabled && !field.matches?.(':disabled'))) {
            showSdmValidationError(form, message, form.querySelector(focus));
            return false;
        }
    }

    if (action === 'forward' && form.dataset?.sdmRequiresAssessment === 'true'
        && !form.querySelector('input[name^="items["][name$="[contract_penalty_clause_id]"]:not(:disabled)')) {
        showSdmValidationError(form, 'Select at least one contractual clause before forwarding.',
            form.querySelector('[data-add-assessment-clause]'));
        return false;
    }

    return true;
};

export const validateSdmAction = (form, action = '', { allowIncomplete = false } = {}) => {
    const requirements = new Map();
    if (allowIncomplete) {
        const optionalFields = JSON.parse(form.dataset?.sdmDraftOptionalFields || '[]');
        for (const field of Array.from(form.elements || [])) {
            if (optionalFields.includes(field.name)) {
                requirements.set(field, field.required);
                field.required = false;
            }
        }
    }
    try {
        return validatePreparedSdmAction(form, action, allowIncomplete);
    } finally {
        for (const [field, required] of requirements) field.required = required;
    }
};

export const installSdmActionValidation = (root = document) => {
    const isSdmForm = (form) => form?.tagName === 'FORM' && form.method.toLowerCase() !== 'get'
        && (form.dataset.sdmValidate === 'true'
            || /\/sdm-memos(?:\/|$)/.test(new URL(form.getAttribute?.('action') || form.action, root.baseURI).pathname));

    // Run conditional checks before native validation, including for keyboard submissions.
    // Without JavaScript the forms retain their normal browser validation.
    for (const form of root.querySelectorAll('form')) {
        if (isSdmForm(form)) form.noValidate = true;
    }

    root.addEventListener('submit', (event) => {
        const form = event.target;
        if (!isSdmForm(form)) return;
        const action = event.submitter?.name === 'action' ? event.submitter.value
            : form.elements.namedItem?.('action')?.value || event.submitter?.value || '';
        const allowIncomplete = Boolean(event.submitter?.formNoValidate && action !== 'verify');
        if (!validateSdmAction(form, action, { allowIncomplete })) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);

    for (const eventName of ['input', 'change']) {
        root.addEventListener(eventName, (event) => clearValidation(event.target), true);
    }
};
