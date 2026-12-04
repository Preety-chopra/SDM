import assert from 'node:assert/strict';
import test from 'node:test';
import { createTableScroll } from '../../resources/js/table-scroll.js';

function tableScroll() {
    let resized;
    let disconnected = false;
    const observed = [];
    const component = createTableScroll(class {
        constructor(callback) { resized = callback; }
        observe(element) { observed.push(element); }
        disconnect() { disconnected = true; }
    });
    const attributes = {};
    component.$refs = {
        viewport: { clientWidth: 800, scrollWidth: 1600, scrollLeft: 0 },
        table: {},
        scrollbar: { scrollLeft: 0 },
        spacer: { setAttribute(name, value) { attributes[name] = value; } },
    };
    component.$nextTick = (callback) => callback();

    return { component, attributes, observed, resize: () => resized(), disconnected: () => disconnected };
}

test('top scrollbar and table scroll together in either direction', () => {
    const { component } = tableScroll();
    const { scrollbar, viewport } = component.$refs;
    scrollbar.scrollLeft = 375;

    component.syncScroll(scrollbar, viewport);

    assert.equal(viewport.scrollLeft, 375);

    viewport.scrollLeft = 125;
    component.syncScroll(viewport, scrollbar);

    assert.equal(scrollbar.scrollLeft, 125);
});

test('synchronized scroll events do not write the same position again', () => {
    const { component } = tableScroll();
    const target = {
        get scrollLeft() { return 200; },
        set scrollLeft(value) { assert.fail('Repeated writes can cause scroll feedback loops'); },
    };

    component.syncScroll({ scrollLeft: 200 }, target);
});

test('scrollbar tracks table width, viewport resizing and the current scroll position', () => {
    const { component, attributes, observed, resize } = tableScroll();
    component.init();

    assert.equal(component.overflows, true);
    assert.equal(attributes.width, 1600);
    assert.deepEqual(observed, [component.$refs.viewport, component.$refs.table]);

    component.$refs.viewport.scrollWidth = 2100;
    component.$refs.viewport.scrollLeft = 450;
    resize();

    assert.equal(attributes.width, 2100);
    assert.equal(component.$refs.scrollbar.scrollLeft, 450);

    component.$refs.viewport.clientWidth = 2200;
    component.$refs.viewport.scrollLeft = 0;
    resize();

    assert.equal(component.overflows, false);
    assert.equal(component.$refs.scrollbar.scrollLeft, 0);
});

test('removing the table disconnects its resize observer', () => {
    const { component, disconnected } = tableScroll();
    component.init();

    component.destroy();

    assert.equal(disconnected(), true);
});
