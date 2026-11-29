import { browser } from 'k6/browser';
import { check } from 'k6';

export const options = {
    scenarios: {
        admin_ui: {
            executor: 'shared-iterations',
            iterations: 1,
            options: { browser: { type: 'chromium' } },
            vus: 1,
        },
    },
};

const baseUrl = __ENV.APP_URL || 'http://127.0.0.1:8000';
const outputDirectory = __ENV.SCREENSHOT_DIR;

export default async function () {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });

    try {
        await page.goto(`${baseUrl}/admin/login`, { waitUntil: 'networkidle' });
        await page.locator('input[type="email"]').fill(__ENV.ADMIN_EMAIL);
        await page.locator('input[type="password"]').fill(__ENV.ADMIN_PASSWORD);
        await Promise.all([
            page.waitForNavigation({ waitUntil: 'networkidle' }),
            page.locator('.fi-simple-main button[type="submit"]').click(),
        ]);

        check(page, {
            'admin login succeeded': () => !page.url().includes('/login'),
        });

        await capture(page, '/admin/payment-methods/01a2022e-8df3-702a-872a-654374e3efcd', 'payment-method-ar-light.png');
        await capture(page, '/admin/products/first-product', 'product-view-ar-light.png');
        await capture(page, '/admin/sales-invoices/30ccb4c7-3813-56ba-a1a5-f9f4e9bceaf0', 'sales-invoice-ar-light.png');
        await capture(page, '/admin/products', 'products-table-ar-light.png');

        await page.goto(`${baseUrl}/admin/products/create`, { waitUntil: 'networkidle' });
        const combobox = page.locator('.fi-select-input-btn').first();
        if (await combobox.isVisible()) {
            await combobox.click();
            await page.screenshot({ path: `${outputDirectory}/product-create-open-select-ar-light.png`, fullPage: false });
        }

        await page.evaluate(() => document.documentElement.classList.add('dark'));
        await page.screenshot({ path: `${outputDirectory}/product-create-open-select-ar-dark.png`, fullPage: false });

        await page.setViewportSize({ width: 390, height: 844 });
        await capture(page, '/admin/payment-methods/01a2022e-8df3-702a-872a-654374e3efcd', 'payment-method-ar-mobile.png', false);

        await page.setViewportSize({ width: 1440, height: 1000 });
        await Promise.all([
            page.waitForNavigation({ waitUntil: 'load' }),
            page.locator('button[lang="en"]').click(),
        ]);
        await capture(page, '/admin/payment-methods/01a2022e-8df3-702a-872a-654374e3efcd', 'payment-method-en-light.png');
    } finally {
        await page.close();
    }
}

async function capture(page, path, filename, fullPage = true) {
    await page.goto(`${baseUrl}${path}`, { waitUntil: 'networkidle' });
    await page.screenshot({ path: `${outputDirectory}/${filename}`, fullPage });
}
