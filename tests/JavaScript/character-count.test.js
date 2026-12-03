import test from 'node:test';
import assert from 'node:assert/strict';
import { attachCharacterCount } from '../../resources/js/character-count.js';

function field(value = '') {
    const input = new EventTarget();
    const output = { textContent: '' };
    input.value = value;
    input.maxLength = 5000;
    input.nextElementSibling = { querySelector: () => output };
    const cleanup = attachCharacterCount(input);

    return { input, output, cleanup };
}

test('shows the remaining allowance for empty and restored remarks on initialization', () => {
    assert.equal(field().output.textContent, '5,000 characters left');
    assert.equal(field('Saved remarks').output.textContent, '4,987 characters left');
});

test('updates immediately after typing, pasting, and deleting', () => {
    const { input, output } = field();

    for (const [value, expected] of [['Hello', '4,995 characters left'], ['a'.repeat(5000), '0 characters left'], ['', '5,000 characters left']]) {
        input.value = value;
        input.dispatchEvent(new Event('input'));
        assert.equal(output.textContent, expected);
    }
});

test('counts Unicode using the browser maxlength convention and never shows negative remaining characters', () => {
    assert.equal(field('🙂').output.textContent, '4,998 characters left');
    assert.equal(field('a'.repeat(5001)).output.textContent, '0 characters left');
});

test('each field updates independently and removes its listener on cleanup', () => {
    const first = field();
    const second = field('Saved remarks');
    first.input.value = 'Hello';
    first.input.dispatchEvent(new Event('input'));

    assert.equal(second.output.textContent, '4,987 characters left');
    first.cleanup();
    first.input.value = '';
    first.input.dispatchEvent(new Event('input'));
    assert.equal(first.output.textContent, '4,995 characters left');
});
