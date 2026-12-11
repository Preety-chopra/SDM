import { tableOutputHost } from './table-output.js';

export const PAGE_SIZES = [10, 15, 20, 25, 30];

export function pageSize(value) {
    const size = Number(value);
    return PAGE_SIZES.includes(size) ? size : 10;
}

export function createTablePagination(total = 0) {
    return {
        total, size: 10, page: 1,
        get pages() { return Math.max(1, Math.ceil(this.total / this.size)); },
        get range() {
            return { start: (this.page - 1) * this.size, end: Math.min(this.page * this.size, this.total) };
        },
        goTo(page) { this.page = Math.max(1, Math.min(page, this.pages)); },
        resize(size) { this.size = pageSize(size); this.page = 1; },
        update(total) { this.total = total; this.goTo(this.page); },
    };
}

// Rows joined by rowspans stay together when a table is paginated locally.
export function tableRowGroups(table) {
    const groups = [];
    for (const body of table.tBodies) {
        let remaining = 0;
        for (const row of body.rows) {
            if (row.matches('[data-pagination-ignore]') || row.style.display === 'none'
                || (row.hidden && !row.hasAttribute('data-pagination-hidden'))) continue;
            const cells = Array.from(row.cells);
            if (cells.length === 1 && cells[0].colSpan > 1) continue;
            if (remaining === 0) groups.push([]);
            groups.at(-1).push(row);
            remaining = Math.max(remaining, ...cells.map((cell) => cell.rowSpan === 0 ? body.rows.length : cell.rowSpan), 1) - 1;
        }
    }
    return groups;
}

export function createInvalidFieldHandler(table, state, render) {
    let revealingInvalidField = false;
    return (event) => {
        if (revealingInvalidField) return;
        revealingInvalidField = true;
        setTimeout(() => { revealingInvalidField = false; }, 0);
        const index = tableRowGroups(table).findIndex((rows) => rows.some((row) => row.contains(event.target)));
        if (index >= 0) { state.goTo(Math.floor(index / state.size) + 1); render(); }
    };
}

export function installTablePagination(document = globalThis.document) {
    const installed = new WeakSet();
    const observers = [];
    function install() {
        document.querySelectorAll('main table').forEach((table) => {
            if (installed.has(table) || table.hasAttribute('data-server-paginated')
                || table.closest('[data-table-pagination-ignore], table table')) return;
            installed.add(table);
            const selectable = !table.closest('[data-table-page-size-disabled]');
            const state = createTablePagination();
            const controls = document.createElement('div');
            controls.className = 'flex flex-wrap items-center gap-3 py-3 text-sm text-gray-700 dark:text-gray-300 print:hidden';
            controls.dataset.tablePagination = '';
            const label = document.createElement('label');
            label.className = 'flex items-center gap-2';
            label.append('Rows per page');
            const select = document.createElement('select');
            select.setAttribute('aria-label', 'Rows per page');
            select.className = 'rounded-lg border-gray-300 py-1.5 text-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100';
            for (const size of PAGE_SIZES) {
                const option = document.createElement('option');
                option.value = String(size);
                option.textContent = String(size);
                select.append(option);
            }
            label.append(select);
            const topLabel = label.cloneNode(true);
            const topSelect = topLabel.querySelector('select');
            if (selectable) table.tablePageSizeControl = topLabel;
            const status = document.createElement('span');
            status.setAttribute('role', 'status');
            const previous = document.createElement('button');
            const next = document.createElement('button');
            for (const [button, text] of [[previous, 'Previous'], [next, 'Next']]) {
                button.type = 'button';
                button.textContent = text;
                button.className = 'rounded-lg border border-gray-300 px-3 py-1.5 font-semibold hover:bg-gray-50 disabled:cursor-default disabled:opacity-50 dark:border-gray-600 dark:hover:bg-gray-700';
            }
            if (selectable) controls.append(label);
            controls.append(status, previous, next);
            const host = tableOutputHost(table);
            const group = document.createElement('div');
            group.className = 'flex min-w-0 flex-col gap-3';
            const gridClasses = Array.from(host.classList).filter((name) => /(?:^|:)(?:col|row)-(?:span|start|end)-/.test(name));
            group.classList.add(...gridClasses);
            host.before(group);
            group.append(host, controls);

            function render() {
                const groups = tableRowGroups(table);
                state.update(groups.length);
                const { start, end } = state.range;
                groups.forEach((rows, index) => rows.forEach((row) => {
                    const hidden = index < start || index >= end;
                    row.hidden = hidden;
                    row.toggleAttribute('data-pagination-hidden', hidden);
                }));
                status.textContent = `Showing ${state.total ? start + 1 : 0}–${end} of ${state.total}`;
                previous.disabled = state.page === 1;
                next.disabled = state.page === state.pages;
                select.value = topSelect.value = String(state.size);
            }
            for (const control of [select, topSelect]) {
                control.addEventListener('change', () => { state.resize(control.value); render(); });
            }
            previous.addEventListener('click', () => { state.goTo(state.page - 1); render(); });
            next.addEventListener('click', () => { state.goTo(state.page + 1); render(); });
            table.addEventListener('table-sorted', () => { state.goTo(1); render(); });
            // Editable tables reveal the page containing a field that needs correction.
            table.addEventListener('invalid', createInvalidFieldHandler(table, state, render), true);
            render();
            const observer = new MutationObserver((mutations) => {
                if (mutations.some((mutation) => mutation.type === 'attributes' && mutation.target.tagName === 'TR'
                    || [...mutation.addedNodes, ...mutation.removedNodes].some((node) => node.nodeType === 1
                        && (node.matches('tr, tbody') || node.querySelector('tr'))))) render();
            });
            observer.observe(table, { childList: true, subtree: true, attributes: true, attributeFilter: ['style'] });
            observers.push(observer);
        });
    }
    install();
    const observer = new MutationObserver((mutations) => {
        if (mutations.some((mutation) => Array.from(mutation.addedNodes).some((node) => node.nodeType === 1
            && (node.matches('table') || node.querySelector('table'))))) install();
    });
    observer.observe(document.querySelector('main'), { childList: true, subtree: true });
    return () => { observer.disconnect(); observers.forEach((item) => item.disconnect()); };
}
