const instances = new WeakMap();
const activeInstances = new Set();
let cleanupRegistered = false;

function colorMarker(row) {
    return row.querySelector('[data-allocation-color-id]');
}

function createColorHeader(group, state, columnCount, sizeLabel, sizesLabel) {
    const header = document.createElement('tr');
    const cell = document.createElement('td');
    const button = document.createElement('button');
    const name = document.createElement('span');
    const count = document.createElement('span');
    const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    const expanded = !state.collapsed.get(group.key);
    const marker = colorMarker(group.rows[0]);
    const color = marker?.querySelector('.fox-inventory-color');

    header.dataset.allocationColorHeader = '';
    header.className = 'allocation-color-group-row';
    cell.colSpan = columnCount;
    button.type = 'button';
    button.className = 'allocation-color-group-toggle';
    button.setAttribute('aria-expanded', String(expanded));

    name.className = 'allocation-color-group-name';
    if (color) {
        name.append(color.cloneNode(true));
    } else {
        name.textContent = marker?.dataset.allocationColorName || '';
    }

    count.className = 'allocation-color-group-count';
    count.textContent = `${group.rows.length} ${group.rows.length === 1 ? sizeLabel : sizesLabel}`;

    icon.setAttribute('viewBox', '0 0 20 20');
    icon.setAttribute('aria-hidden', 'true');
    path.setAttribute('d', 'm6 8 4 4 4-4');
    path.setAttribute('fill', 'none');
    path.setAttribute('stroke', 'currentColor');
    path.setAttribute('stroke-linecap', 'round');
    path.setAttribute('stroke-linejoin', 'round');
    path.setAttribute('stroke-width', '1.8');
    icon.append(path);

    button.append(name, count, icon);
    button.addEventListener('click', () => {
        const collapsed = button.getAttribute('aria-expanded') === 'true';
        state.collapsed.set(group.key, collapsed);
        button.setAttribute('aria-expanded', String(!collapsed));
        group.rows.forEach((row) => {
            row.hidden = collapsed;
        });
    });

    cell.append(button);
    header.append(cell);

    return header;
}

function groupColorRows(section, state) {
    const repeater = section.querySelector('.fi-fo-table-repeater');
    const table = repeater?.querySelector('table');
    const body = table?.tBodies[0];

    if (!table || !body) {
        return;
    }

    const rows = Array.from(body.rows).filter((row) => !row.hasAttribute('data-allocation-color-header'));
    const groups = new Map();
    const ungroupedRows = [];

    rows.forEach((row) => {
        const marker = colorMarker(row);

        if (!marker) {
            ungroupedRows.push(row);
            return;
        }

        const key = marker.dataset.allocationColorId || 'none';
        if (!groups.has(key)) {
            groups.set(key, { key, rows: [] });
        }

        groups.get(key).rows.push(row);
    });

    state.observer.disconnect();

    try {
        body.querySelectorAll(':scope > tr[data-allocation-color-header]').forEach((header) => header.remove());

        const fragment = document.createDocumentFragment();
        const columnCount = Math.max(1, rows[0]?.cells.length || 1);
        const sizeLabel = section.dataset.allocationSizeLabel || '';
        const sizesLabel = section.dataset.allocationSizesLabel || sizeLabel;

        groups.forEach((group) => {
            const expanded = !state.collapsed.get(group.key);
            const header = createColorHeader(group, state, columnCount, sizeLabel, sizesLabel);

            fragment.append(header);
            group.rows.forEach((row) => {
                row.hidden = !expanded;
                fragment.append(row);
            });
        });

        ungroupedRows.forEach((row) => fragment.append(row));
        body.append(fragment);
    } finally {
        state.observer.observe(section, { childList: true, subtree: true });
    }
}

function cleanupColorGroups() {
    activeInstances.forEach((state) => {
        state.observer.disconnect();
        state.active = false;
    });
    activeInstances.clear();
}

export function initializeAllocationColorGroups() {
    if (!cleanupRegistered) {
        document.addEventListener('livewire:navigating', cleanupColorGroups);
        cleanupRegistered = true;
    }

    document.querySelectorAll('.allocation-grid-card').forEach((section) => {
        if (instances.has(section)) {
            const state = instances.get(section);

            if (!state.active) {
                state.active = true;
                activeInstances.add(state);
                state.observer.observe(section, { childList: true, subtree: true });
                groupColorRows(section, state);
            }

            return;
        }

        const state = {
            collapsed: new Map(),
            observer: null,
            active: true,
        };
        const observer = new MutationObserver((records) => {
            const needsRegrouping = records.some((record) => {
                const target = record.target instanceof Element ? record.target : record.target.parentElement;

                return target?.closest('.fi-fo-table-repeater')
                    || Array.from(record.addedNodes).some((node) => node instanceof Element
                        && (node.matches('.fi-fo-table-repeater') || node.querySelector('.fi-fo-table-repeater')));
            });

            if (needsRegrouping) {
                groupColorRows(section, state);
            }
        });

        state.observer = observer;
        instances.set(section, state);
        activeInstances.add(state);
        observer.observe(section, { childList: true, subtree: true });
        groupColorRows(section, state);
    });
}
