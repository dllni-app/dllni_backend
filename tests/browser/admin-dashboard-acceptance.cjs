/* Read-only authenticated acceptance for the local admin dashboard.
 * Supply QA_ADMIN_EMAIL / QA_ADMIN_PASSWORD in the process environment.
 * Optional QA_VIEWPORT=desktop|tablet|mobile; QA_BASE_URL=local URL.
 * Screenshots contain local test records and are saved under storage/app/qa.
 */
const { chromium } = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');

const sizes = { desktop: { width: 1440, height: 900 }, tablet: { width: 768, height: 1024 }, mobile: { width: 390, height: 844 } };
const routes = [
    ['home', '/admin'],
    ['restaurants', '/admin/restaurant-section-hub'],
    ['restaurant-list', '/admin/restaurants', true],
    ['restaurant-orders', '/admin/orders', true],
    ['restaurant-catalog', '/admin/restaurant-products', true],
    ['restaurant-disputes', '/admin/restaurant-disputes/restaurant-order-disputes', true],
    ['supermarket', '/admin/supermarket-section-hub'],
    ['stores', '/admin/sm-stores', true],
    ['supermarket-orders', '/admin/sm-orders', true],
    ['master-products', '/admin/master-products', true],
    ['supermarket-disputes', '/admin/sm-order-disputes', true],
    ['cleaning', '/admin/cleaning-overview'],
    ['cleaning-bookings', '/admin/cleaning-operations/cleaning-bookings', true],
    ['workers', '/admin/workers', true],
    ['cleaning-catalog', '/admin/cleaning-catalog'],
    ['cleaning-materials', '/admin/cleaning-materials'],
    ['cleaning-finance', '/admin/cleaning-financial-report'],
    ['delivery', '/admin/delivery-operations-hub'],
    ['delivery-orders', '/admin/delivery-orders', true],
    ['delivery-companies', '/admin/delivery-companies', true],
    ['delivery-drivers', '/admin/delivery-drivers', true],
    ['delivery-disputes', '/admin/delivery-disputes', true],
    ['finance-payments', '/admin/platform-financial-operations?focus=payments'],
    ['finance-merchants', '/admin/platform-financial-operations?focus=merchants'],
    ['finance-delivery', '/admin/platform-financial-operations?focus=delivery'],
    ['support', '/admin/support-cases', true],
    ['alerts', '/admin/system-alerts', true],
    ['system-managers', '/admin/system-users'],
    ['roles', '/admin/roles'],
    ['settings', '/admin/financial-settings'],
];

(async () => {
    const root = process.env.QA_BASE_URL || 'http://127.0.0.1:8000';
    if (!['localhost', '127.0.0.1'].includes(new URL(root).hostname)) throw new Error('Local test server required');
    const { QA_ADMIN_EMAIL: email, QA_ADMIN_PASSWORD: password } = process.env;
    if (!email || !password) throw new Error('Local QA credentials are required');
    const mode = process.env.QA_VIEWPORT || 'desktop';
    const viewport = sizes[mode];
    if (!viewport) throw new Error('Unknown viewport');
    const evidence = path.resolve(__dirname, '../../storage/app/qa/admin-dashboard-acceptance', mode);
    fs.mkdirSync(evidence, { recursive: true });
    const browserPath = process.env.QA_BROWSER_PATH || 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe';
    const browser = await chromium.launch({ headless: true, ...(fs.existsSync(browserPath) ? { executablePath: browserPath } : {}) });
    const context = await browser.newContext({ viewport, locale: 'ar' });
    const page = await context.newPage();
    const results = [], errors = [], interactions = [], skippedDetails = [];
    let current = 'login';
    page.on('pageerror', error => errors.push({ page: current, kind: 'javascript', message: error.message.slice(0, 220) }));
    page.on('response', response => {
        if (response.status() >= 500 && response.url().startsWith(root)) errors.push({ page: current, status: response.status(), path: new URL(response.url()).pathname });
    });
    async function layout() {
        return page.evaluate(() => {
            const title = document.querySelector('h1')?.textContent?.trim() || '';
            const width = document.documentElement.scrollWidth;
            return { dir: document.documentElement.dir, lang: document.documentElement.lang, title, viewport: innerWidth, documentWidth: width, overflow: width > innerWidth + 2 };
        });
    }
    async function inspect(name, route, via = null) {
        current = name;
        try {
            const start = Date.now();
            const response = via
                ? await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 15000 }), via.click()]).then(([r]) => r)
                : await page.goto(root + route, { waitUntil: 'domcontentloaded', timeout: 20000 });
            await page.locator('main, .fi-main').first().waitFor({ timeout: 10000 });
            await page.waitForFunction(() => Boolean(window.Alpine && window.Livewire), { timeout: 10000 });
            await page.waitForTimeout(150);
            const metrics = await layout();
            const screenshot = name + '.png';
            await page.screenshot({ path: path.join(evidence, screenshot), timeout: 10000, animations: 'disabled' });
            const status = response?.status() || 200;
            const actual = new URL(page.url()).pathname;
            const ok = status === 200 && !actual.endsWith('/login') && metrics.dir === 'rtl' && metrics.lang.startsWith('ar') && !metrics.overflow && !!metrics.title;
            const result = { name, route, status, actual, ...metrics, elapsedMs: Date.now() - start, screenshot, ok };
            results.push(result);
            console.log(JSON.stringify({ name, status, actual, overflow: metrics.overflow, elapsedMs: result.elapsedMs, ok }));
            return ok;
        } catch (error) {
            results.push({ name, route, ok: false, error: String(error.message).slice(0, 250) });
            console.log(JSON.stringify(results.at(-1)));
            return false;
        }
    }
    async function check(name, fn) {
        current = name;
        try { await fn(); interactions.push({ name, ok: true }); }
        catch (error) { interactions.push({ name, ok: false, error: String(error.message).slice(0, 250) }); }
        console.log(JSON.stringify(interactions.at(-1)));
    }
    async function sidebarGroup(name) {
        return page.locator('.fi-sidebar-group').filter({ has: page.locator('.fi-sidebar-group-label', { hasText: name }) }).first();
    }
    try {
        await page.goto(root + '/admin/login?lang=ar', { waitUntil: 'domcontentloaded' });
        await page.locator('input[type=email]').fill(email);
        await page.locator('input[type=password]').fill(password);
        await page.locator('button[type=submit]').first().click();
        await page.waitForURL(url => !url.pathname.endsWith('/login'), { timeout: 15000 });
        await inspect('home', '/admin?lang=ar');
        if (mode === 'desktop') {
            await check('native-sidebar-defaults-and-persistence', async () => {
                const buttons = page.locator('.fi-sidebar-group-collapse-btn');
                assert.ok(await buttons.count() >= 7, 'Expected operational and admin groups');
                const expanded = await buttons.evaluateAll(nodes => nodes.map(node => node.getAttribute('aria-expanded')));
                assert.ok(expanded.every(value => value === 'false'), 'New session should collapse non-home groups: ' + expanded.join(','));
                const group = await sidebarGroup('المطاعم');
                const button = group.locator('.fi-sidebar-group-collapse-btn');
                await button.click();
                await page.waitForFunction(() => [...document.querySelectorAll('.fi-sidebar-group-collapse-btn')].some(node => node.getAttribute('aria-expanded') === 'true'));
                assert.equal(await button.getAttribute('aria-expanded'), 'true');
                await page.reload({waitUntil:'domcontentloaded'});
                await page.waitForFunction(() => Boolean(window.Alpine?.store('sidebar')));
                assert.equal(await button.getAttribute('aria-expanded'), 'true');
                await group.locator('a[href$="/admin/restaurant-section-hub"]').click();
                await page.waitForURL(url => url.pathname === '/admin/restaurant-section-hub');
                await page.goto(root + '/admin', {waitUntil:'domcontentloaded'});
            });
        } else {
            await check('responsive-sidebar-navigation', async () => {
                const opener = page.locator('button[aria-controls="fi-main-sidebar"]').filter({visible:true}).first();
                await opener.click();
                const group = await sidebarGroup('المطاعم');
                const button = group.locator('.fi-sidebar-group-collapse-btn');
                await button.click();
                await group.locator('a[href$="/admin/restaurant-section-hub"]').click();
                await page.waitForURL(url => url.pathname === '/admin/restaurant-section-hub');
                await page.waitForFunction(() => !window.Alpine.store('sidebar').isOpenMobile);
            });
        }
        const selected = mode === 'tablet'
            ? routes.filter(([name]) => ['restaurants','supermarket','cleaning','delivery','finance-delivery','restaurant-orders','delivery-orders','workers'].includes(name))
            : routes.slice(1);
        for (const [name, route, detail] of selected) {
            if (!await inspect(name, route) || !detail) continue;
            const detailPath = await page.evaluate(base => {
                const pattern = new RegExp('^' + base.replace(/[.*+?^$\x7b\x7d()|[\]\\]/g, '\\$&') + '/[^/]+$');
                return [...document.querySelectorAll('.fi-ta a[href], .fi-main a[href]')]
                    .map(a => new URL(a.href, location.href))
                    .find(u => u.origin === location.origin && pattern.test(u.pathname) && !u.pathname.endsWith('/create'))?.pathname || null;
            }, route);
            if (detailPath) await inspect(name + '-detail', detailPath);
            else skippedDetails.push({ name, reason: 'No linked detail record in current local data / selected list' });
        }
        await check('financial-view-switching', async () => {
            await page.goto(root + '/admin/platform-financial-operations?focus=payments',{waitUntil:'domcontentloaded'});
            const merchant = page.getByRole('button',{name:'مالية المطاعم والسوبرماركت',exact:true});
            await merchant.click();
            await page.getByText('إعداد العمولة الحالي للطلبات الجديدة',{exact:false}).first().waitFor({state:'visible',timeout:10000}).catch(async () => {
                assert.ok(await page.getByText('عمولة المنصة',{exact:true}).count() > 0);
            });
            await page.getByRole('button',{name:'حسابات التوصيل',exact:true}).click();
            await page.locator('#delivery-finance-currency').waitFor({state:'visible',timeout:10000});
            assert.equal(await page.getByText('مطابقة معاملات شام كاش',{exact:true}).count(),0);
            await page.getByRole('button',{name:'المدفوعات والاستردادات',exact:true}).click();
            await page.getByText('مدفوعات العملاء',{exact:true}).first().waitFor({state:'visible',timeout:10000});
            assert.equal(await page.locator('#delivery-finance-currency').count(),0);
        });
        await check('disabled-neighborhood-and-coverage', async () => {
            for (const route of ['/admin/cleaning-neighborhoods','/admin/cleaning-neighborhoods/create']) {
                const response = await page.goto(root+route,{waitUntil:'domcontentloaded'});
                assert.equal(response.status(),403);
            }
            const response = await page.goto(root+'/admin/geographic-coverage',{waitUntil:'domcontentloaded'});
            assert.equal(response.status(),404);
        });
    } finally {
        const report = { viewport: mode, size: viewport, date: new Date().toISOString(), results, interactions, errors, skippedDetails };
        fs.writeFileSync(path.join(evidence, 'report.json'), JSON.stringify(report,null,2));
        console.log(JSON.stringify({ viewport: mode, passed: results.filter(r=>r.ok).length, failed: results.filter(r=>!r.ok).length, interactions, errors, skippedDetails, evidence },null,2));
        if (results.some(r=>!r.ok) || interactions.some(r=>!r.ok) || errors.length) process.exitCode = 1;
        await browser.close();
    }
})().catch(error=>{console.error(error.message);process.exitCode=1;});
