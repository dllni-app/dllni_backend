/* Read-only local dashboard acceptance. Supply QA_ADMIN_EMAIL / QA_ADMIN_PASSWORD,
 * or explicitly opt into the local development seed account with --local-seed.
 * Screenshots stay under storage/app/qa and may contain local test records.
 */
const { chromium } = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');

(async () => {
    const root = process.env.QA_BASE_URL || 'http://127.0.0.1:8000';
    assert.ok(['localhost', '127.0.0.1'].includes(new URL(root).hostname), 'Local QA only');
    let email = process.env.QA_ADMIN_EMAIL;
    let password = process.env.QA_ADMIN_PASSWORD;
    if ((!email || !password) && process.argv.includes('--local-seed')) {
        const source = fs.readFileSync(path.resolve(__dirname, '../../database/seeders/AdminUserSeeder.php'), 'utf8');
        email = source.match(/'email'\s*=>\s*'([^']+)'/)?.[1];
        password = source.match(/bcrypt\('([^']+)'\)/)?.[1];
    }
    assert.ok(email && password, 'Local QA credentials required');
    const evidence = path.resolve(__dirname, '../../storage/app/qa/worker-proximity');
    fs.mkdirSync(evidence, { recursive: true });
    const browser = await chromium.launch({
        headless: true,
        executablePath: process.env.QA_BROWSER_PATH || 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
    });
    const errors = [];
    const results = [];
    try {
        const context = await browser.newContext({ locale: 'ar', viewport: { width: 1440, height: 900 } });
        const page = await context.newPage();
        page.on('pageerror', error => errors.push(error.message));
        page.on('response', response => {
            if (response.status() >= 500) errors.push(`${response.status()} ${new URL(response.url()).pathname}`);
        });
        await page.goto(root + '/admin/login', { waitUntil: 'domcontentloaded' });
        await page.locator('input[type=email]').fill(email);
        await page.locator('input[type=password]').fill(password);
        await page.locator('button[type=submit]').first().click();
        await page.waitForURL(url => !url.pathname.includes('/login'), { timeout: 20000 });
        for (const [viewport, size] of Object.entries({ desktop: { width: 1440, height: 900 }, mobile: { width: 390, height: 844 } })) {
            await page.setViewportSize(size);
            for (const [name, route] of [['observations', '/admin/worker-compliance-cases'], ['workers', '/admin/workers']]) {
                const response = await page.goto(root + route, { waitUntil: 'domcontentloaded' });
                assert.equal(response.status(), 200);
                assert.ok(!page.url().includes('/login'));
                await page.locator('.fi-ta').first().waitFor({ state: 'visible' });
                await page.waitForTimeout(500);
                const result = await page.evaluate(() => ({
                    rtl: document.documentElement.dir === 'rtl',
                    bodyOverflow: document.documentElement.scrollWidth > window.innerWidth + 2,
                    gpsDots: document.querySelectorAll('[data-gps-status]').length,
                    gpsStates: [...document.querySelectorAll('[data-gps-status]')].reduce((counts, el) => {
                        counts[el.dataset.gpsStatus] = (counts[el.dataset.gpsStatus] || 0) + 1;
                        return counts;
                    }, {}),
                    tableRows: document.querySelectorAll('.fi-ta tbody tr').length,
                    stats: document.querySelectorAll('.fi-wi-stats-overview').length,
                    sampleColumn: [...document.querySelectorAll('.fi-ta th')].some(el => /عدد العينات|Sample count/i.test(el.innerText)),
                    durationColumn: [...document.querySelectorAll('.fi-ta th')].some(el => /مدة التواجد المرصودة|Observed duration/i.test(el.innerText)),
                    customerColumn: [...document.querySelectorAll('.fi-ta th')].some(el => /العميل القريب|Nearby customer/i.test(el.innerText)),
                    bookingReferenceColumn: [...document.querySelectorAll('.fi-ta th')].some(el => /مرجع الحجز السابق|Historical booking reference/i.test(el.innerText)),
                }));
                assert.equal(result.bodyOverflow, false, `${name} overflows ${viewport}`);
                if (name === 'observations') {
                    assert.equal(result.stats, 0);
                    assert.equal(result.sampleColumn, false);
                    assert.equal(result.customerColumn, true);
                    assert.equal(result.bookingReferenceColumn, false);
                    if (result.tableRows > 0) assert.equal(result.durationColumn, true);
                }
                if (name === 'workers' && result.tableRows > 0) {
                    assert.ok(result.gpsDots > 0, 'No GPS indicators in the seeded worker workspace');
                }
                await page.screenshot({ path: path.join(evidence, `${viewport}-${name}.png`) });
                results.push({ viewport, name, ...result });
            }
        }
    } finally {
        await browser.close();
        fs.writeFileSync(path.join(evidence, 'report.json'), JSON.stringify({ results, errors }, null, 2));
        console.log(JSON.stringify({ results, errors, evidence }, null, 2));
    }
    assert.deepEqual(errors, []);
})().catch(error => { console.error(error.message); process.exitCode = 1; });
