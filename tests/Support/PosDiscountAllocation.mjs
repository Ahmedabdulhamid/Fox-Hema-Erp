import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { chromium } from 'playwright';

test('offline checkout synchronizes discount totals, preserves manual cash and split allocations', { timeout: 60000 }, async () => {
    const source = await readFile(new URL('../../resources/js/pos-offline.js', import.meta.url));
    const numeric = await readFile(new URL('../../resources/js/numeric-format.js', import.meta.url));
    const css = await readFile(new URL('../../resources/css/filament/admin/pos-terminal.css', import.meta.url));
    const manifest = JSON.parse(await readFile(new URL('../../public/build/manifest.json', import.meta.url), 'utf8'));
    const theme = await readFile(new URL('../../public/build/' + manifest['resources/css/filament/admin/theme.css'].file, import.meta.url));
    const html = `<!doctype html><html dir="rtl"><head><link rel="stylesheet" href="/theme.css"><link rel="stylesheet" href="/pos.css"></head><body>
        <main class="fox-pos-terminal" data-pos-terminal style="--fox-action:#008579;--fox-surface:#fff;--fox-ink:#17212b;--fox-button-text:#fff"><section data-pos-local data-pos-context="discount-test" data-pos-device-code="TEST"
            data-pos-scope='{"branch_id":1,"device_id":2,"session_id":3,"cashier_id":4}' data-pos-outbox-url="/outbox"></section></main>
        <script type="module">
            import { attachOfflineTerminal } from '/pos-offline.js';
            document.cookie = 'fox_pos_context=discount-test; Path=/; SameSite=Strict';
            const scope = { branch_id:1, device_id:2, session_id:3, cashier_id:4 };
            window.catalogCalls = 0;
            const wire = { async offlineCatalogPage() {
                window.catalogCalls++;
                return { scope, context: 'discount-test', catalog: { page:1, last_page:1, items:[{
                    id:1, name:'Test product', discounts:[], variants:[{ id:9, label:'42', price:'400.0000', available:'5.0000', taxes:[] }]
                }] }, payment_methods:[{id:11,name:'Cash',type:'cash'},
                    {id:12,name:'Card',type:'card',surcharge_enabled:true,surcharge_type:'percentage',surcharge_value:'2.0000'}] };
            } };
            await attachOfflineTerminal(document.querySelector('[data-pos-terminal]'), wire, scope);
            window.testReady = true;
        </script></body></html>`;
    const server = createServer((request, response) => {
        if (request.url === '/pos-offline.js' || request.url === '/numeric-format.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(request.url === '/pos-offline.js' ? source : numeric);
        } else if (request.url === '/pos.css') {
            response.setHeader('Content-Type', 'text/css'); response.end(css);
        } else if (request.url === '/theme.css') {
            response.setHeader('Content-Type', 'text/css'); response.end(theme);
        } else if (request.url === '/outbox') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const envelope = JSON.parse(body);
                response.setHeader('Content-Type', 'application/json');
                response.end(JSON.stringify({ outbox_id: envelope.outbox_id, status: envelope.action === 'verify' ? 'verified' : 'registered' }));
            });
        } else { response.setHeader('Content-Type', 'text/html; charset=utf-8'); response.end(html); }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    let browser;
    try {
        browser = await chromium.launch({ channel: 'chrome', headless: true });
        const context = await browser.newContext();
        const page = await context.newPage();
        await page.goto(`http://127.0.0.1:${server.address().port}`);
        await page.waitForFunction(() => window.testReady === true);
        assert.ok(await page.locator('[data-local-products] .fox-pos-add-button').count(), await page.locator('[data-local-status]').textContent());
        await context.setOffline(true);
        await page.locator('[data-local-products] .fox-pos-add-button').click();
        await page.locator('[data-local-checkout]').click();
        await page.locator('.fox-pos-manual-discount-heading').click();
        const setType = (type) => page.locator(`[data-local-discount-type][value="${type}"]`).locator('..').click();
        const amount = async (method = 11) => Number(await page.locator(`[data-tender-amount="${method}"]`).inputValue());
        const cash = async () => Number(await page.locator('[data-local-cash-received]').inputValue());
        const complete = page.locator('[data-local-complete]');

        await setType('fixed');
        await page.locator('[data-local-discount-value]').fill('50');
        assert.equal(await amount(), 350); assert.equal(await cash(), 350);
        assert.equal(await complete.isEnabled(), true);
        await page.locator('[data-local-discount-value]').fill('25');
        assert.equal(await amount(), 375);
        await setType(''); assert.equal(await amount(), 400); assert.equal(await cash(), 400);
        await setType('percentage');
        await page.locator('[data-local-discount-value]').fill('10');
        assert.equal(await amount(), 360); assert.equal(await cash(), 360);

        await page.locator('[data-local-cash-received]').fill('400');
        await setType('fixed');
        await page.locator('[data-local-discount-value]').fill('50');
        assert.equal(await amount(), 350); assert.equal(await cash(), 400);
        assert.match(await page.locator('.fox-pos-allocation-summary').innerText(), /50/);
        await setType(''); assert.equal(await amount(), 400); assert.equal(await cash(), 400);

        await page.locator('[data-local-payment-method]').selectOption('12');
        await setType('fixed');
        assert.equal(await amount(12), 350);
        assert.match(await page.locator('.fox-pos-invoice-summary').innerText(), /7/);
        assert.match(await page.locator('.fox-pos-payable').innerText(), /357/);

        await setType('');
        await page.locator('[data-local-payment-method]').selectOption('11');
        await page.locator('[data-tender-amount="11"]').fill('100');
        await page.locator('[data-local-add-payment-method]').click();
        await page.locator('[data-local-additional-payment-method]').selectOption('12');
        assert.equal(await amount(), 100); assert.equal(await amount(12), 300);
        await setType('fixed');
        assert.equal(await amount(), 100); assert.equal(await amount(12), 300);
        assert.equal(await complete.isDisabled(), true);
        await page.locator('[data-tender-amount="12"]').fill('250');
        assert.equal(await complete.isEnabled(), true);
        assert.match(await page.locator('.fox-pos-payable').innerText(), /355/);
        assert.equal(await page.evaluate(() => window.catalogCalls), 1, 'Discount edits must not fetch Livewire or refresh the catalog');
        assert.ok(await page.locator('.fox-pos-checkout-summary').evaluate((summary) => {
            const panels = [...summary.children];
            return panels.findIndex((panel) => panel.matches('.fox-pos-manual-discount-panel')) + 1
                === panels.findIndex((panel) => panel.matches('.fox-pos-invoice-summary'));
        }));
        await page.evaluate(() => {
            const group = document.createElement('div');
            group.className = 'fi-fo-toggle-buttons';
            group.innerHTML = ['none', 'fixed', 'percentage'].map((type) => `<input id="discount-${type}" name="discount-style" type="radio" value="${type}" class="fi-fo-toggle-buttons-input"><label class="fi-btn fi-color-primary" for="discount-${type}">${type}</label>`).join('');
            document.querySelector('.fox-pos-manual-discount-panel').append(group);
        });
        for (const selected of ['none', 'fixed', 'percentage']) {
            await page.locator(`label[for="discount-${selected}"]`).click();
            await page.waitForFunction((selected) => {
                const labels = [...document.querySelectorAll('.fi-fo-toggle-buttons label')];
                const inactive = labels.filter((label) => label.htmlFor !== `discount-${selected}`);
                const active = labels.find((label) => label.htmlFor === `discount-${selected}`);
                return getComputedStyle(inactive[0]).backgroundColor === getComputedStyle(inactive[1]).backgroundColor
                    && getComputedStyle(active).backgroundColor !== getComputedStyle(inactive[0]).backgroundColor;
            }, selected);
            const backgrounds = await page.locator('.fi-fo-toggle-buttons label').evaluateAll((labels) => labels.map((label) => getComputedStyle(label).backgroundColor));
            assert.equal(new Set(backgrounds).size, 2);
            const neutral = backgrounds.filter((color, index) => index !== ['none', 'fixed', 'percentage'].indexOf(selected));
            assert.equal(neutral[0], neutral[1]);
        }
    } finally {
        await browser?.close();
        await new Promise((resolve) => server.close(resolve));
    }
});
