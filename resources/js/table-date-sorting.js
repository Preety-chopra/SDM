import { tableRowGroups } from './table-pagination.js';

const months = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];

export function dateSortValue(value) {
    const text = String(value ?? '').trim();
    const iso = text.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?/);
    const display = text.match(/^(\d{1,2})[ -](\d{1,2}|[A-Za-z]{3})[ -](\d{2}|\d{4})(?:\s+(\d{1,2}):(\d{2}))?$/);
    if (!iso && !display) return null;
    let year, month, day, hour, minute;
    if (iso) {
        [, year, month, day, hour = '0', minute = '0'] = iso;
        month = Number(month) - 1;
    } else {
        [, day, month, year, hour = '0', minute = '0'] = display;
        month = /^\d+$/.test(month) ? Number(month) - 1 : months.indexOf(month.toLowerCase());
        if (year.length === 2) year = String(2000 + Number(year));
    }
    const result = new Date(Date.UTC(Number(year), month, Number(day), Number(hour), Number(minute), Number(iso?.[6] ?? 0)));
    return result.getUTCFullYear() === Number(year) && result.getUTCMonth() === month
        && result.getUTCDate() === Number(day) && Number(hour) < 24 && Number(minute) < 60 ? result.getTime() : null;
}

export function sortDateRows(rows, value, direction) {
    return rows.map((row) => ({ row, date: dateSortValue(value(row)) }))
        .sort((a, b) => a.date === null ? (b.date === null ? 0 : 1)
            : b.date === null ? -1 : (a.date - b.date) * (direction === 'desc' ? -1 : 1))
        .map(({ row }) => row);
}

export function installTableDateSorting(document = globalThis.document) {
    const template = document.querySelector('[data-table-date-sort-template]');
    if (!template) return;
    const installed = new WeakSet();
    function install() {
        document.querySelectorAll('main table').forEach((table) => {
            if (installed.has(table)) return;
            const sources = Array.from(table.querySelectorAll('[data-date-sort]'));
            const slot = table.tableOutputToolbar?.querySelector('[data-table-sort-slot]');
            if (!sources.length || !slot) return;
            installed.add(table);
            const controls = template.content.firstElementChild.cloneNode(true);
            const select = controls.querySelector('select');
            const ascending = controls.querySelector('[data-sort-direction="asc"]');
            const descending = controls.querySelector('[data-sort-direction="desc"]');
            const active = sources.find((source) => source.dataset.sortDirection !== 'none');
            let direction = active?.dataset.sortDirection === 'descending' ? 'desc' : 'asc';
            for (const source of sources) {
                const option = document.createElement('option');
                option.value = source.dataset.dateSort;
                option.textContent = source.dataset.sortLabel;
                select.append(option);
                source.closest('th').setAttribute('aria-sort', source.dataset.sortDirection);
            }
            select.value = active?.dataset.dateSort || '';
            function render() {
                const selected = sources.find((source) => source.dataset.dateSort === select.value);
                ascending.disabled = descending.disabled = !selected;
                ascending.setAttribute('aria-pressed', String(Boolean(selected) && direction === 'asc'));
                descending.setAttribute('aria-pressed', String(Boolean(selected) && direction === 'desc'));
                sources.forEach((source) => source.closest('th').setAttribute('aria-sort', source === selected
                    ? (direction === 'asc' ? 'ascending' : 'descending') : 'none'));
            }
            function apply(nextDirection) {
                const source = sources.find((item) => item.dataset.dateSort === select.value);
                if (!source) return;
                direction = nextDirection;
                if (!source.hasAttribute('data-sort-local')) {
                    document.defaultView.location.assign(direction === 'asc' ? source.dataset.sortAscUrl : source.dataset.sortDescUrl);
                    return;
                }
                if (source.hasAttribute('data-sort-rows')) {
                    source.dispatchEvent(new CustomEvent('table-sort-date', { detail: { direction } }));
                } else {
                    const column = source.closest('th').cellIndex;
                    const groups = tableRowGroups(table);
                    for (const body of table.tBodies) {
                        const bodyGroups = groups.filter((rows) => rows[0].parentElement === body);
                        const ordered = sortDateRows(bodyGroups, (rows) => {
                            const cell = rows[0].cells[column];
                            return cell?.dataset.sortValue ?? cell?.textContent;
                        }, direction);
                        if (ordered.some((rows, index) => rows !== bodyGroups[index])) {
                            for (const rows of ordered) body.append(...rows);
                        }
                    }
                    table.dispatchEvent(new Event('table-sorted'));
                }
                render();
            }
            select.addEventListener('change', () => { render(); apply(direction); });
            ascending.addEventListener('click', () => apply('asc'));
            descending.addEventListener('click', () => apply('desc'));
            render();
            slot.append(controls);
        });
    }
    install();
    const observer = new document.defaultView.MutationObserver((mutations) => {
        if (mutations.some((mutation) => Array.from(mutation.addedNodes).some((node) => node.nodeType === 1
            && (node.matches('table') || node.querySelector('table'))))) install();
    });
    observer.observe(document.querySelector('main'), { childList: true, subtree: true });
    return () => observer.disconnect();
}
