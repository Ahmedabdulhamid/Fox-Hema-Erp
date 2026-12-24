import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { chromium } from 'playwright';

for (const delayedPrint of [false, true]) {
test(`saved online and offline sales print once without opening the receipt preview (delayed: ${delayedPrint})`, { timeout: 60000 }, async () => {
    const source = await readFile(new URL('../../resources/js/pos-offline.js', import.meta.url));
    const numeric = await readFile(new URL('../../resources/js/numeric-format.js', import.meta.url));
    const stylesheet = await readFile(new URL('../../resources/css/filament/admin/pos-terminal.css', import.meta.url));
    const blade = await readFile(new URL('../../resources/views/pos/terminal.blade.php', import.meta.url), 'utf8');
    const onlineInitialization = blade.match(/class="fox-pos-receipt-launcher"[\s\S]*?x-init="([^"]*)"/)[1];
    const html = `<!doctype html><link rel="stylesheet" href="/pos.css"><main data-pos-terminal><section data-pos-local data-pos-context="print-test"
        data-pos-scope='{"branch_id":1,"device_id":2,"session_id":3,"cashier_id":4}' data-pos-outbox-url="/outbox"></section></main>
        <script type="module">
            import { attachOfflineTerminal } from '/pos-offline.js';
            document.cookie = 'fox_pos_context=print-test; Path=/; SameSite=Strict';
            window.printed = [];
            const recordPrint = () => {
                const copy = document.querySelector('[data-pos-print-root]');
                window.printed.push({text:copy?.textContent,hidden:copy?.hidden,previewVisible:!document.querySelector('[data-local-receipt]').hidden});
            };
            window.simulatedPrint = () => {
                const openPrint = () => {
                    dispatchEvent(new Event('beforeprint'));
                    recordPrint();
                    dispatchEvent(new Event('afterprint'));
                };
                if (${delayedPrint}) setTimeout(openPrint, 40); else openPrint();
            };
            window.print = window.simulatedPrint;
            window.savedSales = () => new Promise((resolve) => {
                const request = indexedDB.open('fox-hema-pos', 10);
                request.onsuccess = () => {
                    const query = request.result.transaction('offline_sales_v1').objectStore('offline_sales_v1').getAll();
                    query.onsuccess = () => { request.result.close(); resolve(query.result); };
                };
            });
            const scope = {branch_id:1,device_id:2,session_id:3,cashier_id:4};
            await attachOfflineTerminal(document.querySelector('[data-pos-terminal]'), {
                async offlineCatalogPage() { return {scope,context:'print-test',catalog:{page:1,last_page:1,items:[{
                    id:1,name:'Saved offline product',discounts:[],variants:[{id:9,label:'42',price:'400',available:'5',taxes:[]}]
                }]},payment_methods:[{id:11,name:'Cash',type:'cash'}]}; }
            }, scope);
            window.testReady = true;
        </script>`;
    let releaseImages = false;
    const pendingImages = [];
    const sendImage = (response) => {
        response.setHeader('Content-Type', 'image/svg+xml');
        response.end('<svg xmlns="http://www.w3.org/2000/svg" width="60" height="30"><text x="0" y="20">Logo</text></svg>');
    };
    const server = createServer((request, response) => {
        if (request.url === '/pos.css') {
            response.setHeader('Content-Type', 'text/css'); response.end(stylesheet); return;
        }
        if (request.url === '/receipt-logo.svg') {
            if (releaseImages) sendImage(response); else pendingImages.push(response);
            return;
        }
        if (request.url === '/release-logo') {
            releaseImages = true;
            pendingImages.splice(0).forEach(sendImage);
            response.end('OK');
            return;
        }
        if (request.url === '/pos-offline.js' || request.url === '/numeric-format.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(request.url === '/pos-offline.js' ? source : numeric);
        } else if (request.url === '/outbox') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const envelope = JSON.parse(body);
                response.setHeader('Content-Type', 'application/json');
                response.end(JSON.stringify({outbox_id:envelope.outbox_id,status:envelope.action === 'verify' ? 'verified' : 'registered'}));
            });
        } else { response.setHeader('Content-Type', 'text/html; charset=utf-8'); response.end(html); }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    let browser;
    try {
        browser = await chromium.launch({channel:'chrome',headless:true});
        const context = await browser.newContext();
        const page = await context.newPage();
        page.on('pageerror', (error) => console.error(error.message));
        await page.goto(`http://127.0.0.1:${server.address().port}`);
        await page.waitForFunction(() => window.testReady === true);
        assert.ok(await page.locator('[data-local-products] .fox-pos-add-button').count(), await page.locator('[data-local-status]').textContent());
        await context.setOffline(true);
        await page.locator('[data-local-products] .fox-pos-add-button').click();
        await page.locator('[data-local-checkout]').click();
        await page.locator('[data-local-cash-received]').fill('100');
        assert.equal(await page.locator('[data-local-complete]').isDisabled(), true);
        assert.equal(await page.evaluate(() => window.printed.length), 0);
        assert.equal(await page.evaluate(async () => (await window.savedSales()).length), 0);
        await page.locator('[data-local-cash-received]').fill('400');
        await page.locator('[data-local-complete]').click();
        await page.waitForFunction(() => window.printed.length === 1);
        const saved = await page.evaluate(() => window.savedSales());
        assert.equal(saved.length, 1); assert.equal(saved[0].status, 'queued');
        const printed = await page.evaluate(() => window.printed[0]);
        assert.match(printed.text, /Saved offline product/);
        assert.equal(printed.hidden, false); assert.equal(printed.previewVisible, false);
        assert.equal(await page.locator('[data-local-receipt]').isVisible(), false);
        assert.equal(await page.evaluate((id) => FoxHemaPosOffline.printCompletedReceipt(document.querySelector('[data-local-receipt]'), 'offline:' + id), saved[0].client_transaction_id), false);
        assert.equal(await page.evaluate(() => window.printed.length), 1);

        await context.setOffline(false);
        await page.evaluate((expression) => {
            const launcher = document.createElement('div'); launcher.dataset.posAutoPrintReceipt = 'server-sale-1';
            launcher.innerHTML = '<dialog><section class="fox-pos-receipt" data-paper-width="80mm">ONLINE-PAID-400<img></section></dialog>';
            document.body.append(launcher);
            const dialog = launcher.querySelector('dialog');
            window.previewOpens = 0; window.completedReceiptClosed = 0;
            dialog.showModal = () => { window.previewOpens++; };
            launcher.querySelector('img').src = '/receipt-logo.svg';
            window.releaseReceiptImage = () => fetch('/release-logo');
            const initialize = new Function('$nextTick', '$el', '$refs', '$wire', 'receiptOpen', 'return ' + expression);
            window.initializeOnlineReceipt = () => initialize((callback) => Promise.resolve().then(callback), launcher,
                {receiptDialog:dialog}, {closeCompletedReceipt() { window.completedReceiptClosed++; }}, false);
            window.onlinePrinting = window.initializeOnlineReceipt();
        }, onlineInitialization);
        assert.equal(await page.evaluate(() => window.printed.length), 1, 'Receipt assets must be ready before printing');
        await page.evaluate(async () => { await window.releaseReceiptImage(); await window.onlinePrinting; });
        assert.equal(await page.evaluate(() => window.previewOpens), 0);
        assert.equal(await page.evaluate(() => window.completedReceiptClosed), 1);
        assert.match(await page.evaluate(() => window.printed[1].text), /ONLINE-PAID-400/);
        await page.evaluate(() => window.initializeOnlineReceipt());
        assert.equal(await page.evaluate(() => window.printed.length), 2, 'Rerendering must not print twice');
        await page.evaluate(() => { document.querySelector('[data-pos-auto-print-receipt]').dataset.posAutoPrintReceipt = ''; return window.initializeOnlineReceipt(); });
        assert.equal(await page.evaluate(() => window.previewOpens), 1, 'Explicit historical receipt preview remains available');
        assert.equal(await page.evaluate(() => window.printed.length), 2);
        assert.equal(await page.evaluate(async () => {
            window.print = () => {};
            return FoxHemaPosOffline.printCompletedReceipt(document.querySelector('[data-local-receipt]'), 'browser-blocked');
        }), false, 'A suppressed print request must not be reported as started');
        assert.equal(await page.locator('[data-pos-print-root]').count(), 0);
        await page.evaluate(() => { window.print = window.simulatedPrint; });
        assert.equal(await page.evaluate(() => FoxHemaPosOffline.printCompletedReceipt(document.querySelector('[data-local-receipt]'), 'browser-blocked')), true, 'A suppressed request can be retried');
        await context.setOffline(true);
        await page.locator('[data-local-last-receipt-print]').click();
        await page.waitForFunction(() => window.printed.length === 4);
        assert.match(await page.evaluate(() => window.printed[3].text), /Saved offline product/);
        assert.equal(await page.locator('[data-local-receipt]').isVisible(), false);
        assert.equal(await page.evaluate(async () => {
            window.print = () => { throw new Error('Printer unavailable'); };
            return FoxHemaPosOffline.printCompletedReceipt(document.querySelector('[data-local-receipt]'), 'printer-failed');
        }), false);
        assert.equal(await page.evaluate(async () => (await window.savedSales()).length), 1, 'Printing errors must not alter saved sales');
    } finally { await browser?.close(); await new Promise((resolve) => server.close(resolve)); }
});
}
