import { formatNumeric, formatMoney as formatCurrency, normalizeNumericInput } from './numeric-format.js';

const databaseName = 'fox-hema-pos';
const databaseVersion = 10;
const catalogStoreName = 'offline_catalog_v1';
const salesStoreName = 'offline_sales_v1';
const returnsStoreName = 'offline_returns_v1';
const offlineImageBudget = 16 * 1024 * 1024;
const placeholderImage = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="160" height="120" viewBox="0 0 160 120"><rect width="160" height="120" fill="#eef2f7"/><path d="m30 90 30-35 25 25 20-20 25 30z" fill="#a3b4c7"/><circle cx="110" cy="34" r="10" fill="#a3b4c7"/></svg>');
const scopeFields = ['branch_id', 'device_id', 'session_id', 'cashier_id'];
const decimalPattern = /^\d+(?:\.\d{1,4})?$/;
let databaseTask;
const scopeContexts = new Map();
const catalogContexts = new Map();
const contextCookie = () => document.cookie.split('; ').find((item) => item.startsWith('fox_pos_context='))?.slice(16) ?? '';
function assertScope(key) {
    if (!scopeContexts.get(key) || scopeContexts.get(key) !== contextCookie()) {
        throw new Error(labels.unavailableScope);
    }
}
async function scopedDatabase(key, requireCatalog = true) {
    assertScope(key);
    if (requireCatalog && catalogContexts.get(key) !== contextCookie()) throw new Error(labels.unavailable);
    const database = await openDatabase();
    assertScope(key);
    if (requireCatalog && catalogContexts.get(key) !== contextCookie()) throw new Error(labels.unavailable);
    return database;
}

const labels = {
    catalog: 'Offline catalog',
    noCatalog: 'Connect once to cache this terminal catalog before working offline.',
    refresh: 'Refresh catalog',
    outboxPending: 'The saved offline sales limit has been reached. Reconnect to synchronize; saved sales are preserved.',
    outboxMembership: 'This saved transaction has no verified membership in this outbox. Reconnect for review; its evidence is preserved.',
    outboxRecovered: 'Offline access was refreshed safely. The catalog is ready.',
    outboxRecoveryRequired: 'Saved offline transactions need review in Synchronization. Nothing was deleted.',
    cancelled: 'Local test sale cancelled; original evidence preserved.',
    archived: 'Historical orphan archived; no current posting. Original acknowledgement preserved.',
    search: 'Search products',
    categories: 'Product categories',
    allCategories: 'All categories',
    allBrands: 'All brands',
    allSizes: 'All sizes',
    allColors: 'All colors',
    brand: 'Brand',
    size: 'Size',
    color: 'Color',
    sku: 'SKU',
    barcode: 'Barcode',
    productsCount: 'Products: :count',
    paginationRange: 'Showing :from–:to of :total',
    noProducts: 'No matching products',
    outOfStock: 'Out of stock',
    stockCount: 'In stock: :count',
    discountBadge: ':value% off',
    variants: 'Available sizes and colors',
    add: 'Add to cart',
    cart: 'Current sale',
    clearCart: 'Clear cart',
    payment: 'Payment and checkout',
    paymentMethod: 'Payment method',
    checkoutHint: 'Review the sale and complete the payment.',
    splitHint: 'Pay with one method or split the amount.',
    invoiceSummary: 'Invoice summary',
    optional: 'Optional',
    netTotal: 'Net total',
    customerName: 'Customer name',
    customerPhone: 'Phone number',
    manualDiscount: 'Order discount',
    discountValue: 'Discount value',
    invalidDiscount: 'The discount must not exceed the net sale amount.',
    emptyHint: 'Add products from the catalog to start a new sale.',
    browseProducts: 'Browse products',
    received: 'Cash received',
    cashReceivedShort: 'Cash received is less than the applied cash amount.',
    reference: 'Payment reference',
    checkout: 'Checkout',
    cancel: 'Cancel',
    complete: 'Complete offline sale',
    empty: 'Add products to get started.',
    subtotal: 'Subtotal',
    discount: 'Discount',
    tax: 'Tax',
    surcharge: 'Payment surcharge',
    surchargeRule: 'Surcharge: :value (:type)',
    fixed: 'Fixed amount',
    percentage: 'Percentage',
    finalPayable: 'Final payable',
    unitPrice: 'Unit price',
    currency: 'EGP',
    noDiscount: 'No discount',
    pending: 'Queued for secure synchronization',
    completed: 'Synchronized',
    conflict: 'Could not synchronize; the sale is preserved for review.',
    permanentFailure: 'The server rejected this sale. It was saved and will not be retried automatically.',
    retry: 'Correct details and retry',
    retrying: 'Retrying sale…',
    reference: 'Payment reference',
    retryScheduled: 'Temporary synchronization failure. Retrying in :seconds seconds.',
    unavailable: 'Offline sales are unavailable until a shift, catalog, and payment method are cached.',
    unavailableScope: 'Reconnect and sign in to verify this offline POS scope. Saved transactions are preserved.',
    signInAgain: 'Sign in again, then retry synchronization.',
    syncRejected: 'Synchronization was rejected (HTTP :status).',
    syncUnconfirmed: 'The server did not confirm a completed sale with an official invoice number.',
    syncing: 'Synchronization is running in the background…',
    backgroundSync: 'You can continue selling. Synchronization is running in the background.',
    pendingSummary: 'Pending synchronization',
    conflictSummary: 'Transactions need review',
    total: 'Total',
    itemCount: 'Item count',
    remaining: 'Remaining',
    salesReceiptTitle: 'Sales invoice',
    receiptSubtotal: 'Subtotal',
    receiptNet: 'Net total',
    receiptPaid: 'Paid',
    receiptUnitPrice: 'Price',
    receiptLineTotal: 'Total',
    invoiceNotes: 'Invoice notes',
    quantity: 'Quantity',
    wholeQuantity: 'Enter a positive whole-number quantity (1, 2, 3, ...).',
    selectReturnItem: 'Select item to return',
    remove: 'Remove',
    pendingCount: 'Pending synchronization',
    syncErrors: 'Synchronization errors',
    savedSales: 'Saved sales',
    receiptTitle: 'Sales receipt',
    invoice: 'Invoice',
    localReference: 'Receipt number',
    date: 'Date',
    cashier: 'Cashier',
    item: 'Item',
    amount: 'Amount',
    paymentBreakdown: 'Payment details',
    thankYou: 'Thank you for visiting — Fox & Hema',
    newSale: 'New sale',
    printReceipt: 'Print receipt',
    paperSize: 'Receipt paper',
    applyTaxes: 'Apply tax',
    invoiceOptions: 'Invoice options',
    browserPaper: 'Standard paper',
    pendingReceipt: 'Provisional sales receipt',
    legacyReceipt: 'Product descriptions were not saved on this older receipt; original item IDs are shown.',
    lineDiscount: 'Discount',
    returns: 'Offline returns',
    startReturn: 'Start return',
    returnSource: 'Original synchronized sale',
    returnInvoiceSearch: 'Search invoice number or date...',
    returnInvoicePagination: 'Return invoice pages',
    returnHistoryPagination: 'Return history pages',
    returnInvoicePage: 'Page :page of :pages',
    noReturnInvoices: 'No matching return invoices.',
    returnUnavailable: 'Unavailable for return',
    previousPage: 'Previous page',
    nextPage: 'Next page',
    returnQuantity: 'Return quantity',
    returnReason: 'Return reason',
    returnDetails: 'Return details',
    returnItemsTitle: 'Original invoice items',
    returnNotes: 'Notes (optional)',
    returnPersistence: 'Saved locally on this device and synchronized automatically when connected.',
    returnOfflineMode: 'Offline mode',
    returnOnlineMode: 'Connected',
    returnReasonPlaceholder: 'Example: wrong size or damaged product',
    returnDisposition: 'Disposition',
    returnNote: 'A queued return is not a refund and does not restore stock until it is approved and posted online.',
    returnSubmit: 'Save return for synchronization',
    returnQueued: 'Return saved locally and queued for secure synchronization.',
    returnSelectItemBeforeSave: 'Select at least one item before saving the return.',
    returnSyncing: 'Synchronizing offline returns…',
    returnSynced: 'Return synchronized and posted. Inventory restoration and refund are complete.',
    returnConflict: 'Return synchronization failed; the return is preserved for review.',
    returnPermissionExpired: 'Offline return permission is missing or expired. Reconnect and refresh authorization.',
    returnSourceUnavailable: 'The original sale is not synchronized or is not eligible for an offline return.',
    returnQuantityExceeded: 'Return quantity exceeds the locally available sold quantity.',
    returnNoLines: 'No eligible quantities remain on this sale.',
    returnRestock: 'Restock after approval',
    returnDamaged: 'Damaged',
    returnScrap: 'Scrap',
    returnRetry: 'Retry synchronization',
    returnRefresh: 'Refresh return authorization and eligible sales',
    returnSourcesHint: 'Online and synchronized offline sales from this branch, device, cashier, and shift are eligible. Connect and refresh to cache them before working offline.',
    returnNoSales: 'No eligible original sales are cached for this branch, device, cashier, and shift. Connect and refresh eligible sales.',
    returnSourcesRefreshFailed: 'Eligible sales could not be refreshed. Reconnect and refresh Returns before saving a return.',
    returnAllQuantitiesUsed: 'All cached return quantities have already been returned or reserved by local returns.',
    returnPendingState: 'Pending Sync',
    returnSyncedState: 'Synced',
    returnFailedState: 'Failed',
    pendingDocument: 'Pending synchronization',
    productFallback: 'Product',
    returnsTitle: 'Returns',
    salesHistory: 'Sales history',
    syncTitle: 'Synchronization',
    newReturn: 'New return',
    returnHistoryTitle: 'Return history',
    noReturnHistory: 'No returns saved for this shift.',
    approvalStatus: 'Approval',
    inventoryStatus: 'Inventory',
    refundStatus: 'Refund',
    draft: 'Draft',
    notPosted: 'Not posted',
    notStarted: 'Not started',
    noSalesHistory: 'No sales available in this history yet.',
    authorized: 'Authorized',
    validUntil: 'Valid until',
    purchased: 'Purchased',
    returnable: 'Returnable',
    soldQuantity: 'Sold',
    returnedQuantity: 'Returned',
    remainingQuantity: 'Remaining',
    estimatedRefund: 'Estimated refundable amount',
    refundMethods: 'Refund payment allocation',
    addRefundMethod: 'Add refund method',
    removeRefundMethod: 'Remove method',
    refundRemaining: 'Remaining to allocate',
    refundTotalMismatch: 'The refund payment amounts must add up to the return total.',
    refundMethodRequired: 'Select a different available method for each refund payment.',
    referenceRequired: 'Enter a reference for each selected payment method that requires one.',
    returnSubtitle: 'Return products to stock and distribute the refund',
    refundTotal: 'Total refund amount',
    refundAllocated: 'Allocated amount',
    returnInvoiceNumber: 'Invoice number',
    returnInvoiceDate: 'Invoice date',
    returnCustomer: 'Customer',
    returnWalkIn: 'Walk-in customer',
    closeDrawer: 'Close panel',
    syncDescription: 'Saved offline sales and synchronization errors. Return history is available in the Returns panel.',
    syncErrorHelp: 'Unable to synchronize. Refresh authorization and retry. Ask a supervisor if the error continues.',
};

function scopeKey(scope) {
    if (!scope || scopeFields.some((field) => !Number.isSafeInteger(Number(scope[field])) || Number(scope[field]) < 1)) {
        throw new Error('Invalid offline POS scope');
    }

    return scopeFields.map((field) => Number(scope[field])).join(':');
}

function snapshotCart(cart) {
    return Object.fromEntries(Object.entries(cart ?? {}).map(([variantId, line]) => [
        variantId,
        { quantity: line.quantity, discount_id: line.discount_id ?? null },
    ]));
}

function openDatabase() {
    if (databaseTask) return databaseTask;
    databaseTask = new Promise((resolve, reject) => {
        const request = indexedDB.open(databaseName, databaseVersion);
        request.onupgradeneeded = () => {
            const database = request.result;
            if (!database.objectStoreNames.contains(catalogStoreName)) {
                database.createObjectStore(catalogStoreName, { keyPath: 'scopeKey' });
            }
            const store = database.objectStoreNames.contains(salesStoreName)
                ? request.transaction.objectStore(salesStoreName)
                : database.createObjectStore(salesStoreName, { keyPath: 'client_transaction_id' });
            if (!store.indexNames.contains('scopeKey')) store.createIndex('scopeKey', 'scopeKey');
            if (!store.indexNames.contains('branchId')) store.createIndex('branchId', 'scope.branch_id');
            if (!store.indexNames.contains('deviceId')) store.createIndex('deviceId', 'scope.device_id');
            const returns = database.objectStoreNames.contains(returnsStoreName)
                ? request.transaction.objectStore(returnsStoreName)
                : database.createObjectStore(returnsStoreName, { keyPath: 'client_transaction_id' });
            if (!returns.indexNames.contains('scopeKey')) returns.createIndex('scopeKey', 'scopeKey');
        };
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error ?? new Error('Unable to open offline POS storage'));
        request.onblocked = () => reject(new Error('Close other POS tabs to upgrade offline storage'));
    });

    return databaseTask;
}

function storeRequest(database, storeName, mode, perform) {
    return new Promise((resolve, reject) => {
        const transaction = database.transaction(storeName, mode);
        const request = perform(transaction.objectStore(storeName));
        let result;
        request.onsuccess = () => { result = request.result; };
        request.onerror = () => reject(request.error ?? new Error('Offline POS storage request failed'));
        transaction.oncomplete = () => resolve(result);
        transaction.onabort = () => reject(transaction.error ?? new Error('Offline POS storage transaction aborted'));
    });
}

async function saveCatalog(catalog) {
    const allowedImages = new Set((catalog.products ?? []).flatMap((product) =>
        [product.image, ...(product.variants ?? []).map((variant) => variant.image)])
        .concat((catalog.return_sources ?? []).flatMap((sale) => (sale.result?.return_lines ?? []).map((line) => line.image)))
        .map(publicImageUrl).filter(Boolean));
    if (catalog.receipt_logo_url) allowedImages.add(catalog.receipt_logo_url);
    if (catalog.receipt_logo_fallback_url) allowedImages.add(catalog.receipt_logo_fallback_url);
    return updateCatalog(catalog.scopeKey, (existing) => ({
        ...catalog,
        offline_outbox: existing?.offline_outbox ?? catalog.offline_outbox,
        historical_verifications: existing?.historical_verifications ?? {},
        offline_images: Object.fromEntries(Object.entries(catalog.offline_images ?? existing?.offline_images ?? {})
            .filter(([url]) => allowedImages.has(url))),
        image_revision: catalog.image_revision ?? existing?.image_revision,
    }));
}

async function updateCatalog(key, update) {
    const database = await scopedDatabase(key, false);
    return new Promise((resolve, reject) => {
        const transaction = database.transaction(catalogStoreName, 'readwrite');
        const store = transaction.objectStore(catalogStoreName);
        const request = store.get(key);
        let result;
        let failure;
        request.onsuccess = () => {
            try {
                assertScope(key);
                result = update(request.result);
                store.put(result);
            } catch (error) {
                failure = error;
                transaction.abort();
            }
        };
        transaction.oncomplete = () => resolve(result);
        transaction.onabort = () => reject(failure ?? transaction.error ?? new Error('Unable to update offline outbox'));
    });
}

async function readCatalog(key) {
    const database = await scopedDatabase(key, false);
    const catalog = await storeRequest(database, catalogStoreName, 'readonly', (store) => store.get(key));
    if (!catalog || catalog.context !== contextCookie() || scopeKey(catalog.scope) !== key) return null;
    catalogContexts.set(key, catalog.context);
    return catalog;
}

async function saveSale(sale) {
    const database = await scopedDatabase(sale.scopeKey);
    return storeRequest(database, salesStoreName, 'readwrite', (store) => store.put(sale));
}

async function listSales(key, requireCatalog = true) {
    const database = await scopedDatabase(key, requireCatalog);
    return storeRequest(database, salesStoreName, 'readonly', (store) => store.index('scopeKey').getAll(key));
}

async function listSalesForBranch(branchId, key) {
    if (Number(key.split(':')[0]) !== Number(branchId)) throw new Error(labels.unavailable);
    const database = await scopedDatabase(key);
    return storeRequest(database, salesStoreName, 'readonly', (store) => store.index('branchId').getAll(Number(branchId)));
}

async function listReturns(key, requireCatalog = true) {
    const database = await scopedDatabase(key, requireCatalog);
    return storeRequest(database, returnsStoreName, 'readonly', (store) => store.index('scopeKey').getAll(key));
}

function returnSources(catalog, sales, key) {
    const sources = new Map(sales.filter((sale) => sale.scopeKey === key && sale.status === 'completed')
        .map((sale) => [sale.client_transaction_id, sale]));
    for (const sale of catalog?.return_sources ?? []) {
        if (scopeKey(sale.scope) === key && sale.status === 'completed') {
            sources.set(sale.client_transaction_id, { ...sale, scopeKey: key });
        }
    }
    return [...sources.values()];
}

async function updateSale(transactionId, update) {
    const database = await openDatabase();
    return new Promise((resolve, reject) => {
        const transaction = database.transaction(salesStoreName, 'readwrite');
        const store = transaction.objectStore(salesStoreName);
        const request = store.get(transactionId);
        request.onsuccess = () => {
            if (!request.result || request.result.scopeKey !== scopeKey(request.result.scope)) {
                transaction.abort();
                reject(new Error('Offline sale no longer exists'));
                return;
            }
            assertScope(request.result.scopeKey);
            store.put({ ...request.result, ...update });
        };
        request.onerror = () => reject(request.error ?? new Error('Unable to read offline sale'));
        transaction.oncomplete = () => resolve();
        transaction.onabort = () => reject(transaction.error ?? new Error('Unable to update offline sale'));
    });
}

async function updateReturn(transactionId, update) {
    const database = await openDatabase();
    return new Promise((resolve, reject) => {
        const transaction = database.transaction(returnsStoreName, 'readwrite');
        const store = transaction.objectStore(returnsStoreName);
        const request = store.get(transactionId);
        request.onsuccess = () => {
            if (!request.result || catalogContexts.get(request.result.scopeKey) !== contextCookie()) {
                transaction.abort();
                reject(new Error('Offline return no longer exists'));
                return;
            }
            store.put({ ...request.result, ...update });
        };
        request.onerror = () => reject(request.error ?? new Error('Unable to read offline return'));
        transaction.oncomplete = () => resolve();
        transaction.onabort = () => reject(transaction.error ?? new Error('Unable to update offline return'));
    });
}

function decimalUnits(value) {
    const text = String(value);
    if (!decimalPattern.test(text)) throw new Error('Invalid cached decimal');
    const [whole, fraction = ''] = text.split('.');
    return BigInt(whole) * 10000n + BigInt(fraction.padEnd(4, '0'));
}

function decimalText(units) {
    return `${units / 10000n}.${String(units % 10000n).padStart(4, '0')}`;
}

function wholeQuantityUnits(value) {
    if (!decimalPattern.test(String(value))) throw new Error(labels.wholeQuantity);
    const units = decimalUnits(value);
    if (units < 10000n || units % 10000n !== 0n) throw new Error(labels.wholeQuantity);
    return units;
}

function formatQuantity(value) {
    return formatNumeric(value);
}

function formatMoney(value) {
    return formatCurrency(value, labels.currency);
}

function formatMoneyAmount(value) {
    return formatNumeric(value);
}

function formatScaledDecimal(units) {
    const sign = units < 0n ? '-' : '';
    const absolute = units < 0n ? -units : units;

    return formatNumeric(`${sign}${absolute / 10000n}.${String(absolute % 10000n).padStart(4, '0')}`);
}

function formatMoneyUnits(units) {
    return `${formatScaledDecimal(units)} ${labels.currency}`;
}

function returnQuantityStep(value, direction, available) {
    const current = wholeQuantityUnits(value);
    const next = current + BigInt(direction) * 10000n;
    return normalizeNumericInput(decimalText(next < 10000n || next > available ? current : next));
}

async function validateSyncQuantities(record, items, update) {
    try {
        for (const item of items) wholeQuantityUnits(item.quantity);
        return true;
    } catch (error) {
        await update(record.client_transaction_id, {
            status: 'conflict', next_retry_at: null, error: labels.wholeQuantity,
            error_history: appendSyncError(record, 422, labels.wholeQuantity),
        });
        return false;
    }
}

function roundedRatio(numerator, denominator) {
    return (numerator + denominator / 2n) / denominator;
}

function isSaleReservedAgainstCatalog(sale, capturedAt) {
    if (['cancelled', 'archived'].includes(sale.status)) return false;
    return sale.status !== 'completed'
        || !sale.synced_at
        || Date.parse(sale.synced_at) > Date.parse(capturedAt);
}

function applyLocalStock(catalog, sales) {
    if (!catalog) return null;
    const reservations = new Map();
    for (const sale of sales) {
        if (!isSaleReservedAgainstCatalog(sale, catalog.captured_at)) continue;
        for (const item of sale.sale?.items ?? []) {
            const key = Number(item.variant_id);
            reservations.set(key, (reservations.get(key) ?? 0n) + decimalUnits(item.quantity));
        }
    }

    return {
        ...catalog,
        products: catalog.products.map((product) => ({
            ...product,
            variants: product.variants.map((variant) => {
                const available = decimalUnits(variant.available ?? '0') - (reservations.get(Number(variant.id)) ?? 0n);
                return { ...variant, available: decimalText(available > 0n ? available : 0n) };
            }),
        })),
    };
}

async function queueOfflineSale(sale, deviceId, deviceCode) {
    for (const item of [...sale.sale.items, ...sale.quote.items]) wholeQuantityUnits(item.quantity);
    if (sale.scopeKey !== scopeKey(sale.scope) || Number(deviceId) !== Number(sale.scope.device_id)) throw new Error(labels.unavailable);
    const database = await scopedDatabase(sale.scopeKey);
    return new Promise((resolve, reject) => {
        const transaction = database.transaction([catalogStoreName, salesStoreName], 'readwrite');
        const catalogRequest = transaction.objectStore(catalogStoreName).get(sale.scopeKey);
        const store = transaction.objectStore(salesStoreName);
        const branchSalesRequest = store.index('branchId').getAll(Number(sale.scope.branch_id));
        const deviceSalesRequest = store.index('scopeKey').getAll(sale.scopeKey);
        const results = {};
        let failure = null;
        const rejectTransaction = (error) => {
            failure = error;
            transaction.abort();
        };
        const validateAndQueue = () => {
            assertScope(sale.scopeKey);
            if (Object.keys(results).length < 3) return;
            if (!results.catalog) {
                rejectTransaction(new Error('The cached catalog is unavailable. Refresh before selling offline.'));
                return;
            }
            const catalog = results.catalog;
            if (!catalog.offline_outbox?.registered) {
                rejectTransaction(new Error(labels.outboxMembership));
                return;
            }
            if (results.branchSales.filter((existing) => existing.scopeKey === sale.scopeKey).length >= 10000) {
                rejectTransaction(new Error(labels.outboxPending));
                return;
            }
            sale.outbox_id = catalog.offline_outbox.id;
            const effective = applyLocalStock(catalog, results.branchSales);
            const availableByVariant = new Map(effective.products.flatMap((product) => product.variants.map((variant) => [
                Number(variant.id),
                decimalUnits(variant.available ?? '0'),
            ])));
            for (const item of sale.sale.items) {
                if (decimalUnits(item.quantity) > (availableByVariant.get(Number(item.variant_id)) ?? 0n)) {
                    rejectTransaction(new Error('The cached stock estimate is insufficient after pending offline sales.'));
                    return;
                }
            }

            const deviceSales = results.deviceSales.sort((left, right) => left.created_at.localeCompare(right.created_at));
            let sequence = deviceSales.reduce((highest, existing) => {
                const match = existing.local_reference?.match(/-S(\d+)$/);
                return match ? Math.max(highest, Number(match[1])) : highest;
            }, 0);
            for (const existing of deviceSales) {
                if (existing.local_reference) continue;
                sequence += 1;
                existing.local_reference = readableSaleReference(deviceCode, sequence);
                store.put(existing);
            }
            sequence += 1;
            sale.local_reference = readableSaleReference(deviceCode, sequence);
            store.add(sale);
        };
        catalogRequest.onsuccess = () => { results.catalog = catalogRequest.result; validateAndQueue(); };
        branchSalesRequest.onsuccess = () => { results.branchSales = branchSalesRequest.result; validateAndQueue(); };
        deviceSalesRequest.onsuccess = () => { results.deviceSales = deviceSalesRequest.result; validateAndQueue(); };
        for (const request of [catalogRequest, branchSalesRequest, deviceSalesRequest]) {
            request.onerror = () => rejectTransaction(request.error ?? new Error('Unable to reserve local stock'));
        }
        transaction.oncomplete = () => resolve(sale);
        transaction.onabort = () => reject(failure ?? transaction.error ?? new Error('Unable to reserve local stock'));
    });
}

async function queueOfflineReturn(offlineReturn) {
    for (const item of offlineReturn.return.items) wholeQuantityUnits(item.quantity);
    if (offlineReturn.scopeKey !== scopeKey(offlineReturn.scope)) throw new Error(labels.unavailable);
    const database = await scopedDatabase(offlineReturn.scopeKey);
    return new Promise((resolve, reject) => {
        const transaction = database.transaction([catalogStoreName, salesStoreName, returnsStoreName], 'readwrite');
        const catalogRequest = transaction.objectStore(catalogStoreName).get(offlineReturn.scopeKey);
        const salesRequest = transaction.objectStore(salesStoreName).get(offlineReturn.source_client_transaction_id);
        const store = transaction.objectStore(returnsStoreName);
        const returnsRequest = store.index('scopeKey').getAll(offlineReturn.scopeKey);
        const results = {};
        let failure = null;
        const rejectTransaction = (error) => {
            failure = error;
            transaction.abort();
        };
        const validateAndQueue = () => {
            assertScope(offlineReturn.scopeKey);
            if (Object.keys(results).length < 3) return;
            if (!results.catalog) {
                rejectTransaction(new Error(labels.unavailable));
                return;
            }
            const sourceSale = returnSources(results.catalog, results.sourceSale ? [results.sourceSale] : [], offlineReturn.scopeKey)
                .find((sale) => sale.client_transaction_id === offlineReturn.source_client_transaction_id);
            if (!sourceSale || results.catalog.return_sources_refresh_failed) {
                rejectTransaction(new Error(labels.returnSourceUnavailable));
                return;
            }
            const authorization = results.catalog.return_authorization;
            if (!authorization?.can_create_returns || !authorization.token
                || !Number.isFinite(Date.parse(authorization.expires_at))
                || Date.parse(authorization.expires_at) <= Date.now()) {
                rejectTransaction(new Error(labels.returnPermissionExpired));
                return;
            }
            if (sourceSale.status !== 'completed' || sourceSale.scopeKey !== offlineReturn.scopeKey
                || !Array.isArray(sourceSale.result?.return_lines)) {
                rejectTransaction(new Error(labels.returnSourceUnavailable));
                return;
            }
            const localReservations = new Map();
            for (const existing of results.returns) {
                if (existing.source_client_transaction_id !== offlineReturn.source_client_transaction_id
                    || existing.status === 'cancelled') continue;
                for (const item of existing.return.items) {
                    const itemId = Number(item.sales_delivery_item_id);
                    localReservations.set(itemId, (localReservations.get(itemId) ?? 0n) + decimalUnits(item.quantity));
                }
            }
            const sourceLines = new Map(sourceSale.result.return_lines.map((line) => [Number(line.sales_delivery_item_id), line]));
            const requestedItems = new Set();
            for (const item of offlineReturn.return.items) {
                const sourceLine = sourceLines.get(Number(item.sales_delivery_item_id));
                if (!sourceLine || requestedItems.has(Number(item.sales_delivery_item_id))
                    || Number(sourceLine.sales_invoice_item_id) !== Number(item.sales_invoice_item_id)) {
                    rejectTransaction(new Error(labels.returnSourceUnavailable));
                    return;
                }
                const available = decimalUnits(sourceLine.remaining ?? sourceLine.quantity)
                    - (localReservations.get(Number(item.sales_delivery_item_id)) ?? 0n);
                requestedItems.add(Number(item.sales_delivery_item_id));
                if (decimalUnits(item.quantity) <= 0n || decimalUnits(item.quantity) > available) {
                    rejectTransaction(new Error(labels.returnQuantityExceeded));
                    return;
                }
            }
            offlineReturn.authorization_token = authorization.token;
            store.add(offlineReturn);
        };
        catalogRequest.onsuccess = () => { results.catalog = catalogRequest.result; validateAndQueue(); };
        salesRequest.onsuccess = () => { results.sourceSale = salesRequest.result; validateAndQueue(); };
        returnsRequest.onsuccess = () => { results.returns = returnsRequest.result; validateAndQueue(); };
        for (const request of [catalogRequest, salesRequest, returnsRequest]) {
            request.onerror = () => rejectTransaction(request.error ?? new Error('Unable to reserve local return quantity'));
        }
        transaction.oncomplete = () => resolve(offlineReturn);
        transaction.onabort = () => reject(failure ?? transaction.error ?? new Error('Unable to reserve local return quantity'));
    });
}

function localQuote(catalog, cart, manualDiscountType = null, manualDiscountValue = '0', applyTaxes = true) {
    const variants = new Map(catalog.products.flatMap((product) => product.variants.map((variant) => [
        variant.id,
        { ...variant, product, discounts: product.discounts ?? [] },
    ])));
    const items = Object.entries(cart).map(([id, line]) => {
        const variant = variants.get(Number(id));
        const quantity = wholeQuantityUnits(line.quantity);
        if (!variant || quantity > decimalUnits(variant.available ?? '0')) {
            throw new Error('The cached stock estimate is insufficient');
        }
        const subtotal = roundedRatio(quantity * decimalUnits(variant.price), 10000n);
        const discount = line.discount_id === null ? null : variant.discounts.find((item) => item.id === line.discount_id);
        if (line.discount_id !== null && !discount) throw new Error('The cached discount is no longer available');
        const discountAmount = discount
            ? roundedRatio(subtotal * decimalUnits(discount.value), 1000000n)
            : 0n;
        const taxable = subtotal - discountAmount;
        const taxAmount = (applyTaxes ? variant.taxes ?? [] : []).reduce((sum, tax) => {
            if (tax.type !== 'percentage' || tax.price_inclusion !== 'excluded') {
                throw new Error('The cached tax policy cannot be estimated offline');
            }
            return sum + roundedRatio(taxable * decimalUnits(tax.rate), 1000000n);
        }, 0n);

        return {
            variant_id: Number(id),
            quantity: decimalText(quantity),
            discount_id: line.discount_id,
            unit_price: decimalText(decimalUnits(variant.price)),
            subtotal: decimalText(subtotal),
            discount_amount: decimalText(discountAmount),
            tax_amount: decimalText(taxAmount),
            line_total: decimalText(taxable + taxAmount),
        };
    }).sort((left, right) => left.variant_id - right.variant_id);
    const discountValue = manualDiscountType ? decimalUnits(manualDiscountValue || '0') : 0n;
    const discountBase = items.reduce((sum, item) => sum + decimalUnits(item.subtotal) - decimalUnits(item.discount_amount), 0n);
    const manualDiscount = manualDiscountType === 'percentage' ? roundedRatio(discountBase * discountValue, 1000000n) : discountValue;
    if ((manualDiscountType && !['fixed', 'percentage'].includes(manualDiscountType))
        || (manualDiscountType === 'percentage' && discountValue > 1000000n) || manualDiscount > discountBase) {
        throw new Error(labels.invalidDiscount);
    }
    let allocatedDiscount = 0n;
    for (const [index, item] of items.entries()) {
        const base = decimalUnits(item.subtotal) - decimalUnits(item.discount_amount);
        const remaining = manualDiscount - allocatedDiscount;
        const proportional = index === items.length - 1 ? remaining
            : discountBase > 0n ? roundedRatio(manualDiscount * base, discountBase) : 0n;
        const allocation = [proportional, remaining, base].reduce((minimum, value) => value < minimum ? value : minimum);
        allocatedDiscount += allocation;
        item.manual_discount_amount = decimalText(allocation);
        if (allocation === 0n) continue;
        const taxable = base - allocation;
        const tax = (applyTaxes ? variants.get(item.variant_id).taxes ?? [] : []).reduce((sum, rate) => sum + roundedRatio(taxable * decimalUnits(rate.rate), 1000000n), 0n);
        item.discount_amount = decimalText(decimalUnits(item.discount_amount) + allocation);
        item.tax_amount = decimalText(tax);
        item.line_total = decimalText(taxable + tax);
    }
    const totals = {
        subtotal: items.reduce((sum, item) => sum + decimalUnits(item.subtotal), 0n),
        discount_amount: items.reduce((sum, item) => sum + decimalUnits(item.discount_amount), 0n),
        tax_amount: items.reduce((sum, item) => sum + decimalUnits(item.tax_amount), 0n),
        total_amount: items.reduce((sum, item) => sum + decimalUnits(item.line_total), 0n),
    };

    return Object.fromEntries([
        ['items', items],
        ['manual_discount_type', manualDiscount > 0n ? manualDiscountType : null],
        ['manual_discount_value', decimalText(discountValue)],
        ['manual_discount_amount', decimalText(manualDiscount)],
        ...Object.entries(totals).map(([field, amount]) => [field, decimalText(amount)]),
    ]);
}

function paymentSurcharge(method, baseAmount) {
    const amount = decimalUnits(baseAmount);
    if (amount <= 0n || !method?.surcharge_enabled || method.type === 'cash') return 0n;
    if (method.surcharge_type === 'percentage') {
        return roundedRatio(amount * decimalUnits(method.surcharge_value), 1000000n);
    }
    return decimalUnits(method.surcharge_value);
}

function makeElement(tag, className, text) {
    const element = document.createElement(tag);
    if (className) element.className = className;
    if (text !== undefined) element.textContent = cashierText(text);
    return element;
}

function checkoutIcon(name) {
    const paths = {
        cart: 'M2.25 3h1.5l2.7 12h12.6l2.7-9H4.5M8.25 20.25h.01M17.25 20.25h.01',
        card: 'M3 5.25h18v13.5H3zM3 9h18M6 14.25h4.5',
        cash: 'M2.25 6h19.5v12H2.25zM9 12a3 3 0 1 0 6 0a3 3 0 1 0-6 0M5.25 12h.01M18.75 12h.01',
        bank: 'm3 9 9-6 9 6H3Zm2.25 3v6m4.5-6v6m4.5-6v6m4.5-6v6M3 21h18',
        wallet: 'M3 5.25h15v3M3 5.25v13.5h18V8.25H6a3 3 0 0 1-3-3ZM16.5 12v3H21M17.25 13.5h.01',
        layers: 'm3 7 9-4 9 4-9 4-9-4Zm0 5 9 4 9-4M3 17l9 4 9-4',
        receipt: 'M6 3h12v18l-3-1.5-3 1.5-3-1.5L6 21V3Zm3 4.5h6m-6 4.5h6m-6 4.5h3',
        calendar: 'M8 3v4m8-4v4M3 10h18M4 5h16v16H4V5Zm3 9h3m4 0h3m-10 4h3',
        user: 'M15.75 6.75a3.75 3.75 0 1 1-7.5 0a3.75 3.75 0 0 1 7.5 0ZM4.5 21v-2.25a7.5 7.5 0 0 1 15 0V21',
        trash: 'M4.5 6h15M9 6V3h6v3M6 6l.75 15h10.5L18 6M10 10v7m4-7v7',
        close: 'm6 6 12 12M6 18 18 6',
        plus: 'M12 4.5v15M4.5 12h15',
        check: 'm5 12 4 4L19 6',
        down: 'm6 9 6 6 6-6',
        grid: 'M3 3h6v6H3zM15 3h6v6h-6zM3 15h6v6H3zM15 15h6v6h-6z',
        tag: 'M3 3h7.5L21 13.5 13.5 21 3 10.5V3Zm4.5 4.5h.01',
    };
    const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    for (const [key, value] of Object.entries({ viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', 'stroke-width': '1.6', 'stroke-linecap': 'round', 'stroke-linejoin': 'round', 'aria-hidden': 'true' })) icon.setAttribute(key, value);
    const path = document.createElementNS(icon.namespaceURI, 'path');
    path.setAttribute('d', paths[name] ?? paths.card);
    icon.append(path);
    return icon;
}

function wrapFilamentInput(input, suffix = null) {
    input.classList.add(input.tagName === 'SELECT' ? 'fi-select-input' : 'fi-input');
    const wrapper = makeElement('div', 'fi-input-wrp');
    const content = makeElement('div', 'fi-input-wrp-content-ctn');
    content.append(input);
    wrapper.append(content);
    if (suffix) wrapper.append(makeElement('span', 'fox-pos-local-suffix', suffix));
    return wrapper;
}

function cashierText(value) {
    const text = String(value ?? '');
    if (/SQLSTATE|Exception|No query results for model|\b\w+_id\b|idempotency|authorization_token|\bid\s*[:=#]\s*\d+/i.test(text)) {
        return labels.syncErrorHelp;
    }
    return text.replace(/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/gi, labels.pendingDocument);
}

function installTerminalPresentation(root, elements, host, signal) {
    const makeDrawer = (id, title) => {
        const dialog = makeElement('dialog', 'fox-pos-drawer');
        dialog.id = id;
        const heading = makeElement('header', 'fox-pos-drawer-heading');
        const titleElement = makeElement('h2', '', title);
        titleElement.id = `${id}-heading`;
        dialog.setAttribute('aria-labelledby', titleElement.id);
        const close = makeElement('button', 'fox-pos-drawer-close', '×');
        close.type = 'button';
        close.dataset.posDialogClose = '';
        close.setAttribute('aria-label', labels.closeDrawer);
        heading.append(titleElement, close);
        dialog.append(heading);
        host.append(dialog);
        return dialog;
    };
    const returns = makeDrawer('pos-returns-drawer', labels.returnsTitle);
    const returnHeading = returns.querySelector('h2');
    const returnTitle = makeElement('div', 'fox-pos-return-title');
    const returnTitleText = makeElement('div');
    returnHeading.replaceWith(returnTitle);
    returnTitleText.append(returnHeading, makeElement('p', '', labels.returnSubtitle));
    returnTitle.append(checkoutIcon('receipt'), returnTitleText);
    const connection = makeElement('span', 'fox-pos-return-connection');
    const updateReturnConnection = () => {
        connection.textContent = navigator.onLine ? labels.returnOnlineMode : labels.returnOfflineMode;
        connection.dataset.online = String(navigator.onLine);
    };
    updateReturnConnection();
    window.addEventListener('online', updateReturnConnection, { signal });
    window.addEventListener('offline', updateReturnConnection, { signal });
    returns.querySelector('.fox-pos-drawer-heading h2').after(connection);
    returns.append(elements.returns);
    const history = makeDrawer('pos-local-history-drawer', labels.salesHistory);
    const sync = makeDrawer('pos-sync-drawer', labels.syncTitle);
    sync.append(makeElement('p', 'fox-pos-drawer-description', labels.syncDescription), elements.status.parentElement);
    const queue = makeElement('div', 'fox-pos-drawer-content');
    sync.append(queue);
    const tabs = makeElement('div', 'fox-pos-drawer-tabs');
    const newReturn = makeElement('button', '', labels.newReturn);
    const returnHistory = makeElement('button', '', labels.returnHistoryTitle);
    newReturn.type = returnHistory.type = 'button';
    newReturn.prepend(checkoutIcon('plus'));
    returnHistory.prepend(checkoutIcon('receipt'));
    newReturn.setAttribute('aria-controls', 'pos-return-form');
    returnHistory.setAttribute('aria-controls', 'pos-return-history');
    elements.returnForm.id = 'pos-return-form';
    elements.returnHistory.id = 'pos-return-history';
    const showReturnView = (showHistory) => {
        elements.returnForm.hidden = showHistory;
        elements.returnHistory.hidden = !showHistory;
        newReturn.setAttribute('aria-pressed', String(!showHistory));
        returnHistory.setAttribute('aria-pressed', String(showHistory));
    };
    newReturn.addEventListener('click', () => showReturnView(false));
    returnHistory.addEventListener('click', () => showReturnView(true));
    tabs.append(newReturn, returnHistory);
    elements.returns.prepend(tabs);
    showReturnView(false);
    let opener = null;
    const openDrawer = (dialog, trigger) => {
        if (!dialog || dialog.open) return;
        root.querySelectorAll('dialog[open]').forEach((current) => current.close());
        opener = trigger ?? document.activeElement;
        root.querySelectorAll('[data-pos-nav][aria-expanded]').forEach((button) => {
            button.setAttribute('aria-expanded', String(button === trigger));
        });
        dialog.showModal();
        dialog.querySelector('[data-pos-dialog-close]')?.focus();
    };
    const openReturns = (trigger) => {
        showReturnView(false);
        openDrawer(returns, trigger ?? root.querySelector('[data-pos-nav="returns"]'));
    };
    const onClick = (event) => {
        if (event.target.closest('[data-pos-open-stock-filters]')) {
            root.querySelector('[data-pos-stock-filter-sheet]')?.showModal();
            return;
        }
        if (event.target.closest('[data-pos-close-stock-filters]')) {
            event.target.closest('[data-pos-stock-filter-sheet]')?.close();
            return;
        }
        if (event.target.closest('button')?.getAttribute('wire:click')?.startsWith('openReceipt')) {
            event.target.closest('dialog')?.close();
        }
        const close = event.target.closest('[data-pos-dialog-close]');
        if (close) {
            close.closest('dialog')?.close();
            return;
        }
        const trigger = event.target.closest('[data-pos-nav]');
        if (!trigger) return;
        const view = trigger.dataset.posNav;
        if (view === 'returns' && trigger instanceof HTMLAnchorElement) {
            const operatingMode = root.querySelector('[data-pos-operating-mode]')?.dataset.mode;
            if (operatingMode !== 'offline') return;
            event.preventDefault();
        }
        if (view === 'more') {
            root.querySelector('[data-pos-mobile-more-menu]')?.showModal();
            return;
        }
        const moreMenu = root.querySelector('[data-pos-mobile-more-menu]');
        if (moreMenu?.open) moreMenu.close();
        root.querySelectorAll('[data-pos-nav]').forEach((button) => {
            if (button === trigger) button.setAttribute('aria-current', 'page');
            else button.removeAttribute('aria-current');
        });
        if (view === 'returns') openReturns(trigger);
        if (view === 'history') {
            history.append(elements.sales);
            const onlineHistoryDrawer = root.querySelector('[data-pos-online-history-dialog]');
            const historyDrawer = root.dataset.posOperatingMode === 'offline' || !onlineHistoryDrawer
                ? history : onlineHistoryDrawer;
            openDrawer(historyDrawer, trigger);
        }
        if (view === 'sync') {
            queue.append(elements.sales);
            openDrawer(sync, trigger);
        }
        if (view === 'sales') {
            root.querySelectorAll('dialog[open]').forEach((dialog) => dialog.close());
            root.querySelector('[data-pos-stock-explorer]')?.setAttribute('hidden', '');
            root.querySelector('.fox-pos-workspace')?.removeAttribute('hidden');
            root.querySelector('[data-pos-online]:not([hidden]) input[type="search"], [data-pos-local]:not([hidden]) input[type="search"]')?.focus();
        }
        if (view === 'stock-explorer') {
            root.querySelectorAll('dialog[open]').forEach((dialog) => dialog.close());
            root.querySelector('.fox-pos-workspace')?.setAttribute('hidden', '');
            root.querySelector('[data-pos-stock-explorer]')?.removeAttribute('hidden');
            root.querySelector('[data-pos-stock-explorer] [data-stock-search-name]')?.focus();
        }
    };
    const onClose = (event) => {
        if (!(event.target instanceof HTMLDialogElement)) return;
        root.querySelectorAll('[data-pos-nav][aria-expanded]').forEach((button) => button.setAttribute('aria-expanded', 'false'));
        if (!root.querySelector('dialog[open]') && opener?.isConnected) opener.focus();
    };
    root.addEventListener('click', onClick, { signal });
    root.addEventListener('close', onClose, { capture: true, signal });
    const requestedView = window.location.hash.slice(1);
    if (['returns', 'history', 'sync'].includes(requestedView)) {
        queueMicrotask(() => {
            if (!signal.aborted) root.querySelector(`[data-pos-nav="${requestedView}"]`)?.click();
        });
    }
    const onKeydown = (event) => {
        if (event.key === 'F12' && root.querySelector('dialog[open]')) {
            event.preventDefault();
            event.stopPropagation();
        }
    };
    root.addEventListener('keydown', onKeydown, { signal });
    const observer = new MutationObserver(() => {
        for (const element of root.querySelectorAll('[data-local-status], [data-local-return-status]')) {
            const safeText = cashierText(element.textContent);
            if (safeText !== element.textContent) element.textContent = safeText;
        }
    });
    observer.observe(root, { childList: true, characterData: true, subtree: true });
    const destroy = () => {
        observer.disconnect();
    };
    signal.addEventListener('abort', destroy, { once: true });

    return { openReturns, destroy };
}

function uuid() {
    if (typeof crypto.randomUUID === 'function') return crypto.randomUUID();
    throw new Error('This browser cannot create secure offline sale identifiers');
}

function readableSaleReference(deviceCode, sequence) {
    const code = String(deviceCode).replace(/[^A-Z0-9-]/gi, '') || 'POS';

    return `${code}-S${String(sequence).padStart(4, '0')}`;
}

function receiptBarcode(value) {
    if (typeof value !== 'string' || !/^[\x20-\x7e]{1,255}$/.test(value)) return null;
    const patterns = [
        '212222','222122','222221','121223','121322','131222','122213','122312','132212','221213',
        '221312','231212','112232','122132','122231','113222','123122','123221','223211','221132',
        '221231','213212','223112','312131','311222','321122','321221','312212','322112','322211',
        '212123','212321','232121','111323','131123','131321','112313','132113','132311','211313',
        '231113','231311','112133','112331','132131','113123','113321','133121','313121','211331',
        '231131','213113','213311','213131','311123','311321','331121','312113','312311','332111',
        '314111','221411','431111','111224','111422','121124','121421','141122','141221','112214',
        '112412','122114','122411','142112','142211','241211','221114','413111','241112','134111',
        '111242','121142','121241','114212','124112','124211','411212','421112','421211','212141',
        '214121','412121','111143','111341','131141','114113','114311','411113','411311','113141',
        '114131','311141','411131','211412','211214','211232','2331112',
    ];
    const values = Array.from(value, (character) => character.charCodeAt(0) - 32);
    const checksum = values.reduce((sum, code, index) => sum + code * (index + 1), 104) % 103;
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('role', 'img');
    svg.setAttribute('aria-label', value);
    svg.setAttribute('shape-rendering', 'crispEdges');
    const background = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
    background.setAttribute('width', '100%');
    background.setAttribute('height', '100%');
    background.setAttribute('fill', 'white');
    svg.append(background);
    let position = 11;
    for (const code of [104, ...values, checksum, 106]) {
        Array.from(patterns[code], Number).forEach((width, index) => {
            if (index % 2 === 0) {
                const bar = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
                bar.setAttribute('x', String(position));
                bar.setAttribute('y', '0');
                bar.setAttribute('width', String(width));
                bar.setAttribute('height', '80');
                bar.setAttribute('fill', 'black');
                svg.append(bar);
            }
            position += width;
        });
    }
    svg.setAttribute('viewBox', `0 0 ${position + 11} 80`);
    svg.setAttribute('height', '26.4mm');
    svg.setAttribute('width', `${(position + 11) * 0.33}mm`);
    return svg;
}

function syncFailureMessage(response, body, labels) {
    const validationErrors = Object.values(body?.errors ?? {}).flat().filter((message) => typeof message === 'string');
    if (validationErrors.length > 0) {
        return [...new Set(validationErrors)].join(' ');
    }

    if (typeof body?.message === 'string' && body.message.trim() !== '') {
        return body.message.trim();
    }

    if (response.redirected) {
        return labels.signInAgain;
    }

    return labels.syncRejected.replace(':status', String(response.status));
}

function appendSyncError(sale, status, message) {
    const history = Array.isArray(sale.error_history) ? sale.error_history : [];

    return [...history.slice(-9), { status, message, at: new Date().toISOString() }];
}

async function assignLocalReferences(key, deviceCode, newSale = null) {
    const database = await scopedDatabase(key);
    return new Promise((resolve, reject) => {
        const transaction = database.transaction(salesStoreName, 'readwrite');
        const store = transaction.objectStore(salesStoreName);
        const request = store.index('scopeKey').getAll(key);
        let sales = [];

        request.onsuccess = () => {
            assertScope(key);
            sales = request.result.sort((left, right) => left.created_at.localeCompare(right.created_at));
            let sequence = sales.reduce((highest, sale) => {
                const match = sale.local_reference?.match(/-S(\d+)$/);

                return match ? Math.max(highest, Number(match[1])) : highest;
            }, 0);

            for (const sale of sales) {
                if (sale.local_reference) continue;
                sequence += 1;
                sale.local_reference = readableSaleReference(deviceCode, sequence);
                store.put(sale);
            }

            if (newSale) {
                sequence += 1;
                newSale.local_reference = readableSaleReference(deviceCode, sequence);
                store.add(newSale);
                sales.push(newSale);
            }
        };
        request.onerror = () => reject(request.error ?? new Error('Unable to allocate an offline sale reference'));
        transaction.oncomplete = () => resolve(sales);
        transaction.onabort = () => reject(transaction.error ?? new Error('Unable to save the offline sale reference'));
    });
}

function publicImageUrl(image) {
    if (!image) return null;
    try {
        const url = new URL(image, location.href);
        if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password || url.hash
            || (url.search && !/^\?v=[a-f0-9]{12}$/i.test(url.search))
            || !/^\/(?:storage\/(?:products|branding\/logos)|images)\/[a-zA-Z0-9_./%-]+\.(?:png|jpe?g|webp|gif|svg|avif)$/i.test(url.pathname)
            || /(?:\.\.|%2e|%2f|%5c)/i.test(url.pathname)) return null;
        return new URL(url.pathname + url.search, location.origin).href;
    } catch {
        return null;
    }
}

async function thumbnailResponse(url) {
    const response = await fetch(url, { credentials: 'omit', cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(5000) });
    if (response.status === 404 || response.status === 410) return null;
    if (!response.ok) throw new Error('Public image unavailable');
    const type = response.headers.get('content-type') ?? '';
    if (!type.startsWith('image/') || /private|no-store/i.test(response.headers.get('cache-control') ?? '')) return null;
    const reader = response.body.getReader();
    const chunks = [];
    let bytes = 0;
    while (true) {
        const { done, value } = await reader.read();
        if (done) break;
        bytes += value.byteLength;
        if (bytes > 8 * 1024 * 1024) {
            await reader.cancel();
            return null;
        }
        chunks.push(value);
    }
    const blob = new Blob(chunks, { type });
    const objectUrl = URL.createObjectURL(blob);
    try {
        const image = new Image();
        image.src = objectUrl;
        await image.decode();
        if (type.toLowerCase().startsWith('image/webp')
            && Math.max(image.naturalWidth, image.naturalHeight) <= 480) return blob;
        const scale = Math.min(1, 480 / Math.max(image.naturalWidth, image.naturalHeight));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(image.naturalWidth * scale));
        canvas.height = Math.max(1, Math.round(image.naturalHeight * scale));
        canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);
        return await new Promise((resolve) => canvas.toBlob(resolve, 'image/webp', 0.82));
    } finally {
        URL.revokeObjectURL(objectUrl);
    }
}

async function cacheCatalogImages(catalog) {
    const urls = new Set((catalog.products ?? []).flatMap((product) =>
        [product.image, ...(product.variants ?? []).map((variant) => variant.image)])
        .concat((catalog.return_sources ?? []).flatMap((sale) => (sale.result?.return_lines ?? []).map((line) => line.image)))
        .map(publicImageUrl).filter(Boolean));
    if (catalog.receipt_logo_url) urls.add(catalog.receipt_logo_url);
    if (catalog.receipt_logo_fallback_url) urls.add(catalog.receipt_logo_fallback_url);
    const previous = (await readCatalog(catalog.scopeKey))?.offline_images ?? {};
    let budget = offlineImageBudget;
    try {
        const estimate = await navigator.storage?.estimate();
        if (Number.isFinite(estimate?.quota) && Number.isFinite(estimate?.usage)) {
            const replacedBytes = Object.values(previous).reduce((sum, image) => sum + (image instanceof Blob ? image.size : 0), 0);
            budget = Math.min(budget, Math.max(0, estimate.quota - estimate.usage - 4 * 1024 * 1024 + replacedBytes));
        }
    } catch { /* Storage estimates are advisory; the bounded write still handles quota failures. */ }
    const images = {};
    let bytes = 0;
    const pending = [...urls].slice(0, 512);
    await Promise.all(Array.from({ length: 4 }, async () => {
        while (pending.length) {
            const url = pending.pop();
            let image;
            try {
                image = await thumbnailResponse(url);
            } catch {
                image = previous[url];
            }
            if (image instanceof Blob && bytes + image.size <= budget) {
                images[url] = image;
                bytes += image.size;
            }
        }
    }));
    try {
        await updateCatalog(catalog.scopeKey, (current) => {
            if (current.captured_at !== catalog.captured_at) return current;
            const replacementReady = catalog.receipt_logo_url && images[catalog.receipt_logo_url] instanceof Blob;
            if (replacementReady && catalog.receipt_logo_fallback_url) delete images[catalog.receipt_logo_fallback_url];

            return { ...current, offline_images: images, image_revision: uuid(),
                receipt_logo_fallback_url: replacementReady ? null : catalog.receipt_logo_fallback_url };
        });
    } catch (error) {
        console.warn('POS image storage is full or unavailable; saved sales are unaffected.', error);
    }
}

let selectedReceipt = null;
let printPending = false;
let activePrintJob = null;
const automaticallyPrintedReceipts = new Set();
const receiptPaperWidths = ['80mm', '58mm', '50mm'];
const receiptPaperStorageKey = 'fox-hema-pos-receipt-paper-width';
let selectedReceiptPaperWidth = null;

function receiptPaperWidth(fallback = '80mm') {
    try {
        const saved = localStorage.getItem(receiptPaperStorageKey);
        if (receiptPaperWidths.includes(saved)) return saved;
    } catch {}
    return selectedReceiptPaperWidth ?? (receiptPaperWidths.includes(fallback) ? fallback : '80mm');
}

function setReceiptPaperWidth(width) {
    if (!receiptPaperWidths.includes(width)) return;
    selectedReceiptPaperWidth = width;
    try { localStorage.setItem(receiptPaperStorageKey, width); } catch {}
    for (const select of document.querySelectorAll('[data-pos-receipt-paper]')) select.value = width;
    for (const receipt of document.querySelectorAll('.fox-pos-receipt')) receipt.dataset.paperWidth = width;
}

document.addEventListener('change', (event) => {
    if (event.target.matches?.('[data-pos-receipt-paper]')) setReceiptPaperWidth(event.target.value);
});

function prepareReceiptPrintCopy(receipt) {
    receipt.dataset.paperWidth = receiptPaperWidth(receipt.dataset.paperWidth);
    document.querySelector('[data-pos-print-root]')?.remove();
    const copy = receipt.cloneNode(true);
    copy.dataset.posPrintRoot = '';
    copy.dir = getComputedStyle(receipt).direction;
    copy.removeAttribute('id');
    copy.removeAttribute('hidden');
    for (const image of copy.querySelectorAll('img')) image.loading = 'eager';
    document.documentElement.style.setProperty('--pos-paper-width', receipt.dataset.paperWidth ?? '80mm');
    document.body.append(copy);
    return copy;
}

async function waitForReceiptAssets(receipt) {
    const timeout = new Promise((resolve) => setTimeout(resolve, 1500));
    const images = [...receipt.querySelectorAll('img')]
        .filter((image) => !image.complete)
        .map((image) => image.decode?.().catch(() => undefined)
            ?? new Promise((resolve) => image.addEventListener('load', resolve, { once: true })));
    const fonts = document.fonts?.ready?.catch(() => undefined) ?? Promise.resolve();
    await Promise.race([Promise.allSettled([fonts, ...images]), timeout]);
}

async function printReceipt(receipt) {
    if (!receipt || printPending) return false;
    printPending = true;
    selectedReceipt = receipt;
    const job = { copy: null, started: false, onStart: null };
    try {
        job.copy = prepareReceiptPrintCopy(receipt);
        activePrintJob = job;
        await waitForReceiptAssets(job.copy);
        if (!job.copy.isConnected) return false;
        const started = new Promise((resolve) => { job.onStart = resolve; });
        window.print();
        if (!job.started) {
            await Promise.race([started, new Promise((resolve) => setTimeout(resolve, 1500))]);
        }
        return job.started;
    } finally {
        printPending = false;
        if (!job.started) {
            job.copy?.remove();
            if (activePrintJob === job) activePrintJob = null;
        }
    }
}

async function printCompletedReceipt(receipt, key) {
    if (!receipt || !key || automaticallyPrintedReceipts.has(key)) return false;
    automaticallyPrintedReceipts.add(key);
    try {
        const printed = await printReceipt(receipt);
        if (!printed) automaticallyPrintedReceipts.delete(key);
        return printed;
    } catch (error) {
        automaticallyPrintedReceipts.delete(key);
        console.warn('The sale was saved, but automatic receipt printing could not start. Reprint it from sales history.', error);
        return false;
    }
}

document.addEventListener('click', (event) => {
    const receipt = event.target.closest?.('.fox-pos-receipt');
    const printButton = event.target.closest?.('[data-pos-print-receipt]');
    if (receipt && printButton) {
        event.preventDefault();
        void printReceipt(receipt);
    } else if (receipt && event.target.closest('button')) {
        selectedReceipt = receipt;
    }
}, true);
window.addEventListener('beforeprint', () => {
    if (activePrintJob?.copy?.isConnected) {
        activePrintJob.started = true;
        activePrintJob.onStart?.();
        return;
    }
    const isAvailable = (receipt) => receipt?.isConnected
        && (receipt.getClientRects().length > 0 || receipt.closest('dialog')?.open);
    const receipt = isAvailable(selectedReceipt) ? selectedReceipt
        : [...document.querySelectorAll('[data-pos-terminal] .fox-pos-receipt:not([hidden])')]
            .reverse().find(isAvailable);
    if (!receipt) return;
    prepareReceiptPrintCopy(receipt);
});
window.addEventListener('afterprint', () => {
    document.querySelector('[data-pos-print-root]')?.remove();
    activePrintJob = null;
});

async function captureCatalog(wire, expectedScope, receiptLogoUrl = null) {
    const first = await wire.offlineCatalogPage(1);
    const key = scopeKey(expectedScope);
    if (first.context !== contextCookie() || scopeKey(first.scope) !== key || first.catalog.page !== 1 || first.catalog.last_page > 200) {
        throw new Error('The terminal scope or offline catalog size changed');
    }
    const products = [...first.catalog.items];
    for (let page = 2; page <= first.catalog.last_page; page += 1) {
        const next = await wire.offlineCatalogPage(page);
        if (next.context !== first.context || scopeKey(next.scope) !== key || next.catalog.page !== page) {
            throw new Error('The terminal changed while the offline catalog was loading');
        }
        products.push(...next.catalog.items);
    }
    if (!first.payment_methods.length) throw new Error('No payment methods are configured for this terminal');

    return {
        scopeKey: key,
        context: first.context,
        scope: expectedScope,
        products,
        payment_methods: first.payment_methods,
        return_authorization: first.return_authorization,
        receipt_logo_url: publicImageUrl(receiptLogoUrl),
        captured_at: new Date().toISOString(),
    };
}

function mountOfflineUi(panel) {
    const toolbar = makeElement('div', 'fox-pos-receipt-actions');
    const status = makeElement('p', 'fox-pos-mode-reason');
    status.dataset.localStatus = '';
    const refresh = makeElement('button', 'fox-pos-button', labels.refresh);
    refresh.type = 'button';
    refresh.dataset.localRefresh = '';
    const lastReceiptPrint = makeElement('button', 'fox-pos-button fox-pos-button--primary', labels.printReceipt);
    lastReceiptPrint.type = 'button';
    lastReceiptPrint.dataset.localLastReceiptPrint = '';
    lastReceiptPrint.hidden = true;
    toolbar.append(status, refresh);

    const catalog = makeElement('main', 'fox-pos-catalog');
    catalog.setAttribute('aria-label', labels.catalog);
    const categories = makeElement('nav', 'fox-pos-categories');
    categories.setAttribute('aria-label', labels.categories);
    const catalogToolbar = makeElement('div', 'fox-pos-catalog-toolbar');
    const searchLabel = makeElement('label', 'fox-pos-search');
    const search = makeElement('input');
    search.type = 'search';
    search.placeholder = labels.search;
    search.setAttribute('aria-label', labels.search);
    search.dataset.localSearch = '';
    searchLabel.append(search);
    const filter = (name, allLabel, key) => {
        const label = makeElement('label');
        const labelText = makeElement('span', 'sr-only', name);
        const select = makeElement('select');
        select.dataset[key] = '';
        const allOption = makeElement('option', '', allLabel);
        allOption.value = '';
        select.append(allOption);
        label.append(labelText, select);
        return { label, select };
    };
    const brandFilter = filter(labels.brand, labels.allBrands, 'localBrand');
    const sizeFilter = filter(labels.size, labels.allSizes, 'localSize');
    const colorFilter = filter(labels.color, labels.allColors, 'localColor');
    const productCount = makeElement('span', 'fox-pos-product-count');
    catalogToolbar.append(searchLabel, brandFilter.label, sizeFilter.label, colorFilter.label, productCount);
    const products = makeElement('div', 'fox-pos-product-grid');
    products.dataset.localProducts = '';
    const productPaginationWrap = makeElement('div', 'fox-pos-pagination-wrap');
    const productPaginationSummary = makeElement('p', 'fox-pos-pagination-summary');
    const productPagination = makeElement('nav', 'fox-pos-pagination');
    productPagination.setAttribute('aria-label', labels.pagination ?? labels.productsCount);
    productPaginationWrap.append(productPaginationSummary, productPagination);
    catalog.append(categories, catalogToolbar, products, productPaginationWrap);

    const workspace = makeElement('div', 'fox-pos-workspace');
    const cartSection = makeElement('aside', 'fox-pos-cart');
    cartSection.setAttribute('aria-labelledby', 'pos-cart-heading');
    const cartShortcut = makeElement('button', 'fox-pos-mobile-cart-shortcut');
    cartShortcut.type = 'button';
    cartShortcut.hidden = true;
    cartShortcut.addEventListener('click', () => cartSection.scrollIntoView({ behavior: 'smooth', block: 'start' }));
    const cartSale = makeElement('div', 'fox-pos-cart-sale');
    const cartHeading = makeElement('div', 'fox-pos-section-heading');
    const cartTitle = makeElement('h2', '', labels.cart);
    cartTitle.prepend(checkoutIcon('cart'));
    cartTitle.id = 'pos-cart-heading';
    const cartCount = makeElement('span', '', '(0)');
    cartTitle.append(' ', cartCount);
    const clearCart = makeElement('button', 'fox-pos-clear', labels.clearCart);
    clearCart.type = 'button';
    clearCart.dataset.localClear = '';
    clearCart.prepend(checkoutIcon('trash'));
    cartHeading.append(cartTitle, clearCart);
    const cart = makeElement('div', 'fox-pos-cart-items');
    cart.dataset.localCart = '';
    const emptyCart = makeElement('div', 'fox-pos-cart-empty');
    const emptyCartIcon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    emptyCartIcon.setAttribute('viewBox', '0 0 24 24');
    emptyCartIcon.setAttribute('fill', 'none');
    emptyCartIcon.setAttribute('stroke', 'currentColor');
    emptyCartIcon.setAttribute('stroke-width', '1.5');
    emptyCartIcon.setAttribute('aria-hidden', 'true');
    const emptyCartPath = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    emptyCartPath.setAttribute('d', 'M2 3h2l2.4 11.2a2 2 0 0 0 2 1.6h9.8a2 2 0 0 0 2-1.6L22 7H5 M9 21a1 1 0 1 0 0-2 1 1 0 0 0 0 2Zm9 0a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z');
    emptyCartIcon.append(emptyCartPath);
    emptyCart.append(emptyCartIcon, makeElement('strong', '', labels.empty));
    const browseProducts = makeElement('button', 'fox-pos-browse-products', labels.browseProducts);
    browseProducts.type = 'button';
    browseProducts.prepend(checkoutIcon('grid'));
    browseProducts.addEventListener('click', () => search.focus());
    emptyCart.append(makeElement('p', '', labels.emptyHint), browseProducts);
    const footer = makeElement('div', 'fox-pos-cart-footer');
    const totals = makeElement('dl', 'fox-pos-totals');
    const totalRow = (title, key, className = '') => {
        const row = makeElement('div', className);
        const term = makeElement('dt', '', title);
        const value = makeElement('dd');
        value.dataset[key] = '';
        row.append(term, value);
        totals.append(row);
        return value;
    };
    const subtotal = totalRow(labels.subtotal, 'localSubtotal');
    const discount = totalRow(labels.discount, 'localDiscount', 'fox-pos-discount-total');
    const tax = totalRow(labels.tax, 'localTax');
    const total = totalRow(labels.total, 'localTotal', 'fox-pos-total');
    const complete = makeElement('button', 'fox-pos-checkout-button', labels.checkout);
    complete.type = 'button';
    complete.dataset.localCheckout = '';
    complete.prepend(checkoutIcon('card'));
    const discountPanel = makeElement('details', 'fox-pos-manual-discount-panel');
    const discountHeading = makeElement('summary', 'fox-pos-manual-discount-heading');
    const discountIcon = makeElement('span');
    discountIcon.append(checkoutIcon('tag'));
    discountHeading.append(discountIcon, makeElement('strong', '', labels.manualDiscount));
    const discountFields = makeElement('div', 'fi-sc fox-pos-local-discount');
    const discountTypes = makeElement('div', 'fox-pos-local-toggle-buttons');
    for (const [value, title] of [['', labels.noDiscount], ['fixed', labels.fixed], ['percentage', labels.percentage]]) {
        const option = makeElement('label');
        const radio = makeElement('input');
        radio.type = 'radio';
        radio.name = 'offline-manual-discount-type';
        radio.value = value;
        radio.checked = value === '';
        radio.dataset.localDiscountType = '';
        option.append(radio, makeElement('span', '', title));
        discountTypes.append(option);
    }
    const discountValueLabel = makeElement('label', 'fox-pos-local-field', labels.discountValue);
    const discountValue = makeElement('input');
    discountValue.type = 'number';
    discountValue.min = '0';
    discountValue.step = '0.01';
    discountValue.value = '0';
    discountValue.inputMode = 'decimal';
    discountValue.dataset.localDiscountValue = '';
    discountValueLabel.hidden = true;
    discountValueLabel.append(wrapFilamentInput(discountValue));
    discountFields.append(discountTypes, discountValueLabel);
    discountPanel.append(discountHeading, discountFields);
    footer.append(totals, complete);
    cartSale.append(cartHeading, cart, emptyCart, footer);

    const paymentModal = makeElement('div', 'fox-pos-modal-backdrop');
    paymentModal.hidden = true;
    paymentModal.dataset.localPaymentModal = '';
    const paymentDialog = makeElement('section', 'fox-pos-payment-modal fox-pos-checkout');
    paymentDialog.setAttribute('role', 'dialog');
    paymentDialog.setAttribute('aria-modal', 'true');
    paymentDialog.setAttribute('aria-labelledby', 'pos-offline-payment-heading');
    const paymentHeader = makeElement('header', 'fox-pos-checkout-header');
    const paymentHeading = makeElement('div');
    paymentHeading.append(makeElement('h2', '', labels.payment), makeElement('p', '', labels.checkoutHint));
    paymentHeading.firstChild.id = 'pos-offline-payment-heading';
    const closePayment = makeElement('button', 'fox-pos-drawer-close');
    closePayment.type = 'button';
    closePayment.setAttribute('aria-label', labels.cancel);
    closePayment.append(checkoutIcon('close'));
    closePayment.dataset.localPaymentClose = '';
    const paymentEmblem = makeElement('span', 'fox-pos-checkout-emblem');
    paymentEmblem.append(checkoutIcon('card'));
    paymentHeader.append(paymentEmblem, paymentHeading, closePayment);
    const paymentTotal = makeElement('section', 'fox-pos-invoice-summary');
    const invoiceHeading = makeElement('h3', '', labels.invoiceSummary);
    invoiceHeading.prepend(checkoutIcon('receipt'));
    const invoiceTotals = makeElement('dl');
    const invoiceRow = (title, className = '') => {
        const row = makeElement('div', className);
        const value = makeElement('dd');
        row.append(makeElement('dt', '', title), value);
        invoiceTotals.append(row);
        return value;
    };
    const invoiceSubtotal = invoiceRow(labels.subtotal);
    const invoiceDiscount = invoiceRow(labels.discount, 'fox-pos-discount-total');
    const invoiceTax = invoiceRow(labels.tax);
    const paymentSurchargeAmount = invoiceRow(labels.surcharge);
    const paymentBaseAmount = invoiceRow(labels.netTotal, 'fox-pos-invoice-net');
    paymentTotal.append(invoiceHeading, invoiceTotals);
    paymentBaseAmount.dataset.localPaymentBase = '';
    paymentSurchargeAmount.dataset.localPaymentSurcharge = '';
    const paymentAmount = makeElement('strong');
    paymentAmount.dataset.localPaymentTotal = '';
    const payable = makeElement('div', 'fox-pos-payable');
    const payableIcon = makeElement('span', 'fox-pos-payable-icon');
    payableIcon.append(checkoutIcon('wallet'));
    const payableText = makeElement('div');
    payableText.append(makeElement('span', '', labels.finalPayable), paymentAmount);
    payable.append(payableIcon, payableText);
    const invoiceOptions = makeElement('section', 'fox-pos-checkout-options');
    invoiceOptions.setAttribute('aria-label', labels.invoiceOptions);
    const taxChoice = makeElement('label', 'fox-pos-tax-choice');
    const applyTaxes = makeElement('input');
    applyTaxes.type = 'checkbox';
    applyTaxes.checked = true;
    applyTaxes.dataset.localApplyTaxes = '';
    taxChoice.append(applyTaxes, makeElement('span', '', labels.applyTaxes));
    const receiptPaperLabel = makeElement('label', 'fox-pos-receipt-paper', labels.paperSize);
    const receiptPaper = makeElement('select');
    receiptPaper.dataset.posReceiptPaper = '';
    for (const width of receiptPaperWidths) {
        const option = makeElement('option', '', width.replace('mm', ' mm'));
        option.value = width;
        receiptPaper.append(option);
    }
    receiptPaper.value = receiptPaperWidth();
    receiptPaperLabel.append(receiptPaper);
    invoiceOptions.append(taxChoice, receiptPaperLabel);
    const customerPanel = makeElement('details', 'fox-pos-customer-panel');
    const customerHeading = makeElement('summary');
    const customerTitle = makeElement('span', '', labels.customer);
    customerTitle.append(makeElement('small', '', labels.optional));
    customerHeading.append(checkoutIcon('user'), customerTitle, checkoutIcon('down'));
    const customerFields = makeElement('div', 'fox-pos-payment-customer');
    const customerField = (name, title, type, maxLength) => {
        const label = makeElement('label', 'fox-pos-local-field', title);
        const input = makeElement('input');
        input.type = type;
        input.maxLength = maxLength;
        input.dataset[name] = '';
        if (type === 'tel') input.dir = 'ltr';
        label.append(wrapFilamentInput(input));
        customerFields.append(label);
        return input;
    };
    const customerName = customerField('localCustomerName', labels.customerName, 'text', 255);
    const customerPhone = customerField('localCustomerPhone', labels.customerPhone, 'tel', 30);
    customerPanel.append(customerHeading, customerFields);
    const paymentMethodLabel = makeElement('label', 'fox-pos-payment-method fox-pos-local-field', labels.paymentMethod);
    const paymentMethod = makeElement('select');
    paymentMethod.dataset.localPaymentMethod = '';
    paymentMethodLabel.append(wrapFilamentInput(paymentMethod));
    const paymentSection = makeElement('div', 'fox-pos-checkout-payments');
    const paymentMethodHeading = makeElement('div', 'fox-pos-checkout-section-heading');
    const methodsTitle = makeElement('h3', '', labels.paymentMethod);
    methodsTitle.prepend(checkoutIcon('layers'));
    paymentMethodHeading.append(methodsTitle, makeElement('p', '', labels.splitHint));
    const paymentTenders = makeElement('div', 'fox-pos-tender-list');
    paymentTenders.dataset.localTenderRows = '';
    const paymentAllocation = makeElement('div', 'fox-pos-allocation-summary');
    const allocatedLabel = makeElement('div');
    allocatedLabel.append(makeElement('span', '', labels.allocatedAmount));
    const allocatedAmount = makeElement('strong');
    allocatedLabel.append(allocatedAmount);
    const remainingLabel = makeElement('div');
    remainingLabel.append(makeElement('span', '', labels.remainingAmount));
    const remainingAmount = makeElement('strong');
    remainingLabel.append(remainingAmount);
    const cashChangeLabel = makeElement('div');
    cashChangeLabel.append(makeElement('span', '', labels.change));
    const cashChange = makeElement('strong');
    cashChangeLabel.append(cashChange);
    paymentAllocation.append(allocatedLabel, remainingLabel, cashChangeLabel);
    const paymentTools = makeElement('div', 'fox-pos-tender-tools');
    const addAnotherMethod = makeElement('button', 'fox-pos-button fox-pos-add-payment');
    const addPaymentIcon = checkoutIcon('plus');
    addAnotherMethod.append(addPaymentIcon, makeElement('span', '', labels.addAnotherPaymentMethod));
    addAnotherMethod.type = 'button';
    addAnotherMethod.dataset.localAddPaymentMethod = '';
    const additionalMethodLabel = makeElement('label', 'fox-pos-local-field', labels.selectAdditionalPaymentMethod);
    additionalMethodLabel.hidden = true;
    const additionalMethod = makeElement('select');
    additionalMethod.dataset.localAdditionalPaymentMethod = '';
    const additionalMethodPlaceholder = makeElement('option', '', labels.paymentMethod);
    additionalMethodPlaceholder.value = '';
    additionalMethod.append(additionalMethodPlaceholder);
    additionalMethodLabel.append(wrapFilamentInput(additionalMethod));
    const cancelAdditionalMethod = makeElement('button', 'fox-pos-button', labels.cancel);
    cancelAdditionalMethod.type = 'button';
    cancelAdditionalMethod.dataset.localCancelAdditionalPaymentMethod = '';
    cancelAdditionalMethod.hidden = true;
    paymentTools.append(addAnotherMethod, additionalMethodLabel, cancelAdditionalMethod);
    const cashLabel = makeElement('label', 'fox-pos-cash-received', labels.received);
    const cashReceived = makeElement('input');
    cashReceived.type = 'number';
    cashReceived.min = '0';
    cashReceived.step = '0.01';
    cashReceived.dataset.localCashReceived = '';
    cashReceived.inputMode = 'decimal';
    cashLabel.append(wrapFilamentInput(cashReceived, labels.currency));
    const paymentActions = makeElement('footer', 'fox-pos-checkout-footer');
    const paymentReasons = makeElement('div', 'fox-pos-payment-reasons');
    paymentReasons.setAttribute('role', 'status');
    paymentReasons.setAttribute('aria-live', 'polite');
    const cancelPayment = makeElement('button', 'fox-pos-button', labels.cancel);
    cancelPayment.type = 'button';
    cancelPayment.dataset.localPaymentClose = '';
    const completeSale = makeElement('button', 'fox-pos-button fox-pos-button--primary', labels.complete);
    completeSale.type = 'button';
    completeSale.dataset.localComplete = '';
    completeSale.prepend(checkoutIcon('check'));
    cancelPayment.prepend(checkoutIcon('close'));
    paymentActions.append(paymentReasons, completeSale, cancelPayment);
    paymentSection.append(paymentMethodHeading, paymentMethodLabel, paymentTenders, paymentTools, paymentAllocation);
    const paymentBody = makeElement('div', 'fox-pos-checkout-body');
    const paymentSummary = makeElement('aside', 'fox-pos-checkout-summary');
    paymentSummary.append(payable, invoiceOptions, discountPanel, paymentTotal, customerPanel);
    paymentBody.append(paymentSummary, paymentSection);
    paymentDialog.append(paymentHeader, paymentBody, paymentActions);
    paymentModal.append(paymentDialog);

    const sales = makeElement('section', 'fox-pos-recent');
    sales.dataset.localSales = '';
    const returns = makeElement('section', 'fox-pos-return-workspace');
    returns.dataset.localReturns = '';
    const returnNote = makeElement('p', '', labels.returnNote);
    const returnStatus = makeElement('p');
    returnStatus.dataset.localReturnStatus = '';
    returnStatus.setAttribute('role', 'status');
    const returnNotification = makeElement('div', 'fox-pos-return-notification');
    returnNotification.dataset.posReturnNotification = '';
    returnNotification.setAttribute('aria-live', 'polite');
    returnNotification.setAttribute('aria-atomic', 'true');
    returnNotification.hidden = true;
    const returnAvailability = makeElement('p');
    returnAvailability.setAttribute('role', 'status');
    const refreshReturns = makeElement('button', 'fox-pos-button', labels.returnRefresh);
    refreshReturns.type = 'button';
    const returnSourceSearch = makeElement('input', 'fox-pos-return-source-search');
    returnSourceSearch.type = 'search';
    returnSourceSearch.placeholder = labels.returnInvoiceSearch;
    returnSourceSearch.setAttribute('aria-label', labels.returnInvoiceSearch);
    returnSourceSearch.setAttribute('role', 'combobox');
    returnSourceSearch.setAttribute('aria-autocomplete', 'list');
    returnSourceSearch.setAttribute('aria-haspopup', 'listbox');
    returnSourceSearch.setAttribute('aria-controls', 'fox-pos-return-source-options');
    returnSourceSearch.setAttribute('aria-expanded', 'false');
    returnSourceSearch.setAttribute('autocomplete', 'off');
    const returnSourceDropdown = makeElement('div', 'fox-pos-return-source-dropdown');
    returnSourceDropdown.id = 'fox-pos-return-source-options';
    returnSourceDropdown.setAttribute('role', 'listbox');
    returnSourceDropdown.hidden = true;
    const returnSourcePicker = makeElement('div', 'fox-pos-return-source-picker');
    returnSourcePicker.append(returnSourceSearch, returnSourceDropdown);
    const returnSourcePagination = makeElement('nav', 'fox-pos-return-source-pagination');
    returnSourcePagination.setAttribute('aria-label', labels.returnInvoicePagination);
    const returnSourcePrevious = makeElement('button', '', labels.previousPage);
    returnSourcePrevious.type = 'button';
    const returnSourcePage = makeElement('span');
    const returnSourceNext = makeElement('button', '', labels.nextPage);
    returnSourceNext.type = 'button';
    returnSourcePagination.append(returnSourcePrevious, returnSourcePage, returnSourceNext);
    const returnItems = makeElement('tbody');
    returnItems.dataset.localReturnItems = '';
    const returnTable = makeElement('table', 'fox-pos-return-table');
    const returnTableHead = makeElement('thead');
    const returnTableHeadRow = makeElement('tr');
    for (const heading of [labels.selectReturnItem, labels.productFallback, labels.size, `${labels.soldQuantity} / ${labels.remainingQuantity}`, labels.returnQuantity, labels.returnDisposition, labels.unitPrice, labels.amount]) {
        const cell = makeElement('th', '', heading);
        cell.scope = 'col';
        returnTableHeadRow.append(cell);
    }
    returnTableHead.append(returnTableHeadRow);
    returnTable.append(returnTableHead, returnItems);
    const returnTableWrap = makeElement('div', 'fox-pos-return-table-wrap');
    returnTableWrap.append(returnTable);
    const returnInvoiceInfo = makeElement('div', 'fox-pos-return-info-cards');
    const completeReturn = makeElement('button', 'fox-pos-button fox-pos-button--primary');
    completeReturn.type = 'button';
    completeReturn.dataset.localReturnComplete = '';
    completeReturn.append(checkoutIcon('check'), makeElement('span', '', labels.returnSubmit));
    const returnReason = makeElement('textarea', 'fox-pos-return-reason');
    const returnPayments = makeElement('div', 'fox-pos-refund-payments');
    returnPayments.dataset.localReturnPayments = '';
    const addReturnPayment = makeElement('button', 'fox-pos-button');
    addReturnPayment.type = 'button';
    addReturnPayment.dataset.localAddReturnPayment = '';
    addReturnPayment.append(checkoutIcon('plus'), makeElement('span', '', labels.addRefundMethod));
    const returnPaymentBalance = makeElement('p');
    returnPaymentBalance.setAttribute('aria-live', 'polite');
    const refundPayments = makeElement('section', 'fox-pos-return-refund-section fox-pos-offline-refund-section');
    const refundFields = makeElement('div', 'fox-pos-refund-payments');
    const refundHeading = makeElement('h3', 'fox-pos-return-section-heading', labels.refundMethods);
    refundHeading.prepend(checkoutIcon('wallet'));
    refundFields.append(refundHeading, returnPayments, addReturnPayment);
    const returnTotalCard = makeElement('aside', 'fox-pos-return-summary-card');
    const returnPaymentTotal = makeElement('strong');
    const returnAllocated = makeElement('p');
    returnTotalCard.append(checkoutIcon('layers'), makeElement('span', '', labels.refundTotal), returnPaymentTotal, returnAllocated, returnPaymentBalance);
    refundPayments.append(refundFields, returnTotalCard);
    returnReason.maxLength = 255;
    returnReason.rows = 2;
    returnReason.placeholder = labels.returnReasonPlaceholder;
    const reasonLabel = makeElement('label', 'fox-pos-return-reason-label', labels.returnReason);
    reasonLabel.append(returnReason);
    const returnNotes = makeElement('textarea', 'fox-pos-return-notes fi-input');
    returnNotes.rows = 3;
    returnNotes.maxLength = 16000;
    const notesLabel = makeElement('label', 'fox-pos-return-notes-label', labels.returnNotes);
    notesLabel.append(returnNotes);
    returnReason.classList.add('fi-input');
    returnSourceSearch.classList.add('fi-input');
    const returnHistory = makeElement('div');
    returnHistory.dataset.localReturnHistory = '';
    const returnHistoryPagination = makeElement('nav', 'fox-pos-return-history-pagination');
    returnHistoryPagination.setAttribute('aria-label', labels.returnHistoryPagination);
    const returnHistoryPrevious = makeElement('button', '', labels.previousPage);
    returnHistoryPrevious.type = 'button';
    const returnHistoryPage = makeElement('span');
    const returnHistoryNext = makeElement('button', '', labels.nextPage);
    returnHistoryNext.type = 'button';
    returnHistoryPagination.append(returnHistoryPrevious, returnHistoryPage, returnHistoryNext);
    const returnForm = makeElement('div', 'fox-pos-return-form');
    const returnSummary = makeElement('p', 'fox-pos-return-summary');
    const returnAuthorization = makeElement('p', 'fox-pos-return-authorization');
    const authorizationRow = makeElement('div', 'fox-pos-authorization-row');
    authorizationRow.append(returnAuthorization, refreshReturns);
    const sourceLabel = makeElement('label', 'fox-pos-return-source-label', labels.returnSource);
    sourceLabel.append(returnSourcePicker);
    returnNote.className = 'fox-pos-return-notice';
    const details = makeElement('details', 'fox-pos-return-details');
    details.open = true;
    details.append(makeElement('summary', '', labels.returnDetails), sourceLabel, reasonLabel, notesLabel);
    const returnProducts = makeElement('details', 'fox-pos-return-products');
    returnProducts.open = true;
    returnProducts.append(makeElement('summary', '', labels.returnItemsTitle), returnTableWrap);
    const returnFooter = makeElement('footer', 'fox-pos-return-footer');
    returnSummary.setAttribute('aria-live', 'polite');
    returnFooter.append(returnSummary, completeReturn);
    const persistence = makeElement('p', 'fox-pos-return-persistence', labels.returnPersistence);
    returnForm.append(returnAvailability, persistence, returnInvoiceInfo, details, returnProducts, refundPayments, returnNote, returnFooter,
        makeElement('p', 'fox-pos-return-hint', labels.returnSourcesHint));
    returns.append(returnStatus, authorizationRow, returnForm, returnHistory);
    const receipt = makeElement('section', 'fox-pos-receipt');
    receipt.hidden = true;
    receipt.dataset.localReceipt = '';
    cartSection.append(cartShortcut, cartSale, lastReceiptPrint, sales);
    workspace.append(catalog, cartSection);
    panel.replaceChildren(toolbar, workspace, returns, receipt, paymentModal);

    return {
        status, refresh, lastReceiptPrint, search, products, productPaginationWrap, productPaginationSummary, productPagination, categories, cartSection, cartShortcut, brand: brandFilter.select, size: sizeFilter.select,
        color: colorFilter.select, productCount, cart, cartCount, emptyCart, clearCart, subtotal, discount,
        tax, total, checkout: complete, paymentModal, paymentMethod, paymentBaseAmount, paymentSurchargeAmount,
        invoiceSubtotal, invoiceDiscount, invoiceTax, applyTaxes, receiptPaper, customerName, customerPhone, discountTypes, discountValue, discountValueLabel,
        paymentTotal: paymentAmount, paymentTenders, allocatedAmount, remainingAmount, cashChange,
        cashChangeLabel, addAnotherMethod, additionalMethodLabel, additionalMethod, cancelAdditionalMethod,
        cashLabel, cashReceived, paymentReasons, complete: completeSale, closePayment, cancelPayment, receipt, sales,
        returns, returnSourceSearch, returnSourceDropdown, returnSourcePicker, returnSourcePagination, returnSourcePrevious, returnSourcePage, returnSourceNext,
        returnItems, returnSummary, returnReason, returnNotes, returnPayments, addReturnPayment, returnPaymentBalance, returnPaymentTotal, returnAllocated, returnTotalCard, returnInvoiceInfo, completeReturn, returnHistory, returnHistoryPagination, returnHistoryPrevious, returnHistoryPage, returnHistoryNext,
        returnStatus, returnNotification, returnAvailability, refreshReturns, returnForm, returnAuthorization,
    };
}

export async function attachOfflineTerminal(root, wire, scope, options = {}) {
    if (!root || root.dataset.offlineAttached) return;
    const panel = root.querySelector('[data-pos-local]');
    if (!panel) return;
    root.dataset.offlineAttached = 'true';
    const presentationSettings = JSON.parse(root.dataset.posPresentation ?? '{}');
    const receiptAppearance = presentationSettings.receipt ?? {};
    const businessAppearance = presentationSettings.business ?? {};
    const branchAppearance = presentationSettings.branch ?? {};
    const effectiveReceiptLogoUrl = receiptAppearance.show_logo === false
        ? null
        : publicImageUrl(presentationSettings.receipt_logo_url);
    const authorizedScope = JSON.parse(panel.dataset.posScope ?? 'null');
    const context = panel.dataset.posContext;
    if (!context || context !== contextCookie() || !authorizedScope
        || scopeKey(scope ?? authorizedScope) !== scopeKey(authorizedScope)) {
        root.replaceChildren(makeElement('p', '', labels.unavailableScope));
        root.hidden = false;
        return;
    }
    scopeContexts.set(scopeKey(authorizedScope), context);
    root.hidden = false;
    const strings = { ...labels, ...(options.labels ?? {}) };
    Object.assign(labels, strings);
    const elements = mountOfflineUi(panel);
    elements.receiptPaper.value = receiptPaperWidth(receiptAppearance.paper_width);
    const lifecycle = new AbortController();
    const { signal } = lifecycle;
    root.append(elements.receipt);
    root.append(elements.returnNotification);
    const returnsHost = root.querySelector('[data-pos-returns-host]');
    if (returnsHost) returnsHost.append(elements.returns);
    const presentation = installTerminalPresentation(root, elements, returnsHost ?? panel, signal);
    const onlinePanel = root.querySelector('[data-pos-online]');
    const parsedScope = scope ?? JSON.parse(panel.dataset.posScope ?? 'null');
    if (!parsedScope) {
        elements.status.textContent = labels.unavailable;
        return;
    }
    const key = scopeKey(parsedScope);
    const syncUrl = panel.dataset.posSyncUrl;
    const outboxUrl = panel.dataset.posOutboxUrl;
    const returnSyncUrl = panel.dataset.posReturnSyncUrl;
    const deviceCode = panel.dataset.posDeviceCode || `POS${parsedScope.device_id}`;
    const fallbackImage = placeholderImage;
    const imageSources = new Map();
    let imageRevision = null;
    const imageSource = (image) => imageSources.get(publicImageUrl(image)) ?? fallbackImage;
    let catalog = null;
    let serverCatalog = null;
    let cart = {};
    let offlineTenders = {};
    let lastOfflineQuoteTotal = null;
    let selectedReturnSaleId = '';
    let returnRefundSourceId = '';
    let returnRefundPayments = [];
    let returnRefundTotal = 0n;
    const returnSelections = new Map();
    let returnSourceQuery = '';
    let returnSourceOpen = false;
    let returnNotificationTimer = null;
    let returnSourcePage = 1;
    let returnHistoryPage = 1;
    let productPage = 1;
    let returnSales = [];
    let localReturns = [];
    let recoveryEvidenceVisible = false;
    let savingReturn = false;
    let cashReceivedEdited = false;
    let localDiscountType = null;
    let localCustomerId = null;
    let isAddingAdditionalPaymentMethod = false;
    const hasReturnAuthorization = () => catalog?.return_authorization?.can_create_returns === true
        && Boolean(catalog.return_authorization.token)
        && Number.isFinite(Date.parse(catalog.return_authorization.expires_at))
        && Date.parse(catalog.return_authorization.expires_at) > Date.now();
    const setReturnStatus = (message) => {
        elements.returnStatus.textContent = message;
        elements.status.textContent = message;
    };
    const notifyReturnOutcome = (message, isError = false) => {
        clearTimeout(returnNotificationTimer);
        elements.returnNotification.dataset.state = isError ? 'error' : 'success';
        elements.returnNotification.setAttribute('role', isError ? 'alert' : 'status');
        elements.returnNotification.setAttribute('aria-live', isError ? 'assertive' : 'polite');
        elements.returnNotification.textContent = message;
        elements.returnNotification.hidden = false;
        returnNotificationTimer = setTimeout(() => {
            elements.returnNotification.hidden = true;
            elements.returnNotification.textContent = '';
            delete elements.returnNotification.dataset.state;
        }, 7000);
    };
    let refreshingReturnAuthorization = false;
    let lastReturnAuthorizationRefresh = 0;
    const refreshReturnAuthorization = async (force = false) => {
        if (!wire || !navigator.onLine || refreshingReturnAuthorization) return false;
        if (!force && Date.now() - lastReturnAuthorizationRefresh < 60000) return hasReturnAuthorization();
        refreshingReturnAuthorization = true;
        lastReturnAuthorizationRefresh = Date.now();
        try {
            const response = await wire.offlineReturnAuthorization();
            if (scopeKey(response?.scope) !== key || response?.context !== contextCookie()) {
                throw new Error(labels.returnPermissionExpired);
            }
            catalog = { ...catalog, return_authorization: response.return_authorization };
            serverCatalog = serverCatalog
                ? { ...serverCatalog, return_authorization: response.return_authorization }
                : serverCatalog;
            await updateCatalog(key, (existing) => existing
                ? { ...existing, return_authorization: response.return_authorization }
                : existing);

            return hasReturnAuthorization();
        } catch (error) {
            setReturnStatus(labels.returnPermissionExpired);
            console.warn('POS offline return authorization could not be refreshed.', error);

            return false;
        } finally {
            refreshingReturnAuthorization = false;
        }
    };
    const scheduleReturnAuthorizationRefresh = () => {
        clearTimeout(returnAuthorizationTimer);
        const expiresAt = Date.parse(catalog?.return_authorization?.expires_at ?? '');
        if (!navigator.onLine || !Number.isFinite(expiresAt)) return;
        returnAuthorizationTimer = setTimeout(async () => {
            const refreshed = await refreshReturnAuthorization(true);
            if (refreshed) await renderSales();
        }, Math.max(0, expiresAt - Date.now() - 60000));
    };
    const selectedVariantIds = {};
    let activeMode = null;
    let offlineCartDirty = false;
    let offlinePaymentDirty = false;
    let receiptTransactionId = null;
    let syncing = false;
    let cartVisible = false;
    const cartObserver = typeof IntersectionObserver === 'function' ? new IntersectionObserver(([entry]) => {
        cartVisible = entry.isIntersecting;
        elements.cartShortcut.hidden = cartVisible || Object.keys(cart).length === 0;
    }, { threshold: 0.1 }) : null;
    cartObserver?.observe(elements.cartSection);
    let historicalRetryTimer = null;
    let attached = true;
    let retryTimer = null;
    let contextTimer = null;
    let returnAuthorizationTimer = null;
    const stockChannel = typeof BroadcastChannel === 'function'
        ? new BroadcastChannel(`fox-hema-pos-stock-${parsedScope.branch_id}`)
        : null;
    let cleanedUp = false;
    const cleanup = () => {
        if (cleanedUp) return;
        cleanedUp = true;
        attached = false;
        lifecycle.abort();
        clearInterval(contextTimer);
        clearTimeout(returnAuthorizationTimer);
        clearTimeout(returnNotificationTimer);
        cartObserver?.disconnect();
        clearTimeout(retryTimer);
        if (historicalRetryTimer) clearTimeout(historicalRetryTimer.id);
        stockChannel?.close();
        selectedReceipt = null;
        document.querySelector('[data-pos-print-root]')?.remove();
        for (const url of imageSources.values()) URL.revokeObjectURL(url);
        imageSources.clear();
        delete root.dataset.offlineAttached;
        if (root.foxHemaOfflineCleanup === cleanup) delete root.foxHemaOfflineCleanup;
    };
    root.foxHemaOfflineCleanup = cleanup;
    const cleanupForPageHide = () => {
        cleanup();
        root.replaceChildren(makeElement('p', '', labels.unavailableScope));
    };
    const checkContext = () => {
        try {
            if (context !== contextCookie()) throw new Error(labels.unavailable);
            assertScope(key);
            return true;
        } catch {
            cleanup();
            root.replaceChildren(makeElement('p', '', labels.unavailableScope));
            return false;
        }
    };
    contextTimer = setInterval(() => {
        if (document.visibilityState === 'visible') checkContext();
    }, 15000);
    const guardContext = (event) => {
        if (!checkContext()) { event.preventDefault(); event.stopImmediatePropagation(); }
    };
    root.addEventListener('click', guardContext, true);
    root.addEventListener('keydown', guardContext, true);
    window.addEventListener('focus', checkContext, { signal });
    window.addEventListener('pageshow', checkContext, { signal });
    document.addEventListener('visibilitychange', checkContext, { signal });
    document.addEventListener('livewire:navigating', cleanup, { signal });
    window.addEventListener('pagehide', cleanupForPageHide, { once: true, signal });

    const setMode = (offline) => {
        if (!offline) elements.receipt.hidden = true;
        if (offline) root.querySelector('#pos-receipt-drawer[open]')?.close();
        if (offline) root.querySelector('[data-pos-online-history-dialog][open]')?.close();
        if (onlinePanel) onlinePanel.hidden = offline;
        panel.hidden = !offline;
        root.dataset.posOperatingMode = offline ? 'offline' : 'online';
        const changed = activeMode !== offline;
        activeMode = offline;
        if (changed && wire && typeof wire.$get === 'function') {
            if (offline) {
                const onlineCart = wire.$get('cart');
                if (onlineCart && !offlineCartDirty) cart = snapshotCart(onlineCart);
                if (!offlineCartDirty) {
                    elements.applyTaxes.checked = wire.$get('applyTaxes') !== false;
                    localDiscountType = wire.$get('manualDiscountType') || null;
                    elements.discountValue.value = wire.$get('manualDiscountValue') || '0';
                    for (const radio of elements.discountTypes.querySelectorAll('input')) radio.checked = radio.value === (localDiscountType || '');
                    elements.discountValueLabel.hidden = !localDiscountType;
                }
                if (!offlinePaymentDirty) {
                    localCustomerId = wire.$get('customerId') || null;
                    elements.customerName.value = wire.$get('customerName') || '';
                    elements.customerPhone.value = wire.$get('customerPhone') || '';
                    elements.customerName.readOnly = elements.customerPhone.readOnly = localCustomerId !== null;
                }
                const onlineTenders = wire.$get('tenders');
                const tenderEntries = onlineTenders && Object.entries(onlineTenders);
                if (tenderEntries?.length && !offlinePaymentDirty) {
                    offlineTenders = Object.fromEntries(tenderEntries.map(([methodId, tender]) => [String(methodId), {
                        amount: String(tender.amount ?? '0'),
                        external_reference: String(tender.external_reference ?? ''),
                    }]));
                    elements.paymentMethod.value = String(tenderEntries[0][0]);
                }
                const cashReceived = wire.$get('cashReceived');
                if (cashReceived !== undefined && cashReceived !== null) {
                    elements.cashReceived.value = normalizeNumericInput(String(cashReceived) || '0');
                    const cashApplied = Object.entries(offlineTenders).reduce((sum, [methodId, tender]) => {
                        const method = catalog?.payment_methods.find((item) => String(item.id) === methodId);
                        return method?.type === 'cash' ? sum + unitsOrZero(tender.amount) : sum;
                    }, 0n);
                    cashReceivedEdited = unitsOrZero(cashReceived) > cashApplied;
                }
                renderProducts();
                renderCart();
            } else if ((offlineCartDirty || offlinePaymentDirty) && typeof wire.$set === 'function') {
                Promise.resolve(wire.$set('applyTaxes', elements.applyTaxes.checked, false))
                    .then(() => wire.$set('cart', structuredClone(cart)))
                    .then(async () => {
                        await wire.$set('manualDiscountType', localDiscountType, false);
                        await wire.$set('manualDiscountValue', elements.discountValue.value || '0', false);
                        await wire.$set('customerId', localCustomerId, false);
                        await wire.$set('customerName', elements.customerName.value || null, false);
                        await wire.$set('customerPhone', elements.customerPhone.value || null, false);
                        await wire.$set('tenders', structuredClone(offlineTenders));
                        const cashApplied = Object.entries(offlineTenders).reduce((sum, [methodId, tender]) => {
                            const method = catalog?.payment_methods.find((item) => String(item.id) === methodId);
                            return method?.type === 'cash' ? sum + unitsOrZero(tender.amount) : sum;
                        }, 0n);
                        await wire.$set('cashReceived', cashApplied > 0n ? (elements.cashReceived.value || '0') : '0');
                        offlineCartDirty = false;
                        offlinePaymentDirty = false;
                    })
                    .catch((error) => {
                        elements.status.textContent = error instanceof Error ? error.message : labels.unavailable;
                    });
            } else {
                const onlineCart = wire.$get('cart');
                if (onlineCart) cart = snapshotCart(onlineCart);
                renderCart();
            }
        }
    };
    const setCatalogReadiness = (ready) => {
        root.dataset.posCatalogReady = ready ? 'true' : 'false';
        root.dispatchEvent(new CustomEvent('pos-offline-catalog', { detail: { ready } }));
    };

    const expireReturnAuthorization = () => {
        elements.returnAvailability.textContent = labels.returnPermissionExpired;
        elements.returnAuthorization.textContent = labels.returnPermissionExpired;
        elements.returnAuthorization.dataset.authorized = 'false';
        elements.completeReturn.disabled = true;
        elements.returnSourceSearch.disabled = true;
        elements.returns.querySelectorAll('input, select, [data-return-retry], [data-return-step]').forEach((input) => {
            input.disabled = true;
        });
    };
    const scheduleReturnAuthorizationExpiry = () => {
        clearTimeout(returnAuthorizationTimer);
        returnAuthorizationTimer = null;
        if (!catalog?.return_authorization?.can_create_returns) return;
        const expiresAt = Date.parse(catalog.return_authorization.expires_at);
        if (!Number.isFinite(expiresAt) || expiresAt <= Date.now()) {
            expireReturnAuthorization();
            return;
        }
        returnAuthorizationTimer = setTimeout(() => {
            if (hasReturnAuthorization()) scheduleReturnAuthorizationExpiry();
            else expireReturnAuthorization();
        }, Math.min(expiresAt - Date.now() + 50, 2147483647));
    };

    const refreshLocalStock = async () => {
        if (!serverCatalog) {
            catalog = null;
            return;
        }
        const local = await readCatalog(key);
            serverCatalog = { ...serverCatalog, offline_outbox: local?.offline_outbox,
                receipt_logo_fallback_url: local?.receipt_logo_fallback_url ?? null };
        if (local?.image_revision !== imageRevision) {
            for (const url of imageSources.values()) URL.revokeObjectURL(url);
            imageSources.clear();
            for (const [url, image] of Object.entries(local?.offline_images ?? {})) {
                if (image instanceof Blob) imageSources.set(url, URL.createObjectURL(image));
            }
            imageRevision = local?.image_revision;
        }
        catalog = applyLocalStock(serverCatalog, await listSalesForBranch(parsedScope.branch_id, key));
        scheduleReturnAuthorizationExpiry();
    };

    const renderPaymentMethods = () => {
        const selected = elements.paymentMethod.value;
        elements.paymentMethod.replaceChildren(...(catalog?.payment_methods ?? []).map((method) => {
            const option = makeElement('option', '', method.name);
            option.value = String(method.id);
            return option;
        }));
        if ([...elements.paymentMethod.options].some((option) => option.value === selected)) {
            elements.paymentMethod.value = selected;
        }
        else {
            const defaultMethod = catalog?.payment_methods?.find((method) => method.type === 'cash')
                ?? catalog?.payment_methods?.[0];
            elements.paymentMethod.value = String(defaultMethod?.id ?? '');
        }
    };

    const findVariant = (variantId) => {
        for (const product of catalog?.products ?? []) {
            const variant = product.variants.find((candidate) => candidate.id === variantId);
            if (variant) return { ...variant, product, discounts: product.discounts ?? [] };
        }
        return null;
    };

    const outboxRequest = async (action, outbox) => {
        if (!navigator.onLine || !outboxUrl) throw new Error(labels.outboxReconnect);
        const response = await fetch(outboxUrl, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': panel.dataset.posCsrf },
            body: JSON.stringify({ action, scope: parsedScope, outbox_id: outbox.id,
                 }),
        });
        const body = await response.json().catch(() => null);
        if (!response.ok || response.redirected || body?.outbox_id !== outbox.id
            || body?.status !== (action === 'verify' ? 'verified' : 'registered')) {
            const error = new Error(syncFailureMessage(response, body, labels));
            error.outboxAuthorizationFailed = action === 'verify' && (response.redirected || [401, 403, 404, 409].includes(response.status));
            error.missingOutbox = action === 'verify' && !response.redirected && response.status === 409;
            throw error;
        }
        return body;
    };

    const outboxVerificationMaxAge = 6 * 60 * 60 * 1000;
    const hasPendingOutboxWork = async () => {
        const sales = [...await listSales(key), ...await historicalSalesForSynchronization()];

        return sales.some((sale) => sale.status === 'queued'
            || (sale.status === 'completed' && !sale.outbox_id && sale.acknowledgement_outbox_id));
    };
    const hasUnresolvedOutboxEvidence = async (outboxId) => {
        const database = await scopedDatabase(key, false);
        const [sales, returns] = await Promise.all([
            storeRequest(database, salesStoreName, 'readonly', (store) => store.getAll()),
            storeRequest(database, returnsStoreName, 'readonly', (store) => store.getAll()),
        ]);
        const belongsToOutbox = (record) => record.scopeKey === key
            || record.outbox_id === outboxId
            || record.acknowledgement_outbox_id === outboxId;
        const saleResolved = (sale) => ['cancelled', 'archived'].includes(sale.status)
            || (sale.status === 'completed' && Boolean(sale.synced_at));
        const returnResolved = (offlineReturn) => offlineReturn.status === 'synced'
            && Boolean(offlineReturn.synced_at);

        return sales.some((sale) => belongsToOutbox(sale) && !saleResolved(sale))
            || returns.some((offlineReturn) => belongsToOutbox(offlineReturn) && !returnResolved(offlineReturn));
    };
    const outboxRecoveryError = () => {
        const error = new Error(labels.outboxRecoveryRequired);
        error.outboxAuthorizationFailed = true;
        return error;
    };
    const replaceMissingOutbox = async (local) => {
        const hasHistoricalEvidence = await hasUnresolvedOutboxEvidence(local.offline_outbox.id);
        recoveryEvidenceVisible ||= hasHistoricalEvidence;
        const replacement = { id: uuid(), registered: false };
        local = await updateCatalog(key, (existing) => {
            if (existing.offline_outbox.id !== local.offline_outbox.id) return existing;

            return { ...existing, offline_outbox: {
                ...replacement,
                ...(hasHistoricalEvidence ? {
                    historical_recovery_required: true,
                    historical_recovery_at: new Date().toISOString(),
                } : {}),
            } };
        });
        await outboxRequest('register', local.offline_outbox);

        return updateCatalog(key, (existing) => ({ ...existing, offline_outbox: {
            ...existing.offline_outbox,
            registered: true,
            verified_at: new Date().toISOString(),
            recovered_at: new Date().toISOString(),
        } }));
    };

    const refreshCatalog = async (retryBlockedOutbox = false) => {
        if (!attached || !wire || !navigator.onLine || elements.refresh.disabled) return;
        elements.refresh.disabled = true;
        elements.status.textContent = labels.refresh;
        let outboxRecovered = false;
        let outboxVerified = false;
        try {
            const currentCatalog = await readCatalog(key);
            let local = await updateCatalog(key, (existing) => {
                if (existing && scopeKey(existing.scope) !== key) {
                    throw new Error('Saved offline catalog belongs to a different terminal scope');
                }

                return {
                    ...existing,
                    ...(retryBlockedOutbox ? { historical_verifications: Object.fromEntries(
                        Object.entries(existing?.historical_verifications ?? {}).filter(([, value]) => value.state !== 'missing'),
                    ) } : {}),
                    scopeKey: key,
                    scope: parsedScope,
                    offline_outbox: existing?.offline_outbox ?? { id: uuid(), registered: false },
                };
            });
            if (local.captured_at && !currentCatalog && !local.offline_outbox.registered) {
                throw new Error(labels.outboxMembership);
            }
            if (local.offline_outbox.registered) {
                if (local.offline_outbox.recovery_blocked) {
                    recoveryEvidenceVisible = true;
                    if (!retryBlockedOutbox) throw outboxRecoveryError();
                    let verified;
                    try {
                        verified = await outboxRequest('verify', local.offline_outbox);
                    } catch (error) {
                        if (!error?.missingOutbox) throw error;
                        local = await replaceMissingOutbox(local);
                        outboxRecovered = true;
                    }
                    if (verified) {
                        local = await updateCatalog(key, (existing) => ({ ...existing, offline_outbox: {
                            ...existing.offline_outbox,
                            recovery_blocked: false,
                            verified_at: new Date().toISOString(),
                            ...(verified.transaction_ids !== null && verified.transaction_ids !== undefined
                                ? { transaction_ids: verified.transaction_ids }
                                : {}),
                        } }));
                        outboxVerified = true;
                    }
                }
                const verifiedAt = Date.parse(local.offline_outbox.verified_at ?? '');
                const verificationExpired = !Number.isFinite(verifiedAt)
                    || Date.now() - verifiedAt >= outboxVerificationMaxAge;
                if (!outboxVerified && (!currentCatalog || verificationExpired || await hasPendingOutboxWork())) {
                    let verified;
                    try {
                        verified = await outboxRequest('verify', local.offline_outbox);
                    } catch (error) {
                        if (!error?.missingOutbox) throw error;
                        local = await replaceMissingOutbox(local);
                        outboxRecovered = true;
                    }
                    if (verified) {
                        local = await updateCatalog(key, (existing) => ({ ...existing, offline_outbox: {
                            ...existing.offline_outbox,
                            verified_at: new Date().toISOString(),
                            ...(verified.transaction_ids !== null && verified.transaction_ids !== undefined
                                ? { transaction_ids: verified.transaction_ids }
                                : {}),
                        } }));
                    }
                }
            } else {
                await outboxRequest('register', local.offline_outbox);
                local = await updateCatalog(key, (existing) => ({ ...existing,
                    offline_outbox: {
                        ...existing.offline_outbox,
                        registered: true,
                        verified_at: new Date().toISOString(),
                    } }));
            }
            const fresh = await captureCatalog(wire, parsedScope, effectiveReceiptLogoUrl);
            fresh.offline_outbox = local.offline_outbox;
            fresh.receipt_logo_fallback_url = fresh.receipt_logo_url
                ? (local.receipt_logo_url !== fresh.receipt_logo_url
                    ? (local.receipt_logo_url ?? local.receipt_logo_fallback_url ?? null)
                    : (local.receipt_logo_fallback_url ?? null))
                : null;
            await saveCatalog(fresh);
            serverCatalog = fresh;
            recoveryEvidenceVisible = false;
            if (fresh.return_authorization?.can_create_returns && typeof wire.offlineReturnSources === 'function') {
                try {
                    const sources = new Map();
                    let afterId = 0;
                    do {
                        const response = await wire.offlineReturnSources(null, afterId);
                        if (scopeKey(response?.scope) !== key || !Array.isArray(response.sales)) {
                            throw new Error(labels.returnSourcesRefreshFailed);
                        }
                        for (const sale of response.sales) {
                            if (scopeKey(sale.scope) !== key) throw new Error(labels.returnSourcesRefreshFailed);
                            sources.set(sale.client_transaction_id, sale);
                        }
                        const nextId = response.next_after_id;
                        if (nextId !== null && (!Number.isSafeInteger(nextId) || nextId <= afterId)) {
                            throw new Error(labels.returnSourcesRefreshFailed);
                        }
                        afterId = nextId;
                    } while (afterId !== null);
                    fresh.return_sources = [...sources.values()];
                } catch (error) {
                    fresh.return_sources_refresh_failed = true;
                    setReturnStatus(labels.returnSourcesRefreshFailed);
                    console.warn('POS offline return sources could not be refreshed.', error);
                }
            }
            await saveCatalog(fresh);
            await refreshLocalStock();
            await cacheCatalogImages(fresh);
            await refreshLocalStock();
            renderPaymentMethods();
            setCatalogReadiness(true);
            elements.status.textContent = fresh.return_sources_refresh_failed ? labels.returnSourcesRefreshFailed
                : outboxRecovered ? labels.outboxRecovered
                    : `${labels.catalog} · ${new Date(fresh.captured_at).toLocaleString()}`;
            renderProducts();
            renderCart();
            renderSales();
        } catch (error) {
            if (error?.outboxAuthorizationFailed && catalog) {
                setCatalogReadiness(true);
                elements.status.textContent = labels.outboxRecoveryRequired;
                renderProducts();
                renderCart();
                void renderSales().catch((renderError) => {
                    elements.status.textContent = renderError instanceof Error ? renderError.message : labels.conflict;
                });
            } else if (catalog) {
                setCatalogReadiness(true);
                elements.status.textContent = labels.backgroundSync;
                renderProducts();
                renderCart();
                renderSales();
            } else {
                elements.status.textContent = error instanceof Error ? error.message : labels.unavailable;
            }
        } finally {
            elements.refresh.disabled = false;
        }
    };

    const addCartLine = (product, variant) => {
        const discountId = product.discounts?.length === 1 ? product.discounts[0].id : null;
        const existing = cart[variant.id];
        const updatedCart = { ...cart, [variant.id]: {
            quantity: decimalText((existing ? wholeQuantityUnits(existing.quantity) : 0n) + 10000n),
            discount_id: existing?.discount_id ?? discountId,
        } };
        try {
            localQuote(catalog, updatedCart, localDiscountType, elements.discountValue.value, elements.applyTaxes.checked);
        } catch (error) {
            elements.status.textContent = error instanceof Error ? error.message : labels.unavailable;
            return;
        }
        cart = updatedCart;
        offlineCartDirty = activeMode === true;
        renderCart();
    };

    const renderProducts = () => {
        elements.products.replaceChildren();
        const term = elements.search.value.trim().toLocaleLowerCase();
        const products = catalog?.products ?? [];
        const activeCategory = elements.categories.dataset.selectedCategory ?? '';
        const activeBrand = elements.brand.value;
        const activeSize = elements.size.value;
        const activeColor = elements.color.value;
        const categories = [...new Set(products.map((product) => product.category).filter(Boolean))].sort();
        const brands = [...new Set(products.map((product) => product.brand).filter(Boolean))].sort();
        const sizes = [...new Set(products.flatMap((product) => product.variants.map((variant) => variant.size).filter(Boolean)))].sort();
        const colors = [...new Set(products.flatMap((product) => product.variants.map((variant) => variant.color).filter(Boolean)))].sort();
        const setOptions = (select, allLabel, values, selected) => {
            const allOption = makeElement('option', '', allLabel);
            allOption.value = '';
            select.replaceChildren(allOption, ...values.map((value) => makeElement('option', '', value)));
            select.value = values.includes(selected) ? selected : '';
        };
        setOptions(elements.brand, labels.allBrands, brands, activeBrand);
        setOptions(elements.size, labels.allSizes, sizes, activeSize);
        setOptions(elements.color, labels.allColors, colors, activeColor);

        const categoryButtons = [makeElement('button', activeCategory ? '' : 'is-selected', labels.allCategories)];
        categoryButtons[0].type = 'button';
        categoryButtons[0].addEventListener('click', () => {
            elements.categories.dataset.selectedCategory = '';
            productPage = 1;
            renderProducts();
        });
        for (const category of categories) {
            const button = makeElement('button', category === activeCategory ? 'is-selected' : '', category);
            button.type = 'button';
            button.addEventListener('click', () => {
                elements.categories.dataset.selectedCategory = category;
                productPage = 1;
                renderProducts();
            });
            categoryButtons.push(button);
        }
        elements.categories.replaceChildren(...categoryButtons);

        const visibleProducts = products.flatMap((product) => {
            if (activeCategory && product.category !== activeCategory) return [];
            if (activeBrand && product.brand !== activeBrand) return [];
            const variants = product.variants.filter((variant) =>
                (!activeSize || variant.size === activeSize) && (!activeColor || variant.color === activeColor));
            const searchable = `${product.name} ${product.sku ?? ''} ${product.brand ?? ''} ${product.category ?? ''} ${variants.map((variant) => `${variant.label} ${variant.sku ?? ''} ${variant.barcode ?? ''}`).join(' ')}`.toLocaleLowerCase();
            if (!variants.length || (term && !searchable.includes(term))) return [];

            const prioritizedVariants = variants.slice().sort((left, right) =>
                Number(decimalUnits(right.available ?? '0') > 0n) - Number(decimalUnits(left.available ?? '0') > 0n));
            return [{ product, variants: prioritizedVariants, isAvailable: prioritizedVariants.some((variant) => decimalUnits(variant.available ?? '0') > 0n) }];
        }).sort((left, right) => Number(right.isAvailable) - Number(left.isAvailable));
        elements.productCount.textContent = labels.productsCount.replace(':count', formatNumeric(visibleProducts.length));
        const lastPage = Math.max(1, Math.ceil(visibleProducts.length / 10));
        productPage = Math.min(productPage, lastPage);
        const paginatedProducts = visibleProducts.slice((productPage - 1) * 10, productPage * 10);
        elements.productPagination.replaceChildren();
        elements.productPaginationWrap.hidden = lastPage <= 1;
        if (lastPage > 1) {
            const from = ((productPage - 1) * 10) + 1;
            const to = Math.min(visibleProducts.length, productPage * 10);
            elements.productPaginationSummary.textContent = labels.paginationRange
                .replace(':from', formatNumeric(from))
                .replace(':to', formatNumeric(to))
                .replace(':total', formatNumeric(visibleProducts.length));
            const pageButton = (label, page, options = {}) => {
                const button = makeElement('button', [options.selected ? 'is-selected' : '', options.navigation ? 'fox-pos-pagination-nav' : ''].filter(Boolean).join(' '), label);
                button.type = 'button';
                button.disabled = options.disabled === true;
                if (options.ariaLabel) button.setAttribute('aria-label', options.ariaLabel);
                if (options.selected) button.setAttribute('aria-current', 'page');
                button.addEventListener('click', () => {
                    productPage = page;
                    renderProducts();
                     requestAnimationFrame(() => elements.products.scrollIntoView({ behavior: 'smooth', block: 'start' }));
                });
                return button;
            };
            elements.productPagination.append(pageButton('‹', Math.max(1, productPage - 1), {
                disabled: productPage === 1, ariaLabel: labels.previousPage, navigation: true,
            }));
            const pages = Array.from({ length: lastPage }, (_, index) => index + 1)
                .filter((page) => page === 1 || page === lastPage || Math.abs(page - productPage) <= 1);
            pages.forEach((page, index) => {
                if (index > 0 && page - pages[index - 1] > 1) {
                    elements.productPagination.append(makeElement('span', 'fox-pos-pagination-ellipsis', '…'));
                }
                elements.productPagination.append(pageButton(formatNumeric(page), page, { selected: page === productPage }));
            });
            elements.productPagination.append(pageButton('›', Math.min(lastPage, productPage + 1), {
                disabled: productPage === lastPage, ariaLabel: labels.nextPage, navigation: true,
            }));
        }
        if (!catalog || visibleProducts.length === 0) {
            const empty = makeElement('div', 'fox-pos-no-products');
            empty.append(makeElement('strong', '', catalog ? labels.noProducts : labels.noCatalog));
            elements.products.append(empty);
            return;
        }

        for (const { product, variants } of paginatedProducts) {
            const selectedId = Number(product.selected_variant_id ?? product.variants?.find((variant) => variant.id === selectedVariantIds[product.id])?.id);
            const variant = variants.find((candidate) => candidate.id === selectedId) ?? variants[0];
            selectedVariantIds[product.id] = variant.id;
            const card = makeElement('article', 'fox-pos-product-card');
            if (product.discounts?.length === 1) {
                card.append(makeElement('span', 'fox-pos-product-badge', labels.discountBadge.replace(':value', normalizeNumericInput(product.discounts[0].value))));
            }
            const image = makeElement('img', 'fox-pos-product-image');
            image.src = imageSource(variant.image || product.image);
            image.alt = product.name;
            image.loading = 'lazy';
            image.decoding = 'async';
            image.addEventListener('error', () => {
                image.onerror = null;
                image.src = fallbackImage;
            }, { once: true });
            card.append(image);
            const title = makeElement('h3');
            title.title = product.name;
            title.append(makeElement('bdi', '', product.name));
            card.append(title);
            const metadata = makeElement('div', 'fox-pos-product-meta');
            if (variant.sku || product.sku) metadata.append(makeElement('span', 'fox-pos-product-sku', variant.sku || product.sku));
            if (product.brand) metadata.append(makeElement('span', 'fox-pos-product-brand', product.brand));
            card.append(metadata);
            card.dataset.cardProduct = String(product.id);
            card.classList.toggle('is-out-of-stock', decimalUnits(variant.available ?? '0') <= 0n);
            const selectors = makeElement('div', 'fox-pos-card-variants');
            for (const [field, label, otherField] of [['size', labels.size, 'color'], ['color', labels.color, 'size']]) {
                const values = [...new Set(variants.map((option) => option[field]).filter(Boolean))];
                if (!values.length) continue;
                const group = makeElement('div', 'fox-pos-card-variant-group');
                group.setAttribute('role', 'group');
                group.setAttribute('aria-label', label);
                group.append(makeElement('span', 'fox-pos-card-variant-label', label));
                const options = makeElement('div', field === 'size' ? 'fox-pos-card-sizes' : 'fox-pos-card-colors');
                for (const value of values) {
                    const matching = variants.filter((option) => option[field] === value);
                    const option = matching.find((candidate) => candidate[otherField] === variant[otherField]) ?? matching[0];
                    const colorLabel = String(value).replace(/#[0-9a-f]{3,8}\b/gi, '').trim() || labels.color;
                    const button = makeElement('button', field === 'color' ? 'fox-pos-color-chip' : '', field === 'size' ? value : '');
                    button.type = 'button';
                    button.classList.toggle('is-selected', variant[field] === value);
                    button.setAttribute('aria-pressed', String(variant[field] === value));
                    button.setAttribute('aria-label', field === 'color' ? colorLabel : value);
                    button.title = field === 'color' ? colorLabel : value;
                    button.dataset.dimension = field;
                    button.dataset.optionValue = value;
                    if (field === 'color') {
                        const hasColor = /^#[0-9a-f]{6}$/i.test(option.color_hex ?? '');
                        const swatch = makeElement('span', 'fox-pos-color-chip-swatch');
                        swatch.classList.toggle('is-unset', !hasColor);
                        swatch.setAttribute('aria-hidden', 'true');
                        if (hasColor) button.style.setProperty('--fox-swatch', option.color_hex);
                        button.append(swatch, makeElement('span', '', colorLabel));
                    }
                    button.addEventListener('click', () => {
                        selectedVariantIds[product.id] = option.id;
                        renderProducts();
                        elements.products.querySelector(`[data-card-product="${product.id}"] [data-dimension="${field}"][data-option-value="${CSS.escape(value)}"]`)?.focus();
                    });
                    options.append(button);
                }
                group.append(options);
                selectors.append(group);
            }
            card.append(selectors);
            const price = makeElement('div', 'fox-pos-product-price');
            price.append(makeElement('strong', '', formatMoney(variant.price)));
            price.append(makeElement('span', '', decimalUnits(variant.available ?? '0') <= 0n
                ? labels.outOfStock
                : labels.stockCount.replace(':count', formatQuantity(variant.available))));
            card.append(price);
            const add = makeElement('button', 'fox-pos-add-button', decimalUnits(variant.available ?? '0') <= 0n ? labels.outOfStock : labels.add);
            add.type = 'button';
            add.disabled = decimalUnits(variant.available ?? '0') <= 0n;
            add.addEventListener('click', () => addCartLine(product, variant));
            card.append(add);
            elements.products.append(card);
        }
    };

    const validTenderAmount = (value) => decimalPattern.test(String(value));
    const unitsOrZero = (value) => {
        const text = String(value ?? '').trim();
        if (text === '' || text === '-') return 0n;
        const isNegative = text.startsWith('-');
        const amount = isNegative ? text.slice(1) : text;
        if (!decimalPattern.test(amount)) return 0n;
        const units = decimalUnits(amount);
        return isNegative ? -units : units;
    };
    const tenderAllocatedUnits = () => Object.values(offlineTenders)
        .reduce((sum, tender) => sum + unitsOrZero(tender.amount), 0n);
    const cashAllocatedUnits = () => Object.entries(offlineTenders).reduce((sum, [methodId, tender]) => {
        const method = catalog?.payment_methods.find((item) => String(item.id) === methodId);
        return method?.type === 'cash' ? sum + unitsOrZero(tender.amount) : sum;
    }, 0n);

    const renderPayment = (quote, isEmpty = false, rebuildFields = true) => {
        if (isEmpty) {
            offlineTenders = {};
            lastOfflineQuoteTotal = null;
            isAddingAdditionalPaymentMethod = false;
            elements.cashReceived.value = '0';
            cashReceivedEdited = false;
        } else if (catalog && Object.keys(offlineTenders).length === 0) {
            const method = catalog.payment_methods.find((item) => String(item.id) === elements.paymentMethod.value)
                ?? catalog.payment_methods.find((item) => item.type === 'cash')
                ?? catalog.payment_methods[0];
            if (method) {
                elements.paymentMethod.value = String(method.id);
                offlineTenders = {
                    [method.id]: { amount: quote.total_amount, external_reference: '' },
                };
                elements.cashReceived.value = method.type === 'cash' ? normalizeNumericInput(quote.total_amount) : '0';
                cashReceivedEdited = false;
                lastOfflineQuoteTotal = quote.total_amount;
            }
        } else {
            const tenderEntries = Object.entries(offlineTenders);
            if (tenderEntries.length === 1 && lastOfflineQuoteTotal !== null
                && decimalUnits(lastOfflineQuoteTotal) !== decimalUnits(quote.total_amount)) {
                const [methodId, tender] = tenderEntries[0];
                tender.amount = quote.total_amount;
                const method = catalog?.payment_methods.find((item) => String(item.id) === methodId);
                if (method?.type === 'cash' && !cashReceivedEdited) {
                    elements.cashReceived.value = normalizeNumericInput(quote.total_amount);
                }
            }
            lastOfflineQuoteTotal = quote.total_amount;
        }

        const entries = Object.entries(offlineTenders);
        const allocated = tenderAllocatedUnits();
        const remaining = decimalUnits(quote.total_amount) - allocated;
        const cashAllocated = cashAllocatedUnits();
        const surcharge = entries.reduce((sum, [methodId, tender]) => {
            const method = catalog?.payment_methods.find((item) => String(item.id) === methodId);
            const amount = unitsOrZero(tender.amount);
            return amount > 0n ? sum + paymentSurcharge(method, tender.amount) : sum;
        }, 0n);
        const cashReceived = unitsOrZero(elements.cashReceived.value);
        const change = cashAllocated > 0n && cashReceived > cashAllocated ? cashReceived - cashAllocated : 0n;

        elements.paymentBaseAmount.textContent = formatMoney(quote.total_amount);
        elements.invoiceSubtotal.textContent = formatMoney(quote.subtotal);
        elements.invoiceDiscount.textContent = `− ${formatMoney(quote.discount_amount)}`;
        elements.invoiceTax.textContent = formatMoney(quote.tax_amount);
        elements.paymentSurchargeAmount.textContent = formatMoneyUnits(surcharge);
        elements.paymentTotal.textContent = formatMoneyUnits(decimalUnits(quote.total_amount) + surcharge);
        elements.allocatedAmount.textContent = formatMoneyUnits(allocated);
        elements.remainingAmount.textContent = formatMoneyUnits(remaining);
        elements.remainingAmount.parentElement.classList.toggle('is-overallocated', remaining < 0n);
        elements.remainingAmount.parentElement.classList.toggle('is-balanced', remaining === 0n);
        elements.cashChange.textContent = formatMoneyUnits(change);
        elements.cashChangeLabel.hidden = cashAllocated <= 0n;
        elements.cashLabel.hidden = cashAllocated <= 0n;

        if (rebuildFields) elements.paymentTenders.replaceChildren();
        for (const [methodId, tender] of rebuildFields ? entries : []) {
            const method = catalog?.payment_methods.find((item) => String(item.id) === methodId);
            if (!method) continue;
            const row = makeElement('article', 'fox-pos-tender-row');
            row.dataset.methodId = methodId;
            const methodDetails = makeElement('div', 'fox-pos-tender-identity');
            methodDetails.append(checkoutIcon(({ cash: 'cash', bank_transfer: 'bank', wallet: 'wallet' })[method.type] ?? 'card'), makeElement('strong', '', method.name));
            const amount = unitsOrZero(tender.amount);
            const methodSurcharge = amount > 0n ? paymentSurcharge(method, tender.amount) : 0n;
            let surchargeDetails = null;
            if (method.surcharge_enabled && method.type !== 'cash') {
                surchargeDetails = makeElement('div', 'col-span-full grid gap-1');
                const surchargeValue = normalizeNumericInput(method.surcharge_value ?? '0');
                surchargeDetails.append(makeElement('small', '', labels.surchargeRule
                    .replace(':value', surchargeValue)
                    .replace(':type', labels[method.surcharge_type] ?? method.surcharge_type)));
                const surchargeAmount = makeElement('small');
                surchargeAmount.append(makeElement('span', '', `${labels.surcharge}: `));
                surchargeAmount.append(makeElement('bdi', '', formatMoneyUnits(methodSurcharge)));
                surchargeDetails.append(surchargeAmount);
            }
            row.append(methodDetails);
            if (entries.length > 1) {
                const remove = makeElement('button', 'fox-pos-remove', labels.remove);
                remove.type = 'button';
                remove.setAttribute('aria-label', labels.remove);
                remove.append(checkoutIcon('trash'));
                remove.addEventListener('click', () => {
                    delete offlineTenders[methodId];
                    isAddingAdditionalPaymentMethod = false;
                    if (method.type === 'cash' && cashAllocatedUnits() === 0n) {
                        elements.cashReceived.value = '0';
                        cashReceivedEdited = false;
                    }
                    offlinePaymentDirty = activeMode === true;
                    renderPayment(quote, false);
                });
                methodDetails.append(remove);
            }
            const amountLabel = makeElement('label');
            if (method.type !== 'cash') amountLabel.classList.add('is-full-width');
            amountLabel.append(makeElement('span', '', labels.invoiceAmount));
            const amountInput = makeElement('input');
            amountInput.type = 'number';
            amountInput.min = '0';
            amountInput.step = '0.01';
            amountInput.inputMode = 'decimal';
            amountInput.value = tender.amount === '' ? '' : normalizeNumericInput(tender.amount);
            amountInput.dataset.tenderAmount = methodId;
            const otherAllocated = allocated - amount;
            amountInput.max = decimalText(decimalUnits(quote.total_amount) > otherAllocated
                ? decimalUnits(quote.total_amount) - otherAllocated
                : 0n);
            amountInput.addEventListener('input', () => {
                tender.amount = amountInput.value;
                if (method.type === 'cash' && !cashReceivedEdited) {
                    elements.cashReceived.value = amountInput.value || '0';
                }
                offlinePaymentDirty = activeMode === true;
                renderPayment(quote, false, false);
            });
            amountLabel.append(wrapFilamentInput(amountInput, labels.currency));
            row.append(amountLabel);
            if (method.type === 'cash' && cashAllocated > 0n) row.append(elements.cashLabel);
            if (surchargeDetails) row.append(surchargeDetails);
            if (method.requires_reference) {
                const referenceLabel = makeElement('label', 'fox-pos-tender-reference');
                referenceLabel.append(makeElement('span', '', labels.reference));
                const reference = makeElement('input');
                reference.type = 'text';
                reference.maxLength = 191;
                reference.value = tender.external_reference ?? '';
                reference.dataset.tenderReference = methodId;
                referenceLabel.append(wrapFilamentInput(reference));
                reference.dir = 'ltr';
                reference.required = amount > 0n;
                const referenceHint = makeElement('small', '', labels.referenceRequired);
                referenceHint.hidden = amount <= 0n || Boolean(reference.value.trim());
                referenceLabel.append(referenceHint);
                reference.addEventListener('input', () => {
                    tender.external_reference = reference.value;
                    offlinePaymentDirty = activeMode === true;
                    referenceHint.hidden = unitsOrZero(tender.amount) <= 0n || Boolean(reference.value.trim());
                    renderPayment(quote, false, false);
                });
                row.append(referenceLabel);
            }
            elements.paymentTenders.append(row);
        }

        const selectedMethod = catalog?.payment_methods.find((method) => String(method.id) === elements.paymentMethod.value);
        const hasAvailableMethod = (catalog?.payment_methods ?? []).some((method) =>
            !Object.prototype.hasOwnProperty.call(offlineTenders, String(method.id)));
        if (remaining <= 0n) isAddingAdditionalPaymentMethod = false;
        elements.addAnotherMethod.hidden = isEmpty || !hasAvailableMethod || isAddingAdditionalPaymentMethod;
        elements.addAnotherMethod.disabled = remaining <= 0n;
        const previousAdditionalMethod = elements.additionalMethod.value;
        elements.additionalMethod.replaceChildren(makeElement('option', '', labels.paymentMethod));
        elements.additionalMethod.options[0].value = '';
        for (const method of catalog?.payment_methods ?? []) {
            if (Object.prototype.hasOwnProperty.call(offlineTenders, String(method.id))) continue;
            const option = makeElement('option', '', method.name);
            option.value = String(method.id);
            elements.additionalMethod.append(option);
        }
        elements.additionalMethod.value = [...elements.additionalMethod.options].some((option) => option.value === previousAdditionalMethod)
            ? previousAdditionalMethod
            : '';
        elements.additionalMethodLabel.hidden = isEmpty || !isAddingAdditionalPaymentMethod;
        elements.cancelAdditionalMethod.hidden = elements.additionalMethodLabel.hidden;
        const hasMissingReference = entries.some(([methodId, tender]) => {
            const method = catalog?.payment_methods.find((item) => String(item.id) === methodId);
            return method?.requires_reference && unitsOrZero(tender.amount) > 0n && !String(tender.external_reference ?? '').trim();
        });
        const hasInvalidAmount = entries.some(([, tender]) => !validTenderAmount(tender.amount));
        const cashReceivedInvalid = cashAllocated > 0n && !validTenderAmount(elements.cashReceived.value);
        const cashShort = cashAllocated > 0n && cashReceived < cashAllocated;
        const isAllocated = remaining === 0n;
        elements.complete.disabled = elements.checkout.disabled || !isAllocated || hasMissingReference || hasInvalidAmount
            || cashReceivedInvalid || cashShort
            || (!selectedMethod && entries.length === 0) || isAddingAdditionalPaymentMethod;
        elements.paymentReasons.textContent = elements.checkout.disabled ? (elements.checkout.title || labels.unavailable)
            : hasInvalidAmount || cashReceivedInvalid ? labels.invalidTenderAmount
                : !isAllocated ? labels.tenderTotalMismatch
                    : hasMissingReference ? labels.referenceRequired
                        : cashShort ? labels.cashReceivedShort
                            : isAddingAdditionalPaymentMethod || (!selectedMethod && entries.length === 0) ? labels.selectAdditionalPaymentMethod : '';
    };

    const renderCart = () => {
        elements.cart.replaceChildren();
        const isEmpty = !catalog || Object.keys(cart).length === 0;
        elements.emptyCart.hidden = !isEmpty;
        elements.cart.hidden = isEmpty;
        elements.clearCart.disabled = isEmpty;
        const offlineUnavailable = !catalog?.offline_outbox?.registered || catalog.offline_outbox.recovery_blocked;
        elements.checkout.disabled = isEmpty || offlineUnavailable || !catalog?.payment_methods?.length;
        elements.complete.disabled = elements.checkout.disabled;
        elements.checkout.title = elements.complete.title = offlineUnavailable ? labels.outboxMembership : '';
        let quote = { items: [], subtotal: '0.0000', discount_amount: '0.0000', tax_amount: '0.0000', total_amount: '0.0000' };
        if (!isEmpty) {
            try {
                quote = localQuote(catalog, cart, localDiscountType, elements.discountValue.value, elements.applyTaxes.checked);
            } catch (error) {
                elements.status.textContent = error instanceof Error ? error.message : labels.unavailable;
                elements.checkout.disabled = true;
                return;
            }
        }
        for (const line of quote.items) {
            const variant = findVariant(line.variant_id);
            const row = makeElement('article', 'fox-pos-cart-item');
            const image = makeElement('img');
            image.src = imageSource(variant?.image || variant?.product.image);
            image.alt = '';
            image.loading = 'lazy';
            image.addEventListener('error', () => {
                image.onerror = null;
                image.src = fallbackImage;
            }, { once: true });
            const details = makeElement('div', 'fox-pos-cart-item-body');
            details.append(makeElement('strong', '', variant?.product.name ?? labels.productFallback));
            if (variant?.size || variant?.color) {
                const attributes = [
                    variant?.size ? `${labels.size}: ${variant.size}` : null,
                    variant?.color ? `${labels.color}: ${variant.color}` : null,
                ].filter(Boolean).join(' · ');
                details.append(makeElement('small', 'fox-pos-cart-variant-details', attributes));
            } else {
                details.append(makeElement('small', '', variant?.label ?? ''));
            }
            if (variant?.sku) details.append(makeElement('small', 'fox-pos-cart-variant-details', `${labels.sku}: ${variant.sku}`));
            if (variant?.barcode) details.append(makeElement('small', 'fox-pos-cart-variant-details', `${labels.barcode}: ${variant.barcode}`));
            details.append(makeElement('small', 'fox-pos-unit-price', `${labels.unitPrice} ${formatMoney(line.unit_price)}`));
            if (variant?.discounts?.length) {
                const discountLabel = makeElement('label', 'fox-pos-cart-discount');
                discountLabel.append(makeElement('span', '', labels.discount));
                const discountSelect = makeElement('select');
                discountSelect.append(makeElement('option', '', labels.noDiscount));
                for (const discount of variant.discounts) {
                    const option = makeElement('option', '', `${discount.name} (${discount.value}%)`);
                    option.value = String(discount.id);
                    option.selected = Number(line.discount_id) === discount.id;
                    discountSelect.append(option);
                }
                discountSelect.value = line.discount_id === null ? '' : String(line.discount_id);
                discountSelect.addEventListener('change', () => {
                    cart[line.variant_id].discount_id = discountSelect.value ? Number(discountSelect.value) : null;
                    offlineCartDirty = activeMode === true;
                    renderCart();
                });
                discountLabel.append(discountSelect);
                details.append(discountLabel);
            }
            if (decimalUnits(line.discount_amount) > 0n) {
                details.append(makeElement('small', 'fox-pos-cart-line-breakdown', `${labels.discount}: ${formatMoney(line.discount_amount)}`));
            }
            if (decimalUnits(line.tax_amount) > 0n) {
                details.append(makeElement('small', 'fox-pos-cart-line-breakdown', `${labels.tax}: ${formatMoney(line.tax_amount)}`));
            }
            const controls = makeElement('div', 'fox-pos-cart-controls');
            controls.append(makeElement('span', 'fox-pos-cart-line-total', formatMoney(line.line_total)));
            const quantity = makeElement('div', 'fox-pos-quantity');
            const decrease = makeElement('button', '', '−');
            decrease.type = 'button';
            decrease.disabled = wholeQuantityUnits(line.quantity) === 10000n;
            decrease.setAttribute('aria-label', `${labels.quantity} −`);
            decrease.addEventListener('click', () => {
                const quantity = wholeQuantityUnits(cart[line.variant_id].quantity) - 10000n;
                if (quantity < 10000n) return;
                cart[line.variant_id].quantity = decimalText(quantity);
                offlineCartDirty = activeMode === true;
                renderCart();
            });
            const increase = makeElement('button', '', '+');
            increase.type = 'button';
            increase.setAttribute('aria-label', `${labels.quantity} +`);
            increase.addEventListener('click', () => {
                cart[line.variant_id].quantity = decimalText(wholeQuantityUnits(cart[line.variant_id].quantity) + 10000n);
                offlineCartDirty = activeMode === true;
                renderCart();
            });
            const quantityCount = makeElement('input');
            quantityCount.type = 'number';
            quantityCount.min = '1';
            quantityCount.step = '1';
            quantityCount.inputMode = 'numeric';
            quantityCount.value = normalizeNumericInput(line.quantity);
            quantityCount.setAttribute('aria-label', labels.quantity);
            quantityCount.addEventListener('change', () => {
                try {
                    cart[line.variant_id].quantity = decimalText(wholeQuantityUnits(quantityCount.value));
                    offlineCartDirty = activeMode === true;
                    renderCart();
                } catch {
                    quantityCount.value = normalizeNumericInput(cart[line.variant_id].quantity);
                    elements.status.textContent = labels.wholeQuantity;
                }
            });
            quantity.append(decrease, quantityCount, increase);
            controls.append(quantity);
            details.append(controls);
            const remove = makeElement('button', 'fox-pos-remove', labels.remove);
            remove.type = 'button';
            remove.setAttribute('aria-label', labels.remove);
            remove.replaceChildren(checkoutIcon('trash'));
            remove.addEventListener('click', () => {
                delete cart[line.variant_id];
                offlineCartDirty = activeMode === true;
                renderCart();
            });
            row.append(image, details, remove);
            elements.cart.append(row);
        }
        elements.cartCount.textContent = `(${quote.items.length})`;
        elements.subtotal.textContent = formatMoney(quote.subtotal);
        elements.discount.textContent = `− ${formatMoney(quote.discount_amount)}`;
        elements.tax.textContent = formatMoney(quote.tax_amount);
        elements.total.textContent = formatMoney(quote.total_amount);
        elements.cartShortcut.textContent = `${labels.cart} · ${quote.items.reduce((sum, item) => sum + Number(item.quantity), 0)} · ${formatMoney(quote.total_amount)}`;
        elements.cartShortcut.hidden = isEmpty || cartVisible;
        renderPayment(quote, isEmpty);
    };

    let historicalSalesTask = null;
    let historicalFailureMessage = null;
    const scheduleHistoricalRetry = (at) => {
        if (!attached || !navigator.onLine || !Number.isFinite(at)) return;
        if (historicalRetryTimer && historicalRetryTimer.at <= at) return;
        if (historicalRetryTimer) clearTimeout(historicalRetryTimer.id);
        historicalRetryTimer = { at, id: setTimeout(() => {
            historicalRetryTimer = null;
            void syncSales().catch((error) => {
                if (attached) elements.status.textContent = error instanceof Error ? error.message : labels.conflict;
            });
        }, Math.max(0, at - Date.now())) };
    };
    const historicalSalesForSynchronization = () => {
        if (!historicalSalesTask) {
            historicalSalesTask = findHistoricalSales().finally(() => { historicalSalesTask = null; });
        }
        return historicalSalesTask;
    };
    const findHistoricalSales = async () => {
        if (!navigator.onLine || !checkContext()) return [];
        historicalFailureMessage = null;
        const database = await scopedDatabase(key);
        const candidates = await storeRequest(database, salesStoreName, 'readonly', (store) => store.index('deviceId').getAll(Number(parsedScope.device_id)));
        const owned = candidates.filter((sale) => sale.scopeKey !== key
            && (['queued', 'conflict'].includes(sale.status) || (sale.status === 'completed' && !sale.outbox_id))
            && Number(sale.scope?.branch_id) === Number(parsedScope.branch_id)
            && Number(sale.scope?.cashier_id) === Number(parsedScope.cashier_id)
            && Number(sale.scope?.device_id) === Number(parsedScope.device_id)
            && scopeKey(sale.scope) === sale.scopeKey);
        const verified = [];
        for (const sale of owned) {
            try {
                const historicalCatalog = sale.outbox_id ? null : await storeRequest(database, catalogStoreName, 'readonly', (store) => store.get(sale.scopeKey));
                const outboxId = sale.outbox_id ?? historicalCatalog?.offline_outbox?.id;
                if (!outboxId) continue;
                const verificationKey = `${sale.scopeKey}:${outboxId}`;
                const verify = async () => {
                    if (!navigator.onLine || !checkContext()) return null;
                    const current = await readCatalog(key);
                    const previous = current?.historical_verifications?.[verificationKey];
                    if (previous?.context === contextCookie()) {
                        if (previous.state === 'missing') {
                            historicalFailureMessage = elements.status.textContent = labels.outboxRecoveryRequired;
                            return null;
                        }
                        if (previous.until > Date.now()) {
                            if (previous.state === 'retry') scheduleHistoricalRetry(previous.until);
                            if (previous.message) historicalFailureMessage = elements.status.textContent = previous.message;
                            return previous.body ?? null;
                        }
                    }
                    let result;
                    try {
                        const response = await fetch(outboxUrl, {
                            method: 'POST', credentials: 'same-origin', cache: 'no-store',
                            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': panel.dataset.posCsrf },
                            body: JSON.stringify({ action: 'verify', scope: sale.scope, outbox_id: outboxId }),
                        });
                        const body = await response.json().catch(() => null);
                        if (!response.redirected && [404, 409].includes(response.status)) {
                            result = { state: 'missing', status: response.status };
                            historicalFailureMessage = elements.status.textContent = labels.outboxRecoveryRequired;
                        } else if (response.ok && !response.redirected && body?.status === 'verified' && body.outbox_id === outboxId) {
                            result = { state: 'verified', body, until: Date.now() + 1000 };
                        } else {
                            const temporary = !response.redirected && (response.status === 408 || response.status === 429 || response.status >= 500);
                            result = temporary ? null : { state: 'blocked', status: response.status,
                                message: syncFailureMessage(response, body, labels), until: Date.now() + 300000 };
                            if (!temporary) historicalFailureMessage = elements.status.textContent = syncFailureMessage(response, body, labels);
                        }
                    } catch {
                        result = null;
                    }
                    if (!result) {
                        const attempts = (previous?.state === 'retry' ? previous.attempts : 0) + 1;
                        const delay = Math.min(300000, 5000 * (2 ** Math.min(attempts - 1, 6)));
                        result = { state: 'retry', attempts, until: Date.now() + delay,
                            message: labels.retryScheduled.replace(':seconds', String(Math.ceil(delay / 1000))) };
                        historicalFailureMessage = elements.status.textContent = result.message;
                        scheduleHistoricalRetry(result.until);
                    }
                    if (!checkContext()) return null;
                    await updateCatalog(key, (existing) => ({ ...existing, historical_verifications: {
                        ...existing.historical_verifications, [verificationKey]: { ...result, context: contextCookie() },
                    } }));
                    return result.body ?? null;
                };
                const body = navigator.locks?.request
                    ? await navigator.locks.request(`fox-hema-pos-verify-${verificationKey}`, verify)
                    : await verify();
                if (!checkContext() || !body || body.status !== 'verified' || body.outbox_id !== outboxId
                    || (!sale.outbox_id && !body.transaction_ids?.includes(sale.client_transaction_id))) continue;
                scopeContexts.set(sale.scopeKey, contextCookie());
                catalogContexts.set(sale.scopeKey, contextCookie());
                verified.push(sale.outbox_id ? sale : { ...sale, acknowledgement_outbox_id: outboxId });
            } catch { /* Keep historical transactions untouched until their owner reconnects. */ }
        }
        return verified;
    };

    const renderSales = async () => {
        const catalogReadyForScope = Boolean(catalog && catalogContexts.get(key) === contextCookie());
        const scopedSales = catalogReadyForScope
            ? await assignLocalReferences(key, deviceCode)
            : await listSales(key, false);
        const historicalSales = catalogReadyForScope ? await historicalSalesForSynchronization() : [];
        const allDeviceSales = [...scopedSales, ...historicalSales];
        const returns = await listReturns(key, false);
        returnSales = scopedSales;
        localReturns = returns;
        await refreshLocalStock();
        renderProducts();
        const pendingCount = allDeviceSales.filter((sale) => sale.status === 'queued').length;
        const errorCount = allDeviceSales.filter((sale) => sale.status === 'conflict').length;
        const syncIndicator = root.querySelector('[data-pos-sync-indicator]');
        if (syncIndicator) syncIndicator.dataset.state = errorCount ? 'failed' : pendingCount ? 'pending' : 'synced';
        const pendingStatus = root.querySelector('[data-pos-offline-sales-readiness]');
        const errorStatus = root.querySelector('[data-pos-sync-errors]');
        if (pendingStatus) pendingStatus.textContent = `${labels.pendingCount}: ${pendingCount}`;
        if (errorStatus) errorStatus.textContent = errorCount ? `${labels.syncErrors}: ${errorCount}` : '';
        const sales = allDeviceSales
            .filter((sale) => scopeContexts.get(sale.scopeKey) === contextCookie())
            .sort((left, right) => right.created_at.localeCompare(left.created_at));
        elements.sales.replaceChildren();
        if (sales.length === 0) {
            elements.sales.hidden = false;
            elements.sales.append(makeElement('p', 'fox-pos-drawer-empty', labels.noSalesHistory));
        } else {
            elements.sales.hidden = false;
            elements.sales.append(makeElement('h3', '', labels.savedSales));
        }
        for (const sale of sales.slice(0, 25)) {
            const state = sale.status === 'queued' ? labels.pending : labels[sale.status] ?? sale.status;
            const invoiceNumber = sale.result?.invoice_number;
            const error = sale.error ? ` · ${labels.syncErrors}: ${sale.error}` : '';
            const entry = makeElement('div', 'fox-pos-recent-sale');
            const item = makeElement('button', '', `${invoiceNumber || labels.pendingDocument} · ${formatMoney(sale.quote.total_amount)} · ${state}${error}`);
            item.type = 'button';
            if (sale.error) item.title = cashierText(sale.error);
            item.addEventListener('click', () => {
                receiptTransactionId = sale.client_transaction_id;
                renderReceipt(sale);
                requestAnimationFrame(() => elements.receipt.scrollIntoView({ block: 'nearest' }));
                root.querySelectorAll('dialog[open]').forEach((dialog) => dialog.close());
            });
            entry.append(item);
            if (sale.status === 'conflict') {
                const controls = makeElement('div', 'fox-pos-retry-controls');
                const referenceInputs = new Map();
                const saleTenders = sale.sale.tenders ?? [];
                const cashApplied = saleTenders.reduce((sum, tender) => {
                    const method = catalog?.payment_methods.find((paymentMethod) => paymentMethod.id === tender.payment_method_id);
                    return method?.type === 'cash' ? sum + decimalUnits(tender.amount) : sum;
                }, 0n);
                let cashCorrection = null;
                const cashCorrectionRequired = cashApplied > 0n
                    || sale.error?.includes(labels.cashReceivedShort);
                if (cashCorrectionRequired) {
    const cashLabel = makeElement('label', 'fox-pos-cash-received', labels.received);
                    cashCorrection = makeElement('input');
                    cashCorrection.type = 'number';
                    cashCorrection.min = '0';
                    cashCorrection.step = '0.0001';
                    cashCorrection.value = sale.sale.cash_received;
                    cashCorrection.dataset.localRetryCashReceived = '';
                    cashLabel.append(cashCorrection);
                    controls.append(cashLabel);
                }
                for (const tender of saleTenders) {
                    const method = catalog?.payment_methods.find((paymentMethod) => paymentMethod.id === tender.payment_method_id);
                    if (!method?.requires_reference && !sale.error?.includes(labels.referenceRequired)) continue;
                    const referenceLabel = makeElement('label', '', `${method.name} · ${labels.reference}`);
                    const reference = makeElement('input');
                    reference.type = 'text';
                    reference.maxLength = 191;
                    reference.value = tender.external_reference ?? '';
                    referenceInputs.set(tender.payment_method_id, reference);
                    referenceLabel.append(reference);
                    controls.append(referenceLabel);
                }
                const retry = makeElement('button', '', labels.retry);
                retry.type = 'button';
                retry.addEventListener('click', async () => {
                    retry.disabled = true;
                    elements.status.textContent = labels.retrying;
                    const correctedSale = {
                        ...sale.sale,
                        cash_received: cashCorrection ? cashCorrection.value : sale.sale.cash_received,
                        tenders: saleTenders.map((existingTender) => {
                            const reference = referenceInputs.get(existingTender.payment_method_id);
                            return reference
                                ? { ...existingTender, external_reference: reference.value.trim() || null }
                                : existingTender;
                        }),
                    };
                    try {
                        if (cashCorrection && decimalUnits(correctedSale.cash_received) < cashApplied) {
                            throw new Error(labels.cashReceivedShort);
                        }
                        await updateSale(sale.client_transaction_id, {
                            original_sale: sale.original_sale ?? sale.sale,
                            sale: correctedSale,
                            status: 'queued',
                            next_retry_at: null,
                            retry_count: 0,
                        });
                        await renderSales();
                        await syncSales([sale.client_transaction_id]);
                    } catch (error) {
                        elements.status.textContent = error instanceof Error ? error.message : labels.conflict;
                        retry.disabled = false;
                    }
                });
                controls.append(retry);
                entry.append(controls);
            }
            if (sale.status === 'completed' && Array.isArray(sale.result?.return_lines)
                && catalog?.return_authorization?.can_create_returns) {
                const startReturn = makeElement('button', 'fox-pos-button', labels.startReturn);
                startReturn.type = 'button';
                startReturn.addEventListener('click', () => {
                    selectedReturnSaleId = sale.client_transaction_id;
                    renderReturnForm(scopedSales, returns);
                    presentation.openReturns();
                });
                entry.append(startReturn);
            }
            elements.sales.append(entry);
        }
        const activeReceipt = sales.find((sale) => sale.client_transaction_id === receiptTransactionId);
        if (activeMode === true && activeReceipt) renderReceipt(activeReceipt);
        renderReturnForm(scopedSales, returns);
        renderReturns(returns, scopedSales);
    };

    const returnPaymentMethods = () => (catalog?.payment_methods || [])
        .filter((method) => method && method.is_active !== false && method.available_in_pos !== false);
    const allocatedReturnRefund = () => returnRefundPayments.reduce((total, payment) =>
        total + (decimalPattern.test(payment.amount) ? decimalUnits(payment.amount) : 0n), 0n);
    const updateReturnPaymentBalance = () => {
        const allocated = allocatedReturnRefund();
        const remaining = returnRefundTotal - allocated;
        elements.returnPaymentTotal.textContent = formatMoneyUnits(returnRefundTotal);
        elements.returnAllocated.textContent = `${labels.refundAllocated}: ${formatMoneyUnits(allocated)}`;
        elements.returnPaymentBalance.textContent = `${labels.refundRemaining}: ${formatMoneyUnits(remaining)}`;
        elements.returnTotalCard.classList.toggle('is-balanced', remaining === 0n);
        elements.returnTotalCard.classList.toggle('is-unbalanced', remaining !== 0n);
    };
    const renderReturnPayments = () => {
        const methods = returnPaymentMethods();
        elements.returnPayments.closest('.fox-pos-offline-refund-section').hidden = returnRefundTotal <= 0n;
        if (!returnRefundPayments.length && methods[0]) {
            returnRefundPayments.push({ payment_method_id: Number(methods[0].id), amount: decimalText(returnRefundTotal), external_reference: '' });
        }
        elements.returnPayments.replaceChildren();
        for (const [index, payment] of returnRefundPayments.entries()) {
            const row = makeElement('div', 'fox-pos-refund-payment');
            const methodLabel = makeElement('label', '', labels.paymentMethod);
            const methodSelect = makeElement('select', 'fox-pos-return-payment-method');
            methodSelect.dataset.localReturnPaymentMethod = '';
            for (const method of methods) {
                const option = makeElement('option', '', method.name || method.code || `#${method.id}`);
                option.value = String(method.id);
                option.disabled = returnRefundPayments.some((other) => other !== payment && other.payment_method_id === Number(method.id));
                methodSelect.append(option);
            }
            methodSelect.value = String(payment.payment_method_id);
            methodSelect.addEventListener('change', () => {
                payment.payment_method_id = Number(methodSelect.value);
                payment.external_reference = '';
                renderReturnPayments();
            });
            methodLabel.append(wrapFilamentInput(methodSelect));
            const amountLabel = makeElement('label', '', labels.amount);
            const amount = makeElement('input', 'fi-input');
            amount.type = 'text';
            amount.inputMode = 'decimal';
            amount.dataset.localReturnPaymentAmount = '';
            amount.value = decimalPattern.test(payment.amount) ? normalizeNumericInput(payment.amount) : payment.amount;
            amount.addEventListener('input', () => {
                payment.amount = amount.value.trim();
                updateReturnPaymentBalance();
            });
            amountLabel.append(wrapFilamentInput(amount, labels.currency));
            row.append(methodLabel, amountLabel);
            const method = methods.find((candidate) => Number(candidate.id) === payment.payment_method_id);
            if (method?.requires_reference) {
                const referenceLabel = makeElement('label', 'fox-pos-return-refund-reference', labels.reference);
                const reference = makeElement('input', 'fi-input');
                reference.type = 'text';
                reference.maxLength = 191;
                reference.required = true;
                reference.autocomplete = 'off';
                reference.dataset.localReturnReference = '';
                reference.value = payment.external_reference;
                reference.addEventListener('input', () => { payment.external_reference = reference.value; });
                referenceLabel.append(wrapFilamentInput(reference));
                row.append(referenceLabel);
            }
            if (returnRefundPayments.length > 1) {
                const remove = makeElement('button', 'fox-pos-button', labels.removeRefundMethod);
                remove.classList.add('fox-pos-return-remove-refund');
                remove.setAttribute('aria-label', labels.removeRefundMethod);
                remove.title = labels.removeRefundMethod;
                remove.replaceChildren(checkoutIcon('trash'));
                remove.type = 'button';
                remove.dataset.localRemoveReturnPayment = '';
                remove.addEventListener('click', () => {
                    returnRefundPayments.splice(index, 1);
                    if (returnRefundPayments.length === 1) returnRefundPayments[0].amount = decimalText(returnRefundTotal);
                    renderReturnPayments();
                });
                row.append(remove);
            }
            elements.returnPayments.append(row);
        }
        elements.addReturnPayment.disabled = returnRefundPayments.length >= Math.min(20, methods.length);
        updateReturnPaymentBalance();
    };
    elements.addReturnPayment.addEventListener('click', () => {
        const method = returnPaymentMethods().find((method) => !returnRefundPayments.some((payment) => payment.payment_method_id === Number(method.id)));
        if (!method || returnRefundPayments.length >= 20) return;
        const remaining = returnRefundTotal - allocatedReturnRefund();
        returnRefundPayments.push({ payment_method_id: Number(method.id), amount: decimalText(remaining > 0n ? remaining : 0n), external_reference: '' });
        renderReturnPayments();
    });

    const renderReturnForm = (scopedSales, returns) => {
        renderReturnPayments();
        const authorized = hasReturnAuthorization() && !catalog?.return_sources_refresh_failed;
        const reservations = new Map();
        for (const entry of returns) {
            if (entry.status === 'cancelled') continue;
            for (const item of entry.return?.items ?? []) {
                const reservationKey = `${entry.source_client_transaction_id}:${item.sales_delivery_item_id}`;
                reservations.set(reservationKey, (reservations.get(reservationKey) ?? 0n) + decimalUnits(item.quantity));
            }
        }
        const localReturnReservations = (sourceTransactionId, deliveryItemId) =>
            reservations.get(`${sourceTransactionId}:${deliveryItemId}`) ?? 0n;
        if (hasReturnAuthorization()) scheduleReturnAuthorizationRefresh();
        if (catalog && !hasReturnAuthorization() && navigator.onLine) {
            void refreshReturnAuthorization().then((refreshed) => {
                if (refreshed) void renderSales();
            });
        }
        elements.returnAuthorization.textContent = hasReturnAuthorization()
            ? `${labels.authorized} · ${labels.validUntil}: ${new Date(catalog.return_authorization.expires_at).toLocaleString(root.lang || document.documentElement.lang || undefined)}`
            : labels.returnPermissionExpired;
        elements.returnAuthorization.dataset.authorized = String(hasReturnAuthorization());
        const originalSales = returnSources(catalog, scopedSales, key)
            .sort((left, right) => (Date.parse(right.created_at ?? '') || 0) - (Date.parse(left.created_at ?? '') || 0));
        const eligibleSales = originalSales.filter((sale) => sale.status === 'completed'
            && Array.isArray(sale.result?.return_lines)
            && sale.result.return_lines.some((line) => decimalUnits(line.remaining ?? line.quantity)
                >= 10000n + localReturnReservations(sale.client_transaction_id, line.sales_delivery_item_id)));
        const eligibleSaleIds = new Set(eligibleSales.map((sale) => sale.client_transaction_id));
        const searchTerm = returnSourceQuery.trim().toLocaleLowerCase();
        const matchingSales = originalSales.filter((sale) => [
            sale.result?.invoice_number,
            sale.created_at,
            sale.quote?.total_amount,
            ...(Array.isArray(sale.result?.return_lines)
                ? sale.result.return_lines.flatMap((line) => [line.barcode, line.sku])
                : []),
        ].some((value) => String(value ?? '').toLocaleLowerCase().includes(searchTerm)));
        const pageCount = Math.max(1, Math.ceil(matchingSales.length / 20));
        returnSourcePage = Math.min(returnSourcePage, pageCount);
        if (!eligibleSaleIds.has(selectedReturnSaleId)) {
            selectedReturnSaleId = eligibleSales[0]?.client_transaction_id ?? '';
        }
        if (returnRefundSourceId !== selectedReturnSaleId) {
            returnRefundSourceId = selectedReturnSaleId;
            returnRefundPayments = [];
            returnRefundTotal = 0n;
            renderReturnPayments();
        }
        elements.returns.hidden = false;
        const availability = !hasReturnAuthorization() ? labels.returnPermissionExpired
            : catalog?.return_sources_refresh_failed ? labels.returnSourcesRefreshFailed
                : originalSales.length === 0 ? labels.returnNoSales
                    : eligibleSales.length === 0 ? labels.returnAllQuantitiesUsed : '';
        elements.returnAvailability.textContent = availability;
        elements.refreshReturns.disabled = !navigator.onLine || !wire;
        elements.returnSourceSearch.disabled = originalSales.length === 0;
        const updateReturnSaveState = () => {
            elements.completeReturn.disabled = savingReturn || !authorized || eligibleSales.length === 0;
        };
        const updateReturnSummary = () => {
            const selectedInputs = [...elements.returnItems.querySelectorAll('[data-return-quantity]')]
                .filter((input) => !input.disabled);
            const selectedQuantity = selectedInputs.reduce((total, input) => total + (input.validity.valid ? wholeQuantityUnits(input.value || '0') : 0n), 0n);
            const estimatedRefund = selectedInputs.reduce((total, input) => {
                const line = eligibleSales.find((sale) => sale.client_transaction_id === selectedReturnSaleId)
                    ?.result?.return_lines?.find((candidate) =>
                        String(candidate.sales_delivery_item_id) === String(input.dataset.deliveryItemId));
                const refund = input.validity.valid
                    ? decimalUnits(line?.refundable_per_unit ?? '0') * wholeQuantityUnits(input.value || '0') / 10000n : 0n;
                input.closest('.fox-pos-return-item').querySelector('.fox-pos-return-refund').textContent = formatMoney(decimalText(refund));
                return total + refund;
            }, 0n);
            if (returnRefundTotal !== estimatedRefund) {
                returnRefundTotal = estimatedRefund;
                if (returnRefundPayments.length === 1) {
                    returnRefundPayments[0].amount = decimalText(estimatedRefund);
                }
                renderReturnPayments();
            }
            elements.returnSummary.replaceChildren(
                makeElement('span', '', `${labels.quantity}: ${formatScaledDecimal(selectedQuantity)}`),
                makeElement('span', '', labels.estimatedRefund),
                makeElement('strong', '', formatMoney(decimalText(estimatedRefund))),
            );
        };
        updateReturnSaveState();
        const pageStart = (returnSourcePage - 1) * 20;
        elements.returnSourceDropdown.replaceChildren();
        for (const sale of matchingSales.slice(pageStart, pageStart + 20)) {
            const invoice = sale.result?.invoice_number || labels.pendingDocument;
            const option = makeElement('button', 'fox-pos-return-source-option');
            option.type = 'button';
            option.dataset.returnSourceOption = sale.client_transaction_id;
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', String(sale.client_transaction_id === selectedReturnSaleId));
            option.disabled = !eligibleSaleIds.has(sale.client_transaction_id);
            option.append(
                makeElement('strong', '', invoice),
                makeElement('span', '', `${new Date(sale.created_at).toLocaleDateString(root.lang || document.documentElement.lang || undefined)} · ${formatMoney(sale.quote.total_amount)}`),
            );
            if (option.disabled) {
                option.append(makeElement('small', 'fox-pos-return-source-unavailable', labels.returnUnavailable));
            }
            option.addEventListener('click', () => {
                selectedReturnSaleId = sale.client_transaction_id;
                returnSourceQuery = '';
                returnSourceOpen = false;
                elements.returnSourceDropdown.hidden = true;
                elements.returnSourceSearch.value = '';
                renderReturnForm(returnSales, localReturns);
            });
            elements.returnSourceDropdown.append(option);
        }
        if (returnSourceOpen && matchingSales.length === 0) {
            const emptyMessage = makeElement('div', 'fox-pos-return-source-empty', labels.noReturnInvoices);
            emptyMessage.setAttribute('role', 'option');
            emptyMessage.setAttribute('aria-disabled', 'true');
            elements.returnSourceDropdown.append(emptyMessage);
        }
        elements.returnSourceDropdown.append(elements.returnSourcePagination);
        elements.returnSourceDropdown.hidden = !returnSourceOpen;
        elements.returnSourceSearch.setAttribute('aria-expanded', String(!elements.returnSourceDropdown.hidden));
        if (!returnSourceQuery) {
            const selectedSale = eligibleSales.find((sale) => sale.client_transaction_id === selectedReturnSaleId);
            elements.returnSourceSearch.value = selectedSale
                ? `${selectedSale.result?.invoice_number || labels.pendingDocument} · ${new Date(selectedSale.created_at).toLocaleDateString(root.lang || document.documentElement.lang || undefined)} · ${formatMoney(selectedSale.quote.total_amount)}`
                : '';
        }
        elements.returnSourcePage.textContent = labels.returnInvoicePage
            .replace(':page', String(returnSourcePage))
            .replace(':pages', String(pageCount));
        elements.returnSourcePagination.hidden = matchingSales.length <= 20;
        elements.returnSourcePrevious.disabled = returnSourcePage <= 1;
        elements.returnSourceNext.disabled = returnSourcePage >= pageCount;
        elements.returnItems.replaceChildren();
        const appendEmptyReturnRow = (message) => {
            const row = makeElement('tr');
            const cell = makeElement('td', 'fox-pos-drawer-empty', message);
            cell.colSpan = 8;
            row.append(cell);
            elements.returnItems.append(row);
        };
        const source = eligibleSales.find((sale) => sale.client_transaction_id === selectedReturnSaleId);
        elements.returnSummary.textContent = '';
        elements.returnInvoiceInfo.replaceChildren();
        if (source) {
            const knownCustomer = Object.hasOwn(source.result ?? {}, 'customer_name') || Object.hasOwn(source.sale ?? {}, 'customer_name');
            const customer = source.result?.customer_name || source.sale?.customer_name || (knownCustomer ? labels.returnWalkIn : '—');
            for (const [label, value, icon] of [
                [labels.returnCustomer, customer, 'user'],
                [labels.returnInvoiceDate, source.created_at ? new Date(source.created_at).toLocaleString(root.lang || document.documentElement.lang || undefined) : '—', 'calendar'],
                [labels.returnInvoiceNumber, source.result?.invoice_number || labels.pendingDocument, 'receipt'],
            ]) {
                const card = makeElement('div');
                const text = makeElement('span', '', label);
                text.append(makeElement('strong', '', value));
                card.append(checkoutIcon(icon), text);
                elements.returnInvoiceInfo.append(card);
            }
        }
        if (!source) {
            if (searchTerm && matchingSales.length === 0) {
                appendEmptyReturnRow(labels.noReturnInvoices);
            }
            return;
        }
        const lines = source.result.return_lines.filter((line) => {
            const remaining = decimalUnits(line.remaining ?? line.quantity)
                - localReturnReservations(source.client_transaction_id, line.sales_delivery_item_id);
            return remaining >= 10000n;
        });
        if (!lines.length) {
            appendEmptyReturnRow(labels.returnNoLines);
            return;
        }
        for (const line of lines) {
            const available = decimalUnits(line.remaining ?? line.quantity)
                - localReturnReservations(source.client_transaction_id, line.sales_delivery_item_id);
            const row = makeElement('tr', 'fox-pos-cart-item fox-pos-return-item');
            const detail = makeElement('div', 'fox-pos-cart-item-body');
            const variant = findVariant(line.variant_id);
            const image = makeElement('img', 'fox-pos-return-image');
            image.src = imageSource(line.image || variant?.image || variant?.product.image);
            image.alt = '';
            image.loading = 'lazy';
            detail.append(makeElement('strong', '', line.product_name || variant?.product.name || line.label || labels.productFallback));
            const brand = line.brand || variant?.product.brand?.name || variant?.product.brand;
            if (brand) detail.append(makeElement('small', '', `${labels.brand}: ${brand}`));
            const attributes = [
                line.color || variant?.color,
                line.size || variant?.size,
            ].filter(Boolean);
            const variantDetails = makeElement('div', 'fox-pos-return-variant');
            for (const attribute of attributes) variantDetails.append(makeElement('span', 'fox-pos-return-size', attribute));
            if (line.color && /^#[0-9a-f]{3,8}$/i.test(line.color_hex || '')) {
                const swatch = makeElement('i');
                swatch.style.backgroundColor = line.color_hex;
                variantDetails.prepend(swatch);
            }
            if (line.sku || variant?.sku) detail.append(makeElement('small', '', `${labels.sku}: ${line.sku || variant.sku}`));
            if (line.barcode || variant?.barcode) detail.append(makeElement('small', '', `${labels.barcode}: ${line.barcode || variant.barcode}`));
            const soldQuantity = line.sold_quantity ?? line.quantity;
            const remainingQuantity = line.remaining_quantity ?? line.remaining ?? line.quantity;
            const returned = decimalUnits(line.returned_quantity ?? decimalText(decimalUnits(soldQuantity) - decimalUnits(remainingQuantity)));
            const availabilityText = makeElement('div', 'fox-pos-return-quantities', `${formatQuantity(soldQuantity)} / ${formatScaledDecimal(available)}`);
            availabilityText.append(makeElement('small', '', `${labels.returnedQuantity}: ${formatScaledDecimal(returned)}`));
            const originalPrice = line.unit_price ?? source.quote?.items?.find((item) => Number(item.variant_id) === Number(line.variant_id))?.unit_price;
            const priceText = makeElement('span', '', originalPrice == null ? '—' : formatMoney(originalPrice));
            const refundableUnits = decimalUnits(line.refundable_per_unit ?? '0') * (available / 10000n);
            const refundText = makeElement('strong', 'fox-pos-return-refund', formatMoney(decimalText(refundableUnits)));
            const quantityLabel = makeElement('label');
            quantityLabel.append(makeElement('span', '', labels.returnQuantity));
            const quantity = makeElement('input');
            quantity.type = 'number';
            quantity.classList.add('fi-input');
            quantity.inputMode = 'numeric';
            quantity.setAttribute('aria-label', labels.returnQuantity);
            quantity.min = '1';
            quantity.max = normalizeNumericInput(decimalText(available));
            quantity.step = '1';
            const selectionKey = `${source.client_transaction_id}:${line.sales_delivery_item_id}`;
            const savedSelection = returnSelections.get(selectionKey);
            quantity.value = savedSelection?.quantity || '1';
            quantity.disabled = !savedSelection?.selected;
            quantity.dataset.returnQuantity = '';
            quantity.dataset.deliveryItemId = String(line.sales_delivery_item_id);
            quantity.dataset.invoiceItemId = String(line.sales_invoice_item_id);
            quantity.addEventListener('beforeinput', (event) => {
                if (event.data && /[^0-9]/.test(event.data)) {
                    event.preventDefault();
                    setReturnStatus(labels.wholeQuantity);
                }
            });
            const quantityControls = makeElement('div', 'fox-pos-return-stepper');
            const adjust = (direction) => {
                const button = makeElement('button', '', direction < 0 ? '−' : '+');
                button.type = 'button';
                button.disabled = true;
                button.dataset.returnStep = '';
                button.setAttribute('aria-label', `${direction < 0 ? '−' : '+'} ${labels.returnQuantity}`);
                button.addEventListener('click', () => {
                    try {
                        quantity.value = returnQuantityStep(quantity.value, direction, available);
                    } catch (error) {
                        quantity.setCustomValidity(labels.wholeQuantity);
                        quantity.reportValidity();
                        return;
                    }
                    selected.checked = true;
                    quantity.disabled = false;
                    returnSelections.set(selectionKey, { selected: true, quantity: quantity.value });
                    quantity.dispatchEvent(new Event('input', { bubbles: true }));
                });
                return button;
            };
            quantity.addEventListener('input', () => {
                try {
                    const current = wholeQuantityUnits(quantity.value);
                    quantity.setCustomValidity(current > available ? labels.returnQuantityExceeded : '');
                    if (current > 0n) {
                        selected.checked = true;
                        quantity.disabled = false;
                        returnSelections.set(selectionKey, { selected: true, quantity: quantity.value });
                    }
                } catch (error) {
                    quantity.setCustomValidity(labels.wholeQuantity);
                }
                updateReturnSaveState();
                updateReturnSummary();
            });
            quantityControls.append(adjust(-1), quantity, adjust(1));
            const selectLabel = makeElement('label', 'fox-pos-return-select');
            const selected = makeElement('input');
            selected.type = 'checkbox';
            selected.setAttribute('aria-label', `${labels.selectReturnItem}: ${line.product_name || line.label || ''}`);
            selected.classList.add('fi-checkbox-input');
            selected.disabled = !authorized || savingReturn;
            selected.addEventListener('change', () => {
                quantity.disabled = !selected.checked;
                if (selected.checked && !quantity.value) quantity.value = '1';
                returnSelections.set(selectionKey, { selected: selected.checked, quantity: quantity.value });
                for (const button of quantityControls.querySelectorAll('button')) button.disabled = !selected.checked;
                updateReturnSaveState();
                updateReturnSummary();
            });
            selected.checked = Boolean(savedSelection?.selected);
            for (const button of quantityControls.querySelectorAll('button')) button.disabled = !selected.checked;
            selectLabel.append(selected, makeElement('span', '', labels.selectReturnItem));
            quantityLabel.append(quantityControls);
            const dispositionLabel = makeElement('label');
            dispositionLabel.append(makeElement('span', '', labels.returnDisposition));
            const disposition = makeElement('select');
            disposition.setAttribute('aria-label', labels.returnDisposition);
            disposition.dataset.returnDisposition = '';
            disposition.disabled = !authorized || savingReturn;
            for (const [value, label] of [
                ['restock', labels.returnRestock],
                ['damaged', labels.returnDamaged],
                ['scrap', labels.returnScrap],
            ]) {
                const option = makeElement('option', '', label);
                option.value = value;
                disposition.append(option);
            }
            dispositionLabel.append(wrapFilamentInput(disposition));
            const product = makeElement('div');
            product.append(image, detail);
            for (const [label, content, className] of [
                [labels.selectReturnItem, selectLabel, 'fox-pos-return-selection'],
                [labels.productFallback, product, 'fox-pos-return-table-product'],
                [labels.size, variantDetails, ''],
                [labels.remainingQuantity, availabilityText, 'fox-pos-return-availability'],
                [labels.returnQuantity, quantityLabel, ''],
                [labels.returnDisposition, dispositionLabel, ''],
                [labels.unitPrice, priceText, ''],
                [labels.amount, refundText, ''],
            ]) {
                const cell = makeElement('td', className);
                cell.dataset.label = label;
                cell.append(content);
                row.append(cell);
            }
            elements.returnItems.append(row);
            updateReturnSaveState();
            updateReturnSummary();
        }
    };

    const renderReturns = (returns, scopedSales) => {
        const list = makeElement('div', 'fox-pos-return-history-list');
        const sources = new Map(returnSources(catalog, scopedSales, key)
            .map((sale) => [sale.client_transaction_id, sale]));
        const sourceLines = new Map();
        for (const sale of sources.values()) {
            for (const line of sale.result?.return_lines ?? []) {
                sourceLines.set(`${sale.client_transaction_id}:${line.sales_delivery_item_id}:${line.sales_invoice_item_id}`, line);
            }
        }
        const sortedReturns = [...returns].sort((left, right) => right.client_occurred_at.localeCompare(left.client_occurred_at));
        const pageCount = Math.max(1, Math.ceil(sortedReturns.length / 20));
        returnHistoryPage = Math.min(returnHistoryPage, pageCount);
        elements.returnHistoryPage.textContent = labels.returnInvoicePage
            .replace(':page', String(returnHistoryPage))
            .replace(':pages', String(pageCount));
        elements.returnHistoryPagination.hidden = sortedReturns.length <= 20;
        elements.returnHistoryPrevious.disabled = returnHistoryPage <= 1;
        elements.returnHistoryNext.disabled = returnHistoryPage >= pageCount;
        for (const offlineReturn of sortedReturns.slice((returnHistoryPage - 1) * 20, returnHistoryPage * 20)) {
            const row = makeElement('div', 'fox-pos-return-history-entry');
            const result = offlineReturn.result?.return_number || labels.pendingDocument;
            const state = offlineReturn.status === 'queued' ? labels.returnPendingState
                : offlineReturn.status === 'synced' ? labels.returnSyncedState
                    : labels.returnFailedState;
            row.dataset.returnState = offlineReturn.status;
            row.append(makeElement('strong', '', result), makeElement('span', 'fox-pos-state-badge', state),
                makeElement('small', '', new Date(offlineReturn.client_occurred_at).toLocaleString()));
            const itemCount = Array.isArray(offlineReturn.return?.items) ? offlineReturn.return.items.length : 0;
            row.append(makeElement('small', '', `${itemCount} ${labels.selectReturnItem}`));
            if (offlineReturn.status === 'synced') {
                row.append(makeElement('small', '', `${labels.approvalStatus}: ${offlineReturn.result?.return_status || labels.draft}`));
                row.append(makeElement('small', '', `${labels.inventoryStatus}: ${offlineReturn.result?.inventory_status || labels.notPosted}`));
                row.append(makeElement('small', '', `${labels.refundStatus}: ${offlineReturn.result?.refund_status || labels.notStarted}`));
            }
            const sourceSale = sources.get(offlineReturn.source_client_transaction_id);
            const items = makeElement('div', 'fox-pos-return-history-items');
            for (const item of offlineReturn.return?.items ?? []) {
                const sourceLine = sourceLines.get(
                    `${offlineReturn.source_client_transaction_id}:${item.sales_delivery_item_id}:${item.sales_invoice_item_id}`,
                ) ?? sourceSale?.result?.return_lines?.find((line) =>
                    Number(line.sales_delivery_item_id) === Number(item.sales_delivery_item_id)
                    && Number(line.sales_invoice_item_id) === Number(item.sales_invoice_item_id));
                const itemRow = makeElement('div', 'fox-pos-return-history-item');
                if (sourceLine?.image) {
                    const image = makeElement('img', 'fox-pos-return-history-image');
                    image.src = imageSource(sourceLine.image);
                    image.alt = '';
                    image.loading = 'lazy';
                    itemRow.append(image);
                }
                const itemDetails = makeElement('div');
                itemDetails.append(makeElement('strong', '', sourceLine?.product_name || sourceLine?.label || labels.productFallback));
                const variantDetails = [
                    sourceLine?.brand ? `${labels.brand}: ${sourceLine.brand}` : null,
                    sourceLine?.color,
                    sourceLine?.size,
                    sourceLine?.sku ? `${labels.sku}: ${sourceLine.sku}` : null,
                    sourceLine?.barcode ? `${labels.barcode}: ${sourceLine.barcode}` : null,
                ].filter(Boolean);
                if (variantDetails.length) itemDetails.append(makeElement('small', '', variantDetails.join(' · ')));
                itemDetails.append(makeElement('small', '', `${labels.returnedQuantity}: ${formatQuantity(item.quantity)}`));
                if (sourceLine?.refundable_per_unit) {
                    const amount = decimalUnits(sourceLine.refundable_per_unit) * (decimalUnits(item.quantity) / 10000n);
                    itemDetails.append(makeElement('small', '', `${labels.estimatedRefund}: ${formatMoney(decimalText(amount))}`));
                }
                itemRow.append(itemDetails);
                items.append(itemRow);
            }
            if (items.childElementCount) row.append(items);
            if (offlineReturn.error) row.append(makeElement('p', 'fox-pos-return-error', offlineReturn.error));
            if (offlineReturn.status === 'synced') row.append(makeElement('small', '', labels.returnSynced));
            if (offlineReturn.status === 'conflict') {
                const retry = makeElement('button', 'fox-pos-button', labels.returnRetry);
                retry.type = 'button';
                retry.dataset.returnRetry = '';
                retry.disabled = !hasReturnAuthorization();
                retry.addEventListener('click', async () => {
                    if (!hasReturnAuthorization()) {
                        setReturnStatus(labels.returnPermissionExpired);
                        return;
                    }
                    retry.disabled = true;
                    try {
                        await updateReturn(offlineReturn.client_transaction_id, {
                            status: 'queued',
                            authorization_token: catalog.return_authorization.token,
                            next_retry_at: null,
                            retry_count: 0,
                        });
                        await syncReturns([offlineReturn.client_transaction_id]);
                    } catch (error) {
                        setReturnStatus(error instanceof Error ? error.message : labels.returnConflict);
                    } finally {
                        await renderSales();
                    }
                });
                row.append(retry);
            }
            list.append(row);
        }
        if (!returns.length) list.append(makeElement('p', 'fox-pos-drawer-empty', labels.noReturnHistory));
        elements.returnHistory.replaceChildren(elements.returnHistoryPagination, list);
    };

    const renderReceipt = (sale) => {
        elements.receipt.replaceChildren();
        if (!sale) {
            elements.receipt.hidden = true;
            return;
        }
        elements.receipt.hidden = false;
        elements.receipt.classList.add('fox-pos-thermal-sale');
        elements.receipt.dataset.paperWidth = receiptPaperWidth(receiptAppearance.paper_width);
        elements.receipt.dataset.receiptSpacing = receiptAppearance.spacing ?? 'standard';
        elements.receipt.style.setProperty('--receipt-font-size', String(receiptAppearance.font_size ?? 9) + 'px');
        elements.receipt.style.setProperty('--receipt-logo-size', String(receiptAppearance.logo_size ?? 35) + 'mm');
        elements.receipt.style.setProperty('--receipt-header-align', receiptAppearance.header_alignment ?? 'center');
        elements.receipt.style.setProperty('--receipt-footer-align', receiptAppearance.footer_alignment ?? 'center');
        elements.receipt.style.setProperty('--receipt-separator', receiptAppearance.separator ?? 'dashed');
        const actions = makeElement('div', 'fox-pos-receipt-actions');
        const close = makeElement('button', 'fox-pos-button', '×');
        close.type = 'button';
        close.setAttribute('aria-label', labels.closeDrawer);
        close.addEventListener('click', () => {
            receiptTransactionId = null;
            elements.receipt.hidden = true;
        });
        const print = makeElement('button', 'fox-pos-button fox-pos-button--primary', labels.printReceipt);
        print.type = 'button';
        print.dataset.posPrintReceipt = '';
        const newSale = makeElement('button', 'fox-pos-button', labels.newSale);
        newSale.type = 'button';
        newSale.addEventListener('click', () => {
            receiptTransactionId = null;
            elements.receipt.hidden = true;
            renderCart();
        });
        actions.append(close, print, newSale);
        const paper = makeElement('select');
        paper.setAttribute('aria-label', labels.paperSize);
        paper.dataset.posReceiptPaper = '';
        for (const value of receiptPaperWidths) {
            const label = value.replace('mm', ' mm');
            const option = makeElement('option', '', label);
            option.value = value;
            paper.append(option);
        }
        paper.value = elements.receipt.dataset.paperWidth ?? '80mm';
        actions.append(paper);
        const header = makeElement('header', 'fox-pos-receipt-header');
        const cachedReceiptLogo = effectiveReceiptLogoUrl ? imageSources.get(effectiveReceiptLogoUrl) : null;
        const cachedFallbackLogo = catalog?.receipt_logo_fallback_url
            ? imageSources.get(catalog.receipt_logo_fallback_url)
            : null;
        const logoSource = cachedReceiptLogo ?? cachedFallbackLogo ?? (navigator.onLine ? effectiveReceiptLogoUrl : null);
        const logo = logoSource ? makeElement('img', 'fox-pos-receipt-logo') : null;
        if (logo) {
            logo.src = logoSource;
            logo.alt = businessAppearance.name || '';
            logo.addEventListener('error', () => logo.remove(), { once: true });
        }
        const receiptBranch = makeElement('div', 'fox-pos-receipt-branch');
        receiptBranch.append(makeElement('h2', '', labels.salesReceiptTitle));
        if (receiptAppearance.show_business_name !== false && businessAppearance.name) {
            receiptBranch.append(makeElement('strong', '', businessAppearance.name));
        }
        const snapshot = sale.receipt_snapshot;
        const branchName = snapshot?.branch ?? branchAppearance.name ?? root.querySelector('[data-pos-branch]')?.textContent?.trim() ?? String(sale.scope.branch_id);
        if (receiptAppearance.show_branch_name !== false) receiptBranch.append(makeElement('strong', '', branchName));
        for (const [visible, value] of [
            [receiptAppearance.show_business_address, businessAppearance.address],
            [receiptAppearance.show_branch_address, snapshot?.branch_address ?? branchAppearance.address],
            [receiptAppearance.show_business_phone, businessAppearance.phone],
            [receiptAppearance.show_branch_phone, snapshot?.branch_phone ?? branchAppearance.phone],
            [receiptAppearance.show_secondary_phone, businessAppearance.secondary_phone],
            [receiptAppearance.show_whatsapp, businessAppearance.whatsapp],
            [receiptAppearance.show_email, businessAppearance.email],
            [receiptAppearance.show_website, businessAppearance.website],
            [receiptAppearance.show_commercial_number, businessAppearance.commercial_number],
            [receiptAppearance.show_tax_number, businessAppearance.tax_number],
        ]) {
            if (visible && value) receiptBranch.append(makeElement('span', '', value));
        }
        const cashierName = snapshot?.cashier ?? root.querySelector('[data-pos-cashier]')?.textContent?.trim() ?? String(sale.scope.cashier_id);
        const metadata = makeElement('table', 'fox-pos-thermal-meta');
        const metadataBody = makeElement('tbody');
        metadata.append(metadataBody);
        let barcodeWrapper = null;
        const invoice = sale.status === 'completed' && sale.result?.invoice_number ? sale.result.invoice_number : labels.pendingDocument;
        for (const [label, value] of [
            ...(invoice === labels.pendingDocument ? [] : [[labels.invoice, invoice]]),
            [labels.date, new Date(sale.created_at).toLocaleString()],
            ...(receiptAppearance.show_cashier === false ? [] : [[labels.cashier, cashierName]]),
            ...(sale.sale.customer_name ? [[labels.customer, sale.sale.customer_name]] : []),
            [labels.localReference, sale.local_reference || sale.client_transaction_id],
        ]) {
            const entry = makeElement('tr');
            const content = makeElement('td', '', value);
            content.colSpan = 3;
            entry.append(makeElement('th', '', label), content);
            if (label === labels.localReference) {
                const barcode = receiptBarcode(value);
                if (barcode) {
                    const wrapper = makeElement('div', 'fox-pos-invoice-barcode');
                    wrapper.dir = 'ltr';
                    wrapper.append(barcode);
                    barcodeWrapper = wrapper;
                }
            }
            metadataBody.append(entry);
        }
        header.append(...(receiptAppearance.show_logo === false || !logo ? [] : [logo]), receiptBranch, metadata);
        const lines = makeElement('table', 'fox-pos-thermal-products');
        const linesHeading = makeElement('thead');
        const headingRow = makeElement('tr');
        for (const title of [labels.item, labels.quantity, labels.receiptUnitPrice, labels.receiptLineTotal]) headingRow.append(makeElement('th', '', title));
        linesHeading.append(headingRow);
        const lineBody = makeElement('tbody');
        lines.append(linesHeading, lineBody);
        for (const line of snapshot?.items ?? sale.quote.items) {
            const row = makeElement('tr');
            const detail = makeElement('td');
            detail.append(makeElement('strong', '', line.name ?? `${labels.productFallback} #${line.variant_id}`));
            detail.append(makeElement('small', '', [
                receiptAppearance.show_sku === false ? null : line.sku,
                receiptAppearance.show_size === false || !line.size ? null : `${labels.size}: ${line.size}`,
                receiptAppearance.show_color === false || !line.color ? null : `${labels.color}: ${line.color}`,
            ].filter(Boolean).join(' ? ')));
            row.append(detail, makeElement('td', '', formatQuantity(line.quantity)),
                makeElement('td', '', formatMoneyAmount(line.unit_price)),
                makeElement('td', '', formatMoneyAmount(line.line_total)));
            lineBody.append(row);
        }
        const totals = makeElement('table', 'fox-pos-thermal-summary');
        const summaryBody = makeElement('tbody');
        totals.append(summaryBody);
        const summaryRow = (cells, className = '') => {
            const row = makeElement('tr', className);
            for (const [index, value] of cells.entries()) row.append(makeElement(index % 2 === 0 ? 'th' : 'td', '', value));
            if (cells.length === 2) for (const cell of row.children) cell.colSpan = 2;
            summaryBody.append(row);
        };
        const receiptMethods = snapshot?.payment_methods ?? catalog?.payment_methods ?? [];
        const localSurcharge = sale.sale.tenders.reduce((sum, tender) => {
            const method = receiptMethods.find((item) => item.id === tender.payment_method_id);
            return sum + paymentSurcharge(method, tender.amount);
        }, 0n);
        const surchargeAmount = sale.result?.surcharge_amount ?? decimalText(localSurcharge);
        const payableAmount = sale.result?.payable_amount
            ?? decimalText(decimalUnits(sale.quote.total_amount) + decimalUnits(surchargeAmount));
        const receiptItems = snapshot?.items ?? sale.quote.items;
        summaryRow([`${labels.itemCount}: ${formatNumeric(receiptItems.length)}`,
            receiptAppearance.show_quantity_total === false ? '' : `${labels.quantityTotal}: ${formatScaledDecimal(receiptItems.reduce((sum, item) => sum + decimalUnits(item.quantity), 0n))}`]);
        summaryRow([labels.receiptSubtotal, formatMoneyAmount(sale.quote.subtotal)]);
        summaryRow([labels.discount, formatMoneyAmount(sale.quote.discount_amount), labels.tax, formatMoneyAmount(sale.quote.tax_amount)]);
        if (decimalUnits(surchargeAmount) > 0n) summaryRow([labels.surcharge, formatMoneyAmount(surchargeAmount)]);
        summaryRow([labels.receiptNet, formatMoney(payableAmount)], 'fox-pos-thermal-net');
        const paidAmount = sale.result?.payable_amount ?? decimalText(sale.sale.tenders.reduce((sum, tender) => {
            const method = receiptMethods.find((item) => item.id === tender.payment_method_id);
            return sum + decimalUnits(tender.amount) + paymentSurcharge(method, tender.amount);
        }, 0n));
        const remaining = decimalUnits(payableAmount) - decimalUnits(paidAmount);
        summaryRow([labels.receiptPaid, formatMoneyAmount(paidAmount), labels.remaining, formatScaledDecimal(remaining > 0n ? remaining : 0n)]);
        const cashApplied = sale.sale.tenders.reduce((sum, tender) => {
            const method = receiptMethods.find((item) => item.id === tender.payment_method_id);
            return method?.type === 'cash' ? sum + decimalUnits(tender.amount) : sum;
        }, 0n);
        if (cashApplied > 0n) {
            const cashReceived = decimalUnits(sale.sale.cash_received ?? '0');
            const cashChange = sale.result?.cash_change
                ?? decimalText(cashReceived > cashApplied ? cashReceived - cashApplied : 0n);
            summaryRow([labels.received, formatScaledDecimal(cashReceived), labels.change, formatMoneyAmount(cashChange)]);
        }
        summaryRow([labels.invoiceNotes, sale.sale.notes || '']);
        const paymentSection = makeElement('section', 'fox-pos-receipt-payment-section');
        paymentSection.append(makeElement('h3', '', labels.paymentBreakdown));
        for (const tender of sale.sale.tenders) {
            const paymentRow = makeElement('div', 'fox-pos-receipt-line');
            const method = receiptMethods.find((item) => item.id === tender.payment_method_id);
            const collected = decimalUnits(tender.amount) + paymentSurcharge(method, tender.amount);
            paymentRow.append(makeElement('strong', '', `${method?.name ?? labels.paymentMethod}:`),
                makeElement('strong', 'fox-pos-receipt-item-total', formatMoneyUnits(collected)));
            paymentSection.append(paymentRow);
        }
        receiptBranch.append(makeElement('span', 'fox-pos-thermal-payment-type', sale.sale.tenders.map((tender) => receiptMethods.find((item) => item.id === tender.payment_method_id)?.name ?? labels.paymentMethod).filter((value, index, values) => values.indexOf(value) === index).join(' / ')));
        if (invoice === labels.pendingDocument) header.append(makeElement('strong', 'fox-pos-receipt-status', labels.pendingReceipt));
        if (!snapshot) header.append(makeElement('small', '', labels.legacyReceipt));
        const language = document.documentElement.lang === 'ar' ? 'ar' : 'en';
        const thankYou = receiptAppearance['thank_you_' + language] || labels.thankYou;
        const footer = [...(barcodeWrapper ? [barcodeWrapper] : []), makeElement('p', 'fox-pos-receipt-thanks', thankYou)];
        if (receiptAppearance['return_policy_' + language]) footer.push(makeElement('p', 'fox-pos-receipt-policy', receiptAppearance['return_policy_' + language]));
        if (receiptAppearance['footer_text_' + language]) footer.push(makeElement('p', 'fox-pos-receipt-footer', receiptAppearance['footer_text_' + language]));
        const brandRow = makeElement('div', 'fox-pos-thermal-brand-row');
        const company = makeElement('div', 'fox-pos-thermal-company');
        company.append(...receiptBranch.querySelectorAll(':scope > strong'));
        brandRow.append(...(receiptAppearance.show_logo === false || !logo ? [] : [logo]), company);
        const invoiceKind = makeElement('div', 'fox-pos-thermal-invoice-kind');
        invoiceKind.append(receiptBranch.querySelector('h2'), receiptBranch.querySelector('.fox-pos-thermal-payment-type'));
        header.prepend(brandRow);
        header.insertBefore(invoiceKind, metadata);
        elements.receipt.append(actions, header, lines, totals, paymentSection, ...footer);
    };

    const scheduleSyncRetry = async () => {
        clearTimeout(retryTimer);
        retryTimer = null;
        if (!attached || !navigator.onLine) return;
        const queuedSales = [...await listSales(key), ...await historicalSalesForSynchronization()]
            .filter((sale) => sale.status === 'queued' && sale.next_retry_at);
        const queuedReturns = (await listReturns(key)).filter((offlineReturn) =>
            offlineReturn.status === 'queued' && offlineReturn.next_retry_at);
        const retryTimes = [...queuedSales, ...queuedReturns]
            .map((transaction) => Date.parse(transaction.next_retry_at))
            .filter(Number.isFinite);
        if (!retryTimes.length) return;
        const nextRetry = Math.min(...retryTimes);
        if (!Number.isFinite(nextRetry)) return;
        retryTimer = setTimeout(() => {
            syncSales();
            void syncReturnsSafely();
        }, Math.max(0, nextRetry - Date.now()));
    };

    let salesSyncTask = null;
    const syncSales = (transactionIds = null) => {
        if (!salesSyncTask) {
            salesSyncTask = performSalesSync(transactionIds).finally(() => { salesSyncTask = null; });
        }
        return salesSyncTask;
    };
    const performSalesSync = async (transactionIds = null) => {
        if (!navigator.onLine || syncing || !syncUrl || !checkContext()) return;
        syncing = true;
        elements.status.textContent = labels.syncing;
        let failureMessage = null;
        let completedSale = false;
        let lockAcquired = true;
        try {
            const synchronize = async () => {
                for (let sale of [...await listSales(key, false), ...await historicalSalesForSynchronization()]) {
                    const historicalAcknowledgement = sale.status === 'completed' && !sale.outbox_id
                        && (sale.acknowledgement_outbox_id || catalog?.offline_outbox?.transaction_ids?.includes(sale.client_transaction_id));
                    if ((sale.status !== 'queued' && !historicalAcknowledgement)
                        || (transactionIds && !transactionIds.includes(sale.client_transaction_id))
                        || (sale.next_retry_at && Date.parse(sale.next_retry_at) > Date.now())) continue;
                    try {
                        const activeOutbox = sale.scopeKey === key
                            ? (await readCatalog(key))?.offline_outbox ?? (sale.outbox_id ? { id: sale.outbox_id } : null)
                            : { id: sale.outbox_id ?? sale.acknowledgement_outbox_id };
                        const acknowledgementOnly = !sale.outbox_id && (sale.acknowledgement_outbox_id || activeOutbox?.transaction_ids?.includes(sale.client_transaction_id));
                        if ((!sale.outbox_id && !acknowledgementOnly) || (sale.outbox_id && sale.outbox_id !== activeOutbox?.id)) {
                            await updateSale(sale.client_transaction_id, { status: 'conflict', next_retry_at: null,
                                error: labels.outboxMembership });
                            failureMessage = elements.status.textContent = labels.outboxMembership;
                            continue;
                        }
                        if (!await validateSyncQuantities(sale, [
                            ...(Array.isArray(sale.sale?.items) ? sale.sale.items : []),
                            ...(Array.isArray(sale.quote?.items) ? sale.quote.items : []),
                        ], updateSale)) {
                            failureMessage = elements.status.textContent = labels.wholeQuantity;
                            continue;
                        }
                        const response = await fetch(syncUrl, {
                            method: 'POST',
                            credentials: 'same-origin',
                            cache: 'no-store',
                            headers: {
                                Accept: 'application/json',
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': panel.dataset.posCsrf,
                            },
                            body: JSON.stringify({
                                client_transaction_id: sale.client_transaction_id,
                                outbox_id: sale.outbox_id ?? activeOutbox.id,
                                ...(acknowledgementOnly ? { acknowledgement_only: true } : {}),
                                scope: sale.scope,
                                client_occurred_at: sale.created_at,
                                sale: sale.sale,
                                ...(sale.quote ? { quote: sale.quote } : {}),
                            }),
                        });
                        const body = await response.json().catch(() => null);
                        if (!response.ok || response.redirected || !response.headers.get('content-type')?.includes('application/json')) {
                            const serverError = syncFailureMessage(response, body, labels);
                            const temporary = response.status === 408 || response.status === 429 || response.status >= 500;
                            const pauseSynchronization = response.status === 401 || response.status === 403
                                || response.status === 419 || response.status === 429 || response.status >= 500;
                            if (temporary) {
                                const retryCount = (sale.retry_count ?? 0) + 1;
                                const retryDelay = Math.min(300000, 5000 * (2 ** Math.min(retryCount - 1, 6)));
                                const error = labels.retryScheduled.replace(':seconds', String(Math.ceil(retryDelay / 1000))) + ` ${serverError}`;
                                await updateSale(sale.client_transaction_id, {
                                    status: 'queued',
                                    retry_count: retryCount,
                                    next_retry_at: new Date(Date.now() + retryDelay).toISOString(),
                                    error,
                                    error_history: appendSyncError(sale, response.status, serverError),
                                });
                                elements.status.textContent = error;
                                failureMessage = error;
                                if (pauseSynchronization) break;
                                continue;
                            }
                            const error = `${labels.permanentFailure} ${serverError}`;
                            await updateSale(sale.client_transaction_id, {
                                status: 'conflict',
                                next_retry_at: null,
                                error,
                                error_history: appendSyncError(sale, response.status, serverError),
                            });
                            elements.status.textContent = error;
                            failureMessage = error;
                            continue;
                        }
                        if (body?.client_transaction_id === sale.client_transaction_id
                            && ((body?.status === 'cancelled' && body?.result?.local_test_cancellation === true)
                                || (body?.status === 'archived' && body?.result?.local_historical_orphan_archive === true))
                            && body?.result?.outbox_id === activeOutbox.id) {
                            await updateSale(sale.client_transaction_id, { status: body.status, cancellation: body.result,
                                next_retry_at: null, error: null });
                            continue;
                        }
                        if (acknowledgementOnly || body?.client_transaction_id !== sale.client_transaction_id
                            || body?.status !== 'completed'
                            || typeof body?.result?.invoice_number !== 'string'
                            || body.result.invoice_number.trim() === '') {
                            const serverError = typeof body?.message === 'string'
                                ? body.message
                                : labels.syncUnconfirmed;
                            const error = `${labels.permanentFailure} ${serverError}`;
                            await updateSale(sale.client_transaction_id, {
                                status: 'conflict',
                                next_retry_at: null,
                                error,
                                error_history: appendSyncError(sale, response.status, serverError),
                            });
                            elements.status.textContent = error;
                            failureMessage = error;
                            continue;
                        }
                        await updateSale(sale.client_transaction_id, {
                            status: 'completed',
                            result: body.result,
                            synced_at: new Date().toISOString(),
                            next_retry_at: null,
                            error: null,
                        });
                        completedSale = true;
                    } catch (error) {
                        const serverError = error instanceof Error ? error.message : labels.conflict;
                        const retryCount = (sale.retry_count ?? 0) + 1;
                        const retryDelay = Math.min(300000, 5000 * (2 ** Math.min(retryCount - 1, 6)));
                        const message = labels.retryScheduled.replace(':seconds', String(Math.ceil(retryDelay / 1000))) + ` ${serverError}`;
                        await updateSale(sale.client_transaction_id, {
                            status: 'queued',
                            retry_count: retryCount,
                            next_retry_at: new Date(Date.now() + retryDelay).toISOString(),
                            error: message,
                            error_history: appendSyncError(sale, null, serverError),
                        });
                        elements.status.textContent = message;
                        failureMessage = message;
                        break;
                    }
                }
                if (failureMessage === null) elements.status.textContent = historicalFailureMessage ?? labels.completed;
            };
            if (navigator.locks?.request) {
                await navigator.locks.request(`fox-hema-pos-sync-${key}`, { ifAvailable: true }, async (lock) => {
                    if (!lock) {
                        lockAcquired = false;
                        return;
                    }
                    await synchronize();
                });
            } else {
                await synchronize();
            }
        } catch (error) {
            elements.status.textContent = error instanceof Error ? error.message : labels.conflict;
        } finally {
            syncing = false;
            await renderSales();
            await scheduleSyncRetry();
            if (completedSale && navigator.onLine && wire) {
                stockChannel?.postMessage({ type: 'stock-updated' });
                await refreshCatalog();
            }
            if (!lockAcquired) {
                clearTimeout(retryTimer);
                retryTimer = setTimeout(() => syncSales(transactionIds), 1000);
            }
        }
    };

    let syncingReturns = false;
    let returnsSyncTask = null;
    const syncReturns = (transactionIds = null) => {
        if (!returnsSyncTask) {
            returnsSyncTask = performReturnsSync(transactionIds).finally(() => { returnsSyncTask = null; });
        }
        return returnsSyncTask;
    };
    const syncReturnsSafely = async (transactionIds = null) => {
        try {
            await syncReturns(transactionIds);
        } catch (error) {
            if (attached) {
                setReturnStatus(error instanceof Error ? error.message : labels.returnConflict);
            }
        }
    };
    const performReturnsSync = async (transactionIds = null) => {
        if (!navigator.onLine || syncingReturns || !returnSyncUrl || !catalog || !checkContext()) return;
        syncingReturns = true;
        let failureMessage = null;
        let synchronizedCount = 0;
        let lockAcquired = true;
        try {
            const synchronize = async () => {
                for (const offlineReturn of await listReturns(key)) {
                    if (offlineReturn.status !== 'queued'
                        || (transactionIds && !transactionIds.includes(offlineReturn.client_transaction_id))
                        || (offlineReturn.next_retry_at && Date.parse(offlineReturn.next_retry_at) > Date.now())) continue;
                    try {
                        const returnAuthorization = catalog.return_authorization;
                        if (scopeKey(offlineReturn.scope) === key
                            && returnAuthorization?.can_create_returns === true
                            && typeof returnAuthorization.token === 'string'
                            && returnAuthorization.token.length > 0
                            && Number.isFinite(Date.parse(returnAuthorization.expires_at))
                            && Date.parse(returnAuthorization.expires_at) > Date.now()) {
                            offlineReturn.authorization_token = returnAuthorization.token;
                            await updateReturn(offlineReturn.client_transaction_id, {
                                authorization_token: returnAuthorization.token,
                            });
                        }
                        if (!await validateSyncQuantities(offlineReturn, offlineReturn.return.items, updateReturn)) {
                            failureMessage = labels.wholeQuantity;
                            setReturnStatus(failureMessage);
                            continue;
                        }
                        const response = await fetch(returnSyncUrl, {
                            method: 'POST',
                            credentials: 'same-origin',
                            cache: 'no-store',
                            headers: {
                                Accept: 'application/json',
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': panel.dataset.posCsrf,
                            },
                            body: JSON.stringify({
                                client_transaction_id: offlineReturn.client_transaction_id,
                                source_client_transaction_id: offlineReturn.source_client_transaction_id,
                                client_occurred_at: offlineReturn.client_occurred_at,
                                authorization_token: offlineReturn.authorization_token,
                                scope: offlineReturn.scope,
                                return: offlineReturn.return,
                            }),
                        });
                        const body = await response.json().catch(() => null);
                        if (!response.ok || response.redirected
                            || !response.headers.get('content-type')?.includes('application/json')) {
                            const serverError = syncFailureMessage(response, body, labels);
                            const temporary = response.status === 408 || response.status === 429 || response.status >= 500;
                            if (temporary) {
                                const retryCount = (offlineReturn.retry_count ?? 0) + 1;
                                const retryDelay = Math.min(300000, 5000 * (2 ** Math.min(retryCount - 1, 6)));
                                const error = labels.retryScheduled.replace(':seconds', String(Math.ceil(retryDelay / 1000))) + ` ${serverError}`;
                                await updateReturn(offlineReturn.client_transaction_id, {
                                    status: 'queued',
                                    retry_count: retryCount,
                                    next_retry_at: new Date(Date.now() + retryDelay).toISOString(),
                                    error,
                                    error_history: appendSyncError(offlineReturn, response.status, serverError),
                                });
                                setReturnStatus(error);
                                failureMessage = error;
                                break;
                            }
                            const error = `${labels.returnConflict} ${serverError}`;
                            await updateReturn(offlineReturn.client_transaction_id, {
                                status: 'conflict',
                                next_retry_at: null,
                                error,
                                error_history: appendSyncError(offlineReturn, response.status, serverError),
                            });
                            setReturnStatus(error);
                            failureMessage = error;
                            continue;
                        }
                        if (body?.client_transaction_id !== offlineReturn.client_transaction_id
                            || body?.status !== 'completed'
                            || typeof body?.result?.return_number !== 'string'
                            || body.result.return_status !== 'posted'
                            || body.result.credit_note_status !== 'posted'
                            || body.result.refund_status !== 'posted'
                            || body.result.inventory_status !== 'posted') {
                            const serverError = typeof body?.message === 'string'
                                ? body.message
                                : 'The server did not confirm a posted return, credit note, refund, and inventory update.';
                            const error = `${labels.returnConflict} ${serverError}`;
                            await updateReturn(offlineReturn.client_transaction_id, {
                                status: 'conflict',
                                next_retry_at: null,
                                error,
                                error_history: appendSyncError(offlineReturn, response.status, serverError),
                            });
                            setReturnStatus(error);
                            failureMessage = error;
                            continue;
                        }
                        await updateReturn(offlineReturn.client_transaction_id, {
                            status: 'synced',
                            result: body.result,
                            synced_at: new Date().toISOString(),
                            next_retry_at: null,
                            error: null,
                        });
                        synchronizedCount += 1;
                        stockChannel?.postMessage({ type: 'returns-updated' });
                    } catch (error) {
                        const serverError = error instanceof Error ? error.message : labels.returnConflict;
                        const retryCount = (offlineReturn.retry_count ?? 0) + 1;
                        const retryDelay = Math.min(300000, 5000 * (2 ** Math.min(retryCount - 1, 6)));
                        const message = labels.retryScheduled.replace(':seconds', String(Math.ceil(retryDelay / 1000))) + ` ${serverError}`;
                        await updateReturn(offlineReturn.client_transaction_id, {
                            status: 'queued',
                            retry_count: retryCount,
                            next_retry_at: new Date(Date.now() + retryDelay).toISOString(),
                            error: message,
                            error_history: appendSyncError(offlineReturn, null, serverError),
                        });
                        setReturnStatus(message);
                        failureMessage = message;
                        break;
                    }
                }
                if (failureMessage === null && synchronizedCount > 0) {
                    setReturnStatus(labels.returnSynced);
                    if (wire && typeof wire.refreshPendingRefunds === 'function') {
                        await wire.refreshPendingRefunds();
                    }
                }
            };
            if (navigator.locks?.request) {
                await navigator.locks.request(`fox-hema-pos-return-sync-${key}`, { ifAvailable: true }, async (lock) => {
                    if (!lock) {
                        lockAcquired = false;
                        return;
                    }
                    await synchronize();
                });
            } else {
                await synchronize();
            }
        } catch (error) {
            setReturnStatus(error instanceof Error ? error.message : labels.returnConflict);
        } finally {
            syncingReturns = false;
            if (catalog && checkContext()) {
                try {
                    await renderSales();
                    await scheduleSyncRetry();
                } catch (error) {
                    setReturnStatus(error instanceof Error ? error.message : labels.returnConflict);
                }
            }
            if (!lockAcquired && catalog && checkContext()) {
                clearTimeout(retryTimer);
                retryTimer = setTimeout(() => { void syncReturnsSafely(transactionIds); }, 1000);
            }
        }
    };

    let lastCompletedSale = null;
    elements.lastReceiptPrint.addEventListener('click', () => {
        if (!lastCompletedSale) return;
        renderReceipt(lastCompletedSale);
        elements.receipt.hidden = true;
        void printReceipt(elements.receipt);
    }, { signal });

    const completeSale = async () => {
        if (!catalog || Object.keys(cart).length === 0) return;
        elements.complete.disabled = true;
        elements.applyTaxes.disabled = true;
        try {
            const quote = localQuote(catalog, cart, localDiscountType, elements.discountValue.value, elements.applyTaxes.checked);
            if (Object.values(offlineTenders).some((tender) => !validTenderAmount(tender.amount))) {
                throw new Error(labels.invalidTenderAmount);
            }
            const tenders = Object.entries(offlineTenders)
                .filter(([, tender]) => unitsOrZero(tender.amount) > 0n)
                .map(([methodId, tender]) => ({
                    payment_method_id: Number(methodId),
                    amount: tender.amount,
                    external_reference: String(tender.external_reference ?? '').trim() || null,
                }));
            const allocated = tenders.reduce((sum, tender) => sum + decimalUnits(tender.amount), 0n);
            const cashApplied = tenders.reduce((sum, tender) => {
                const method = catalog.payment_methods.find((item) => item.id === tender.payment_method_id);
                return method?.type === 'cash' ? sum + decimalUnits(tender.amount) : sum;
            }, 0n);
            if (cashApplied > 0n && !validTenderAmount(elements.cashReceived.value)) {
                throw new Error(labels.invalidTenderAmount);
            }
            const cashReceived = cashApplied > 0n ? (elements.cashReceived.value || '0.0000') : '0.0000';
            const hasMissingReference = tenders.some((tender) => {
                const method = catalog.payment_methods.find((item) => item.id === tender.payment_method_id);
                return method?.requires_reference && !tender.external_reference;
            });
            if (allocated !== decimalUnits(quote.total_amount)) throw new Error(labels.tenderTotalMismatch);
            if (hasMissingReference) throw new Error(labels.referenceRequired);
            if (cashApplied > 0n && decimalUnits(cashReceived) < cashApplied) {
                throw new Error(labels.cashReceivedShort);
            }
            const sale = {
                customer_id: localCustomerId,
                customer_name: elements.customerName.value.trim() || null,
                customer_phone: elements.customerPhone.value.trim() || null,
                manual_discount_type: quote.manual_discount_type,
                manual_discount_value: quote.manual_discount_value,
                apply_taxes: elements.applyTaxes.checked,
                items: quote.items.map((item) => ({
                    variant_id: item.variant_id,
                    quantity: item.quantity,
                    discount_id: item.discount_id,
                })),
                tenders,
                cash_received: cashReceived,
            };
            const transactionId = uuid();
            const queuedSale = await queueOfflineSale({
                client_transaction_id: transactionId,
                scopeKey: key,
                scope: parsedScope,
                sale,
                quote,
                receipt_snapshot: {
                    branch: (branchAppearance.name ?? root.querySelector('[data-pos-branch]')?.textContent?.trim()) || String(parsedScope.branch_id),
                    branch_address: branchAppearance.address ?? null,
                    branch_phone: branchAppearance.phone ?? null,
                    cashier: root.querySelector('[data-pos-cashier]')?.textContent?.trim() || String(parsedScope.cashier_id),
                    payment_methods: catalog.payment_methods.map(({ id, name, type, surcharge_enabled, surcharge_type, surcharge_value }) => ({
                        id, name, type, surcharge_enabled, surcharge_type, surcharge_value,
                    })),
                    items: quote.items.map((line) => {
                        const variant = findVariant(line.variant_id);
                        return { ...line, name: variant?.product.name ?? `${labels.productFallback} #${line.variant_id}`,
                            sku: variant?.sku ?? null, brand: variant?.product.brand ?? null, size: variant?.size ?? null,
                            color: variant?.color ?? null, label: variant?.label ?? null };
                    }),
                },
                status: 'queued',
                retry_count: 0,
                next_retry_at: null,
                created_at: new Date().toISOString(),
            }, parsedScope.device_id, deviceCode);
            receiptTransactionId = null;
            cart = {};
            offlineTenders = {};
            elements.applyTaxes.checked = true;
            lastOfflineQuoteTotal = null;
            isAddingAdditionalPaymentMethod = false;
            offlineCartDirty = activeMode === true;
            offlinePaymentDirty = false;
            elements.paymentModal.hidden = true;
            elements.cashReceived.value = '0';
            cashReceivedEdited = false;
            lastCompletedSale = queuedSale;
            elements.lastReceiptPrint.hidden = false;
            renderReceipt(queuedSale);
            elements.receipt.hidden = true;
            await printCompletedReceipt(elements.receipt, `offline:${queuedSale.client_transaction_id}`);
            await refreshLocalStock();
            stockChannel?.postMessage({ type: 'stock-updated' });
            renderCart();
            await renderSales();
            elements.status.textContent = labels.pending;
            if (navigator.onLine) await syncSales();
        } catch (error) {
            elements.status.textContent = error instanceof Error ? error.message : labels.unavailable;
            renderPayment(localQuote(catalog, cart, localDiscountType, elements.discountValue.value, elements.applyTaxes.checked));
        } finally {
            elements.applyTaxes.disabled = false;
        }
    };

    const completeReturn = async () => {
        if (savingReturn) return;
        if (!hasReturnAuthorization()) {
            const refreshed = await refreshReturnAuthorization(true);
            if (!refreshed) {
                setReturnStatus(labels.returnPermissionExpired);
                notifyReturnOutcome(labels.returnPermissionExpired, true);
                return;
            }
        }
        const authorization = catalog?.return_authorization;
        if (catalog?.return_sources_refresh_failed) {
            setReturnStatus(labels.returnSourcesRefreshFailed);
            notifyReturnOutcome(labels.returnSourcesRefreshFailed, true);
            return;
        }
        const returnReason = elements.returnReason.value.trim();
        if (!returnReason) {
            elements.returnReason.setCustomValidity(labels.returnReason);
            elements.returnReason.reportValidity();
            notifyReturnOutcome(labels.returnReason, true);
            return;
        }
        elements.returnReason.setCustomValidity('');
        if (!elements.returnItems.querySelector('[data-return-quantity]:not(:disabled)')) {
            notifyReturnOutcome(labels.returnSelectItemBeforeSave, true);
            return;
        }
        const refundPayments = [];
        for (const payment of returnRefundTotal > 0n ? returnRefundPayments : []) {
            const method = returnPaymentMethods().find((method) => Number(method.id) === payment.payment_method_id);
            if (!method || refundPayments.some((entry) => entry.payment_method_id === payment.payment_method_id)) {
                notifyReturnOutcome(labels.refundMethodRequired, true);
                return;
            }
            if (!decimalPattern.test(payment.amount) || decimalUnits(payment.amount) <= 0n) {
                notifyReturnOutcome(labels.refundTotalMismatch, true);
                return;
            }
            const externalReference = payment.external_reference.trim();
            if ((method.requires_reference && !externalReference) || externalReference.length > 191) {
                notifyReturnOutcome(labels.referenceRequired, true);
                return;
            }
            refundPayments.push({ payment_method_id: payment.payment_method_id, amount: decimalText(decimalUnits(payment.amount)), external_reference: externalReference || null });
        }
        if (returnRefundTotal > 0n && (!refundPayments.length || allocatedReturnRefund() !== returnRefundTotal)) {
            notifyReturnOutcome(labels.refundTotalMismatch, true);
            return;
        }
        savingReturn = true;
        elements.completeReturn.disabled = true;
        try {
            const sourceSale = returnSources(catalog, await listSales(key), key)
                .find((sale) => sale.client_transaction_id === selectedReturnSaleId);
            if (!sourceSale || sourceSale.status !== 'completed' || !Array.isArray(sourceSale.result?.return_lines)) {
                throw new Error(labels.returnSourceUnavailable);
            }
            const items = [...elements.returnItems.querySelectorAll('[data-return-quantity]')]
                .filter((input) => !input.disabled)
                .map((input) => {
                    const quantity = wholeQuantityUnits(input.value);
                    if (quantity <= 0n) throw new Error(labels.returnNoLines);
                    if (quantity > decimalUnits(input.max)) throw new Error(labels.returnQuantityExceeded);
                    return {
                        sales_delivery_item_id: Number(input.dataset.deliveryItemId),
                        sales_invoice_item_id: Number(input.dataset.invoiceItemId),
                        quantity: decimalText(quantity),
                        disposition: input.closest('.fox-pos-cart-item')?.querySelector('[data-return-disposition]')?.value || 'restock',
                        notes: null,
                    };
                })
                .filter(Boolean);
            if (!items.length) throw new Error(labels.returnSelectItemBeforeSave);
            const transactionId = uuid();
            const occurredAt = new Date().toISOString();
            const offlineReturn = {
                client_transaction_id: transactionId,
                source_client_transaction_id: sourceSale.client_transaction_id,
                scopeKey: key,
                scope: parsedScope,
                authorization_token: authorization.token,
                client_occurred_at: occurredAt,
                return: {
                    return_date: occurredAt.slice(0, 10),
                    reason: returnReason,
                    notes: elements.returnNotes.value.trim() || null,
                    ...(refundPayments.length ? { refund_payments: refundPayments } : {}),
                    items,
                },
                status: 'queued',
                retry_count: 0,
                next_retry_at: null,
                created_at: occurredAt,
            };
            await queueOfflineReturn(offlineReturn);
            setReturnStatus(labels.returnQueued);
            returnSelections.clear();
            returnRefundPayments = [];
            returnRefundTotal = 0n;
            elements.returnReason.value = '';
            elements.returnNotes.value = '';
            returnSourceQuery = '';
            stockChannel?.postMessage({ type: 'returns-updated' });
            await renderSales();
            if (navigator.onLine) await syncReturns([transactionId]);
            const savedReturn = (await listReturns(key))
                .find((entry) => entry.client_transaction_id === transactionId);
            if (savedReturn?.status === 'synced') {
                notifyReturnOutcome(labels.returnSynced);
            } else if (savedReturn?.error) {
                notifyReturnOutcome(savedReturn.error, true);
            } else {
                notifyReturnOutcome(labels.returnQueued);
            }
        } catch (error) {
            const message = error instanceof Error ? error.message : labels.returnConflict;
            setReturnStatus(message);
            notifyReturnOutcome(message, true);
        } finally {
            savingReturn = false;
            await renderSales();
        }
    };

    let networkRecoveryTask = null;
    const onNetworkChange = () => {
        if (!attached) return;
        setMode(!navigator.onLine);
        if (!navigator.onLine || networkRecoveryTask) return;
        networkRecoveryTask = (async () => {
            await refreshCatalog();
            if (!attached) return;
            await Promise.all([syncSales(), syncReturnsSafely()]);
        })().catch((error) => {
            if (attached) elements.status.textContent = error instanceof Error ? error.message : labels.conflict;
        }).finally(() => { networkRecoveryTask = null; });
    };
    const onPageVisible = () => {
        if (document.visibilityState === 'visible' && navigator.onLine) {
            syncSales();
            void syncReturnsSafely();
        }
    };
    const onShellStatus = ({ detail }) => {
        setMode(detail?.offline === true);
        if (!detail?.offline) {
            syncSales();
            void syncReturnsSafely();
        }
    };
    const resetProductPageAndRender = () => {
        productPage = 1;
        renderProducts();
    };
    elements.search.addEventListener('input', resetProductPageAndRender);
    elements.brand.addEventListener('change', resetProductPageAndRender);
    elements.size.addEventListener('change', resetProductPageAndRender);
    elements.color.addEventListener('change', resetProductPageAndRender);
    elements.refresh.addEventListener('click', () => refreshCatalog(true));
    elements.complete.addEventListener('click', completeSale);
    elements.returnSourceSearch.addEventListener('input', () => {
        returnSourceQuery = elements.returnSourceSearch.value;
        returnSourcePage = 1;
        renderReturnForm(returnSales, localReturns);
    });
    elements.returnSourceSearch.addEventListener('focus', () => {
        if (!elements.returnSourceSearch.disabled) {
            returnSourceOpen = true;
            elements.returnSourceDropdown.hidden = false;
            elements.returnSourceSearch.setAttribute('aria-expanded', 'true');
            elements.returnSourceSearch.select();
        }
    });
    elements.returnSourceSearch.addEventListener('keydown', (event) => {
        if (event.key === 'ArrowDown' && !elements.returnSourceSearch.disabled) {
            event.preventDefault();
            returnSourceOpen = true;
            renderReturnForm(returnSales, localReturns);
            elements.returnSourceDropdown.querySelector('[data-return-source-option]:not(:disabled)')?.focus();
        } else if (event.key === 'Enter' && returnSourceOpen) {
            event.preventDefault();
            elements.returnSourceDropdown.querySelector('[data-return-source-option]:not(:disabled)')?.click();
        } else if (event.key === 'Escape' && returnSourceOpen) {
            returnSourceOpen = false;
            returnSourceQuery = '';
            renderReturnForm(returnSales, localReturns);
        }
    });
    elements.returnSourceDropdown.addEventListener('keydown', (event) => {
        if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
        const options = [...elements.returnSourceDropdown.querySelectorAll('[data-return-source-option]:not(:disabled)')];
        const currentIndex = options.indexOf(event.target);
        const nextIndex = currentIndex + (event.key === 'ArrowDown' ? 1 : -1);
        event.preventDefault();
        if (nextIndex < 0) {
            elements.returnSourceSearch.focus();
            return;
        }
        options[nextIndex]?.focus();
    });
    elements.returnSourcePicker.addEventListener('focusout', (event) => {
        if (elements.returnSourcePicker.contains(event.relatedTarget)) return;
        returnSourceOpen = false;
        returnSourceQuery = '';
        renderReturnForm(returnSales, localReturns);
    });
    elements.returnSourcePrevious.addEventListener('click', () => {
        returnSourcePage = Math.max(1, returnSourcePage - 1);
        renderReturnForm(returnSales, localReturns);
    });
    elements.returnSourceNext.addEventListener('click', () => {
        returnSourcePage += 1;
        renderReturnForm(returnSales, localReturns);
    });
    elements.returnHistoryPrevious.addEventListener('click', () => {
        returnHistoryPage = Math.max(1, returnHistoryPage - 1);
        renderReturns(localReturns, returnSales);
    });
    elements.returnHistoryNext.addEventListener('click', () => {
        returnHistoryPage += 1;
        renderReturns(localReturns, returnSales);
    });
    elements.completeReturn.addEventListener('click', completeReturn);
    elements.refreshReturns.addEventListener('click', async () => {
        elements.refreshReturns.disabled = true;
        await refreshCatalog(true);
        setReturnStatus(elements.status.textContent);
    });
    elements.checkout.addEventListener('click', () => {
        renderCart();
        elements.paymentModal.hidden = false;
    });
    elements.discountTypes.addEventListener('change', (event) => {
        localDiscountType = event.target.value || null;
        elements.discountValueLabel.hidden = !localDiscountType;
        offlineCartDirty = activeMode === true;
        renderCart();
    });
    elements.applyTaxes.addEventListener('change', () => {
        offlineCartDirty = activeMode === true;
        offlinePaymentDirty = activeMode === true;
        renderCart();
    });
    elements.discountValue.addEventListener('input', () => {
        offlineCartDirty = activeMode === true;
        renderCart();
    });
    for (const input of [elements.customerName, elements.customerPhone]) {
        input.addEventListener('input', () => { offlinePaymentDirty = activeMode === true; });
    }
    elements.closePayment.addEventListener('click', () => { elements.paymentModal.hidden = true; });
    elements.cancelPayment.addEventListener('click', () => { elements.paymentModal.hidden = true; });
    elements.paymentModal.addEventListener('click', (event) => {
        if (event.target === elements.paymentModal) elements.paymentModal.hidden = true;
    });
    elements.clearCart.addEventListener('click', () => {
        cart = {};
        offlineTenders = {};
        lastOfflineQuoteTotal = null;
        isAddingAdditionalPaymentMethod = false;
        cashReceivedEdited = false;
        elements.cashReceived.value = '0';
        offlineCartDirty = activeMode === true;
        renderCart();
    });
    elements.paymentMethod.addEventListener('change', () => {
        const method = catalog?.payment_methods.find((item) => String(item.id) === elements.paymentMethod.value);
        const quote = localQuote(catalog, cart, localDiscountType, elements.discountValue.value, elements.applyTaxes.checked);
        if (!method) return;
        offlineTenders = {
            [method.id]: { amount: quote.total_amount, external_reference: '' },
        };
        elements.cashReceived.value = method.type === 'cash' ? normalizeNumericInput(quote.total_amount) : '0';
        cashReceivedEdited = false;
        lastOfflineQuoteTotal = quote.total_amount;
        isAddingAdditionalPaymentMethod = false;
        offlinePaymentDirty = activeMode === true;
        renderPayment(quote);
    });
    elements.addAnotherMethod.addEventListener('click', () => {
        if (elements.addAnotherMethod.disabled) return;
        isAddingAdditionalPaymentMethod = true;
        renderPayment(localQuote(catalog, cart, localDiscountType, elements.discountValue.value, elements.applyTaxes.checked));
    });
    elements.cancelAdditionalMethod.addEventListener('click', () => {
        isAddingAdditionalPaymentMethod = false;
        renderPayment(localQuote(catalog, cart, localDiscountType, elements.discountValue.value, elements.applyTaxes.checked));
    });
    elements.additionalMethod.addEventListener('change', () => {
        const method = catalog?.payment_methods.find((item) => String(item.id) === elements.additionalMethod.value);
        const quote = localQuote(catalog, cart, localDiscountType, elements.discountValue.value, elements.applyTaxes.checked);
        const remaining = decimalUnits(quote.total_amount) - tenderAllocatedUnits();
        if (!method || remaining <= 0n || Object.prototype.hasOwnProperty.call(offlineTenders, String(method.id))) {
            return;
        }
        offlineTenders[method.id] = { amount: decimalText(remaining), external_reference: '' };
        if (method.type === 'cash' && !cashReceivedEdited) {
            elements.cashReceived.value = normalizeNumericInput(decimalText(remaining));
        }
        isAddingAdditionalPaymentMethod = false;
        offlinePaymentDirty = activeMode === true;
        renderPayment(quote);
    });
    elements.cashReceived.addEventListener('input', () => {
        offlinePaymentDirty = activeMode === true;
        cashReceivedEdited = true;
        renderPayment(localQuote(catalog, cart, localDiscountType, elements.discountValue.value, elements.applyTaxes.checked), false, false);
    });
    const onTerminalKeydown = (event) => {
        if (event.key === 'F12' && activeMode === true && !elements.checkout.disabled) {
            event.preventDefault();
            elements.paymentModal.hidden = false;
        }
    };
    const onPersistedPageShow = (event) => {
        if (event.persisted) location.reload();
    };
    window.addEventListener('keydown', onTerminalKeydown, { signal });
    window.addEventListener('online', onNetworkChange, { signal });
    window.addEventListener('offline', onNetworkChange, { signal });
    window.addEventListener('focus', onPageVisible, { signal });
    window.addEventListener('pageshow', onPageVisible, { signal });
    window.addEventListener('pageshow', onPersistedPageShow, { signal });
    document.addEventListener('visibilitychange', onPageVisible, { signal });
    navigator.serviceWorker?.addEventListener('controllerchange', onPageVisible, { signal });
    root.addEventListener('pos-offline-mode', onShellStatus, { signal });
    stockChannel?.addEventListener('message', async ({ data }) => {
        if (attached && data?.type === 'returns-updated') {
            const [sales, returns] = await Promise.all([listSales(key), listReturns(key)]);
            renderReturnForm(sales, returns);
            renderReturns(returns, sales);
            return;
        }
        if (!attached || data?.type !== 'stock-updated') return;
        await refreshLocalStock();
        renderProducts();
        renderCart();
        await renderSales();
    }, { signal });

    try {
        serverCatalog = await readCatalog(key);
        recoveryEvidenceVisible = serverCatalog?.offline_outbox?.recovery_blocked === true;
        if (!attached) return;
        await refreshLocalStock();
        if (!attached) return;
        if (catalog) {
            setCatalogReadiness(true);
            elements.status.textContent = `${labels.catalog} · ${new Date(catalog.captured_at).toLocaleString()}`;
            renderPaymentMethods();
        } else {
            setCatalogReadiness(false);
            elements.status.textContent = labels.noCatalog;
        }
        if (wire && navigator.onLine) await refreshCatalog();
        if (!attached) return;
        if (options.offlineShell || !navigator.onLine) setMode(true);
        else setMode(false);
        renderProducts();
        renderCart();
        await renderSales();
        if (navigator.onLine) await syncSales();
        if (navigator.onLine) await syncReturns();
    } catch (error) {
        elements.status.textContent = error instanceof Error ? error.message : labels.unavailable;
    }
}

globalThis.FoxHemaPosOffline = Object.freeze({ attachOfflineTerminal, printCompletedReceipt, receiptPaperWidth, setReceiptPaperWidth });
for (const select of document.querySelectorAll('[data-pos-receipt-paper]')) {
    select.value = receiptPaperWidth(select.value);
    const receipt = select.closest('.fox-pos-receipt');
    if (receipt) receipt.dataset.paperWidth = select.value;
}
