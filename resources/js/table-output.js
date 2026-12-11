const ignoredTags = new Set(['SCRIPT', 'STYLE', 'TEMPLATE', 'BUTTON', 'SVG', 'DIALOG']);

function isHidden(element) {
    return element.hidden || element.getAttribute?.('aria-hidden') === 'true'
        || element.ownerDocument?.defaultView?.getComputedStyle(element).display === 'none';
}

export function tableCellText(cell, heading = false) {
    if (isHidden(cell)) return '';
    if (cell.dataset.exportValue !== undefined) return cell.dataset.exportValue;

    function text(node) {
        if (node.nodeType === 3) return node.textContent;
        if (node.nodeType !== 1 || ignoredTags.has(node.tagName) || isHidden(node)
            || node.matches('[data-export-ignore], [popover], .sr-only')) return '';
        if (heading && node.matches('[data-column-filter]')) return node.dataset.columnFilter;
        if (heading && node.tagName === 'FORM') return '';
        if (node.tagName === 'BR') return '\n';
        if (node.tagName === 'SELECT') return Array.from(node.selectedOptions, (option) => option.textContent).join(', ');
        if (node.tagName === 'TEXTAREA') return node.value;
        if (node.tagName === 'INPUT') {
            return ['hidden', 'password', 'checkbox', 'radio', 'file', 'button', 'submit', 'reset'].includes(node.type) ? '' : node.value;
        }
        const content = Array.from(node.childNodes, text).join('');
        return ['P', 'DIV', 'LI', 'UL', 'OL'].includes(node.tagName) ? `\n${content}\n` : content;
    }

    const result = Array.from(cell.childNodes, text).join('').replace(/[\t\r ]+/g, ' ').replace(/ *\n */g, '\n').replace(/\n{3,}/g, '\n\n').trim();
    return heading ? result.replace(/\s+/g, ' ') : result;
}

export function expandTableRows(rows, heading = false) {
    const grid = [];
    Array.from(rows).forEach((row, rowIndex) => {
        grid[rowIndex] ??= [];
        let column = 0;
        Array.from(row.cells).forEach((cell) => {
            while (grid[rowIndex][column] !== undefined) column++;
            const value = tableCellText(cell, heading);
            const rowSpan = cell.rowSpan === 0 ? rows.length - rowIndex : Math.max(1, cell.rowSpan || 1);
            for (let r = rowIndex; r < Math.min(rows.length, rowIndex + rowSpan); r++) {
                grid[r] ??= [];
                for (let c = column; c < column + Math.max(1, cell.colSpan || 1); c++) grid[r][c] = value;
            }
            column += Math.max(1, cell.colSpan || 1);
        });
    });
    return grid;
}

function columnLabel(headers, index) {
    return [...new Set(headers.map((row) => row[index]).filter(Boolean))].join(' / ');
}

export function projectTable(headers, rows, selected) {
    const indices = [...new Set(selected.map(Number))].sort((a, b) => a - b);
    return {
        columns: indices.map((index) => columnLabel(headers, index)),
        rows: rows.map((row) => indices.map((index) => row[index] ?? '')),
    };
}

export function readTableOutput(table) {
    const headerRows = table.tHead ? Array.from(table.tHead.rows) : [table.rows[0]].filter(Boolean);
    const headers = expandTableRows(headerRows, true);
    const width = Math.max(0, ...headers.map((row) => row.length));
    const excluded = new Set();
    // Resolve physical header cells back to their logical indices, including spans.
    headerRows.forEach((row) => Array.from(row.cells).forEach((cell) => {
        const label = tableCellText(cell, true);
        if (cell.hasAttribute('data-export-ignore') || /^(actions?|select(?: all)?|selection)$/i.test(label) || !label) {
            for (let index = 0; index < width; index++) {
                if (headers.every((header) => !header[index] || header[index] === label)) excluded.add(index);
            }
        }
    }));
    const columns = Array.from({ length: width }, (_, index) => ({ index, label: columnLabel(headers, index) }))
        .filter(({ index, label }) => label && !excluded.has(index));
    const groups = [...Array.from(table.tBodies), ...(table.tFoot ? [table.tFoot] : [])];
    const rows = groups.flatMap((group) => {
        // Expand before removing hidden rows so rowspans retain their positions.
        const all = Array.from(group.rows);
        const expanded = expandTableRows(all);
        return expanded.filter((values, index) => {
            const row = all[index];
            if (isHidden(row) || row.hasAttribute('data-export-ignore') || headerRows.includes(row)) return false;
            const cells = Array.from(row.cells);
            // Empty-result/loading messages are presentation, not data records.
            return !(width > 1 && cells.length === 1 && cells[0].colSpan >= width);
        });
    });
    return { headers, columns, rows };
}

export function createTableOutput() {
    let table;
    let endpoint;

    return {
        title: 'Table', columns: [], selected: [], busy: false, error: '', open: false,
        init() {
            table = this.$el.tableOutputSource;
            endpoint = this.$el.dataset.endpoint;
            this.refreshColumns(true);
        },
        refreshColumns(initial = false) {
            const labelledBy = table.getAttribute('aria-labelledby');
            const label = labelledBy ? table.ownerDocument.getElementById(labelledBy)?.textContent : '';
            this.title = (table.getAttribute('aria-label') || label || table.caption?.textContent
                || table.closest('[aria-label]')?.getAttribute('aria-label') || table.ownerDocument.title || 'Table').trim().slice(0, 150);
            const previous = new Map(this.columns.map((column) => [column.index, column.label]));
            this.columns = readTableOutput(table).columns;
            this.selected = initial ? this.columns.map(({ index }) => String(index))
                : this.selected.filter((index) => this.columns.some((column) => column.index === Number(index) && previous.get(column.index) === column.label));
        },
        selectAll() {
            this.selected = this.columns.map(({ index }) => String(index));
        },
        async output(format) {
            this.error = '';
            if (!this.selected.length) {
                this.error = 'Select at least one column.';
                return;
            }
            if (this.busy) return;
            const snapshot = readTableOutput(table);
            const available = new Set(snapshot.columns.map(({ index }) => String(index)));
            const selected = this.selected.filter((index) => available.has(String(index)));
            if (!selected.length) {
                this.error = 'Select at least one column.';
                return;
            }
            const payload = { title: this.title, ...projectTable(snapshot.headers, snapshot.rows, selected) };
            if (payload.rows.length > 500) {
                this.error = 'A table output can contain up to 500 displayed rows. Narrow the table filters and try again.';
                return;
            }
            const document = table.ownerDocument;
            const token = document.querySelector('meta[name="csrf-token"]').content;
            if (format === 'print') {
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = endpoint;
                form.target = '_blank';
                form.rel = 'noopener';
                for (const [name, value] of Object.entries({ _token: token, format, payload: JSON.stringify(payload) })) {
                    const input = document.createElement('input');
                    input.type = 'hidden'; input.name = name; input.value = value;
                    form.append(input);
                }
                document.body.append(form);
                form.submit();
                form.remove();
                return;
            }
            this.busy = true;
            try {
                const response = await fetch(endpoint, {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token },
                    body: JSON.stringify({ ...payload, format }),
                });
                if (!response.ok) {
                    const result = await response.json().catch(() => ({}));
                    throw new Error(Object.values(result.errors ?? {}).flat()[0] || result.message || 'Could not download the table. Refresh the page and try again.');
                }
                if (!response.headers.get('Content-Type')?.includes('spreadsheetml')) {
                    throw new Error('Your session may have expired. Refresh the page and try again.');
                }
                const url = URL.createObjectURL(await response.blob());
                const link = document.createElement('a');
                link.href = url;
                link.download = `${this.title.replace(/[^\p{L}\p{N} _-]/gu, '').slice(0, 100) || 'table'}.xlsx`;
                document.body.append(link);
                link.click(); link.remove();
                setTimeout(() => URL.revokeObjectURL(url), 1000);
            } catch (error) {
                this.error = error.message || 'Could not download the table. Try again.';
            } finally {
                this.busy = false;
            }
        },
    };
}

export function tableOutputHost(table) {
    const viewport = table.closest('.overflow-x-auto, .overflow-auto');
    let host = viewport && viewport.querySelectorAll('table').length === 1 ? viewport : table;
    while (host.parentElement
        && ['DIV', 'SECTION', 'ARTICLE'].includes(host.parentElement.tagName)
        && host.parentElement.matches('.border, .overflow-hidden, .overflow-x-auto, .overflow-auto')
        && host.parentElement.querySelectorAll('table').length === 1) {
        host = host.parentElement;
    }
    return host;
}

export function attachTablePageSize(toolbar, table, serverTemplate) {
    if (table.closest('[data-table-pagination-ignore], [data-table-page-size-disabled], [data-table-page-size-top-disabled]')) return;
    const control = table.hasAttribute('data-server-paginated')
        ? serverTemplate?.content.firstElementChild.cloneNode(true)
        : table.tablePageSizeControl;
    if (control) toolbar.querySelector('[data-table-page-size-slot]').append(control);
}

export function installTableOutputs(document = globalThis.document) {
    const template = document.querySelector('[data-table-output-template]');
    if (!template) return;
    const installed = new WeakSet();
    function install() {
        document.querySelectorAll('main table').forEach((table) => {
            if (installed.has(table) || table.closest('[data-table-output-ignore], table table')) return;
            installed.add(table);
            const toolbar = template.content.firstElementChild.cloneNode(true);
            toolbar.tableOutputSource = table;
            table.tableOutputToolbar = toolbar;
            toolbar.dataset.endpoint = template.dataset.endpoint;
            attachTablePageSize(toolbar, table, document.querySelector('[data-server-page-size-template]'));
            const host = tableOutputHost(table);
            const group = document.createElement('div');
            group.dataset.tableOutputGroup = '';
            group.className = 'flex min-w-0 flex-col gap-3';
            // The table and its controls remain one item in the surrounding grid.
            const gridClasses = Array.from(host.classList).filter((name) => /(?:^|:)(?:col|row)-(?:span|start|end)-/.test(name));
            group.classList.add(...gridClasses);
            host.before(group);
            group.append(toolbar, host);
        });
    }
    install();
    const observer = new MutationObserver((mutations) => {
        if (mutations.some((mutation) => Array.from(mutation.addedNodes).some((node) => node.nodeType === 1
            && (node.matches('table') || node.querySelector('table'))))) install();
    });
    observer.observe(document.querySelector('main'), { childList: true, subtree: true });
    return () => observer.disconnect();
}
