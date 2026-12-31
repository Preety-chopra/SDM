// Runs the production validators against controls serialized from real Blade responses.
// No application rule arrays are reproduced here; native HTML constraints come from the rendered controls.
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { validateSdmAction } from '../../../resources/js/sdm-action-validation.js';
import { createMemoAssessment } from '../../../resources/js/memo-assessment.js';
import { createCmcMemoSelection } from '../../../resources/js/cmc-memo-selection.js';
import { createBulkMemoSelection } from '../../../resources/js/bulk-memo-selection.js';

const dataset = (attributes) => Object.fromEntries(Object.entries(attributes || {})
    .filter(([name]) => name.startsWith('data-'))
    .map(([name, value]) => [name.slice(5).replace(/-([a-z])/g, (_, letter) => letter.toUpperCase()), value]));
const readValue = (payload, name) => name.replaceAll(']', '').split('[').filter(Boolean)
    .reduce((value, key) => value?.[key], payload);

const validate = ({ snapshot, payload, action, allowIncomplete = false }) => {
    const assessment = createMemoAssessment((payload.items || []).map((item) => String(item.contract_penalty_clause_id)));
    assessment.clauses = JSON.parse(snapshot.assessment?.['data-assessment-clauses'] || '{}');
    assessment.proposedTotal = payload.proposed_total ?? '';
    const selection = snapshot.selection?.['data-destinations'] ? createBulkMemoSelection() : createCmcMemoSelection();
    selection.actions = JSON.parse(snapshot.selection?.['data-actions'] || '{}');
    selection.destinations = JSON.parse(snapshot.selection?.['data-destinations'] || '{}');
    selection.action = action || snapshot.selection?.['data-initial-action'] || '';
    const scope = { ...assessment, action, isAvailable: selection.isAvailable.bind(selection),
        has: (type) => (payload.deficiencies || []).includes(type),
        serviceType: payload.service_type || '', lineCode: payload.line_code || '',
        hiddenCashAmount: payload.cash_check?.hidden_cash_amount || '', selected: payload.deficiencies || [],
    };
    const definitions = [...snapshot.fields];
    if (snapshot.deficiencyCheckbox) {
        const options = JSON.parse(snapshot.attributes['data-deficiency-options'] || '{}')[payload.service_type] || [];
        for (const option of options) definitions.push({ ...snapshot.deficiencyCheckbox, type: 'checkbox', value: option.value });
    }
    const fields = definitions.map((attributes) => {
        const name = attributes.name || '';
        const raw = attributes.id === 'sdm-cancellation-remarks' ? payload.remarks : readValue(payload, name);
        const field = {
            ...attributes, name, dataset: dataset(attributes), tagName: attributes.type === 'textarea' ? 'TEXTAREA' : 'INPUT',
            value: attributes.type === 'checkbox' || attributes.type === 'radio' ? attributes.value : String(raw ?? ''),
            required: Object.hasOwn(attributes, 'required'), disabled: Object.hasOwn(attributes, 'disabled'),
            checked: attributes.type === 'checkbox' || attributes.type === 'radio'
                ? (Array.isArray(raw) ? raw.map(String).includes(attributes.value) : String(raw ?? '') === attributes.value) : false,
            files: attributes.type === 'file' ? (Array.isArray(raw) ? raw : raw ? [raw] : []) : [],
            customError: '',
            willValidate: attributes.type !== 'hidden' && !Object.hasOwn(attributes, 'readonly'),
            setCustomValidity(message) { this.customError = message; },
            matches(selector) { return selector === ':disabled' && this.disabled; },
            closest() { return attributes.candidates ? { dataset: { candidates: JSON.stringify(attributes.candidates) } } : null; },
        };
        if (field.type === 'select-one' && !attributes.dynamicOptions && attributes.options?.length
            && !attributes.options.some((option) => option.value === field.value && !option.disabled)) field.value = '';
        for (const property of ['disabled', 'required']) {
            if (attributes[':'+property]) field[property] = Boolean(runInNewContext(attributes[':'+property], scope));
        }
        if ((attributes.fieldsetDisabled || []).some((fieldset) => Object.hasOwn(fieldset, 'disabled')
            || (fieldset[':disabled'] && runInNewContext(fieldset[':disabled'], scope)))) field.disabled = true;
        if (field.dataset.clauseAmount) assessment.clauseAmounts[field.dataset.clauseAmount] = field.value;
        return field;
    });
    fields.namedItem = (name) => fields.find((field) => field.name === name) || null;
    for (const field of fields) {
        Object.defineProperty(field, 'validationMessage', { get() {
            if (this.disabled || this.type === 'hidden') return '';
            if (this.customError) return this.customError;
            if (this.required) {
                const missing = this.type === 'file' ? this.files.length === 0
                    : this.type === 'checkbox' ? !this.checked
                        : this.type === 'radio' ? !fields.some((item) => item.name === this.name && item.checked) : this.value === '';
                if (missing) return 'Required';
            }
            if (this.value !== '' && ['number', 'date', 'time', 'month'].includes(this.type)) {
                if (this.type === 'date' && !/^\d{4}-\d{2}-\d{2}$/.test(this.value)) return 'Invalid date';
                if (this.type === 'month' && !/^\d{4}-(?:0[1-9]|1[0-2])$/.test(this.value)) return 'Invalid month';
                if (this.type === 'time' && !/^(?:[01]\d|2[0-3]):[0-5]\d(?::00)?$/.test(this.value)) return 'Invalid time';
                const value = this.type === 'number' ? Number(this.value) : this.value;
                if (this.type === 'number' && !Number.isFinite(value)) return 'Numeric value required';
                for (const bound of ['min', 'max']) {
                    if (this[bound] === undefined || this[bound] === '') continue;
                    const limit = this.type === 'number' ? Number(this[bound]) : this[bound];
                    if (bound === 'min' ? value < limit : value > limit) return 'Outside permitted range';
                }
                if (this.type === 'number' && this.step !== 'any') {
                    const steps = (value - Number(this.min || 0)) / Number(this.step || 1);
                    if (Math.abs(steps - Math.round(steps)) > 1e-7) return 'Invalid step';
                }
            }
            if (this.maxlength && this.value.length > Number(this.maxlength)) return 'Maximum length exceeded';
            return '';
        } });
        if (field.dataset.clauseAmount && !field.disabled) {
            field.setCustomValidity(assessment.clauseAmountError(field.dataset.clauseAmount));
        }
    }
    const messages = [];
    const form = {
        elements: fields, dataset: dataset(snapshot.attributes),
        querySelectorAll: () => fields.filter((field) => field.dataset.requiredActions !== undefined),
        querySelector: (selector) => selector.startsWith('input[name^="items[')
            ? fields.find((field) => field.name.startsWith('items[') && field.name.endsWith('[contract_penalty_clause_id]') && !field.disabled) || null
            : null,
        reportValidity: () => fields.every((field) => !field.validationMessage),
        dispatchEvent: (event) => messages.push(...event.detail.messages),
    };
    const valid = validateSdmAction(form, action, { allowIncomplete });
    return { valid, errors: fields.filter((field) => field.validationMessage).map((field) => ({ name: field.name || field.id, message: field.validationMessage })), messages };
};

const cases = JSON.parse(readFileSync(0, 'utf8'));
process.stdout.write(JSON.stringify(cases.map(validate)));
