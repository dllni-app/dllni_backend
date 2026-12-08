/* Local, read-only restaurant admin smoke test.
 * Supply QA_ADMIN_EMAIL and QA_ADMIN_PASSWORD via the process environment.
 * Screenshots and report are stored locally; no credentials are logged.
 */
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

(async () => {
  const root = process.env.QA_BASE_URL || 'http://127.0.0.1:8000';
  if (!['localhost', '127.0.0.1'].includes(new URL(root).hostname)) {
    throw new Error('Use a local test server only.');
  }
  if (!process.env.QA_ADMIN_EMAIL || !process.env.QA_ADMIN_PASSWORD) {
    throw new Error('Local QA credentials are required.');
  }
  const evidence = path.resolve(__dirname, '../../storage/app/qa/restaurant-dashboard');
  fs.mkdirSync(evidence, { recursive: true });
  const browserPath = process.env.QA_BROWSER_PATH || 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe';
  const browser = await chromium.launch({ headless: true, ...(fs.existsSync(browserPath) ? { executablePath: browserPath } : {}) });
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'ar' });
  const page = await context.newPage();
  const results = [], errors = [];
  let current = 'login';
  page.on('pageerror', err => errors.push({ page: current, message: String(err.message).slice(0, 180) }));
  page.on('response', response => {
    if (response.status() >= 500 && response.url().startsWith(root)) {
      errors.push({ page: current, status: response.status(), path: new URL(response.url()).pathname });
    }
  });
  const resources = [
    ['restaurants', '/admin/restaurants', ['view','edit']],
    ['orders', '/admin/orders', ['view']],
    ['disputes', '/admin/restaurant-disputes/restaurant-order-disputes', ['view']],
    ['products', '/admin/restaurant-products', ['view','edit']],
    ['food-categories', '/admin/restaurant-food-categories', ['create','edit']],
    ['inventory', '/admin/restaurant-inventory-items', ['view']],
    ['offers', '/admin/restaurant-offers', ['view']],
    ['coupons', '/admin/restaurant-promo-codes', ['view']],
    ['owners', '/admin/restaurant-owners', ['create','view','edit']],
  ];

  async function inspect(name, route) {
    current = name;
    try {
      const response = await page.goto(root + route, { waitUntil: 'domcontentloaded', timeout: 25000 });
      await page.locator('main, .fi-main').first().waitFor({ timeout: 15000 });
      const result = await page.evaluate(() => ({
        dir: document.documentElement.dir,
        overflow: document.documentElement.scrollWidth > window.innerWidth + 2,
        title: document.querySelector('h1')?.textContent?.trim() || document.title,
      }));
      const filename = name + '.png';
      await page.screenshot({ path: path.join(evidence, filename), fullPage: false });
      results.push({ name, route, httpStatus: response?.status(), ...result, screenshot: filename });
      if (response?.status() !== 200 || page.url().includes('/admin/login') || result.overflow) process.exitCode = 1;
      return response?.status() === 200 && !page.url().includes('/admin/login');
    } catch (error) {
      results.push({ name, route, error: String(error.message).slice(0, 200) });
      process.exitCode = 1;
      return false;
    }
  }

  try {
    await page.goto(root + '/admin/login', { waitUntil: 'domcontentloaded', timeout: 25000 });
    await page.locator('input[type=email]').fill(process.env.QA_ADMIN_EMAIL);
    await page.locator('input[type=password]').fill(process.env.QA_ADMIN_PASSWORD);
    await page.locator('button[type=submit]').first().click();
    await page.waitForURL(url => !url.pathname.includes('/admin/login'), { timeout: 20000 });
    console.log('Authenticated local admin.');
    const group = process.env.QA_SMOKE_GROUP || 'all';
    if (group === 'all' || group === 'overview') {
      await inspect('overview', '/admin/restaurant-section-hub');
      await inspect('orders-attention', '/admin/orders?tab=attention');
      await inspect('restaurants-enabled', '/admin/restaurants?tab=enabled');
      await inspect('disputes-attention', '/admin/restaurant-disputes/restaurant-order-disputes?tab=attention');
      await inspect('reports', '/admin/restaurant-stats-page');
      await inspect('commission', '/admin/restaurant-financial-settings');
    }
    for (const [name, base, types] of resources) {
      if (group !== 'all' && group !== 'resources' && !group.split(',').includes(name)) continue;
      if (!await inspect(name, base)) continue;
      // Locate an existing record from the rendered Filament table, rather than fabricate data.
      const links = await page.locator('a[href]').evaluateAll(nodes => nodes.map(a => new URL(a.href).pathname));
      const match = links.find(href => href.startsWith(base + '/') && /^\/[^/]+(?:\/edit)?$/.test(href.slice(base.length)) && !href.endsWith('/create'));
      const record = match?.slice(base.length + 1).split('/')[0];
      for (const type of types) {
        if (type === 'create') await inspect(name + '-create', base + '/create');
        else if (record) await inspect(name + '-' + type, base + '/' + record + (type === 'edit' ? '/edit' : ''));
        else results.push({ name: name + '-' + type, skipped: 'No record link in the current local table.' });
      }
    }
  } catch (error) {
    // Do not capture screenshots of a failed login or print the credentials.
    results.push({ name: current, error: current === 'login' ? 'Local seed login did not succeed.' : String(error.message).slice(0, 200) });
    process.exitCode = 1;
  } finally {
    const report = { date: new Date().toISOString(), results, errors };
    fs.writeFileSync(path.join(evidence, 'report-' + (process.env.QA_SMOKE_GROUP || 'all') + '.json'), JSON.stringify(report, null, 2));
    console.log(JSON.stringify({ ...report, evidence }, null, 2));
    if (errors.length) process.exitCode = 1;
    await browser.close();
  }
})().catch(error => { console.error(String(error.message).slice(0, 200)); process.exitCode = 1; });
