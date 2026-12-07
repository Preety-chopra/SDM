import test from 'node:test';
import assert from 'node:assert/strict';
import { createMemoForm } from '../../resources/js/memo-form.js';

const uploadInput = (files, existing = 0) => ({
    files,
    dataset: { existingAttachments: String(existing), maxFiles: '5', maxFileSize: '10485760' },
    validationMessage: '',
    setCustomValidity(message) { this.validationMessage = message; },
});

test('six selected attachments are invalid before submission', () => {
    const form = createMemoForm();
    const input = uploadInput(Array.from({ length: 6 }, () => ({ size: 100 })));

    assert.equal(form.validateAttachments(input), false);
    assert.equal(input.validationMessage, 'A memo can contain no more than five attachments.');
    assert.equal(form.attachmentError, input.validationMessage);
});

test('saved attachments count toward the five attachment limit', () => {
    const form = createMemoForm();
    const input = uploadInput([{ size: 100 }, { size: 100 }], 4);

    assert.equal(form.validateAttachments(input), false);
    assert.match(input.validationMessage, /five attachments/);
});

test('a file one byte over 10 MB is invalid even among smaller files', () => {
    const form = createMemoForm();
    const input = uploadInput([{ size: 100 }, { size: 10485761 }]);

    assert.equal(form.validateAttachments(input), false);
    assert.equal(input.validationMessage, 'Each attachment must be 10 MB or smaller.');
    assert.equal(form.attachmentError, input.validationMessage);
});

test('five files exactly 10 MB each are valid', () => {
    const form = createMemoForm();
    const input = uploadInput(Array.from({ length: 5 }, () => ({ size: 10485760 })));

    assert.equal(form.validateAttachments(input), true);
    assert.equal(input.validationMessage, '');
    assert.equal(form.attachmentError, '');
});

test('replacing an invalid selection with a valid selection clears its error', () => {
    const form = createMemoForm();
    const input = uploadInput([{ size: 10485761 }], 4);
    form.validateAttachments(input);
    input.files = [{ size: 10485760 }];

    assert.equal(form.validateAttachments(input), true);
    assert.equal(input.validationMessage, '');
    assert.equal(form.attachmentError, '');
});

test('clearing an invalid selection clears its error', () => {
    const form = createMemoForm();
    const input = uploadInput([{ size: 10485761 }]);
    form.validateAttachments(input);
    input.files = [];

    assert.equal(form.validateAttachments(input), true);
    assert.equal(input.validationMessage, '');
    assert.equal(form.attachmentError, '');
});

for (const formNoValidate of [false, true]) {
    test(`invalid attachments block ${formNoValidate ? 'saving a draft' : 'submission'} before confirmation`, () => {
        const form = createMemoForm();
        const input = uploadInput(Array.from({ length: 6 }, () => ({ size: 100 })));
        let prevented = false;
        let reported = false;
        let confirmed = false;
        input.reportValidity = () => { reported = true; };
        form.requestSdmConfirmation = () => { confirmed = true; };

        form.submitMemo({
            submitter: { formNoValidate },
            currentTarget: { elements: { namedItem: () => input } },
            preventDefault() { prevented = true; },
        });

        assert.equal(prevented, true);
        assert.equal(reported, true);
        assert.equal(confirmed, false);
    });
}

test('valid attachments proceed to the existing submission confirmation', () => {
    const form = createMemoForm();
    const input = uploadInput([{ size: 10485760 }]);
    let receivedEvent;
    form.requestSdmConfirmation = (event) => { receivedEvent = event; };
    const event = { currentTarget: { elements: { namedItem: () => input } } };

    form.submitMemo(event);

    assert.equal(receivedEvent, event);
});
