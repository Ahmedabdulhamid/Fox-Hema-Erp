import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { chromium } from 'playwright';
import { normalizeNumericInput } from '../../resources/js/numeric-format.js';

test('offline decimal payments retain their values for every method through storage and synchronization', { timeout: 60000 }, async () => {
    const source = await readFile(new URL('../../resources/js/pos-offline.js', import.meta.url));
    const numeric = await readFile(new URL('../../resources/js/numeric-format.js', import.meta.url));
    const stylesheet = await readFile(new URL('../../resources/css/filament/admin/pos-terminal.css', import.meta.url));
    const methods = ['cash', 'card', 'bank_transfer', 'wallet', 'other'].map((type, index) => ({
        id: index + 11, name: type, type, requires_reference: type !== 'cash',
        surcharge_enabled: type === 'card', surcharge_type: 'percentage', surcharge_value: '4.0000',
    }));
    const synchronized = [];
    let finishSynchronization;
    const synchronizationComplete = new Promise((resolve) => { finishSynchronization = resolve; });
    const html = `<!doctype html><link rel="stylesheet" href="/pos.css"><main data-pos-terminal>
        <section data-pos-local data-pos-context="decimal-test" data-pos-device-code="TEST"
            data-pos-scope='{"branch_id":1,"device_id":2,"session_id":3,"cashier_id":4}'
            data-pos-outbox-url="/outbox" data-pos-sync-url="/sync"></section></main>
        <script type="module">
            import { attachOfflineTerminal } from '/pos-offline.js';
            document.cookie = 'fox_pos_context=decimal-test; Path=/; SameSite=Strict';
            window.print = () => {
                dispatchEvent(new Event('beforeprint'));
                dispatchEvent(new Event('afterprint'));
            };
            window.savedSales = () => new Promise((resolve, reject) => {
                const request = indexedDB.open('fox-hema-pos', 10);
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const query = request.result.transaction('offline_sales_v1').objectStore('offline_sales_v1').getAll();
                    query.onsuccess = () => { request.result.close(); resolve(query.result); };
                };
            });
            const scope = {branch_id:1,device_id:2,session_id:3,cashier_id:4};
            await attachOfflineTerminal(document.querySelector('[data-pos-terminal]'), {
                async offlineCatalogPage() { return {scope,context:'decimal-test',catalog:{page:1,last_page:1,items:[{
                    id:1,name:'Decimal product',discounts:[],variants:[{id:9,label:'42',price:'350.0000',available:'100.0000',taxes:[]}]
                }]},payment_methods:${JSON.stringify(methods)}}; }
            }, scope);
            window.testReady = true;
        </script>`;
    const server = createServer((request, response) => {
        if (request.url === '/pos-offline.js' || request.url === '/numeric-format.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(request.url === '/pos-offline.js' ? source : numeric);
        } else if (request.url === '/pos.css') {
            response.setHeader('Content-Type', 'text/css');
            response.end(stylesheet);
        } else if (request.url === '/outbox' || request.url === '/sync') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const envelope = JSON.parse(body);
                response.setHeader('Content-Type', 'application/json');
                if (request.url === '/sync') {
                    synchronized.push(envelope);
                    response.end(JSON.stringify({status:'completed',client_transaction_id:envelope.client_transaction_id,transaction_uuid:envelope.client_transaction_id,
                        result:{sales_invoice_id:synchronized.length,invoice_number:`DECIMAL-${synchronized.length}`}}));
                    if (synchronized.length === 16) finishSynchronization();
                } else {
                    response.end(JSON.stringify({outbox_id:envelope.outbox_id,status:envelope.action === 'verify' ? 'verified' : 'registered'}));
                }
            });
        } else {
            response.setHeader('Content-Type', 'text/html; charset=utf-8');
            response.end(html);
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    let browser;
    try {
        browser = await chromium.launch({channel:'chrome',headless:true});
        const context = await browser.newContext({viewport:{width:1920,height:1080},reducedMotion:'reduce'});
        const page = await context.newPage();
        const errors = [];
        await page.goto(`http://127.0.0.1:${server.address().port}`);
        await page.waitForFunction(() => window.testReady === true);
        page.on('pageerror', (error) => errors.push(error.stack));
        await context.setOffline(true);
        let saleCount = 0;
        const beginSale = async (discountType, discountValue) => {
            await page.locator('[data-local-products] .fox-pos-add-button').click();
            await page.locator('[data-local-checkout]').click();
            if (!await page.locator('[data-local-discount-value]').isVisible()) {
                await page.locator('.fox-pos-manual-discount-heading').click();
            }
            await page.locator(`[data-local-discount-type][value="${discountType}"]`).locator('..').click();
            await page.locator('[data-local-discount-value]').fill(discountValue);
        };
        const saveSale = async () => {
            assert.equal(await page.locator('[data-local-complete]').isEnabled(), true);
            await page.locator('[data-local-complete]').click();
            saleCount++;
            await page.locator('[data-local-payment-modal]').waitFor({state:'hidden'});
            assert.equal((await page.evaluate(() => window.savedSales())).length, saleCount);
        };

        for (const method of methods) {
            for (const [amount, discountType, discountValue] of [
                ['346.5', 'percentage', '1'], ['346.57', 'fixed', '3.43'], ['0.01', 'fixed', '349.99'],
            ]) {
                await beginSale(discountType, discountValue);
                await page.locator('[data-local-payment-method]').selectOption(String(method.id));
                const input = page.locator(`[data-tender-amount="${method.id}"]`);
                assert.equal(await input.getAttribute('step'), '0.01');
                assert.equal(normalizeNumericInput(await input.inputValue()), amount);
                await input.fill('346.571');
                assert.equal(await input.evaluate((element) => element.validity.stepMismatch), true);
                await input.fill(amount);
                assert.equal(await input.evaluate((element) => element.checkValidity()), true);
                if (method.requires_reference) {
                    assert.equal(await page.locator('[data-local-complete]').isDisabled(), true);
                    await page.locator(`[data-tender-reference="${method.id}"]`).fill(`REF-${method.type}-${amount}`);
                } else {
                    await page.locator('[data-local-cash-received]').fill('0');
                    assert.equal(await page.locator('[data-local-complete]').isDisabled(), true);
                    await page.locator('[data-local-cash-received]').fill('400.00');
                    assert.equal(await page.locator('[data-local-cash-received]').evaluate((element) => element.checkValidity()), true);
                }
                await saveSale();
                const latest = (await page.evaluate(() => window.savedSales())).find((sale) =>
                    sale.sale.tenders[0].payment_method_id === method.id && sale.sale.tenders[0].amount === amount);
                assert.ok(latest);
                assert.equal(latest.status, 'queued');
                assert.equal(latest.sale.tenders[0].amount, amount);
                assert.equal(latest.sale.tenders[0].payment_method_id, method.id);
                assert.equal(normalizeNumericInput(latest.quote.total_amount), amount);
                assert.equal(latest.sale.cash_received, method.type === 'cash' ? '400.00' : '0.0000');
            }
        }

        await beginSale('percentage', '1');
        await page.locator('[data-local-payment-method]').selectOption('11');
        await page.locator('[data-tender-amount="11"]').fill('100.25');
        await page.locator('[data-local-add-payment-method]').click();
        await page.locator('[data-local-additional-payment-method]').selectOption('12');
        assert.equal(await page.locator('[data-tender-amount="12"]').inputValue(), '246.25');
        await page.locator('[data-tender-reference="12"]').fill('SPLIT-DECIMAL');
        await page.locator('[data-local-cash-received]').fill('120.50');
        assert.match(await page.locator('.fox-pos-payable').innerText(), /356\.35/);
        assert.match(await page.locator('.fox-pos-allocation-summary').innerText(), /20\.25/);
        await saveSale();
        const queued = await page.evaluate(() => window.savedSales());
        assert.equal(queued.length, 16);
        assert.equal(synchronized.length, 0);
        await context.setOffline(false);
        let synchronizationTimeout;
        try {
            await Promise.race([synchronizationComplete, new Promise((resolve, reject) => {
                synchronizationTimeout = setTimeout(() => reject(new Error('Offline sales did not synchronize.')), 15000);
            })]);
        } finally {
            clearTimeout(synchronizationTimeout);
        }
        assert.equal(synchronized.length, 16);
        for (const envelope of synchronized) {
            const original = queued.find((sale) => sale.client_transaction_id === envelope.client_transaction_id);
            assert.deepEqual(envelope.sale, original.sale);
            assert.deepEqual(envelope.quote, original.quote);
        }
        assert.deepEqual(errors, []);
    } finally {
        await browser?.close();
        await new Promise((resolve) => server.close(resolve));
    }
});
