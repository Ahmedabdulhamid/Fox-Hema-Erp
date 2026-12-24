import test from 'node:test';
import assert from 'node:assert/strict';
import { createServer as createHttpServer } from 'node:http';
import { readFile, rm, mkdtemp, mkdir, writeFile } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { execFileSync, spawn } from 'node:child_process';
import { deflateSync } from 'node:zlib';
import { createHash } from 'node:crypto';

const outboxStatus = (action) => ({ seal: 'sealed', freeze: 'frozen', verify: 'verified' }[action] ?? 'registered');
const numericFormatSource = await readFile(new URL('../../resources/js/numeric-format.js', import.meta.url));

function createServer(handler) {
    return createHttpServer((request, response) => {
        if (request.url === '/numeric-format.js') {
            response.writeHead(200, { 'Content-Type': 'text/javascript; charset=utf-8' });
            response.end(numericFormatSource);
            return;
        }

        handler(request, response);
    });
}

function pngChunk(type, data) {
    const body = Buffer.concat([Buffer.from(type), data]);
    let crc = 0xffffffff;
    for (const byte of body) {
        crc ^= byte;
        for (let bit = 0; bit < 8; bit += 1) crc = (crc >>> 1) ^ ((crc & 1) ? 0xedb88320 : 0);
    }
    const length = Buffer.alloc(4);
    const checksum = Buffer.alloc(4);
    length.writeUInt32BE(data.length);
    checksum.writeUInt32BE((crc ^ 0xffffffff) >>> 0);

    return Buffer.concat([length, body, checksum]);
}

const pixelImage = Buffer.concat([
    Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]),
    pngChunk('IHDR', Buffer.from([0, 0, 0, 1, 0, 0, 0, 1, 8, 6, 0, 0, 0])),
    pngChunk('IDAT', deflateSync(Buffer.from([0, 220, 220, 220, 255]))),
    pngChunk('IEND', Buffer.alloc(0)),
]);

async function posUiAssets() {
    const manifest = JSON.parse(await readFile(new URL('../../public/build/manifest.json', import.meta.url), 'utf8'));
    const assets = new Map();
    const files = new Set();
    for (const entry of Object.values(manifest)) {
        files.add(entry.file);
        for (const file of [...(entry.css ?? []), ...(entry.assets ?? [])]) files.add(file);
    }
    for (const file of files) {
        assets.set(`/build/${file}`, await readFile(new URL(`../../public/build/${file}`, import.meta.url)));
    }
    assets.set('/pos-offline.js', await readFile(new URL('../../resources/js/pos-offline.js', import.meta.url)));
    assets.set('/numeric-format.js', numericFormatSource);

    return { assets };
}

async function posLayoutHtml(locale, checkout = false) {
    const suffix = checkout ? '-checkout' : '';
    const manifest = JSON.parse(await readFile(new URL('../../public/build/manifest.json', import.meta.url), 'utf8'));
    const stylesheet = `/build/${manifest['resources/css/filament/admin/theme.css'].file}`;
    const html = await readFile(new URL(`../../storage/framework/testing/pos-layout-${locale}${suffix}.html`, import.meta.url), 'utf8');

    return html.replace(/https?:\/\/[^/"']+\/build\/assets\/theme-[^"']+\.css/g, stylesheet);
}

async function launchBrowser(profile) {
    const browserPath = process.env.POS_TEST_BROWSER ?? [
        'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
        'C:/Program Files/Google/Chrome/Application/chrome.exe',
    ].find(existsSync);
    assert.ok(browserPath, 'A native Chromium browser is required.');

    const child = spawn(browserPath, [
        '--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
        '--disable-background-networking', '--disable-extensions', '--remote-debugging-address=127.0.0.1',
        '--remote-debugging-port=0', `--user-data-dir=${profile}`,
    ], { windowsHide: true, stdio: ['ignore', 'ignore', 'pipe'] });
    let output = '';
    let socket;
    child.stderr.on('data', (chunk) => { output += chunk; });
    const stopBrowser = async () => {
        if (child.exitCode !== null || child.signalCode !== null) return;
        child.kill();
        await new Promise((resolve) => {
            if (child.exitCode !== null || child.signalCode !== null) {
                resolve();
                return;
            }
            child.once('exit', resolve);
        });
    };

    try {
        const endpoint = await new Promise((resolve, reject) => {
            const deadline = Date.now() + 20000;
            let settled = false;
            const finish = (error, value) => {
                if (settled) return;
                settled = true;
                clearTimeout(timer);
                error ? reject(error) : resolve(value);
            };
            const timer = setTimeout(() => {
                finish(new Error(`Browser startup timed out${output ? `: ${output.trim()}` : ''}`));
            }, 20000);
            child.once('error', (error) => finish(error));
            child.once('exit', (code, signal) => {
                finish(new Error(`Browser exited before startup (code ${code}, signal ${signal})${output ? `: ${output.trim()}` : ''}`));
            });

            const poll = async () => {
                if (settled) return;
                if (Date.now() >= deadline) {
                    finish(new Error(`Browser startup timed out${output ? `: ${output.trim()}` : ''}`));
                    return;
                }
                try {
                    const activePort = await readFile(join(profile, 'DevToolsActivePort'), 'utf8');
                    const [port] = activePort.trim().split(/\r?\n/);
                    const response = await fetch(`http://127.0.0.1:${port}/json/version`);
                    if (response.ok) {
                        const version = await response.json();
                        if (typeof version.webSocketDebuggerUrl === 'string') {
                            finish(null, version.webSocketDebuggerUrl);
                            return;
                        }
                    }
                } catch {
                    // The browser may not have created its debugging endpoint yet.
                }
                setTimeout(poll, 100);
            };

            poll();
        });

        socket = new WebSocket(endpoint);
        await new Promise((resolve, reject) => {
            socket.addEventListener('open', resolve, { once: true });
            socket.addEventListener('error', reject, { once: true });
        });
        const pending = new Map();
        const diagnostics = [];
        const sequence = { value: 0 };
        socket.addEventListener('message', ({ data }) => {
            const message = JSON.parse(data);
            if (message.method === 'Runtime.exceptionThrown') {
                diagnostics.push(message.params.exceptionDetails.exception?.description ?? message.params.exceptionDetails.text);
            } else if (message.method === 'Runtime.consoleAPICalled' && ['error', 'warning'].includes(message.params.type)) {
                diagnostics.push(message.params.args.map((argument) => argument.value ?? argument.description ?? '').join(' '));
            }
            const callback = pending.get(message.id);
            if (!callback) return;
            pending.delete(message.id);
            if (message.error) callback.reject(new Error(message.error.message));
            else callback.resolve(message.result);
        });
        const send = (method, params = {}, sessionId) => new Promise((resolve, reject) => {
            const id = ++sequence.value;
            pending.set(id, { resolve, reject });
            socket.send(JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) }));
        });
        const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
        const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
        const call = (method, params = {}) => send(method, params, sessionId);
        await call('Runtime.enable');
        await call('Page.enable');
        await call('Network.enable');

        return {
            async resize(width, height = 1000) {
                await call('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });
            },
            async pdf(width) {
                const result = await call('Page.printToPDF', { printBackground: true, paperWidth: width / 25.4,
                    paperHeight: 297 / 25.4, marginTop: 3 / 25.4, marginBottom: 3 / 25.4,
                    marginLeft: 3 / 25.4, marginRight: 3 / 25.4, displayHeaderFooter: false });
                return Buffer.from(result.data, 'base64');
            },
            async screenshot() {
                const result = await call('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
                return Buffer.from(result.data, 'base64');
            },
            async navigate(url) {
                await call('Page.navigate', { url });
            },
            async evaluate(expression) {
                let timer;
                let result;
                try {
                    result = await Promise.race([
                        call('Runtime.evaluate', {
                            expression,
                            awaitPromise: true,
                            returnByValue: true,
                        }),
                        new Promise((resolve, reject) => {
                            timer = setTimeout(() => reject(new Error(`Browser evaluation timed out: ${expression.slice(0, 100)}`)), 15000);
                        }),
                    ]);
                } finally {
                    clearTimeout(timer);
                }
                assert.ok(!result.exceptionDetails, result.exceptionDetails?.exception?.description ?? result.exceptionDetails?.text);
                return result.result.value;
            },
            async setOffline(offline) {
                await call('Network.emulateNetworkConditions', {
                    offline,
                    latency: 0,
                    downloadThroughput: -1,
                    uploadThroughput: -1,
                });
            },
            async wait(expression, label) {
                const deadline = Date.now() + 15000;
                while (Date.now() < deadline) {
                    if (await this.evaluate(expression)) return;
                    await new Promise((resolve) => setTimeout(resolve, 75));
                }
                assert.fail(`Timed out: ${label}${diagnostics.length ? `; browser: ${diagnostics.join(' | ')}` : ''}`);
            },
            async close() {
                await Promise.race([
                    send('Browser.close').catch(() => {}),
                    new Promise((resolve) => setTimeout(resolve, 1000)),
                ]);
                socket.close();
                await stopBrowser();
            },
        };
    } catch (error) {
        socket?.close();
        await stopBrowser();
        throw error;
    }
}

async function removeBrowserProfile(profile) {
    for (let attempt = 0; attempt < 5; attempt += 1) {
        try {
            await rm(profile, { recursive: true, force: true });
            return;
        } catch (error) {
            if (!['EBUSY', 'EPERM'].includes(error.code) || attempt === 4) throw error;
            await new Promise((resolve) => setTimeout(resolve, 200 * (attempt + 1)));
        }
    }
}

function terminalPage(scope, sync, context = `test-${Object.values(scope).join(':')}`, returnSync = false, returnSources = [], paymentMethods = [{ id: 11, name: 'Cash', type: 'cash' }]) {
    const scopeJson = JSON.stringify(scope);
    const returnSourcesJson = JSON.stringify(returnSources);
    const syncUrl = sync ? 'data-pos-sync-url="/sync"' : '';
    const returnSyncUrl = returnSync ? 'data-pos-return-sync-url="/return-sync"' : '';

    return `<!doctype html>
        <main data-pos-terminal>
            <section data-pos-local data-pos-context="${context}" data-pos-scope='${scopeJson}' data-pos-device-code="BR01-POS01" data-pos-local-labels='{}'
                data-pos-csrf="test" data-pos-outbox-url="/outbox" ${syncUrl} ${returnSyncUrl}></section>
        </main>
        <script type="module">
            document.cookie = 'fox_pos_context=${context}; Path=/; SameSite=Strict';
            import { attachOfflineTerminal } from '/pos-offline.js';
            const scope = ${scopeJson};
            const context = ${JSON.stringify(context)};
            const wire = {
                async offlineCatalogPage(page) {
                    return {
                        scope,
                        context,
                        catalog: {
                            items: [{
                                id: 1, name: 'Test shirt', sku: 'SHIRT-1', image: '/images/test-product.svg', discounts: [],
                                variants: [{
                                    id: 9, label: 'Blue / M', sku: 'SHIRT-1-M', barcode: null,
                                    image: '/images/test-variant.svg', price: '10.0000', available: '5.0000', taxes: [],
                                }],
                            }, {
                                id: 2, name: 'Test trousers', sku: 'TROUSERS-1', image: '/images/test-product.svg', discounts: [],
                                variants: [{
                                    id: 10, label: 'Black / M', sku: 'TROUSERS-1-M', barcode: null,
                                    price: '15.0000', available: '3.0000', taxes: [],
                                }],
                            }, {
                                id: 3, name: 'Image-free product', sku: 'NO-IMAGE', discounts: [],
                                variants: [{
                                    id: 11, label: 'Default', sku: 'NO-IMAGE-1', barcode: null,
                                    price: '5.0000', available: '2.0000', taxes: [],
                                }],
                            }],
                            page, last_page: 1,
                        },
                        payment_methods: ${JSON.stringify(paymentMethods)},
                        return_authorization: ${returnSources.length > 0 || returnSync
        ? "{ can_create_returns: true, expires_at: new Date(Date.now() + 3600000).toISOString(), token: 'test-return-token' }"
        : 'null'},
                    };
                },
                async offlineReturnSources(_clientTransactionIds, afterId) {
                    const sales = ${returnSourcesJson}.filter((sale) => sale.id > afterId);
                    const page = sales.slice(0, 100);
                    return { scope, sales: page, next_after_id: sales.length > 100 ? page.at(-1).id : null };
                },
                async offlineReturnAuthorization() {
                    return {
                        scope,
                        context,
                        return_authorization: ${returnSources.length > 0 || returnSync
        ? "{ can_create_returns: true, expires_at: new Date(Date.now() + 3600000).toISOString(), token: 'test-return-token' }"
        : 'null'},
                    };
                },
            };
            globalThis.testWire = wire;
            await attachOfflineTerminal(document.querySelector('[data-pos-terminal]'), wire, scope);
            globalThis.testReady = true;
        </script>`;
}

test('native return modal fits Arabic and English desktop tablet and mobile layouts', { timeout: 90000 }, async () => {
    const { assets } = await posUiAssets();
    const manifest = JSON.parse(await readFile(new URL('../../public/build/manifest.json', import.meta.url), 'utf8'));
    const themeUrl = `/build/${manifest['resources/css/filament/admin/theme.css'].file}`;
    const returnCssUrl = `/build/${manifest['resources/css/filament/admin/pos-terminal.css'].file}`;
    const pages = Object.fromEntries(await Promise.all(['ar', 'en'].map(async (locale) => [locale,
        (await readFile(new URL(`../../storage/framework/testing/pos-return-modal-${locale}.html`, import.meta.url), 'utf8'))
            .replace(/<script\b[^>]*>[\s\S]*?<\/script>/gi, '')
            .replace(/<svg\b[^>]*class="[^"]*fi-loading-indicator[^"]*"[^>]*>[\s\S]*?<\/svg>/gi, ''),
    ])));
    const server = createServer((request, response) => {
        if (assets.has(request.url)) {
            response.writeHead(200, { 'Content-Type': request.url.endsWith('.css') ? 'text/css' : request.url.endsWith('.js') ? 'text/javascript' : 'application/octet-stream' });
            response.end(assets.get(request.url));
            return;
        }
        const locale = request.url === '/ar' ? 'ar' : 'en';
        response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
        response.end(`<!doctype html><html lang="${locale}" dir="${locale === 'ar' ? 'rtl' : 'ltr'}"><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="${themeUrl}"><link rel="stylesheet" href="${returnCssUrl}"><style>[wire\\:loading]{display:none}</style></head><body>${pages[locale]}</body></html>`);
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const profile = await mkdtemp(join(tmpdir(), 'fox-hema-return-modal-'));
    let browser;
    try {
        browser = await launchBrowser(profile);
        const artifactDirectory = new URL('../../storage/framework/testing/pos-browser/', import.meta.url);
        await mkdir(artifactDirectory, { recursive: true });
        for (const locale of ['ar', 'en']) {
            await browser.navigate(`http://127.0.0.1:${server.address().port}/${locale}`);
            await browser.wait(`document.readyState === 'complete' && document.querySelector('.fox-pos-return-modal') !== null`, 'native modal rendered');
            assert.deepEqual(await browser.evaluate(`Array.from(document.querySelectorAll('.fox-pos-return-modal input')).filter((input) => input.id.startsWith('returnForm.amount-')).map((input) => input.value)`), ['30', '70']);
            assert.equal(await browser.evaluate(`/pos\\.(invoice_search|stock_explorer|offline)\\./.test(document.querySelector('.fox-pos-return-modal').textContent)`), false);
            for (const [width, height] of [[1440, 1000], [768, 1024], [390, 844]]) {
                await browser.resize(width, height);
                const metrics = await browser.evaluate(`(() => {
                    const modal = document.querySelector('.fox-pos-return-modal');
                    const body = modal.querySelector('.fox-pos-return-modal-body');
                    const footer = modal.querySelector('form > footer').getBoundingClientRect();
                    const bounds = modal.getBoundingClientRect();
                    return { overflow: modal.scrollWidth - modal.clientWidth, left: bounds.left, right: bounds.right,
                        top: bounds.top, bottom: bounds.bottom, footerTop: footer.top, footerBottom: footer.bottom,
                        bodyOverflow: body.scrollHeight - body.clientHeight };
                })()`);
                assert.ok(metrics.overflow <= 1 && metrics.left >= -1 && metrics.right <= width + 1 && metrics.top >= -1 && metrics.bottom <= height + 1,
                    `${locale}/${width}: ${JSON.stringify(metrics)}`);
                assert.ok(metrics.footerTop >= 0 && metrics.footerBottom <= height + 1, 'confirmation stays visible');
                await writeFile(new URL(`native-return-${locale}-${width}.png`, artifactDirectory), await browser.screenshot());
            }
        }
    } finally {
        if (browser) await browser.close();
        await new Promise((resolve) => server.close(resolve));
        await removeBrowserProfile(profile);
    }
});

test('offline return selector searches and paginates every cached invoice', { timeout: 90000 }, async () => {
    const scope = { branch_id: 1, device_id: 2, session_id: 3, cashier_id: 4 };
    const returnSources = Array.from({ length: 23 }, (_, index) => {
        const number = index + 1;
        const invoice = String(number).padStart(3, '0');

        return {
            id: number,
            client_transaction_id: `00000000-0000-4000-8000-${String(number).padStart(12, '0')}`,
            created_at: new Date(Date.UTC(2026, 0, 24 - number)).toISOString(),
            scope,
            status: 'completed',
            quote: { total_amount: '10.0000' },
            result: {
                invoice_number: `INV-${invoice}`,
                return_lines: [{
                    sales_delivery_item_id: number,
                    sales_invoice_item_id: number,
                    variant_id: 9,
                    quantity: '1.0000',
                    remaining: number === 23 ? '0.0000' : '1.0000',
                    refundable_per_unit: '10.0000',
                    product_name: 'Test shirt',
                    sku: 'SHIRT-1-M',
                }],
            },
        };
    });
    const source = await readFile(new URL('../../resources/js/pos-offline.js', import.meta.url));
    const numericFormat = await readFile(new URL('../../resources/js/numeric-format.js', import.meta.url));
    const { assets } = await posUiAssets();
    const manifest = JSON.parse(await readFile(new URL('../../public/build/manifest.json', import.meta.url), 'utf8'));
    const themeUrl = `/build/${manifest['resources/css/filament/admin/theme.css'].file}`;
    const returnsCssUrl = `/build/${manifest['resources/css/filament/admin/pos-terminal.css'].file}`;
    const returnTranslations = Object.fromEntries(['ar', 'en'].map((locale) => [locale,
        JSON.parse(execFileSync('php', ['-r', 'echo json_encode((require $argv[1])["offline"]);', `lang/${locale}/pos.php`], { encoding: 'utf8', windowsHide: true })),
    ]));
    const page = terminalPage(scope, false, undefined, false, returnSources, [
        { id: 11, name: 'Cash', type: 'cash' },
        { id: 12, name: 'Wallet', type: 'wallet', requires_reference: true },
    ])
        .replace('<main data-pos-terminal>', `<link rel="stylesheet" href="${themeUrl}"><link rel="stylesheet" href="${returnsCssUrl}"><main class="fox-pos-terminal" data-pos-terminal>`);
    const worker = await readFile(new URL('../../resources/js/pos-service-worker.js', import.meta.url), 'utf8');
    const configuration = { version: 'returns-layout', terminal: '/terminal',
        shell: offlineShellPage(scope).replace('data-pos-local data-pos-context', 'data-pos-return-sync-url="/return-sync" data-pos-csrf="test" data-pos-local data-pos-context'),
        assets: Object.fromEntries([...assets].map(([url, data]) => [url, createHash('sha256').update(data).digest('hex')])) };
    let synchronizedReturns = 0;
    let disconnected = false;
    const server = createServer((request, response) => {
        if (disconnected) {
            request.socket.destroy();
            return;
        }
        if (request.url === '/sw.js') {
            response.writeHead(200, { 'Content-Type': 'text/javascript' });
            response.end(worker.replace('__POS_SHELL_CONFIG__', JSON.stringify(configuration)));
            return;
        }
        if (request.method === 'POST' && request.url === '/return-sync') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const envelope = JSON.parse(body);
                synchronizedReturns += 1;
                assert.equal(envelope.return.notes, 'Keep original packaging');
                assert.deepEqual(envelope.return.refund_payments, [
                    { payment_method_id: 11, amount: '3.2500', external_reference: null },
                    { payment_method_id: 12, amount: '6.7500', external_reference: 'WALLET-REFUND' },
                ]);
                response.writeHead(200, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({ client_transaction_id: envelope.client_transaction_id, status: 'completed',
                    result: { return_number: 'RET-LAYOUT-1', return_status: 'posted', credit_note_status: 'posted',
                        refund_status: 'posted', inventory_status: 'posted' } }));
            });
            return;
        }
        if (assets.has(request.url)) {
            response.writeHead(200, { 'Content-Type': request.url.endsWith('.css') ? 'text/css' : request.url.endsWith('.js') ? 'text/javascript' : 'application/octet-stream' });
            response.end(assets.get(request.url));
            return;
        }
        if (request.url === '/pos-offline.js') {
            response.writeHead(200, { 'Content-Type': 'text/javascript' });
            response.end(source);
            return;
        }
        if (request.url === '/numeric-format.js') {
            response.writeHead(200, { 'Content-Type': 'text/javascript' });
            response.end(numericFormat);
            return;
        }
        if (request.url?.startsWith('/images/')) {
            response.writeHead(200, { 'Content-Type': 'image/png' });
            response.end(pixelImage);
            return;
        }
        if (request.method === 'POST' && request.url === '/outbox') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const envelope = JSON.parse(body);
                response.writeHead(200, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({ outbox_id: envelope.outbox_id, status: outboxStatus(envelope.action) }));
            });
            return;
        }
        response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
        const locale = request.url.includes('locale=ar') ? 'ar' : 'en';
        response.end(page.replace('data-pos-terminal>', `data-pos-terminal lang="${locale}">`)
            .replace('wire, scope);', `wire, scope, { labels: ${JSON.stringify(returnTranslations[locale])} });`));
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const profile = await mkdtemp(join(tmpdir(), 'fox-hema-pos-return-selector-'));
    let browser;

    try {
        browser = await launchBrowser(profile);
        await browser.navigate(`http://127.0.0.1:${server.address().port}/terminal`);
        await browser.wait('globalThis.testReady === true', 'return invoices loaded');
        await browser.wait('document.readyState === "complete"', 'return stylesheet loaded');
        await browser.evaluate(`(async () => { await navigator.serviceWorker.register('/sw.js', { scope: '/' }); await navigator.serviceWorker.ready; })()`);
        await browser.wait('navigator.serviceWorker.controller !== null', 'returns offline shell ready');
        assert.equal(await browser.evaluate("document.querySelector('[data-pos-local]').hidden"), true);

        await browser.setOffline(true);
        await browser.wait('navigator.onLine === false && document.querySelector("[data-pos-local]").hidden === false',
            'offline return selector shown');
        await browser.evaluate(`document.querySelector('#pos-returns-drawer').showModal()`);
        const artifactDirectory = new URL('../../storage/framework/testing/pos-browser/', import.meta.url);
        await mkdir(artifactDirectory, { recursive: true });
        for (const direction of ['rtl', 'ltr']) {
            await browser.setOffline(false);
            await browser.navigate(`http://127.0.0.1:${server.address().port}/terminal?locale=${direction === 'rtl' ? 'ar' : 'en'}`);
            await browser.wait('globalThis.testReady === true && document.readyState === "complete"', 'localized returns loaded');
            await browser.setOffline(true);
            await browser.evaluate(`document.querySelector('#pos-returns-drawer').showModal()`);
            await browser.evaluate(`document.querySelector('[data-pos-terminal]').dir = '${direction}'`);
            for (const [width, height] of [[1920, 1080], [1366, 768], [768, 1024], [390, 844], [360, 800]]) {
                await browser.resize(width, height);
                const metrics = await browser.evaluate(`(() => {
                    const dialog = document.querySelector('#pos-returns-drawer');
                    const bounds = dialog.getBoundingClientRect();
                    const details = dialog.querySelector('.fox-pos-return-details').getBoundingClientRect();
                    const products = dialog.querySelector('.fox-pos-return-products').getBoundingClientRect();
                    const save = dialog.querySelector('[data-local-return-complete]').getBoundingClientRect();
                    return { overflow: dialog.scrollWidth - dialog.clientWidth, left: bounds.left, right: bounds.right,
                        detailsRight: details.right, productsLeft: products.left, detailsBottom: details.bottom,
                        productsTop: products.top, saveTop: save.top, saveBottom: save.bottom };
                })()`);
                assert.ok(metrics.overflow <= 1 && metrics.left >= -1 && metrics.right <= width + 1, `${direction}/${width}: ${JSON.stringify(metrics)}`);
                assert.ok(metrics.detailsBottom <= metrics.productsTop, 'return products follow the invoice and reason fields');
                if (width <= 900) {
                    assert.ok(metrics.saveTop >= 0 && metrics.saveBottom <= height + 1, `sticky save remains accessible: ${JSON.stringify(metrics)}`);
                }
                await writeFile(new URL(`returns-${direction}-${width}.png`, artifactDirectory), await browser.screenshot());
            }
            await browser.evaluate(`document.querySelector('[data-local-return-items] input[type="checkbox"]').click()`);
            for (const [width, height] of [[628, 900], [390, 844], [360, 800]]) {
                await browser.resize(width, height);
                await browser.evaluate(`document.querySelector('[data-local-add-return-payment]').scrollIntoView({ block: 'center' })`);
                const buttons = await browser.evaluate(`(() => {
                    const dialog = document.querySelector('#pos-returns-drawer');
                    return Array.from(dialog.querySelectorAll('[data-local-add-return-payment], [data-local-return-complete]')).map((button) => {
                        const bounds = button.getBoundingClientRect();
                        const icon = button.querySelector('svg').getBoundingClientRect();
                        const text = button.querySelector('span').getBoundingClientRect();
                        return { height: bounds.height, left: bounds.left, right: bounds.right,
                            iconCenter: icon.top + icon.height / 2, textCenter: text.top + text.height / 2,
                            overflow: button.scrollWidth - button.clientWidth };
                    });
                })()`);
                assert.ok(buttons.every((button) => button.height >= 44 && button.overflow <= 1 && button.left >= 0 && button.right <= width),
                    `mobile return actions fit and have comfortable touch targets: ${direction}/${width}: ${JSON.stringify(buttons)}`);
                assert.ok(buttons.every((button) => Math.abs(button.iconCenter - button.textCenter) <= 2),
                    `return action icons align with their labels: ${direction}/${width}: ${JSON.stringify(buttons)}`);
                if (width <= 560) {
                    assert.ok(await browser.evaluate(`(() => {
                        const stepper = document.querySelector('.fox-pos-return-stepper');
                        const bounds = stepper.getBoundingClientRect();
                        return Array.from(stepper.querySelectorAll('button')).every((button) => {
                            const target = button.getBoundingClientRect();
                            return target.width >= 44 && target.height >= 44 && target.left >= bounds.left - 1 && target.right <= bounds.right + 1;
                        });
                    })()`), `return quantity buttons fit their mobile field on ${direction}/${width}`);
                }
                await writeFile(new URL(`returns-buttons-${direction}-${width}.png`, artifactDirectory), await browser.screenshot());
            }
            await browser.evaluate(`document.querySelector('[data-local-add-return-payment]').click()`);
            for (const [width, height] of [[628, 900], [390, 844], [360, 800]]) {
                await browser.resize(width, height);
                await browser.evaluate(`document.querySelector('[data-local-remove-return-payment]').scrollIntoView({ block: 'center' })`);
                assert.ok(await browser.evaluate(`Array.from(document.querySelectorAll('[data-local-remove-return-payment]')).every((button) => {
                    const bounds = button.getBoundingClientRect();
                    return bounds.width >= 44 && bounds.height >= 44 && bounds.left >= 0 && bounds.right <= innerWidth;
                })`), `refund removal actions fit on ${direction}/${width}`);
                assert.ok(await browser.evaluate(`(() => {
                    const dialog = document.querySelector('#pos-returns-drawer');
                    return dialog.scrollWidth - dialog.clientWidth <= 1;
                })()`), 'split refund fields do not overflow on mobile');
                await writeFile(new URL(`returns-split-${direction}-${width}.png`, artifactDirectory), await browser.screenshot());
            }
            await browser.evaluate(`(() => {
                Array.from(document.querySelectorAll('[data-local-remove-return-payment]')).at(-1).click();
                document.querySelector('[data-local-return-items] input[type="checkbox"]').click();
            })()`);
        }
        await browser.evaluate(`document.querySelector('.fox-pos-return-source-search').focus()`);
        assert.equal(await browser.evaluate(`document.querySelectorAll('[data-return-source-option]').length`), 20);
        await browser.evaluate(`Array.from(document.querySelectorAll('.fox-pos-return-source-pagination button'))
            .find((button) => button.textContent === 'Next page').click()`);
        assert.equal(await browser.evaluate(`document.querySelectorAll('[data-return-source-option]').length`), 3);
        assert.equal(await browser.evaluate(`document.querySelector('[data-return-source-option$="000000000023"]').disabled`), true);

        await browser.evaluate(`(() => {
            const search = document.querySelector('.fox-pos-return-source-search');
            search.value = 'INV-021';
            search.dispatchEvent(new Event('input'));
        })()`);
        assert.equal(await browser.evaluate(`document.querySelectorAll('[data-return-source-option]').length`), 1);
        assert.equal(await browser.evaluate(`document.querySelector('[data-return-source-option]').textContent.includes('INV-021')`), true);
        await browser.evaluate(`document.querySelector('[data-return-source-option]').click()`);
        assert.equal(await browser.evaluate(`document.querySelector('.fox-pos-return-source-search').value.includes('INV-021')`), true);
        await browser.evaluate(`(() => {
            const search = document.querySelector('.fox-pos-return-source-search');
            search.focus();
            search.value = 'INV-022';
            search.dispatchEvent(new Event('input'));
            search.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true, cancelable: true }));
            document.activeElement.click();
        })()`);
        assert.equal(await browser.evaluate(`document.querySelector('.fox-pos-return-source-search').value.includes('INV-022')`), true);
        assert.equal(await browser.evaluate(`document.querySelector('[data-local-return-complete]').disabled`), false);
        await browser.evaluate(`(() => {
            document.querySelector('.fox-pos-return-reason').value = 'Wrong size';
            document.querySelector('[data-local-return-complete]').click();
        })()`);
        assert.equal(await browser.evaluate(`document.querySelector('[data-pos-return-notification]').getAttribute('role')`), 'alert');
        assert.equal(await browser.evaluate(`document.querySelector('[data-pos-return-notification]').textContent`),
            'Select at least one item before saving the return.');

        await browser.evaluate(`(() => {
            document.querySelector('[data-local-return-items] input[type="checkbox"]').click();
        })()`);
        assert.ok(await browser.evaluate(`document.querySelector('.fox-pos-return-summary').textContent.includes('10')`), 'selecting an item updates the refund total immediately');
        await browser.evaluate(`(() => {
            const amount = document.querySelector('[data-local-return-payment-amount]');
            amount.value = '3.25';
            amount.dispatchEvent(new Event('input'));
            document.querySelector('[data-local-add-return-payment]').click();
        })()`);
        assert.deepEqual(await browser.evaluate(`Array.from(document.querySelectorAll('[data-local-return-payment-amount]')).map((input) => input.value)`), ['3.25', '6.75']);
        await browser.evaluate(`document.querySelector('[data-local-return-complete]').click()`);
        assert.equal(await browser.evaluate(`document.querySelector('[data-pos-return-notification]').getAttribute('role')`), 'alert');
        await browser.evaluate(`(() => {
            const reference = document.querySelector('[data-local-return-reference]');
            reference.value = 'WALLET-REFUND';
            reference.dispatchEvent(new Event('input'));
            const amount = document.querySelector('[data-local-return-payment-amount]');
            amount.value = '4';
            amount.dispatchEvent(new Event('input'));
            document.querySelector('[data-local-return-complete]').click();
        })()`);
        assert.equal(await browser.evaluate(`document.querySelector('[data-pos-return-notification]').textContent`),
            'The refund payment amounts must add up to the return total.');
        await browser.evaluate(`(() => {
            const amount = document.querySelector('[data-local-return-payment-amount]');
            amount.value = '3.25';
            amount.dispatchEvent(new Event('input'));
        })()`);
        await browser.evaluate(`(() => {
            document.querySelector('.fox-pos-return-notes').value = 'Keep original packaging';
            document.querySelector('[data-local-return-complete]').click();
        })()`);
        await browser.wait(
            `document.querySelector('[data-pos-return-notification]')?.textContent.includes('Return saved locally')`,
            'offline return success notification',
        );
        assert.equal(await browser.evaluate(`document.querySelector('[data-pos-return-notification]').getAttribute('role')`), 'status');
        assert.equal(await browser.evaluate(`new Promise((resolve, reject) => {
            const request = indexedDB.open('fox-hema-pos', 10);
            request.onerror = () => reject(request.error);
            request.onsuccess = () => {
                const transaction = request.result.transaction('offline_returns_v1', 'readonly');
                const query = transaction.objectStore('offline_returns_v1').count();
                query.onsuccess = () => resolve(query.result);
                query.onerror = () => reject(query.error);
            };
        })`), 1);
        assert.equal(await browser.evaluate(`new Promise((resolve, reject) => {
            const request = indexedDB.open('fox-hema-pos', 10);
            request.onerror = () => reject(request.error);
            request.onsuccess = () => {
                const query = request.result.transaction('offline_returns_v1', 'readonly').objectStore('offline_returns_v1').getAll();
                query.onsuccess = () => { resolve(query.result[0].return.notes); request.result.close(); };
            };
        })`), 'Keep original packaging');
        await browser.evaluate(`document.querySelector('#pos-returns-drawer .fox-pos-drawer-tabs button:last-child').click()`);
        await browser.wait(
            'document.querySelector("#pos-returns-drawer .fox-pos-return-history-entry") !== null',
            'saved return history layout',
        );
        for (const [width, height] of [[1366, 768], [390, 844]]) {
            await browser.resize(width, height);
            const metrics = await browser.evaluate(`(() => {
                const drawer = document.querySelector('#pos-returns-drawer');
                const entry = drawer.querySelector('.fox-pos-return-history-entry');
                const bounds = entry.getBoundingClientRect();
                return {
                    overflow: drawer.scrollWidth - drawer.clientWidth,
                    left: bounds.left,
                    right: bounds.right,
                    columns: getComputedStyle(entry).gridTemplateColumns.split(' ').length,
                };
            })()`);
            assert.ok(metrics.overflow <= 1 && metrics.left >= -1 && metrics.right <= width + 1,
                `return history fits at ${width}px: ${JSON.stringify(metrics)}`);
            assert.equal(metrics.columns, width > 900 ? 4 : 2, JSON.stringify(metrics));
        }
        disconnected = true;
        await browser.navigate(`http://127.0.0.1:${server.address().port}/terminal`);
        await browser.wait('globalThis.testReady === true && !navigator.onLine && document.querySelector("[data-pos-offline-shell]") !== null && document.querySelector("[data-return-state=queued]") !== null', 'saved return survives a real offline shell reload');
        disconnected = false;
        await browser.setOffline(false);
        await browser.wait('document.querySelector("[data-return-state=synced]") !== null', 'saved return synchronizes automatically after reconnect');
        assert.equal(synchronizedReturns, 1);
        await browser.evaluate('window.dispatchEvent(new Event("online"))');
        await new Promise((resolve) => setTimeout(resolve, 250));
        assert.equal(synchronizedReturns, 1, 'repeated reconnect does not resubmit the return');
    } finally {
        if (browser) await browser.close();
        await new Promise((resolve, reject) => server.close((error) => error ? reject(error) : resolve()));
        await removeBrowserProfile(profile);
    }
});

function offlineShellPage(scope, context = `test-${Object.values(scope).join(':')}`) {
    const scopeJson = JSON.stringify(scope);

    return `<!doctype html>
        <main data-pos-terminal data-pos-offline-shell>
            <section data-pos-local data-pos-context="${context}" data-pos-scope='${scopeJson}'
                data-pos-device-code="BR01-POS01" data-pos-local-labels='{}'></section>
        </main>
        <script type="module">
            document.cookie = 'fox_pos_context=${context}; Path=/; SameSite=Strict';
            import { attachOfflineTerminal } from '/pos-offline.js';
            await attachOfflineTerminal(document.querySelector('[data-pos-terminal]'), null, ${scopeJson}, {
                offlineShell: true,
            });
            globalThis.testReady = true;
        </script>`;
}

test('return lifecycle events remain safe when no catalog is available', { timeout: 90000 }, async () => {
    const scope = { branch_id: 1, device_id: 2, session_id: 3, cashier_id: 4 };
    const source = await readFile(new URL('../../resources/js/pos-offline.js', import.meta.url));
    let returnSyncRequests = 0;
    const server = createServer((request, response) => {
        if (request.url === '/pos-offline.js') {
            response.writeHead(200, { 'Content-Type': 'text/javascript' });
            response.end(source);
            return;
        }
        if (request.url === '/return-sync') returnSyncRequests += 1;
        response.writeHead(200, { 'Content-Type': 'text/html' });
        response.end(`<!doctype html>
            <main data-pos-terminal>
                <section data-pos-local data-pos-context="test-1:2:3:4" data-pos-scope='${JSON.stringify(scope)}'
                    data-pos-return-sync-url="/return-sync"></section>
            </main>
            <script type="module">
                document.cookie = 'fox_pos_context=test-1:2:3:4; Path=/; SameSite=Strict';
                globalThis.unhandledRejections = [];
                window.addEventListener('unhandledrejection', (event) => {
                    globalThis.unhandledRejections.push(String(event.reason));
                    event.preventDefault();
                });
                import { attachOfflineTerminal } from '/pos-offline.js';
                await attachOfflineTerminal(document.querySelector('[data-pos-terminal]'), null, ${JSON.stringify(scope)});
                globalThis.testReady = true;
            </script>`);
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const profile = await mkdtemp(join(tmpdir(), 'fox-hema-pos-no-catalog-'));
    let browser;

    try {
        browser = await launchBrowser(profile);
        await browser.navigate(`http://127.0.0.1:${server.address().port}/terminal`);
        await browser.wait('globalThis.testReady === true', 'missing catalog terminal');
        await browser.evaluate(`(() => {
            window.dispatchEvent(new Event('focus'));
            window.dispatchEvent(new PageTransitionEvent('pageshow'));
            document.dispatchEvent(new Event('visibilitychange'));
            document.querySelector('[data-pos-terminal]').dispatchEvent(
                new CustomEvent('pos-offline-mode', { detail: { offline: false } }),
            );
        })()`);
        await new Promise((resolve) => setTimeout(resolve, 200));
        assert.equal(await browser.evaluate(`document.querySelector('[data-pos-terminal]').dataset.posCatalogReady`), 'false');
        assert.deepEqual(await browser.evaluate('globalThis.unhandledRejections'), []);
        assert.equal(returnSyncRequests, 0);
    } finally {
        if (browser) await browser.close();
        await new Promise((resolve, reject) => server.close((error) => error ? reject(error) : resolve()));
        await removeBrowserProfile(profile);
    }
});

test('stale catalog context is reverified before recapture without losing pending work', { timeout: 90000 }, async () => {
    const scope = { branch_id: 1, device_id: 2, session_id: 3, cashier_id: 4 };
    const scopeKey = Object.values(scope).join(':');
    const source = await readFile(new URL('../../resources/js/pos-offline.js', import.meta.url));
    const outboxActions = [];
    let pendingSaleId = null;
    const server = createServer((request, response) => {
        if (request.url === '/pos-offline.js') {
            response.writeHead(200, { 'Content-Type': 'text/javascript' });
            response.end(source);
            return;
        }
        if (request.url?.startsWith('/images/')) {
            response.writeHead(200, { 'Content-Type': 'image/png' });
            response.end(pixelImage);
            return;
        }
        if (request.method === 'POST' && request.url === '/outbox') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const envelope = JSON.parse(body);
                outboxActions.push(envelope.action);
                response.writeHead(200, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({
                    outbox_id: envelope.outbox_id,
                    status: outboxStatus(envelope.action),
                    ...(envelope.action === 'verify' ? { transaction_ids: [pendingSaleId] } : {}),
                }));
            });
            return;
        }
        response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
        response.end(request.url === '/fresh'
            ? terminalPage(scope, false, 'fresh-auth-context')
            : terminalPage(scope, false, 'old-auth-context'));
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const origin = `http://127.0.0.1:${server.address().port}`;
    const profile = await mkdtemp(join(tmpdir(), 'fox-hema-pos-stale-context-'));
    let browser;

    try {
        browser = await launchBrowser(profile);
        await browser.navigate(`${origin}/terminal`);
        await browser.wait('globalThis.testReady === true', 'initial catalog capture');
        await browser.setOffline(true);
        await browser.evaluate(`(() => {
            document.querySelector('[data-local-products] .fox-pos-add-button').click();
            document.querySelector('[data-local-complete]').click();
        })()`);
        await browser.wait(
            "document.querySelector('[data-local-status]').textContent.includes('Queued for secure synchronization')",
            'pending offline sale',
        );
        const seedResult = await browser.evaluate(`new Promise((resolve, reject) => {
            const request = indexedDB.open('fox-hema-pos', 10);
            request.onerror = () => reject(request.error);
            request.onsuccess = () => {
                const database = request.result;
                const transaction = database.transaction(
                    ['offline_catalog_v1', 'offline_sales_v1', 'offline_returns_v1'],
                    'readwrite',
                );
                const catalogStore = transaction.objectStore('offline_catalog_v1');
                const catalogRequest = catalogStore.get('${scopeKey}');
                let saleId = null;
                catalogRequest.onsuccess = () => {
                    const catalog = catalogRequest.result;
                    catalog.context = 'expired-auth-context';
                    catalogStore.put(catalog);
                };
                const saleRequest = transaction.objectStore('offline_sales_v1').index('scopeKey').getAll('${scopeKey}');
                saleRequest.onsuccess = () => {
                    const sale = saleRequest.result[0];
                    saleId = sale.client_transaction_id;
                    transaction.objectStore('offline_returns_v1').put({
                        client_transaction_id: '22222222-2222-4222-8222-222222222222',
                        source_client_transaction_id: saleId,
                        scopeKey: '${scopeKey}',
                        scope: ${JSON.stringify(scope)},
                        authorization_token: 'expired-test-token',
                        client_occurred_at: new Date().toISOString(),
                        return: { return_date: new Date().toISOString().slice(0, 10), reason: null, notes: null, items: [] },
                        status: 'queued',
                        retry_count: 0,
                        next_retry_at: null,
                        created_at: new Date().toISOString(),
                    });
                };
                transaction.oncomplete = () => resolve(saleId);
                transaction.onerror = () => reject(transaction.error);
            };
        })`);
        pendingSaleId = seedResult;
        assert.ok(pendingSaleId);
        await browser.evaluate(`window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true }))`);
        await browser.setOffline(false);
        await browser.navigate(`${origin}/fresh`);
        await browser.wait(
            `globalThis.testReady === true && document.querySelector('[data-pos-terminal]').dataset.posCatalogReady === 'true'`,
            'catalog refresh after context renewal',
        );
        assert.deepEqual(outboxActions, ['register', 'verify']);
        const recovered = await browser.evaluate(`new Promise((resolve, reject) => {
            const request = indexedDB.open('fox-hema-pos');
            request.onerror = () => reject(request.error);
            request.onsuccess = () => {
                const database = request.result;
                const transaction = database.transaction(
                    ['offline_catalog_v1', 'offline_sales_v1', 'offline_returns_v1'],
                    'readonly',
                );
                const catalogRequest = transaction.objectStore('offline_catalog_v1').get('${scopeKey}');
                const saleRequest = transaction.objectStore('offline_sales_v1').index('scopeKey').getAll('${scopeKey}');
                const returnRequest = transaction.objectStore('offline_returns_v1').index('scopeKey').getAll('${scopeKey}');
                let result = {};
                catalogRequest.onsuccess = () => { result.catalog = catalogRequest.result; };
                saleRequest.onsuccess = () => { result.sales = saleRequest.result; };
                returnRequest.onsuccess = () => { result.returns = returnRequest.result; };
                transaction.oncomplete = () => resolve(result);
                transaction.onerror = () => reject(transaction.error);
            };
        })`);
        assert.equal(recovered.catalog.context, 'fresh-auth-context');
        assert.equal(recovered.catalog.offline_outbox.registered, true);
        assert.ok(recovered.catalog.offline_outbox.transaction_ids.includes(pendingSaleId));
        assert.equal(recovered.sales.length, 1);
        assert.equal(recovered.sales[0].client_transaction_id, pendingSaleId);
        assert.equal(recovered.sales[0].scopeKey, scopeKey);
        assert.equal(recovered.sales[0].status, 'queued');
        assert.equal(recovered.returns.length, 1);
        assert.equal(recovered.returns[0].scopeKey, scopeKey);
        assert.equal(recovered.returns[0].status, 'queued');
        assert.equal(await browser.evaluate(`document.querySelectorAll('[data-local-products] .fox-pos-product-card').length`), 3);
    } finally {
        if (browser) await browser.close();
        await new Promise((resolve, reject) => server.close((error) => error ? reject(error) : resolve()));
        await removeBrowserProfile(profile);
    }
});

test('offline return syncs on reconnect, manual retry succeeds, and duplicate sync is prevented', { timeout: 90000 }, async () => {
    const scope = { branch_id: 1, device_id: 2, session_id: 3, cashier_id: 4 };
    const scopeKey = Object.values(scope).join(':');
    const returnId = '33333333-3333-4333-8333-333333333333';
    const source = await readFile(new URL('../../resources/js/pos-offline.js', import.meta.url));
    const returnSyncEnvelopes = [];
    const server = createServer((request, response) => {
        if (request.url === '/pos-offline.js') {
            response.writeHead(200, { 'Content-Type': 'text/javascript' });
            response.end(source);
            return;
        }
        if (request.url?.startsWith('/images/')) {
            response.writeHead(200, { 'Content-Type': 'image/png' });
            response.end(pixelImage);
            return;
        }
        if (request.method === 'POST' && request.url === '/outbox') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const envelope = JSON.parse(body);
                response.writeHead(200, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({ outbox_id: envelope.outbox_id, status: outboxStatus(envelope.action) }));
            });
            return;
        }
        if (request.method === 'POST' && request.url === '/return-sync') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const envelope = JSON.parse(body);
                returnSyncEnvelopes.push(envelope);
                if (returnSyncEnvelopes.length === 1) {
                    response.writeHead(403, { 'Content-Type': 'application/json' });
                    response.end(JSON.stringify({ message: 'Forbidden' }));
                    return;
                }
                response.writeHead(200, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({
                    client_transaction_id: envelope.client_transaction_id,
                    status: 'completed',
                    result: {
                        return_number: 'RET-TEST-1',
                        return_status: 'posted',
                        credit_note_status: 'posted',
                        refund_status: 'posted',
                        inventory_status: 'posted',
                    },
                }));
            });
            return;
        }
        response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
        response.end(request.url === '/return-sync-terminal'
            ? terminalPage(scope, false, undefined, true)
            : terminalPage(scope, false));
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const origin = `http://127.0.0.1:${server.address().port}`;
    const profile = await mkdtemp(join(tmpdir(), 'fox-hema-pos-return-sync-'));
    let browser;

    try {
        browser = await launchBrowser(profile);
        await browser.navigate(`${origin}/terminal`);
        await browser.wait('globalThis.testReady === true', 'authorized catalog capture');
        await browser.setOffline(true);
        assert.equal(await browser.evaluate(`new Promise((resolve, reject) => {
            const request = indexedDB.open('fox-hema-pos', 10);
            request.onerror = () => reject(request.error);
            request.onsuccess = () => {
                const transaction = request.result.transaction('offline_returns_v1', 'readwrite');
                transaction.objectStore('offline_returns_v1').put({
                    client_transaction_id: '${returnId}',
                    source_client_transaction_id: '11111111-1111-4111-8111-111111111111',
                    scopeKey: '${scopeKey}',
                    scope: ${JSON.stringify(scope)},
                    authorization_token: 'isolated-test-token',
                    client_occurred_at: new Date().toISOString(),
                    return: { return_date: new Date().toISOString().slice(0, 10), reason: null, notes: null, items: [] },
                    status: 'queued',
                    retry_count: 0,
                    next_retry_at: null,
                    created_at: new Date().toISOString(),
                });
                transaction.oncomplete = () => resolve(true);
                transaction.onerror = () => reject(transaction.error);
            };
        })`), true);
        await browser.evaluate(`window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true }))`);
        await browser.setOffline(false);
        await browser.navigate(`${origin}/return-sync-terminal`);
        await browser.wait(
            `globalThis.testReady === true && document.querySelector('[data-return-state="conflict"]') !== null`,
            'automatic synchronization attempt after reconnect',
        );
        assert.equal(returnSyncEnvelopes.length, 1);
        await browser.evaluate(`(() => {
            const drawer = document.querySelector('#pos-returns-drawer');
            if (!drawer.open) drawer.showModal();
            drawer.querySelector('.fox-pos-drawer-tabs button:last-child').click();
        })()`);
        await browser.wait(
            'document.querySelector("[data-return-retry]") !== null && !document.querySelector("[data-return-retry]").disabled',
            'authorized manual retry action',
        );
        await browser.evaluate('document.querySelector("[data-return-retry]").click()');
        await browser.wait(
            `document.querySelector('[data-return-state="synced"]') !== null`,
            'manual retry completion',
        );
        assert.equal(returnSyncEnvelopes.length, 2);
        assert.equal(returnSyncEnvelopes[0].client_transaction_id, returnSyncEnvelopes[1].client_transaction_id);
        assert.deepEqual(returnSyncEnvelopes[0].return, returnSyncEnvelopes[1].return);
        assert.equal(returnSyncEnvelopes[0].authorization_token, 'test-return-token');
        assert.equal(returnSyncEnvelopes[1].authorization_token, 'test-return-token');
        assert.equal(await browser.evaluate(`new Promise((resolve, reject) => {
            const request = indexedDB.open('fox-hema-pos');
            request.onerror = () => reject(request.error);
            request.onsuccess = () => {
                const transaction = request.result.transaction('offline_returns_v1', 'readonly');
                const query = transaction.objectStore('offline_returns_v1').get('${returnId}');
                query.onsuccess = () => resolve(query.result.status === 'synced'
                    && query.result.scopeKey === '${scopeKey}'
                    && query.result.result.return_number === 'RET-TEST-1'
                    && query.result.result.refund_status === 'posted'
                    && query.result.result.inventory_status === 'posted');
                query.onerror = () => reject(query.error);
            };
        })`), true);
        await browser.evaluate('window.dispatchEvent(new Event("online"))');
        await new Promise((resolve) => setTimeout(resolve, 250));
        assert.equal(returnSyncEnvelopes.length, 2, 'a synchronized return is not resubmitted');
    } finally {
        if (browser) await browser.close();
        await new Promise((resolve, reject) => server.close((error) => error ? reject(error) : resolve()));
        await removeBrowserProfile(profile);
    }
});

test('Livewire navigation tears down POS background work and fresh outboxes are not reverified', {
    timeout: Math.max(90000, Number(process.env.POS_IDLE_MEASUREMENT_MS ?? 0) + 30000),
}, async () => {
    const scope = { branch_id: 1, device_id: 2, session_id: 3, cashier_id: 4 };
    const source = await readFile(new URL('../../resources/js/pos-offline.js', import.meta.url));
    const outboxActions = [];
    const requestCounts = new Map();
    const server = createServer((request, response) => {
        requestCounts.set(request.url, (requestCounts.get(request.url) ?? 0) + 1);
        if (request.url === '/pos-offline.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(source);
            return;
        }
        if (request.url?.startsWith('/images/')) {
            response.setHeader('Content-Type', 'image/svg+xml');
            response.end('<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>');
            return;
        }
        if (request.method === 'POST' && request.url === '/outbox') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const envelope = JSON.parse(body);
                outboxActions.push(envelope.action);
                response.setHeader('Content-Type', 'application/json');
                response.end(JSON.stringify({
                    outbox_id: envelope.outbox_id,
                    status: outboxStatus(envelope.action),
                }));
            });
            return;
        }
        response.setHeader('Content-Type', 'text/html; charset=utf-8');
        response.end(terminalPage(scope, false));
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const origin = `http://127.0.0.1:${server.address().port}`;
    const profile = await mkdtemp(join(tmpdir(), 'fox-hema-pos-lifecycle-'));
    let browser;
    try {
        browser = await launchBrowser(profile);
        await browser.navigate(origin);
        await browser.wait('globalThis.testReady === true', 'initial POS lifecycle');
        assert.deepEqual(outboxActions, ['register']);
        const firstMountRequestCount = [...requestCounts.values()].reduce((total, count) => total + count, 0);
        const state = await browser.evaluate(`(async () => {
            const previous = document.querySelector('[data-pos-terminal]');
            document.dispatchEvent(new CustomEvent('livewire:navigating'));
            const cleaned = !previous.dataset.offlineAttached && !previous.foxHemaOfflineCleanup;
            previous.remove();
            const root = document.createElement('main');
            root.dataset.posTerminal = '';
            const panel = document.createElement('section');
            panel.dataset.posLocal = '';
            panel.dataset.posContext = 'test-1:2:3:4';
            panel.dataset.posScope = JSON.stringify(${JSON.stringify(scope)});
            panel.dataset.posDeviceCode = 'BR01-POS01';
            panel.dataset.posLocalLabels = '{}';
            panel.dataset.posCsrf = 'test';
            panel.dataset.posOutboxUrl = '/outbox';
            root.append(panel);
            document.body.prepend(root);
            await FoxHemaPosOffline.attachOfflineTerminal(root, globalThis.testWire, ${JSON.stringify(scope)});
            return { cleaned, attached: root.dataset.offlineAttached === 'true' };
        })()`);
        assert.deepEqual(state, { cleaned: true, attached: true });
        assert.deepEqual(outboxActions, ['register'], 'a fresh verified outbox must not generate another request');
        const remountRequestCount = [...requestCounts.values()].reduce((total, count) => total + count, 0) - firstMountRequestCount;
        console.log(`POS lifecycle measurement: initial=${firstMountRequestCount} requests, remount=${remountRequestCount} requests, outbox=1 then 0`);
        const idleMeasurementMs = Number(process.env.POS_IDLE_MEASUREMENT_MS ?? 0);
        if (idleMeasurementMs > 0) {
            const beforeIdle = Object.fromEntries(requestCounts);
            await new Promise((resolve) => setTimeout(resolve, idleMeasurementMs));
            assert.deepEqual(Object.fromEntries(requestCounts), beforeIdle, 'an idle POS must not generate background network traffic');
            console.log(`POS idle measurement: ${idleMeasurementMs}ms, 0 requests, 0 outbox requests`);
        }
    } finally {
        if (browser) await browser.close();
        await new Promise((resolve, reject) => server.close((error) => error ? reject(error) : resolve()));
        await removeBrowserProfile(profile);
    }
});

test('offline sale payload synchronizes automatically and allows a manual validation retry', { timeout: 90000 }, async () => {
    const scope = { branch_id: 1, device_id: 2, session_id: 3, cashier_id: 4 };
    const source = await readFile(new URL('../../resources/js/pos-offline.js', import.meta.url));
    const syncEnvelopes = [];
    const server = createServer((request, response) => {
        if (request.url === '/pos-offline.js') {
            response.writeHead(200, { 'Content-Type': 'text/javascript; charset=utf-8' });
            response.end(source);
            return;
        }
        if (request.url?.startsWith('/images/')) {
            response.writeHead(200, { 'Content-Type': 'image/png' });
            response.end(pixelImage);
            return;
        }
        if (request.method === 'POST' && request.url === '/sync') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const envelope = JSON.parse(body);
                syncEnvelopes.push(envelope);
                if (syncEnvelopes.length === 1) {
                    response.writeHead(422, { 'Content-Type': 'application/json' });
                    response.end(JSON.stringify({
                        message: 'The sale field must be an array. (and 2 more errors)',
                        errors: {
                            sale: ['The sale details field must be an array.'],
                            quote: ['The sale quote must be valid data.'],
                            'quote.items.0': ['The priced item must contain valid data.'],
                        },
                    }));
                    return;
                }
                response.writeHead(200, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({
                    client_transaction_id: envelope.client_transaction_id,
                    status: 'completed',
                    result: { invoice_number: 'INV-RETRY-1' },
                }));
            });
            return;
        }
        if (request.method === 'POST' && request.url === '/outbox') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const envelope = JSON.parse(body);
                response.writeHead(200, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({ outbox_id: envelope.outbox_id,
                    status: outboxStatus(envelope.action) }));
            });
            return;
        }
        response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
        response.end(request.url === '/shell' ? offlineShellPage(scope)
            : terminalPage(scope, request.url === '/sync-terminal'));
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const origin = `http://127.0.0.1:${server.address().port}`;
    const profile = await mkdtemp(join(tmpdir(), 'fox-hema-pos-offline-retry-'));
    let browser;
    try {
        browser = await launchBrowser(profile);
        await browser.navigate(`${origin}/terminal`);
        await browser.wait('globalThis.testReady === true', 'online catalog capture');
        await browser.setOffline(true);
        await browser.wait("document.querySelector('[data-pos-local]').hidden === false", 'offline checkout mode');
        await browser.evaluate(`(() => {
            document.querySelector('[data-local-products] .fox-pos-add-button').click();
            document.querySelector('[data-local-complete]').click();
        })()`);
        await browser.wait(
            `new Promise((resolve, reject) => {
                const request = indexedDB.open('fox-hema-pos', 10);
                request.onsuccess = () => {
                    const query = request.result.transaction('offline_sales_v1', 'readonly')
                        .objectStore('offline_sales_v1').getAll();
                    query.onsuccess = () => resolve(query.result.length === 1 && query.result[0].status === 'queued');
                    query.onerror = () => reject(query.error);
                };
                request.onerror = () => reject(request.error);
            })`,
            'offline sale persisted before reconnect',
        );
        await browser.setOffline(false);
        await browser.navigate(`${origin}/shell`);
        await browser.wait("location.pathname === '/shell' && globalThis.testReady === true", 'cached shell ready');
        await browser.navigate(`${origin}/sync-terminal`);
        await browser.wait(
            `new Promise((resolve, reject) => {
                const request = indexedDB.open('fox-hema-pos', 10);
                request.onsuccess = () => {
                    const query = request.result.transaction('offline_sales_v1', 'readonly')
                        .objectStore('offline_sales_v1').getAll();
                    query.onsuccess = () => resolve(query.result.length === 1 && query.result[0].status === 'conflict');
                    query.onerror = () => reject(query.error);
                };
                request.onerror = () => reject(request.error);
            })`,
            'automatic synchronization rejection after reconnect',
        );
        assert.equal(syncEnvelopes.length, 1);
        assert.equal(syncEnvelopes[0].sale.manual_discount_type, null);
        assert.equal(syncEnvelopes[0].sale.manual_discount_value, '0.0000');
        assert.equal(syncEnvelopes[0].quote.manual_discount_type, null);
        assert.equal(syncEnvelopes[0].quote.manual_discount_value, '0.0000');
        assert.equal(syncEnvelopes[0].quote.items[0].manual_discount_amount, '0.0000');
        const failureText = await browser.evaluate(`document.querySelector('[data-local-sales]').textContent`);
        assert.ok(failureText.includes('sale details'));
        assert.ok(failureText.includes('priced item'));
        assert.equal(failureText.includes('quote.items.0'), false);
        assert.equal(failureText.includes('(and 2 more errors)'), false);
        await browser.wait("Boolean(document.querySelector('[data-local-sales] .fox-pos-retry-controls button'))", 'manual retry action');
        await browser.evaluate("document.querySelector('[data-local-sales] .fox-pos-retry-controls button').click()");
        await browser.wait(
            `new Promise((resolve, reject) => {
                const request = indexedDB.open('fox-hema-pos', 10);
                request.onsuccess = () => {
                    const query = request.result.transaction('offline_sales_v1', 'readonly')
                        .objectStore('offline_sales_v1').getAll();
                    query.onsuccess = () => resolve(query.result.length === 1 && query.result[0].status === 'completed');
                    query.onerror = () => reject(query.error);
                };
                request.onerror = () => reject(request.error);
            })`,
            'manual retry completion',
        );
        assert.equal(syncEnvelopes.length, 2);
        assert.equal(syncEnvelopes[0].client_transaction_id, syncEnvelopes[1].client_transaction_id);
        assert.deepEqual(syncEnvelopes[0].sale, syncEnvelopes[1].sale);
        assert.deepEqual(syncEnvelopes[0].quote, syncEnvelopes[1].quote);
    } finally {
        if (browser) await browser.close();
        await new Promise((resolve, reject) => server.close((error) => error ? reject(error) : resolve()));
        await removeBrowserProfile(profile);
    }
});

test('offline sale is stored across shell reload and synchronized once on reconnect', { timeout: 90000 }, async () => {
    const scope = { branch_id: 1, device_id: 2, session_id: 3, cashier_id: 4 };
    const source = await readFile(new URL('../../resources/js/pos-offline.js', import.meta.url));
    let synchronizedEnvelope = null;
    let syncCount = 0;
    const server = createServer((request, response) => {
        if (request.url === '/pos-offline.js') {
            response.writeHead(200, { 'Content-Type': 'text/javascript; charset=utf-8' });
            response.end(source);
            return;
        }
        if (request.url?.startsWith('/images/')) {
            response.writeHead(200, { 'Content-Type': 'image/png' });
            response.end(pixelImage);
            return;
        }
        if (request.method === 'POST' && request.url === '/sync') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                synchronizedEnvelope = JSON.parse(body);
                syncCount += 1;
                response.writeHead(200, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({
                    client_transaction_id: synchronizedEnvelope.client_transaction_id,
                    status: 'completed',
                    result: { invoice_number: 'INV-TEST-1' },
                }));
            });
            return;
        }
        if (request.method === 'POST' && request.url === '/outbox') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const envelope = JSON.parse(body);
                response.writeHead(200, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({ outbox_id: envelope.outbox_id,
                    status: outboxStatus(envelope.action) }));
            });
            return;
        }
        response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
        response.end(request.url === '/shell' ? offlineShellPage(scope) : terminalPage(scope, request.url === '/sync-terminal'));
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const origin = `http://127.0.0.1:${server.address().port}`;
    const profile = await mkdtemp(join(tmpdir(), 'fox-hema-pos-offline-'));
    let browser;

    try {
        browser = await launchBrowser(profile);
        await browser.navigate(`${origin}/terminal`);
        await browser.wait('globalThis.testReady === true', 'online catalog capture');
        await browser.wait(
            `new Promise((resolve) => {
                const request = indexedDB.open('fox-hema-pos', 10);
                request.onsuccess = () => {
                    const query = request.result.transaction('offline_catalog_v1', 'readonly').objectStore('offline_catalog_v1').get('1:2:3:4');
                    query.onsuccess = () => resolve(Object.values(query.result.offline_images ?? {}).filter((image) => image.type === 'image/webp').length === 2);
                };
            })`,
            'cached product and variant thumbnails',
        );
        assert.match(await browser.evaluate(`document.querySelectorAll('.fox-pos-product-card')[0].querySelector('img').src`), /^blob:/);
        assert.match(await browser.evaluate(`document.querySelectorAll('.fox-pos-product-card')[2].querySelector('img').src`), /^data:image\/svg\+xml/);
        await browser.setOffline(true);
        await browser.wait("document.querySelector('[data-pos-local]').hidden === false", 'offline checkout mode');
        await browser.evaluate("document.querySelector('[data-local-products] .fox-pos-add-button').click()");
        await browser.evaluate("document.querySelector('[data-local-complete]').click()");
        await browser.wait(
            `new Promise((resolve) => {
                const request = indexedDB.open('fox-hema-pos', 10);
                request.onsuccess = () => {
                    const transaction = request.result.transaction('offline_sales_v1', 'readonly');
                    const query = transaction.objectStore('offline_sales_v1').getAll();
                    query.onsuccess = () => resolve(query.result.length === 1
                        && query.result[0].status === 'queued'
                        && query.result[0].local_reference === 'BR01-POS01-S0001'
                        && /^[0-9a-f-]{36}$/i.test(query.result[0].client_transaction_id));
                };
            })`,
            'durable queued sale',
        );
        await browser.wait(
            "document.querySelector('[data-pos-local] .fox-pos-product-price span').textContent === 'In stock: 4'",
            'local stock reduced after the first offline sale',
        );
        await browser.evaluate(`(() => {
            document.querySelector('[data-pos-local] .fox-pos-add-button').click();
            document.querySelector('[data-pos-local] [data-local-checkout]').click();
            document.querySelector('[data-pos-local] [data-local-complete]').click();
        })()`);
        await browser.wait(
            `new Promise((resolve, reject) => {
                const request = indexedDB.open('fox-hema-pos', 10);
                request.onsuccess = () => {
                    const transaction = request.result.transaction('offline_sales_v1', 'readonly');
                    const query = transaction.objectStore('offline_sales_v1').index('scopeKey').getAll('1:2:3:4');
                    query.onsuccess = () => resolve(query.result.length === 2
                        && query.result.every((sale) => sale.status === 'queued')
                        && query.result.map((sale) => sale.local_reference).sort().join(',') === 'BR01-POS01-S0001,BR01-POS01-S0002');
                    query.onerror = () => reject(query.error);
                };
                request.onerror = () => reject(request.error);
            })`,
            'sequential offline sales receive unique references',
        );
        await browser.evaluate(`(async () => {
            const secondScope = { branch_id: 1, device_id: 6, session_id: 7, cashier_id: 4 };
            const primaryRoot = document.querySelector('[data-pos-terminal]');
            primaryRoot.foxHemaOfflineCleanup?.();
            document.cookie = 'fox_pos_context=test-' + Object.values(secondScope).join(':') + '; Path=/; SameSite=Strict';
            const database = await new Promise((resolve, reject) => {
                const request = indexedDB.open('fox-hema-pos', 10);
                request.onsuccess = () => resolve(request.result);
                request.onerror = () => reject(request.error);
            });
            await new Promise((resolve, reject) => {
                const transaction = database.transaction('offline_catalog_v1', 'readwrite');
                const store = transaction.objectStore('offline_catalog_v1');
                store.put({
                    scopeKey: '1:6:7:4',
                    offline_outbox: { id: crypto.randomUUID(), registered: true, sealed: false },
                    scope: secondScope,
                    context: 'test-' + Object.values(secondScope).join(':'),
                    products: [{
                        id: 1, name: 'Test shirt', sku: 'SHIRT-1', discounts: [],
                        variants: [{
                            id: 9, label: 'Blue / M', sku: 'SHIRT-1-M', barcode: null,
                            price: '10.0000', available: '5.0000', taxes: [],
                        }],
                    }],
                    payment_methods: [{ id: 11, name: 'Cash', type: 'cash' }],
                    captured_at: new Date().toISOString(),
                });
                transaction.oncomplete = resolve;
                transaction.onerror = () => reject(transaction.error);
            });
            const cachedCatalog = await new Promise((resolve, reject) => {
                const transaction = database.transaction('offline_catalog_v1', 'readonly');
                const request = transaction.objectStore('offline_catalog_v1').get('1:6:7:4');
                request.onsuccess = () => resolve(request.result);
                request.onerror = () => reject(request.error);
            });
            const root = document.createElement('main');
            root.dataset.posTerminal = '';
            const panel = document.createElement('section');
            panel.dataset.posLocal = '';
            panel.dataset.posContext = 'test-' + Object.values(secondScope).join(':');
            panel.dataset.posScope = JSON.stringify(secondScope);
            panel.dataset.posDeviceCode = 'BR01-POS02';
            panel.dataset.posCsrf = 'test';
            root.append(panel);
            document.body.append(root);
            await globalThis.FoxHemaPosOffline.attachOfflineTerminal(root, null, secondScope, { offlineShell: true });
            const addButton = root.querySelector('[data-local-products] .fox-pos-add-button');
            const checkoutButton = root.querySelector('[data-local-checkout]');
            const completeButton = root.querySelector('[data-local-complete]');
            if (!addButton || !checkoutButton || !completeButton) {
                const productGrid = root.querySelector('[data-local-products]');
                throw new Error('Second device UI incomplete (add=' + Boolean(addButton)
                    + ', checkout=' + Boolean(checkoutButton) + ', complete=' + Boolean(completeButton)
                    + ', cards=' + root.querySelectorAll('.fox-pos-product-card').length
                    + ', catalog=' + (productGrid?.textContent ?? 'missing')
                    + ', stored-products=' + (cachedCatalog?.products?.length ?? -1)
                    + ', stored-variants=' + (cachedCatalog?.products?.[0]?.variants?.length ?? -1)
                    + '): ' + (panel.querySelector('[data-local-status]')?.textContent ?? 'no status'));
            }
            addButton.click();
            checkoutButton.click();
            completeButton.click();
        })()`);
        await browser.wait(
            `new Promise((resolve, reject) => {
                const request = indexedDB.open('fox-hema-pos', 10);
                request.onsuccess = () => {
                    const transaction = request.result.transaction('offline_sales_v1', 'readonly');
                    const query = transaction.objectStore('offline_sales_v1').getAll();
                    query.onsuccess = () => resolve(query.result.length === 3
                        && query.result.some((sale) => sale.local_reference === 'BR01-POS02-S0001')
                        && new Set(query.result.map((sale) => sale.local_reference)).size === 3);
                    query.onerror = () => reject(query.error);
                };
                request.onerror = () => reject(request.error);
            })`,
            'device-specific offline references',
        );
        await browser.evaluate(`(() => {
            document.querySelectorAll('[data-pos-scope]').forEach((panel) => {
                if (panel.dataset.posScope.includes('"device_id":6')) {
                    panel.closest('[data-pos-terminal]')?.foxHemaOfflineCleanup?.();
                }
            });
            document.cookie = 'fox_pos_context=test-1:2:3:4; Path=/; SameSite=Strict';
        })()`);

        await browser.evaluate(`(async () => {
            const sharedScope = { branch_id: 2, device_id: 21, session_id: 31, cashier_id: 4 };
            const scopes = [sharedScope, sharedScope];
            document.cookie = 'fox_pos_context=test-' + Object.values(sharedScope).join(':') + '; Path=/; SameSite=Strict';
            const database = await new Promise((resolve, reject) => {
                const request = indexedDB.open('fox-hema-pos', 10);
                request.onsuccess = () => resolve(request.result);
                request.onerror = () => reject(request.error);
            });
            await new Promise((resolve, reject) => {
                const transaction = database.transaction('offline_catalog_v1', 'readwrite');
                for (const scope of scopes) {
                    transaction.objectStore('offline_catalog_v1').put({
                        scopeKey: [scope.branch_id, scope.device_id, scope.session_id, scope.cashier_id].join(':'),
                        offline_outbox: { id: crypto.randomUUID(), registered: true, sealed: false },
                        scope,
                        context: 'test-' + Object.values(scope).join(':'),
                        products: [{
                            id: 1, name: 'Race test shirt', sku: 'RACE-1', discounts: [],
                            variants: [{
                                id: 9, label: 'Blue / M', sku: 'RACE-1-M', barcode: null,
                                price: '10.0000', available: '1.0000', taxes: [],
                            }],
                        }],
                        payment_methods: [{ id: 11, name: 'Cash', type: 'cash' }],
                        captured_at: new Date().toISOString(),
                    });
                }
                transaction.oncomplete = resolve;
                transaction.onerror = () => reject(transaction.error);
            });
            const roots = [];
            for (const scope of scopes) {
                const root = document.createElement('main');
                root.dataset.posTerminal = '';
                const panel = document.createElement('section');
                panel.dataset.posLocal = '';
                panel.dataset.posContext = 'test-' + Object.values(scope).join(':');
                panel.dataset.posScope = JSON.stringify(scope);
                panel.dataset.posDeviceCode = 'RACE-POS';
                panel.dataset.posCsrf = 'test';
                root.append(panel);
                document.body.append(root);
                await globalThis.FoxHemaPosOffline.attachOfflineTerminal(root, null, scope, { offlineShell: true });
                root.querySelector('[data-local-products] .fox-pos-add-button').click();
                root.querySelector('[data-local-checkout]').click();
                roots.push(root);
            }
            roots[0].querySelector('[data-local-complete]').click();
            roots[1].querySelector('[data-local-complete]').click();
        })()`);
        await browser.wait(
            `new Promise((resolve, reject) => {
                const request = indexedDB.open('fox-hema-pos', 10);
                request.onsuccess = () => {
                    const transaction = request.result.transaction('offline_sales_v1', 'readonly');
                    const query = transaction.objectStore('offline_sales_v1').index('branchId').getAll(2);
                    query.onsuccess = () => resolve(query.result.length === 1);
                    query.onerror = () => reject(query.error);
                };
                request.onerror = () => reject(request.error);
            })`,
            'concurrent terminals reserve a branch stock unit once',
        );
        await browser.wait(
            "Array.from(document.querySelectorAll('[data-pos-scope]')).filter((panel) => panel.dataset.posScope.includes('\"branch_id\":2')).some((panel) => panel.querySelector('[data-local-status]').textContent.includes('insufficient'))",
            'the losing concurrent checkout reports insufficient cached stock',
        );
        await browser.evaluate(`(() => {
            document.querySelectorAll('[data-pos-scope]').forEach((panel) => {
                panel.closest('[data-pos-terminal]')?.foxHemaOfflineCleanup?.();
            });
            document.cookie = 'fox_pos_context=test-1:2:3:4; Path=/; SameSite=Strict';
        })()`);
        await browser.setOffline(false);
        await browser.navigate(`${origin}/shell`);
        await browser.wait("location.pathname === '/shell' && globalThis.testReady === true", 'cached shell ready');
        await browser.wait('globalThis.testReady === true', 'cached shell rehydration');
        await browser.wait(
            `new Promise((resolve) => {
                const request = indexedDB.open('fox-hema-pos', 10);
                request.onsuccess = () => {
                    const transaction = request.result.transaction('offline_sales_v1', 'readonly');
                    const query = transaction.objectStore('offline_sales_v1').getAll();
                    query.onsuccess = () => resolve(query.result.length === 4
                        && query.result.some((sale) => sale.local_reference === 'BR01-POS01-S0001' && sale.status === 'queued'));
                };
            })`,
            'sale preserved after shell reload',
        );

        await browser.navigate(`${origin}/sync-terminal`);
        await browser.wait("location.pathname === '/sync-terminal' && globalThis.testReady === true", 'sync terminal ready');
        await browser.wait(
            `new Promise((resolve) => {
                const request = indexedDB.open('fox-hema-pos', 10);
                request.onsuccess = () => {
                    const transaction = request.result.transaction('offline_sales_v1', 'readonly');
                    const query = transaction.objectStore('offline_sales_v1').getAll();
                    query.onsuccess = () => resolve(query.result.length === 4
                        && query.result.some((sale) => sale.local_reference === 'BR01-POS01-S0002'
                            && sale.status === 'completed'));
                };
            })`,
            'automatic synchronization on reconnect',
        );
        assert.ok(synchronizedEnvelope);
        assert.equal(syncCount, 2);
        assert.equal(synchronizedEnvelope.scope.session_id, scope.session_id);
        assert.equal(synchronizedEnvelope.sale.items[0].variant_id, 9);
        assert.match(synchronizedEnvelope.outbox_id, /^[0-9a-f-]{36}$/i);
    } finally {
        if (browser) await browser.close();
        await new Promise((resolve, reject) => server.close((error) => error ? reject(error) : resolve()));
        await removeBrowserProfile(profile);
    }
});

test('a missing stale outbox is replaced automatically when no unresolved local evidence exists', { timeout: 90000 }, async () => {
    const scope = { branch_id: 2, device_id: 1, session_id: 1, cashier_id: 1 };
    const source = await readFile(new URL('../../resources/js/pos-offline.js', import.meta.url));
    const outboxRequests = [];
    let staleOutboxId;
    const server = createServer((request, response) => {
        if (request.url === '/pos-offline.js') {
            response.writeHead(200, { 'Content-Type': 'text/javascript' }); response.end(source);
        } else if (request.url?.startsWith('/images/')) {
            response.writeHead(200, { 'Content-Type': 'image/png' }); response.end(pixelImage);
        } else if (request.method === 'POST') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const envelope = JSON.parse(body);
                outboxRequests.push({ action: envelope.action, outbox_id: envelope.outbox_id });
                if (envelope.action === 'verify' && envelope.outbox_id === staleOutboxId) {
                    response.writeHead(409, { 'Content-Type': 'application/json' });
                    response.end(JSON.stringify({ message: 'Registered outbox absent from this server generation' }));
                    return;
                }
                response.writeHead(200, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({ outbox_id: envelope.outbox_id, status: outboxStatus(envelope.action) }));
            });
        } else {
            response.writeHead(200, { 'Content-Type': 'text/html' }); response.end(terminalPage(scope, false));
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const profile = await mkdtemp(join(tmpdir(), 'fox-hema-pos-empty-stale-outbox-'));
    let browser;
    try {
        browser = await launchBrowser(profile);
        const terminalUrl = `http://127.0.0.1:${server.address().port}/terminal`;
        await browser.navigate(terminalUrl);
        await browser.wait('globalThis.testReady === true', 'initial catalog');
        staleOutboxId = outboxRequests[0].outbox_id;
        await browser.evaluate(`new Promise((resolve) => {
            const r = indexedDB.open('fox-hema-pos'); r.onsuccess = () => {
                const tx = r.result.transaction('offline_catalog_v1', 'readwrite');
                const store = tx.objectStore('offline_catalog_v1'); const q = store.getAll();
                q.onsuccess = () => store.put({ ...q.result[0], captured_at: '2026-11-22T00:00:00.000Z',
                    offline_outbox: { ...q.result[0].offline_outbox, verified_at: '2026-11-22T00:00:00.000Z' } });
                tx.oncomplete = () => { r.result.close(); resolve(); };
            };
        })`);
        await browser.navigate(terminalUrl);
        await browser.wait('globalThis.testReady === true', 'recovered catalog initialized');
        await browser.wait(`document.querySelector('[data-local-status]').textContent.includes('Offline access was refreshed safely')`, 'safe stale outbox recovery');
        const recovered = await browser.evaluate(`new Promise((resolve) => {
            const r = indexedDB.open('fox-hema-pos'); r.onsuccess = () => {
                const tx = r.result.transaction(['offline_catalog_v1', 'offline_sales_v1', 'offline_returns_v1'], 'readonly');
                const catalog = tx.objectStore('offline_catalog_v1').getAll();
                const sales = tx.objectStore('offline_sales_v1').count(); const returns = tx.objectStore('offline_returns_v1').count();
                tx.oncomplete = () => { resolve({ catalog: catalog.result[0], sales: sales.result, returns: returns.result }); r.result.close(); };
            };
        })`);
        assert.deepEqual(outboxRequests.map(({ action }) => action), ['register', 'verify', 'register']);
        assert.notEqual(recovered.catalog.offline_outbox.id, staleOutboxId);
        assert.equal(recovered.catalog.offline_outbox.registered, true);
        assert.ok(recovered.catalog.offline_outbox.recovered_at);
        assert.deepEqual([recovered.sales, recovered.returns], [0, 0]);
        assert.ok(await browser.evaluate(`document.querySelector('[data-pos-terminal]').textContent.includes('Test shirt')`));
    } finally {
        if (browser) await browser.close();
        await new Promise((resolve, reject) => server.close((error) => error ? reject(error) : resolve()));
        await removeBrowserProfile(profile);
    }
});

test('offline identity changes deny stale scopes without deleting the owners pending records', { timeout: 90000 }, async () => {
    const scope = { branch_id: 1, device_id: 2, session_id: 3, cashier_id: 4 };
    const scopeKey = Object.values(scope).join(':');
    const source = await readFile(new URL('../../resources/js/pos-offline.js', import.meta.url));
    const numericFormatSource = await readFile(new URL('../../resources/js/numeric-format.js', import.meta.url));
    let serverForgotOutbox = false;
    const outboxActions = [];
    const outboxIds = [];
    const waitForOutboxActions = async (count) => {
        const deadline = Date.now() + 5000;
        while (outboxActions.length < count && Date.now() < deadline) {
            await new Promise((resolve) => setTimeout(resolve, 25));
        }
        assert.equal(outboxActions.length, count);
    };
    const server = createServer((request, response) => {
        if (request.url === '/pos-offline.js') {
            response.writeHead(200, { 'Content-Type': 'text/javascript' }); response.end(source);
        } else if (request.url === '/numeric-format.js') {
            response.writeHead(200, { 'Content-Type': 'text/javascript' }); response.end(numericFormatSource);
        } else if (request.url?.startsWith('/images/')) {
            response.writeHead(200, { 'Content-Type': 'image/png' }); response.end(pixelImage);
        } else if (request.method === 'POST') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const envelope = JSON.parse(body);
                outboxActions.push(envelope.action);
                outboxIds.push(envelope.outbox_id);
                if (serverForgotOutbox && envelope.action === 'verify') {
                    response.writeHead(409, { 'Content-Type': 'application/json' });
                    response.end(JSON.stringify({ message: 'Registered outbox absent from this server generation' }));
                    return;
                }
                response.writeHead(200, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({ outbox_id: envelope.outbox_id, status: outboxStatus(envelope.action) }));
            });
        } else {
            response.writeHead(200, { 'Content-Type': 'text/html' }); response.end(terminalPage(scope, false));
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const profile = await mkdtemp(join(tmpdir(), 'fox-hema-pos-identity-'));
    let browser;
    try {
        browser = await launchBrowser(profile);
        await browser.navigate(`http://127.0.0.1:${server.address().port}/terminal`);
        await browser.wait('globalThis.testReady === true', 'owner terminal');
        await browser.setOffline(true);
        await browser.evaluate(`document.querySelector('[data-local-products] .fox-pos-add-button').click();
            document.querySelector('[data-local-complete]').click()`);
        await browser.wait(`document.querySelector('[data-local-status]').textContent.includes('Queued for secure synchronization')`, 'owner sale');
        const saleId = await browser.evaluate(`new Promise((resolve, reject) => {
            const request = indexedDB.open('fox-hema-pos', 10);
            request.onerror = () => reject(request.error);
            request.onsuccess = () => {
                const database = request.result;
                const transaction = database.transaction(
                    ['offline_catalog_v1', 'offline_sales_v1', 'offline_returns_v1'],
                    'readwrite',
                );
                const catalogs = transaction.objectStore('offline_catalog_v1');
                const catalogQuery = catalogs.get('${scopeKey}');
                catalogQuery.onsuccess = () => {
                    const catalog = catalogQuery.result;
                    catalog.offline_outbox.verified_at = '2000-01-01T00:00:00.000Z';
                    catalogs.put(catalog);
                };
                const sales = transaction.objectStore('offline_sales_v1');
                const query = sales.index('scopeKey').getAll('${scopeKey}');
                let id = null;
                query.onsuccess = () => {
                    const sale = query.result[0];
                    id = sale.client_transaction_id;
                    sale.status = 'conflict';
                    sale.error = 'Needs review';
                    sales.put(sale);
                    transaction.objectStore('offline_returns_v1').put({
                        client_transaction_id: '44444444-4444-4444-8444-444444444444',
                        source_client_transaction_id: id,
                        scopeKey: '${scopeKey}',
                        scope: ${JSON.stringify(scope)},
                        authorization_token: 'isolated-test-token',
                        client_occurred_at: new Date().toISOString(),
                        return: { return_date: new Date().toISOString().slice(0, 10), reason: null, notes: null, items: [] },
                        status: 'queued',
                        retry_count: 0,
                        next_retry_at: null,
                        created_at: new Date().toISOString(),
                    });
                };
                transaction.oncomplete = () => { database.close(); resolve(id); };
                transaction.onerror = () => reject(transaction.error);
            };
        })`);
        assert.ok(saleId);
        await browser.evaluate(`window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true }))`);
        assert.equal(await browser.evaluate(`document.querySelector('[data-pos-terminal]').textContent.includes('Test shirt')`), false, 'Back-forward cache must not retain private POS UI');
        for (const context of ['', 'test-1:2:3:9', 'test-8:2:3:4', 'test-1:7:3:4', 'test-1:2:6:4']) {
            const leaked = await browser.evaluate(`(async () => {
                document.cookie = 'fox_pos_context=${context}; Path=/; SameSite=Strict';
                const root = document.createElement('main'); root.dataset.posTerminal = '';
                const panel = document.createElement('section'); panel.dataset.posLocal = '';
                panel.dataset.posContext = '${context || 'test-1:2:3:4'}'; panel.dataset.posScope = JSON.stringify(${JSON.stringify(scope)});
                root.append(panel);
                document.body.replaceChildren(root);
                await FoxHemaPosOffline.attachOfflineTerminal(root, null, ${JSON.stringify(scope)}, { offlineShell: true });
                return root.textContent.includes('Test shirt') || root.querySelector('[data-local-sales]')?.textContent.includes('BR01-POS01');
            })()`);
            assert.equal(Boolean(leaked), false, 'A missing or different authenticated context must not reveal the old catalog or receipt');
        }
        assert.equal(await browser.evaluate(`new Promise((resolve) => {
            const r = indexedDB.open('fox-hema-pos', 10);
            r.onsuccess = () => {
                const q = r.result.transaction('offline_sales_v1', 'readonly').objectStore('offline_sales_v1').getAll();
                q.onsuccess = () => resolve(q.result.length === 1 && q.result[0].scope.cashier_id === 4 && q.result[0].status === 'conflict');
            };
        })`), true);
        assert.equal(await browser.evaluate(`(async () => {
            document.cookie = 'fox_pos_context=test-1:2:3:4; Path=/; SameSite=Strict';
            const root = document.createElement('main'); root.dataset.posTerminal = '';
            const panel = document.createElement('section'); panel.dataset.posLocal = '';
            panel.dataset.posContext = 'test-1:2:3:4'; panel.dataset.posScope = JSON.stringify(${JSON.stringify(scope)});
            root.append(panel); document.body.replaceChildren(root);
            await FoxHemaPosOffline.attachOfflineTerminal(root, null, ${JSON.stringify(scope)}, { offlineShell: true });
            return root.textContent.includes('Test shirt') && root.textContent.includes('Could not synchronize');
        })()`), true, 'The rightful owner can recover the original pending sale');
        serverForgotOutbox = true;
        await browser.setOffline(false);
        await browser.navigate(`http://127.0.0.1:${server.address().port}/terminal`);
        await browser.wait('globalThis.testReady === true', 'missing server outbox fails closed');
        assert.equal(await browser.evaluate(`document.querySelector('[data-local-sales]').textContent.includes('Could not synchronize')`), true);
        assert.equal(await browser.evaluate(`document.querySelector('[data-local-sales] .fox-pos-retry-controls button')?.textContent`), 'Correct details and retry');
        assert.equal(await browser.evaluate(`document.querySelectorAll('[data-local-return-history] [data-return-state="queued"]').length`), 1);
        const recoveredStatus = await browser.evaluate(`document.querySelector('[data-local-status]').textContent`);
        assert.ok(recoveredStatus.includes('Offline catalog') || recoveredStatus.includes('Offline access was refreshed safely'), recoveredStatus);
        assert.deepEqual(outboxActions, ['register', 'verify', 'register']);
        assert.equal(await browser.evaluate(`new Promise((resolve) => {
            const r = indexedDB.open('fox-hema-pos'); r.onsuccess = () => {
                const q = r.result.transaction('offline_sales_v1', 'readonly').objectStore('offline_sales_v1').getAll();
                q.onsuccess = () => { resolve(q.result.length === 1 && q.result[0].status === 'conflict'); r.result.close(); };
            };
        })`), true, 'Database replacement must preserve historical transactions without adopting them');
        assert.equal(await browser.evaluate(`new Promise((resolve) => {
            const r = indexedDB.open('fox-hema-pos'); r.onsuccess = () => {
                const q = r.result.transaction('offline_catalog_v1', 'readonly').objectStore('offline_catalog_v1').getAll();
                q.onsuccess = () => resolve(q.result[0].offline_outbox.registered === true
                    && q.result[0].offline_outbox.historical_recovery_required === true);
            };
        })`), true, 'The replacement outbox must be registered without rewriting unresolved evidence');
        await browser.evaluate(`document.querySelector('[data-local-refresh]').click()`);
        await waitForOutboxActions(4);
        assert.ok(await browser.evaluate(`document.querySelector('[data-local-products] .fox-pos-product-card') !== null`));
        assert.deepEqual(outboxActions, ['register', 'verify', 'register', 'verify'], 'Manual recovery verifies the replacement outbox');
        assert.notEqual(outboxIds[2], outboxIds[0], 'New sales must use a new outbox ID');
        serverForgotOutbox = false;
        await browser.evaluate(`document.querySelector('[data-local-refresh]').click()`);
        await browser.wait(`document.querySelector('[data-pos-terminal]').dataset.posCatalogReady === 'true'`, 'catalog recovery after outbox verification');
        assert.deepEqual(outboxActions, ['register', 'verify', 'register', 'verify', 'verify']);
        const recovered = await browser.evaluate(`new Promise((resolve, reject) => {
            const request = indexedDB.open('fox-hema-pos');
            request.onerror = () => reject(request.error);
            request.onsuccess = () => {
                const database = request.result;
                const transaction = database.transaction(
                    ['offline_catalog_v1', 'offline_sales_v1', 'offline_returns_v1'],
                    'readonly',
                );
                const result = {};
                const catalog = transaction.objectStore('offline_catalog_v1').get('${scopeKey}');
                const sales = transaction.objectStore('offline_sales_v1').index('scopeKey').getAll('${scopeKey}');
                const returns = transaction.objectStore('offline_returns_v1').index('scopeKey').getAll('${scopeKey}');
                catalog.onsuccess = () => { result.catalog = catalog.result; };
                sales.onsuccess = () => { result.sales = sales.result; };
                returns.onsuccess = () => { result.returns = returns.result; };
                transaction.oncomplete = () => { database.close(); resolve(result); };
                transaction.onerror = () => reject(transaction.error);
            };
        })`);
        assert.equal(recovered.catalog.offline_outbox.id, outboxIds[0]);
        assert.equal(recovered.catalog.offline_outbox.recovery_blocked, false);
        assert.equal(recovered.catalog.products.length, 3);
        assert.equal(recovered.sales[0].client_transaction_id, saleId);
        assert.equal(recovered.sales[0].status, 'conflict');
        assert.equal(recovered.returns.length, 1);
        assert.equal(recovered.returns[0].status, 'queued');
        assert.equal(await browser.evaluate(`document.querySelectorAll('[data-local-products] .fox-pos-product-card').length`), 3);
    } finally {
        if (browser) await browser.close();
        await new Promise((resolve, reject) => server.close((error) => error ? reject(error) : resolve()));
        await removeBrowserProfile(profile);
    }
});

test('offline cash follows the cart total and refuses an explicitly insufficient payment', { timeout: 90000 }, async () => {
    const scope = { branch_id: 2, device_id: 1, session_id: 5, cashier_id: 1 };
    const source = await readFile(new URL('../../resources/js/pos-offline.js', import.meta.url));
    const server = createServer((request, response) => {
        if (request.url === '/pos-offline.js') {
            response.writeHead(200, { 'Content-Type': 'text/javascript' }); response.end(source);
        } else if (request.url?.startsWith('/images/')) {
            response.writeHead(200, { 'Content-Type': 'image/png' }); response.end(pixelImage);
        } else if (request.method === 'POST') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const envelope = JSON.parse(body);
                response.writeHead(200, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({ outbox_id: envelope.outbox_id, status: outboxStatus(envelope.action) }));
            });
        } else {
            response.writeHead(200, { 'Content-Type': 'text/html' }); response.end(terminalPage(scope, false));
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const profile = await mkdtemp(join(tmpdir(), 'fox-hema-pos-cash-'));
    let browser;
    try {
        browser = await launchBrowser(profile);
        await browser.navigate(`http://127.0.0.1:${server.address().port}/terminal`);
        await browser.wait('globalThis.testReady === true', 'terminal ready');
        await browser.setOffline(true);
        await browser.evaluate(`document.querySelector('[data-local-products] .fox-pos-add-button').click();
            document.querySelector('[data-local-products] .fox-pos-add-button').click()`);
        assert.equal(await browser.evaluate(`document.querySelector('[data-local-cash-received]').value`), '20.0000');
        await browser.evaluate(`const input = document.querySelector('[data-local-cash-received]');
            input.value = '5'; input.dispatchEvent(new Event('input'));
            document.querySelector('[data-local-complete]').click()`);
        await browser.wait(`document.querySelector('[data-local-status]').textContent.includes('Cash received is less')`, 'short cash refused');
        assert.equal(await browser.evaluate(`new Promise((resolve) => {
            const r = indexedDB.open('fox-hema-pos', 10);
            r.onsuccess = () => {
                const q = r.result.transaction('offline_sales_v1', 'readonly').objectStore('offline_sales_v1').count();
                q.onsuccess = () => resolve(q.result);
            };
        })`), 0);
        await browser.evaluate(`const correctedCashInput = document.querySelector('[data-local-cash-received]');
            correctedCashInput.value = '25'; correctedCashInput.dispatchEvent(new Event('input'));
            document.querySelector('[data-local-complete]').click()`);
        await browser.wait(`document.querySelector('[data-local-status]').textContent.includes('Queued for secure synchronization')`, 'valid cash queued');
        assert.deepEqual(await browser.evaluate(`new Promise((resolve) => {
            const r = indexedDB.open('fox-hema-pos', 10);
            r.onsuccess = () => {
                const q = r.result.transaction('offline_sales_v1', 'readonly').objectStore('offline_sales_v1').getAll();
                q.onsuccess = () => resolve([q.result.length, q.result[0].sale.cash_received, q.result[0].sale.tenders[0].amount]);
            };
        })`), [1, '25', '20.0000']);
    } finally {
        if (browser) await browser.close();
        await new Promise((resolve, reject) => server.close((error) => error ? reject(error) : resolve()));
        await removeBrowserProfile(profile);
    }
});

test('rejected offline discount preserves evidence and acknowledges terminal dispositions without sealing', { timeout: 90000 }, async () => {
    const scope = { branch_id: 2, device_id: 1, session_id: 6, cashier_id: 1 };
    const source = await readFile(new URL('../../resources/js/pos-offline.js', import.meta.url));
    const error = 'Choose an active discount available for this product.';
    const requests = [];
    const seals = [];
    let cancelledOnServer = false;
    const orphanId = '032a31a9-42bf-40c3-b633-7a89eebedeb1';
    const postedId = '7136240b-4aa3-427a-839f-0a87fe91a3e2';
    const page = terminalPage(scope, true)
        .replace("discounts: []", "discounts: [{ id: 17, name: 'Saved discount', value: '15.0000' }]")
        .replace("price: '10.0000'", "price: '299.0000'");
    const server = createServer((request, response) => {
        if (request.url === '/pos-offline.js') {
            response.writeHead(200, { 'Content-Type': 'text/javascript' });
            response.end(source);
        } else if (request.url?.startsWith('/images/')) {
            response.writeHead(200, { 'Content-Type': 'image/png' });
            response.end(pixelImage);
        } else if (request.method === 'POST') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const envelope = JSON.parse(body);
                if (request.url === '/sync') {
                    requests.push(envelope);
                    if (cancelledOnServer && envelope.client_transaction_id === orphanId && envelope.acknowledgement_only === true) {
                        response.writeHead(200, { 'Content-Type': 'application/json' });
                        response.end(JSON.stringify({ client_transaction_id: orphanId, status: 'archived',
                            result: { local_historical_orphan_archive: true, outbox_id: envelope.outbox_id,
                                disposition: 'historical_orphan_without_current_posting' } }));
                        return;
                    }
                    if (cancelledOnServer && envelope.acknowledgement_only === true) {
                        response.writeHead(200, { 'Content-Type': 'application/json' });
                        response.end(JSON.stringify({ client_transaction_id: envelope.client_transaction_id, status: 'cancelled',
                            result: { local_test_cancellation: true, outbox_id: envelope.outbox_id, reason: 'Authorized local test cancellation' } }));
                        return;
                    }
                    response.writeHead(422, { 'Content-Type': 'application/json' });
                    response.end(JSON.stringify({ message: error, errors: { 'cart.9.discount_id': [error] } }));
                } else {
                    if (envelope.action === 'seal') seals.push(envelope);
                    response.writeHead(200, { 'Content-Type': 'application/json' });
                    response.end(JSON.stringify({ outbox_id: envelope.outbox_id, status: outboxStatus(envelope.action) }));
                }
            });
        } else {
            response.writeHead(200, { 'Content-Type': 'text/html' });
            response.end(request.url === '/new-shift' ? terminalPage({ ...scope, session_id: 7 }, true) : page);
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const profile = await mkdtemp(join(tmpdir(), 'fox-hema-pos-discount-'));
    let browser;
    try {
        browser = await launchBrowser(profile);
        await browser.navigate(`http://127.0.0.1:${server.address().port}/terminal`);
        await browser.wait('globalThis.testReady === true', 'discount catalog');
        await browser.setOffline(true);
        await browser.evaluate(`document.querySelector('[data-local-products] .fox-pos-add-button').click();
            document.querySelector('[data-local-complete]').click()`);
        await browser.wait(`document.querySelector('[data-local-status]').textContent.includes('Queued for secure synchronization')`, 'saved discounted sale');
        await browser.evaluate(`globalThis.readDiscountSale = () => new Promise((resolve) => {
            const r = indexedDB.open('fox-hema-pos');
            r.onsuccess = () => {
                const q = r.result.transaction('offline_sales_v1', 'readonly').objectStore('offline_sales_v1').getAll();
                q.onsuccess = () => { resolve(q.result[0]); r.result.close(); };
            };
        })`);
        await browser.evaluate(`new Promise((resolve) => {
            const r = indexedDB.open('fox-hema-pos');
            r.onsuccess = () => {
                const tx = r.result.transaction('offline_sales_v1', 'readwrite');
                const store = tx.objectStore('offline_sales_v1');
                const q = store.getAll();
                q.onsuccess = () => store.put({ ...q.result[0], original_sale: {
                    ...q.result[0].sale, cash_received: '54.1500'
                } });
                tx.oncomplete = () => { r.result.close(); resolve(); };
            };
        })`);
        const original = await browser.evaluate('readDiscountSale()');
        assert.equal(original.quote.total_amount, '254.1500');
        assert.equal(original.sale.items[0].discount_id, 17);
        await browser.setOffline(false);
        await browser.wait(`readDiscountSale().then(s => s.status === 'conflict')`, 'server discount rejection');
        assert.equal(await browser.evaluate(`document.querySelector('[data-local-finish-offline]') === null`), true);
        const rejected = await browser.evaluate('readDiscountSale()');
        assert.equal(rejected.status, 'conflict');
        assert.ok(rejected.error.includes(error));
        for (const field of ['client_transaction_id', 'scope', 'scopeKey', 'outbox_id', 'sale', 'original_sale', 'quote', 'receipt_snapshot', 'created_at']) {
            assert.deepEqual(rejected[field], original[field], `Rejection must preserve ${field}`);
        }
        assert.ok(requests.length > 0);
        for (const envelope of requests) {
            assert.equal(envelope.client_transaction_id, original.client_transaction_id);
            assert.deepEqual(envelope.sale, original.sale);
            assert.deepEqual(envelope.quote, original.quote);
        }
        assert.equal(seals.length, 0, 'An invalid discount must never be force-sealed');
        cancelledOnServer = true;
        await browser.evaluate(`new Promise((resolve) => {
            const r = indexedDB.open('fox-hema-pos');
            r.onsuccess = () => {
                const tx = r.result.transaction(['offline_sales_v1', 'offline_catalog_v1'], 'readwrite');
                const store = tx.objectStore('offline_sales_v1');
                const q = store.getAll();
                q.onsuccess = () => { const sale = q.result[0]; delete sale.outbox_id; sale.status = 'queued'; store.put(sale);
                    const catalogs = tx.objectStore('offline_catalog_v1'); const c = catalogs.get(sale.scopeKey);
                    c.onsuccess = () => catalogs.put({ ...c.result, offline_outbox: { ...c.result.offline_outbox, transaction_ids: [sale.client_transaction_id] } });
                };
                tx.oncomplete = () => { r.result.close(); resolve(); };
            };
        })`);
        await browser.evaluate(`window.dispatchEvent(new Event('online'))`);
        await browser.wait(`readDiscountSale().then(s => s.status === 'cancelled')`, 'verified cancellation acknowledgement');
        const cancelled = await browser.evaluate('readDiscountSale()');
        assert.equal(cancelled.outbox_id, undefined, 'Acknowledgement must not adopt the legacy sale into an outbox');
        for (const field of ['client_transaction_id', 'scope', 'scopeKey', 'sale', 'original_sale', 'quote', 'receipt_snapshot', 'created_at']) {
            assert.deepEqual(cancelled[field], original[field]);
        }
        const historical = { ...original, client_transaction_id: orphanId, status: 'completed',
            result: { invoice_number: 'HISTORICAL-ACK', sales_invoice_uuid: '8ec0da50-75db-5113-b989-0c4cfadbefd9' },
            synced_at: '2026-11-08T19:45:29.598Z' };
        delete historical.outbox_id;
        await browser.evaluate(`new Promise((resolve) => {
            const r = indexedDB.open('fox-hema-pos'); r.onsuccess = () => {
                const tx = r.result.transaction(['offline_sales_v1', 'offline_catalog_v1'], 'readwrite');
                const sales = tx.objectStore('offline_sales_v1');
                sales.put(${JSON.stringify(historical)});
                sales.put({ ...${JSON.stringify(original)}, client_transaction_id: '${postedId}', status: 'completed', result: { invoice_number: 'CURRENT-POSTED' } });
                const catalogs = tx.objectStore('offline_catalog_v1'); const q = catalogs.getAll();
                q.onsuccess = () => { const c = q.result[0]; c.offline_outbox.transaction_ids = ['${orphanId}', '${original.client_transaction_id}', '${postedId}'].sort(); catalogs.put(c); };
                tx.oncomplete = () => { r.result.close(); resolve(); };
            };
        })`);
        await browser.navigate(`http://127.0.0.1:${server.address().port}/terminal`);
        await browser.wait('globalThis.testReady === true', 'reload after cancellation');
        await browser.wait(`new Promise(resolve => { const r = indexedDB.open('fox-hema-pos'); r.onsuccess = () => { const q = r.result.transaction('offline_sales_v1', 'readonly').objectStore('offline_sales_v1').get('${orphanId}'); q.onsuccess = () => { resolve(q.result?.status === 'archived'); r.result.close(); }; }; })`, 'historical disposition acknowledged');
        assert.equal(seals.length, 0);
        await browser.navigate(`http://127.0.0.1:${server.address().port}/terminal`);
        await browser.wait('globalThis.testReady === true', 'persisted terminal dispositions after reload');
        await browser.navigate(`http://127.0.0.1:${server.address().port}/new-shift`);
        await browser.wait('globalThis.testReady === true', 'independent new shift');
        await browser.setOffline(true);
        await browser.evaluate(`document.querySelector('[data-local-products] .fox-pos-add-button').click();
            document.querySelector('[data-local-complete]').click()`);
        await browser.wait(`document.querySelector('[data-local-status]').textContent.includes('Queued for secure synchronization')`, 'new-shift offline checkout');
        const saved = await browser.evaluate(`new Promise((resolve) => {
            const r = indexedDB.open('fox-hema-pos'); r.onsuccess = () => {
                const q = r.result.transaction('offline_sales_v1', 'readonly').objectStore('offline_sales_v1').getAll();
                q.onsuccess = () => { resolve(q.result); r.result.close(); };
            };
        })`);
        assert.equal(saved.find(s => s.client_transaction_id === original.client_transaction_id).status, 'cancelled');
        const archived = saved.find(s => s.client_transaction_id === orphanId);
        assert.equal(archived.status, 'archived');
        for (const field of ['client_transaction_id', 'scope', 'scopeKey', 'sale', 'original_sale', 'quote', 'receipt_snapshot', 'created_at', 'result', 'synced_at']) {
            assert.deepEqual(archived[field], historical[field], `Archival preserves historical ${field}`);
        }
        assert.equal(archived.outbox_id, undefined);
        assert.equal(saved.find(s => s.client_transaction_id === postedId).status, 'completed');
        const next = saved.find(s => s.scope.session_id === 7);
        assert.equal(next.status, 'queued');
        assert.notEqual(next.outbox_id, original.outbox_id);
    } finally {
        await browser?.close();
        server.closeAllConnections();
        await new Promise((resolve) => server.close(resolve));
        await removeBrowserProfile(profile);
    }
});

test('pending offline sales survive shift changes and synchronize only after owner verification without freeze or seal controls', { timeout: 90000 }, async () => {
    const scope = { branch_id: 2, device_id: 1, session_id: 6, cashier_id: 1 };
    const source = await readFile(new URL('../../resources/js/pos-offline.js', import.meta.url));
    const synchronized = [];
    const actions = [];
    let allowSynchronization = false;
    const server = createServer((request, response) => {
        if (request.url === '/pos-offline.js') {
            response.writeHead(200, { 'Content-Type': 'text/javascript' }); response.end(source);
        } else if (request.url?.startsWith('/images/')) {
            response.writeHead(200, { 'Content-Type': 'image/png' }); response.end(pixelImage);
        } else if (request.method === 'POST') {
            let body = ''; request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const envelope = JSON.parse(body);
                if (request.url === '/sync' && !allowSynchronization) { response.writeHead(503, { 'Content-Type': 'application/json' }); response.end(JSON.stringify({ message: 'Temporarily unavailable' })); return; }
                response.writeHead(200, { 'Content-Type': 'application/json' });
                if (request.url === '/sync') {
                    synchronized.push(envelope);
                    response.end(JSON.stringify({ client_transaction_id: envelope.client_transaction_id, status: 'completed', result: { invoice_number: 'VERIFIED-LATE' } }));
                } else {
                    actions.push(envelope.action);
                    response.end(JSON.stringify({ outbox_id: envelope.outbox_id, status: outboxStatus(envelope.action) }));
                }
            });
        } else {
            response.writeHead(200, { 'Content-Type': 'text/html' });
            response.end(terminalPage(request.url === '/new-shift' ? { ...scope, session_id: 7 } : scope, true));
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const profile = await mkdtemp(join(tmpdir(), 'fox-hema-pos-late-sync-'));
    let browser;
    try {
        browser = await launchBrowser(profile);
        await browser.navigate(`http://127.0.0.1:${server.address().port}/terminal`);
        await browser.wait('globalThis.testReady === true', 'authorized shift 6 catalog');
        await browser.setOffline(true);
        assert.equal(await browser.evaluate(`document.querySelector('[data-local-finish-offline]') === null`), true);
        await browser.evaluate(`new Promise((resolve) => {
            const r = indexedDB.open('fox-hema-pos'); r.onsuccess = () => {
                const tx = r.result.transaction('offline_catalog_v1', 'readwrite'); const store = tx.objectStore('offline_catalog_v1');
                const q = store.getAll(); q.onsuccess = () => { const c = q.result[0]; c.offline_outbox.frozen = true; c.offline_outbox.sealed = true; c.offline_outbox.transaction_ids = ['historical-evidence']; store.put(c); };
                tx.oncomplete = () => { r.result.close(); resolve(); };
            };
        })`);
        await browser.evaluate(`document.querySelector('[data-local-products] .fox-pos-add-button').click(); document.querySelector('[data-local-complete]').click()`);
        await browser.wait(`document.querySelector('[data-local-status]').textContent.includes('Queued for secure synchronization')`, 'offline checkout ignores historical flags');
        const read = `new Promise((resolve) => { const r = indexedDB.open('fox-hema-pos'); r.onsuccess = () => { const q = r.result.transaction('offline_sales_v1', 'readonly').objectStore('offline_sales_v1').getAll(); q.onsuccess = () => { resolve(q.result); r.result.close(); }; }; })`;
        const original = (await browser.evaluate(read))[0];
        const privateSales = ['cashier_id', 'branch_id', 'device_id'].map((field, index) => {
            const privateScope = { ...scope, [field]: 999 };
            return { ...original, client_transaction_id: `00000000-0000-4000-8000-00000000000${index}`,
                scope: privateScope, scopeKey: Object.values(privateScope).join(':'), outbox_id: `private-${field}` };
        });
        await browser.evaluate(`new Promise(resolve => { const r = indexedDB.open('fox-hema-pos'); r.onsuccess = () => {
            const tx = r.result.transaction('offline_sales_v1', 'readwrite');
            for (const sale of ${JSON.stringify(privateSales)}) tx.objectStore('offline_sales_v1').put(sale);
            tx.oncomplete = () => { r.result.close(); resolve(); };
        }; })`);
        await browser.setOffline(false);
        await browser.navigate(`http://127.0.0.1:${server.address().port}/new-shift`);
        await browser.wait('globalThis.testReady === true', 'new shift authorized');
        assert.equal(await browser.evaluate(`document.querySelector('[data-pos-terminal]').dataset.posCatalogReady`), 'true',
            await browser.evaluate(`document.querySelector('[data-local-status]')?.textContent`));
        allowSynchronization = true;
        await browser.evaluate(`window.dispatchEvent(new Event('online'))`);
        await browser.wait(`${read}.then(rows => rows.some(s => s.client_transaction_id === '${original.client_transaction_id}' && s.status === 'completed'))`, 'original shift synchronized after authenticated verification');
        const saved = (await browser.evaluate(read)).find(s => s.client_transaction_id === original.client_transaction_id);
        assert.deepEqual(saved.scope, scope);
        assert.deepEqual(saved.sale, original.sale);
        assert.equal(saved.outbox_id, original.outbox_id);
        assert.equal(synchronized.filter(e => e.client_transaction_id === original.client_transaction_id).length, 1);
        assert.equal(synchronized.length, 1, 'Other owners, branches and devices must never synchronize through this terminal');
        const finalSales = await browser.evaluate(read);
        for (const privateSale of privateSales) {
            assert.deepEqual(finalSales.find(s => s.client_transaction_id === privateSale.client_transaction_id), privateSale);
        }
        assert.equal(synchronized[0].client_occurred_at, original.created_at);
        assert.deepEqual(synchronized[0].scope, scope);
        assert.equal(actions.some(a => a === 'freeze' || a === 'seal'), false);
    } finally {
        await browser?.close(); server.closeAllConnections(); await new Promise(resolve => server.close(resolve)); await removeBrowserProfile(profile);
    }
});

test('real POS Blade layouts fit requested viewports in LTR and RTL, including checkout', { timeout: 120000 }, async () => {
    const { assets } = await posUiAssets();
    const fixtures = new Map();
    for (const locale of ['en', 'ar']) {
        fixtures.set(`/layout/${locale}`, await posLayoutHtml(locale));
        fixtures.set(`/checkout/${locale}`, await posLayoutHtml(locale, true));
    }
    const server = createServer((request, response) => {
        const pathname = new URL(request.url, 'http://test').pathname;
        response.setHeader('Content-Type', pathname.endsWith('.css') ? 'text/css' : 'text/html; charset=utf-8');
        response.end(assets.get(pathname) ?? fixtures.get(pathname) ?? '');
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const origin = `http://127.0.0.1:${server.address().port}`;
    const profile = await mkdtemp(join(tmpdir(), 'fox-hema-pos-responsive-'));
    const artifactDirectory = new URL('../../storage/framework/testing/pos-ui-verification/', import.meta.url);
    await mkdir(artifactDirectory, { recursive: true });
    let browser;
    try {
        browser = await launchBrowser(profile);
        for (const locale of ['en', 'ar']) {
            for (const checkout of [false, true]) {
                const pathname = `/${checkout ? 'checkout' : 'layout'}/${locale}`;
                await browser.navigate(origin + pathname);
                await browser.wait(`location.pathname === '${pathname}' && document.querySelectorAll('.fox-pos-product-card').length === 8`, 'rendered Blade catalog');
                await browser.wait(`document.readyState === 'complete'`, 'loaded stylesheet and layout assets');
                for (const width of [320, 375, 390, 768, 1024, 1440]) {
                    await browser.resize(width);
                    const metrics = await browser.evaluate(`(() => {
                        const cards = [...document.querySelectorAll('.fox-pos-product-card')].map((card) => {
                            const box = card.getBoundingClientRect();
                            const title = card.querySelector('h3');
                            return { width: box.width, overflow: card.scrollWidth - card.clientWidth,
                                titleOverflow: title.scrollHeight - title.clientHeight, titleWhiteSpace: getComputedStyle(title.querySelector('bdi')).whiteSpace,
                                controls: [...card.querySelectorAll('button')].map((button) => ({ className: button.className, width: button.getBoundingClientRect().width, height: button.getBoundingClientRect().height })) };
                        });
                        const modal = document.querySelector('.fox-pos-payment-modal')?.getBoundingClientRect();
                        return { overflow: document.documentElement.scrollWidth - innerWidth, cards,
                            direction: document.querySelector('[data-pos-terminal]').dir,
                            contentDirections: [...document.querySelectorAll('.fox-pos-catalog, .fox-pos-cart')].map((element) => getComputedStyle(element).direction),
                            modal: modal ? { left: modal.left, right: modal.right, top: modal.top, bottom: modal.bottom } : null };
                    })()`);
                    assert.ok(metrics.overflow <= 1, `${locale}/${width}: page overflow ${metrics.overflow}`);
                    assert.equal(metrics.direction, locale === 'ar' ? 'rtl' : 'ltr');
                    assert.ok(metrics.contentDirections.every((direction) => direction === metrics.direction), `${locale}/${width}: catalog/cart direction mismatch`);
                    for (const card of metrics.cards) {
                        assert.ok(card.width >= 180 && card.overflow <= 1, `${locale}/${width}: card ${JSON.stringify(card)}`);
                        assert.notEqual(card.titleWhiteSpace, 'nowrap', `${locale}/${width}: product title must wrap`);
                        if (width <= 1024) assert.ok(card.titleOverflow <= 1, `${locale}/${width}: clipped product title`);
                        assert.ok(card.controls.every((control) => control.width >= 43 && control.height >= 43), `${locale}/${width}: small touch controls ${JSON.stringify(card.controls)}`);
                    }
                    if (checkout) assert.ok(metrics.modal && metrics.modal.left >= -1 && metrics.modal.right <= width + 1
                        && metrics.modal.top >= -1 && metrics.modal.bottom <= 1001, `${locale}/${width}: checkout outside viewport`);
                    if (!checkout && ((width === 768 && locale === 'en') || (width === 320 && locale === 'ar'))) {
                        await writeFile(new URL(`layout-${locale}-${width}.png`, artifactDirectory), await browser.screenshot());
                    }
                }
            }
        }
    } finally {
        if (browser) await browser.close();
        await new Promise((resolve, reject) => server.close((error) => error ? reject(error) : resolve()));
        await removeBrowserProfile(profile);
    }
});

for (const locale of ['en', 'ar']) {
    test(`scoped images survive real service-worker reload and receipt PDF reprints use saved snapshots (${locale})`, { timeout: 120000 }, async () => {
        const scope = { branch_id: 1, device_id: 2, session_id: 3, cashier_id: 4 };
        const { assets } = await posUiAssets();
        const fixture = await posLayoutHtml(locale);
        const labels = JSON.parse(await readFile(new URL(`../../storage/framework/testing/pos-labels-${locale}.json`, import.meta.url), 'utf8'));
        const worker = await readFile(new URL('../../resources/js/pos-service-worker.js', import.meta.url), 'utf8');
        let revision = 0;
        let privateRequests = 0;
        let imageCookies = 0;
        let syncRequests = 0;
        const boot = (offline) => fixture.replace('</body>', `<script type="module">
            import { attachOfflineTerminal } from '/pos-offline.js';
            const scope = ${JSON.stringify(scope)};
            const root = document.querySelector('[data-pos-terminal]');
            root.dataset.posPresentation = JSON.stringify({
                business: { name: 'Receipt business', address: 'Business address', phone: '+201000000001' },
                branch: { name: 'Receipt branch', address: 'Branch address', phone: '+201000000002' },
                receipt: { paper_width: '80mm', font_size: 12, logo_size: 35, header_alignment: 'center', footer_alignment: 'center',
                    spacing: 'standard', separator: 'dashed', show_logo: true, show_business_name: true, show_branch_name: true,
                    show_business_address: true, show_branch_address: true, show_business_phone: true, show_branch_phone: true,
                    show_cashier: true, show_sku: true, show_brand: true, show_color: true, show_size: true, show_variant: true,
                    show_quantity_total: true },
                receipt_logo_url: '/images/receipt-logo.png',
            });
            const panel = root.querySelector('[data-pos-local]');
            panel.dataset.posSyncUrl = '/sync'; panel.dataset.posOutboxUrl = '/outbox';
            panel.dataset.posScope = JSON.stringify(scope);
            panel.dataset.posContext = 'test-' + Object.values(scope).join(':');
            ${offline ? '' : "document.cookie = 'fox_pos_context=test-' + Object.values(scope).join(':') + '; Path=/; SameSite=Strict';"}
            const wire = { async offlineCatalogPage() { return (await fetch('/catalog', { cache: 'no-store' })).json(); } };
            globalThis.cachedCatalog = () => new Promise((resolve) => {
                const request = indexedDB.open('fox-hema-pos', 10);
                request.onsuccess = () => {
                    const query = request.result.transaction('offline_catalog_v1', 'readonly').objectStore('offline_catalog_v1').get('1:2:3:4');
                    query.onsuccess = () => resolve(query.result);
                };
            });
            globalThis.savedSales = () => new Promise((resolve) => {
                const request = indexedDB.open('fox-hema-pos', 10);
                request.onsuccess = () => {
                    const query = request.result.transaction('offline_sales_v1', 'readonly').objectStore('offline_sales_v1').getAll();
                    query.onsuccess = () => resolve(query.result);
                };
            });
            await attachOfflineTerminal(root, ${offline ? 'null' : 'wire'}, scope, { offlineShell: ${offline}, labels: ${JSON.stringify(labels)} });
            ${offline ? '' : `await navigator.serviceWorker.register('/sw.js', { scope: '/' });
                await navigator.serviceWorker.ready;`}
            globalThis.testReady = true;
        </script></body>`);
        const configuration = { version: `pos-ui-${locale}`, terminal: '/terminal', shell: boot(true),
            assets: Object.fromEntries([...assets].map(([url, data]) => [url, createHash('sha256').update(data).digest('hex')])) };
        const server = createServer((request, response) => {
            const pathname = new URL(request.url, 'http://test').pathname;
            if (assets.has(pathname)) {
                response.setHeader('Content-Type', pathname.endsWith('.js') ? 'text/javascript' : pathname.endsWith('.css') ? 'text/css' : 'font/woff2');
                response.end(assets.get(pathname));
            } else if (pathname === '/sw.js') {
                response.setHeader('Content-Type', 'text/javascript');
                response.end(worker.replace('__POS_SHELL_CONFIG__', JSON.stringify(configuration)));
            } else if (pathname === '/catalog') {
                response.setHeader('Content-Type', 'application/json'); response.setHeader('Cache-Control', 'private, no-store');
                response.end(JSON.stringify({ scope, context: 'test-' + Object.values(scope).join(':'), catalog: { page: 1, last_page: 1, items: [{
                    id: 1, name: revision > 1 ? 'CHANGED PRODUCT' : 'Original cotton shirt / قميص أصلي', image: revision > 1 ? null : '/storage/products/product.png',
                    discounts: [{ id: 7, type: 'percentage', value: '10' }],
                    variants: [{ id: 9, sku: 'SHIRT-M-BLUE', size: 'M', color: 'Blue', label: 'M / Blue',
                        image: '/storage/products/variant.svg', price: '100.0000', available: '5.0000',
                        taxes: [{ type: 'percentage', price_inclusion: 'excluded', rate: '14' }] }],
                }, { id: 2, name: 'Private image excluded', image: '/private/photo.png', discounts: [],
                    variants: [{ id: 10, image: '/images/protected.png', price: '5', available: '2', taxes: [] }] },
                ...(revision < 2 ? [{ id: 3, name: 'Deleted socks', image: '/storage/products/deleted.png', discounts: [],
                    variants: [{ id: 11, price: '5', available: '1', taxes: [] }] }] : [])] },
                    payment_methods: [{ id: 11, name: 'Cash / نقدي', type: 'cash' }] }));
            } else if (pathname.startsWith('/storage/products/') || pathname.startsWith('/images/')) {
                if (request.headers.cookie) imageCookies += 1;
                if (pathname === '/images/protected.png') response.setHeader('Cache-Control', 'private, no-store');
                if (revision > 1 && pathname.endsWith('/product.png')) response.statusCode = 404;
                response.setHeader('Content-Type', pathname.endsWith('.svg') ? 'image/svg+xml' : 'image/png');
                response.end(pathname.endsWith('.svg') ? `<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40"><rect width="40" height="40" fill="${revision ? 'red' : 'blue'}"/></svg>` : pixelImage);
            } else if (pathname === '/private/photo.png') {
                privateRequests += 1; response.statusCode = 403; response.end();
            } else if (pathname === '/outbox') {
                let body = ''; request.on('data', (chunk) => { body += chunk; });
                request.on('end', () => { response.setHeader('Content-Type', 'application/json');
                    response.end(JSON.stringify({ outbox_id: JSON.parse(body).outbox_id, status: outboxStatus(JSON.parse(body).action) })); });
            } else if (pathname === '/sync') {
                syncRequests += 1; response.statusCode = 503; response.end();
            } else {
                response.setHeader('Content-Type', 'text/html; charset=utf-8');
                response.setHeader('Set-Cookie', 'pos_test=not-for-images; Path=/; SameSite=Lax');
                response.end(boot(false));
            }
        });
        await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
        const origin = `http://127.0.0.1:${server.address().port}`;
        const profile = await mkdtemp(join(tmpdir(), `fox-hema-pos-images-${locale}-`));
        const artifactDirectory = new URL('../../storage/framework/testing/pos-ui-verification/', import.meta.url);
        await mkdir(artifactDirectory, { recursive: true });
        let browser;
        try {
            browser = await launchBrowser(profile);
            await browser.navigate(`${origin}/terminal`);
            await browser.wait('globalThis.testReady === true', 'authorized catalog and installed service worker');
            await browser.navigate(`${origin}/terminal`);
            await browser.wait('globalThis.testReady === true && navigator.serviceWorker.controller !== null', 'controlled terminal reload');
            assert.equal(await browser.evaluate(`cachedCatalog().then((catalog) => Object.keys(catalog.offline_images).length)`), 4);
            assert.equal(privateRequests, 0); assert.equal(imageCookies, 0);
            const imageHash = () => browser.evaluate(`cachedCatalog().then(async (catalog) => [...new Uint8Array(await crypto.subtle.digest('SHA-256', await catalog.offline_images[location.origin + '/storage/products/variant.svg'].arrayBuffer()))].join(','))`);
            const firstImage = await imageHash();
            revision = 1;
            await browser.evaluate(`document.querySelector('[data-local-refresh]').click()`);
            await browser.wait(`!document.querySelector('[data-local-refresh]').disabled`, 'refreshed image revision');
            assert.notEqual(await imageHash(), firstImage, 'same URL must update its cached pixels');
            await browser.setOffline(true);
            await browser.navigate(`${origin}/terminal`);
            await browser.wait('globalThis.testReady === true && !navigator.onLine', 'service-worker offline reload');
            assert.ok(await browser.evaluate(`[...document.querySelectorAll('[data-pos-local] .fox-pos-product-card img')].every((image) => image.complete && image.naturalWidth > 0)`));
            assert.match(await browser.evaluate(`document.querySelector('[data-pos-local] .fox-pos-product-card img').src`), /^blob:/);
            assert.ok(await browser.evaluate(`(async () => {
                const otherScope = { branch_id: 2, device_id: 20, session_id: 30, cashier_id: 40 };
                const otherKey = '2:20:30:40';
                const source = await cachedCatalog();
                const database = await new Promise((resolve) => { const request = indexedDB.open('fox-hema-pos', 10); request.onsuccess = () => resolve(request.result); });
                await new Promise((resolve) => {
                    const transaction = database.transaction('offline_catalog_v1', 'readwrite');
                    transaction.objectStore('offline_catalog_v1').put({ ...source, scopeKey: otherKey, scope: otherScope,
                        offline_images: {}, image_revision: 'uncached-other-user' });
                    transaction.oncomplete = resolve;
                });
                const root = document.createElement('main'); root.dataset.posTerminal = ''; root.className = 'fox-pos-terminal';
                const panel = document.createElement('section'); panel.dataset.posLocal = ''; root.append(panel); document.body.append(root);
                await FoxHemaPosOffline.attachOfflineTerminal(root, null, otherScope, { offlineShell: true });
                const isolated = !root.querySelector('.fox-pos-product-card img') && root.textContent.includes('Reconnect');
                root.remove(); database.close(); return isolated;
            })()`), 'another branch/cashier cannot reuse the first scope\'s cached image');
            for (const width of [320, 375, 390, 768, 1024, 1440]) {
                await browser.resize(width);
                const metrics = await browser.evaluate(`({ overflow: document.documentElement.scrollWidth - innerWidth,
                    cards: [...document.querySelectorAll('[data-pos-local] .fox-pos-product-card')].map((card) => ({ width: card.getBoundingClientRect().width, overflow: card.scrollWidth - card.clientWidth })) })`);
                assert.ok(metrics.overflow <= 1 && metrics.cards.every((card) => card.width >= 180 && card.overflow <= 1), `${locale}/${width}: offline cards overflow ${JSON.stringify(metrics)}`);
            }
            await browser.evaluate(`document.querySelector('[data-pos-local] .fox-pos-add-button').click(); document.querySelector('[data-local-checkout]').click();`);
            for (const width of [320, 375, 390, 768, 1024, 1440]) {
                await browser.resize(width);
                const modal = await browser.evaluate(`(() => { const modal = document.querySelector('[data-local-payment-modal] .fox-pos-payment-modal') ?? document.querySelector('[data-pos-local] .fox-pos-payment-modal'); const box = modal.getBoundingClientRect(); return { left: box.left, right: box.right, top: box.top, bottom: box.bottom, overflow: modal.scrollWidth - modal.clientWidth }; })()`);
                assert.ok(modal.left >= -1 && modal.right <= width + 1 && modal.top >= -1 && modal.bottom <= 1001 && modal.overflow <= 1, `${locale}/${width}: offline checkout ${JSON.stringify(modal)}`);
            }
            await browser.evaluate(`document.querySelector('[data-local-complete]').click()`);
            await browser.wait(`savedSales().then((sales) => sales.length === 1 && sales[0].receipt_snapshot?.items[0].name.startsWith('Original'))`, 'saved receipt snapshot');
            const transactionReference = await browser.evaluate(`savedSales().then((sales) => sales[0].local_reference)`);
            for (const width of [320, 375, 390, 768, 1024, 1440]) {
                await browser.resize(width);
                const preview = await browser.evaluate(`(() => { const receipt = document.querySelector('[data-local-receipt]'); receipt.scrollIntoView({ block: 'center' }); const box = receipt.getBoundingClientRect(); const workspace = document.querySelector('[data-pos-local] .fox-pos-workspace').getBoundingClientRect(); return { left: box.left, right: box.right, height: box.height, overflow: receipt.scrollWidth - receipt.clientWidth, overlap: workspace.bottom - box.top }; })()`);
                assert.ok(preview.left >= -1 && preview.right <= width + 1 && preview.height <= 801 && preview.overflow <= 1 && preview.overlap <= 1, `${locale}/${width}: receipt overlaps or overflows ${JSON.stringify(preview)}`);
            }
            await browser.resize(390);
            await browser.wait(`document.querySelector('[data-local-receipt]').getBoundingClientRect().height > 0`, 'offline receipt preview');
            assert.ok(await browser.evaluate(`(() => { const logo = document.querySelector('[data-local-receipt] .fox-pos-receipt-logo'); return logo?.complete && logo.naturalWidth > 0; })()`), 'receipt logo must render from the local image cache while offline');
            await writeFile(new URL(`receipt-${locale}-390.png`, artifactDirectory), await browser.screenshot());
            for (const width of [58, 80, 210]) {
                await browser.evaluate(`(() => {
                    const receipt = document.querySelector('[data-local-receipt]');
                    const paper = receipt.querySelector('.fox-pos-receipt-actions select');
                    paper.value = '${width === 210 ? 190 : width}mm'; paper.dispatchEvent(new Event('change', { bubbles: true }));
                    window.addEventListener('beforeprint', () => { globalThis.printedReceipt = document.querySelector('[data-pos-print-root]')?.textContent; }, { once: true });
                })()`);
                const pdf = await browser.pdf(width);
                await writeFile(new URL(`receipt-${locale}-${width}mm.pdf`, artifactDirectory), pdf);
                assert.ok(pdf.length > 8000 && pdf.subarray(0, 4).toString() === '%PDF', 'actual browser PDF must contain rendered content');
                const printed = await browser.evaluate('globalThis.printedReceipt');
                assert.ok(printed.includes('Original cotton shirt') && printed.includes('SHIRT-M-BLUE')
                    && printed.includes('102.60') && printed.includes(transactionReference), `PDF print source must contain saved identity and totals: ${printed}`);
                assert.ok(!printed.includes('INV-'), 'pending receipts cannot invent server invoices');
                await writeFile(new URL(`receipt-${locale}-${width}mm.pdf`, artifactDirectory), pdf);
            }
            assert.equal(await browser.evaluate('savedSales().then((sales) => sales.length)'), 1);
            assert.equal(syncRequests, 0, 'offline printing cannot trigger posting');
            await browser.setOffline(false);
            revision = 2;
            await browser.evaluate(`document.querySelector('[data-local-refresh]').click()`);
            await browser.wait(`!document.querySelector('[data-local-refresh]').disabled`, 'deleted product-image pruning');
            assert.ok(await browser.evaluate(`cachedCatalog().then((catalog) => !Object.hasOwn(catalog.offline_images, location.origin + '/storage/products/product.png')
                && !Object.hasOwn(catalog.offline_images, location.origin + '/storage/products/deleted.png'))`));
            await browser.setOffline(true);
            await browser.navigate(`${origin}/terminal`);
            await browser.wait('globalThis.testReady === true && !navigator.onLine', 'reload with changed catalog');
            await browser.evaluate(`document.querySelector('[data-pos-nav="history"]').click(); document.querySelector('.fox-pos-recent-sale > button').click();`);
            assert.ok((await browser.evaluate(`document.querySelector('[data-local-receipt]').textContent`)).includes('Original cotton shirt'));
            assert.equal(await browser.evaluate('savedSales().then((sales) => sales.length)'), 1);
            assert.equal(privateRequests, 0); assert.equal(imageCookies, 0);
            const cachePaths = await browser.evaluate(`(async () => Promise.all((await caches.keys()).map(async (name) => (await (await caches.open(name)).keys()).map((request) => new URL(request.url).pathname))).then((paths) => paths.flat()))()`);
            assert.ok(!cachePaths.some((path) => /catalog|storage\/products|private|outbox|sync/.test(path)), 'service worker must not cache business or image responses globally');
            await browser.setOffline(false);
            await browser.evaluate(`Object.defineProperty(navigator.storage, 'estimate', { configurable: true, value: async () => ({ quota: 0, usage: 0 }) });
                document.querySelector('[data-local-refresh]').click()`);
            await browser.wait(`!document.querySelector('[data-local-refresh]').disabled`, 'low-storage image fallback');
            assert.ok(await browser.evaluate(`cachedCatalog().then((catalog) => Object.keys(catalog.offline_images).length === 0 && catalog.offline_outbox.registered)`));
            assert.equal(await browser.evaluate('savedSales().then((sales) => sales.length)'), 1, 'image storage pressure must preserve the offline sale');
        } finally {
            if (browser) await browser.close();
            await new Promise((resolve, reject) => server.close((error) => error ? reject(error) : resolve()));
            await removeBrowserProfile(profile);
        }
    });
}
