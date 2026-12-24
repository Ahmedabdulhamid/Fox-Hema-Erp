import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { chromium } from 'playwright';

test('cashier tax selection survives mode changes and receipt widths persist through automatic printing', { timeout: 60000 }, async () => {
    const source = await readFile(new URL('../../resources/js/pos-offline.js', import.meta.url));
    const numeric = await readFile(new URL('../../resources/js/numeric-format.js', import.meta.url));
    const css = await readFile(new URL('../../resources/css/filament/admin/pos-terminal.css', import.meta.url));
    const blade = await readFile(new URL('../../resources/views/pos/terminal.blade.php', import.meta.url), 'utf8');
    const onlineInitialization = blade.match(/class="fox-pos-receipt-launcher"[\s\S]*?x-init="([^"]*)"/)[1];
    const synchronized = [];
    let finishSynchronization;
    const synchronizationComplete = new Promise((resolve) => { finishSynchronization = resolve; });
    const html = `<!doctype html><html dir="rtl"><head><link rel="stylesheet" href="/pos.css"></head><body>
        <main class="fox-pos-terminal" data-pos-terminal><section data-pos-local data-pos-context="options-test"
            data-pos-scope='{"branch_id":1,"device_id":2,"session_id":3,"cashier_id":4}'
            data-pos-outbox-url="/outbox" data-pos-sync-url="/sync"></section></main>
        <script type="module">
            import { attachOfflineTerminal } from '/pos-offline.js';
            document.cookie = 'fox_pos_context=options-test; Path=/; SameSite=Strict';
            window.printed = [];
            window.print = () => {
                dispatchEvent(new Event('beforeprint'));
                const copy = document.querySelector('[data-pos-print-root]');
                window.printed.push({width:copy.dataset.paperWidth, variable:document.documentElement.style.getPropertyValue('--pos-paper-width'), text:copy.textContent});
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
            window.onlineState = {cart:{},applyTaxes:true,manualDiscountType:null,manualDiscountValue:'0',tenders:{},cashReceived:'0'};
            window.handover = [];
            const wire = {
                $get(name) { return window.onlineState[name]; },
                async $set(name, value) { window.onlineState[name] = value; window.handover.push([name, value]); },
                async offlineCatalogPage() { return {scope,context:'options-test',catalog:{page:1,last_page:1,items:[{
                    id:1,name:'Taxed product',discounts:[],variants:[{id:9,label:'42',price:'100.0000',available:'100.0000',
                        taxes:[{id:1,type:'percentage',price_inclusion:'excluded',rate:'14.0000'}]}]
                }]},payment_methods:[{id:11,name:'Cash',type:'cash'},{id:12,name:'Card',type:'card'}]}; }
            };
            await attachOfflineTerminal(document.querySelector('[data-pos-terminal]'), wire, scope);
            window.testReady = true;
        </script></body></html>`;
    const server = createServer((request, response) => {
        if (request.url === '/pos-offline.js' || request.url === '/numeric-format.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(request.url === '/pos-offline.js' ? source : numeric);
        } else if (request.url === '/pos.css') {
            response.setHeader('Content-Type', 'text/css'); response.end(css);
        } else if (request.url === '/outbox' || request.url === '/sync') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const envelope = JSON.parse(body);
                response.setHeader('Content-Type', 'application/json');
                if (request.url === '/sync') {
                    synchronized.push(envelope);
                    response.end(JSON.stringify({status:'completed',client_transaction_id:envelope.client_transaction_id,
                        transaction_uuid:envelope.client_transaction_id,result:{sales_invoice_id:1,invoice_number:'OPTIONS-1'}}));
                    finishSynchronization();
                } else {
                    response.end(JSON.stringify({outbox_id:envelope.outbox_id,status:envelope.action === 'verify' ? 'verified' : 'registered'}));
                }
            });
        } else { response.setHeader('Content-Type', 'text/html; charset=utf-8'); response.end(html); }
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
        await page.locator('[data-local-products] .fox-pos-add-button').click();
        await page.locator('[data-local-checkout]').click();
        const tax = page.locator('[data-local-apply-taxes]');
        const amount = async (id = 11) => Number(await page.locator(`[data-tender-amount="${id}"]`).inputValue());
        const cash = page.locator('[data-local-cash-received]');
        const complete = page.locator('[data-local-complete]');
        assert.equal(await tax.isChecked(), true);
        assert.equal(await amount(), 114);
        await cash.fill('120.50');
        await tax.uncheck();
        assert.equal(await amount(), 100);
        assert.equal(Number(await cash.inputValue()), 120.5);
        await page.locator('.fox-pos-manual-discount-heading').click();
        await page.locator('[data-local-discount-type][value="fixed"]').locator('..').click();
        await page.locator('[data-local-discount-value]').fill('10');
        assert.equal(await amount(), 90);
        await tax.check();
        assert.equal(await amount(), 102.6);
        assert.equal(Number(await cash.inputValue()), 120.5);
        await page.locator('[data-local-discount-type][value=""]').locator('..').click();
        await page.locator('[data-tender-amount="11"]').fill('50');
        await page.locator('[data-local-add-payment-method]').click();
        await page.locator('[data-local-additional-payment-method]').selectOption('12');
        assert.equal(await amount(12), 64);
        await tax.uncheck();
        assert.equal(await amount(), 50); assert.equal(await amount(12), 64);
        assert.equal(await complete.isDisabled(), true);
        await tax.check(); assert.equal(await complete.isEnabled(), true);
        await tax.uncheck();
        await page.locator('[data-tender-amount="12"]').fill('50');
        assert.equal(await complete.isEnabled(), true);

        await context.setOffline(false);
        await page.waitForFunction(() => window.handover.at(-1)?.[0] === 'cashReceived');
        assert.equal(await page.evaluate(() => window.onlineState.applyTaxes), false);
        assert.equal(await page.evaluate(() => window.onlineState.tenders['12'].amount), '50');
        await context.setOffline(true);
        assert.equal(await tax.isChecked(), false);
        const paper = page.locator('.fox-pos-checkout-options [data-pos-receipt-paper]');
        assert.deepEqual(await paper.locator('option').evaluateAll((options) => options.map((option) => option.value)), ['80mm','58mm','50mm']);
        await paper.selectOption('50mm');
        await complete.click();
        await page.waitForFunction(() => window.printed.length === 1);
        const saved = await page.evaluate(() => window.savedSales());
        assert.equal(saved.length, 1);
        assert.equal(saved[0].sale.apply_taxes, false);
        assert.equal(saved[0].quote.tax_amount, '0.0000');
        assert.equal(saved[0].quote.total_amount, '100.0000');
        assert.equal(await tax.isChecked(), true, 'A new sale restores the default tax selection');
        assert.equal((await page.evaluate(() => window.printed[0])).width, '50mm');
        assert.equal(await paper.inputValue(), '50mm');

        for (const width of ['80mm','58mm','50mm']) {
            await page.evaluate(async (width) => {
                FoxHemaPosOffline.setReceiptPaperWidth(width);
                window.print = () => dispatchEvent(new Event('beforeprint'));
                await FoxHemaPosOffline.printCompletedReceipt(document.querySelector('[data-local-receipt]'), 'width:' + width);
            }, width);
            await page.emulateMedia({media:'print'});
            const printedWidth = await page.locator('[data-pos-print-root]').evaluate((copy) => copy.getBoundingClientRect().width);
            assert.ok(Math.abs(printedWidth - Number.parseInt(width) * 96 / 25.4) < 1, `${width} printed at ${printedWidth}px`);
            await page.evaluate(() => dispatchEvent(new Event('afterprint')));
            await page.emulateMedia({media:'screen'});
        }
        await context.setOffline(false);
        await synchronizationComplete;
        assert.equal(synchronized[0].sale.apply_taxes, false);
        assert.equal(synchronized[0].quote.tax_amount, '0.0000');
        await page.evaluate(async (expression) => {
            const launcher = document.createElement('div'); launcher.dataset.posAutoPrintReceipt = 'online-options';
            launcher.innerHTML = '<dialog><section class="fox-pos-receipt fox-pos-thermal-sale" data-paper-width="80mm">ONLINE RECEIPT</section></dialog>';
            document.body.append(launcher);
            const dialog = launcher.querySelector('dialog');
            window.print = () => {
                dispatchEvent(new Event('beforeprint'));
                window.onlinePrintWidth = document.querySelector('[data-pos-print-root]').dataset.paperWidth;
                dispatchEvent(new Event('afterprint'));
            };
            const initialize = new Function('$nextTick', '$el', '$refs', '$wire', 'receiptOpen', 'return ' + expression);
            await initialize((callback) => Promise.resolve().then(callback), launcher, {receiptDialog:dialog}, {closeCompletedReceipt() {}}, false);
        }, onlineInitialization);
        assert.equal(await page.evaluate(() => window.onlinePrintWidth), '50mm');
        await page.reload();
        await page.waitForFunction(() => window.testReady === true);
        assert.equal(await paper.inputValue(), '50mm', 'Printer width survives a reload');
        assert.equal(await page.evaluate(() => {
            localStorage.setItem('fox-hema-pos-receipt-paper-width', 'invalid');
            return FoxHemaPosOffline.receiptPaperWidth('58mm');
        }), '58mm');
        assert.deepEqual(errors, []);
    } finally { await browser?.close(); await new Promise((resolve) => server.close(resolve)); }
});
