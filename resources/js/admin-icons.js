import {
    Boxes,
    ContactRound,
    Package,
    ReceiptText,
    Settings2,
    WalletCards,
    createIcons,
} from 'lucide';

const icons = {
    Boxes,
    ContactRound,
    Package,
    ReceiptText,
    Settings2,
    WalletCards,
};

export function initializeAdminIcons(root = document) {
    createIcons({
        attrs: {
            'aria-hidden': 'true',
            'stroke-width': 1.8,
        },
        icons,
        root,
    });
}
