import test from 'node:test';
import assert from 'node:assert/strict';
import { formatLineCode } from '../../resources/js/line-code.js';

test('line displays prefix only codes starting with a digit', () => {
    for (const [code, expected] of [['1', 'L-1'], ['10', 'L-10'], ['6N', 'L-6N'], ['AEL', 'AEL'], ['L-2', 'L-2'], ['', ''], [null, null]]) {
        assert.equal(formatLineCode(code), expected);
    }
});
