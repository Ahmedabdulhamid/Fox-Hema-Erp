let initializationQueued = false;
let initializationRunning = false;
let rerunRequested = false;

async function initializeAdminPresentation() {
    initializationQueued = false;

    if (initializationRunning) {
        rerunRequested = true;
        return;
    }

    initializationRunning = true;

    try {
        do {
            rerunRequested = false;
            const layout = document.querySelector('.fi-layout');

            if (!layout || document.querySelector('[data-pos-terminal]')) {
                continue;
            }

            const initializers = [];

            if (layout.querySelector('[data-lucide]')) {
                initializers.push(import('./admin-icons.js').then(({ initializeAdminIcons }) => initializeAdminIcons()));
            }

            if (layout.querySelector('.hs-tooltip')) {
                initializers.push(import('./admin-tooltips.js').then(({ initializeAdminTooltips }) => initializeAdminTooltips()));
            }

            if (layout.querySelector('.allocation-grid-card')) {
                initializers.push(import('./admin-size-allocation.js').then(({ initializeAllocationColorGroups }) => initializeAllocationColorGroups()));
            }

            await Promise.all(initializers);
        } while (rerunRequested);
    } finally {
        initializationRunning = false;
    }
}

function queueAdminPresentation() {
    if (initializationQueued) {
        return;
    }

    initializationQueued = true;
    queueMicrotask(() => void initializeAdminPresentation());
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', queueAdminPresentation, { once: true });
} else {
    queueAdminPresentation();
}

document.addEventListener('livewire:navigated', queueAdminPresentation);
document.addEventListener('livewire:init', () => {
    window.Livewire.hook('morphed', queueAdminPresentation);
});
