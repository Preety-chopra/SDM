import { validateSdmAction } from './sdm-action-validation.js';

const parseJsonArray = (value) => {
    try {
        const parsed = JSON.parse(value || '[]');

        return Array.isArray(parsed) ? parsed : [];
    } catch {
        return [];
    }
};

const controlsFor = (control) => {
    if (!control) {
        return [];
    }

    if (typeof control.length === 'number' && !control.tagName) {
        return Array.from(control);
    }

    return [control];
};

const controlValue = (control) => {
    if (control.type === 'checkbox' || control.type === 'radio') {
        if (!control.checked) {
            return '';
        }

        return control.dataset.previewValue || control.labels?.[0]?.textContent?.trim() || control.value;
    }

    if (control.dataset?.previewValue) {
        return control.dataset.previewValue.trim();
    }

    if (control.type === 'select-one') {
        return control.selectedOptions?.[0]?.textContent?.trim() || control.value;
    }

    return String(control.value ?? '').trim();
};

export const createSdmConfirmation = (modalName = 'sdm-action-confirmation') => ({
    sdmPreview: [],
    pendingForm: null,
    pendingSubmitter: null,
    confirmationApproved: false,
    isSubmitting: false,

    get isCancellationRequest() {
        return this.pendingSubmitter?.value === 'request_cancellation';
    },

    requestSdmConfirmation(event) {
        const submitter = event.submitter;

        if (!submitter || submitter.dataset.sdmConfirm === undefined || this.confirmationApproved) {
            return;
        }

        event.preventDefault();

        if (!validateSdmAction(event.currentTarget, submitter.value)) {
            return;
        }

        this.pendingForm = event.currentTarget;
        this.pendingSubmitter = submitter;
        this.sdmPreview = this.buildSdmPreview(event.currentTarget, submitter);
        this.$dispatch('open-modal', modalName);
    },

    cancelSdmConfirmation() {
        if (this.isSubmitting) {
            return;
        }

        this.pendingForm = null;
        this.pendingSubmitter = null;
        this.sdmPreview = [];
        this.$dispatch('close-modal', modalName);
    },

    confirmSdmAction() {
        if (this.isSubmitting || !this.pendingForm || !this.pendingSubmitter) {
            return;
        }

        if (this.isCancellationRequest) {
            const remarks = this.pendingForm.querySelector('#sdm-cancellation-remarks');
            remarks.value = remarks.value.trim();

            if (!remarks.reportValidity()) {
                return;
            }

            this.pendingForm.elements.namedItem('remarks').value = remarks.value;
        }

        if (!validateSdmAction(this.pendingForm, this.pendingSubmitter.value)) {
            return;
        }

        this.isSubmitting = true;
        this.confirmationApproved = true;
        this.pendingForm.requestSubmit(this.pendingSubmitter);
    },

    buildSdmPreview(form, submitter) {
        const fixedItems = parseJsonArray(form.dataset.confirmationPreview);
        const fieldItems = parseJsonArray(form.dataset.confirmationFields).flatMap((field) => {
            if (field.actions && !field.actions.includes(submitter.value)) {
                return [];
            }

            const item = { label: field.label, ...(field.highlight ? { highlight: true } : {}) };

            if (field.value) {
                return [{ ...item, value: field.value }];
            }

            const values = controlsFor(form.elements?.namedItem(field.name))
                .filter((control) => !control.disabled && control.dataset?.previewIgnore === undefined)
                .map((control) => field.optionData
                    ? control.selectedOptions?.[0]?.dataset?.[field.optionData] || ''
                    : controlValue(control))
                .filter(Boolean);

            let value = values.length ? values.join(', ') : field.emptyValue;

            if (field.format === 'rupees' && value !== undefined && value !== '' && Number.isFinite(Number(value))) {
                value = `₹${Number(value).toLocaleString('en-IN', { maximumFractionDigits: 0 })}`;
            }

            return value ? [{ ...item, value }] : [];
        });

        const preview = [
            ...(form.dataset.confirmationShowAction === 'false'
                ? []
                : [{ label: 'Action', value: submitter.dataset.confirmationAction || 'Proceed' }]),
            ...fixedItems,
            ...fieldItems,
        ].filter((item) => item.label && item.value);

        const isLineManager = form.dataset.confirmationLayout === 'line-manager';

        if (!isLineManager && form.dataset.confirmationLayout !== 'station-manager') {
            return preview;
        }

        const values = new Map(preview.map((item) => [item.label, item.value]));

        return [
            { label: 'Line', value: values.get('Line') },
            { label: 'Station', value: values.get('Station') },
            { label: isLineManager ? 'SDM Type' : 'SDM type', value: values.get('SDM type') },
            { label: 'Deficiencies', value: values.get('Deficiencies') },
            { label: isLineManager ? 'Incident Date' : 'Incident date', value: values.get('Incident date') },
            { label: 'Staff Details', value: [values.get('Staff name'), values.get('Staff employee number')].filter(Boolean).join(' / '), highlight: true },
            { label: isLineManager ? 'Forward to' : 'Forward To', value: values.get('Forward to') },
            ...(isLineManager ? [{ label: 'Total Proposed Penalty Amount', value: values.get('Proposed penalty amount') }] : []),
        ].filter((item) => item.value);
    },
});
