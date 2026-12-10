const { chromium } = require('/workspace/ci-check/node_modules/playwright');
const fs = require('fs');
exports.open = async (stand, port) => {
  const base = `http://172.30.0.2:${port}`;
  const pass = fs.readFileSync(`/workspace/b24-stands/${stand}/.bx-admin-password`, 'utf8').trim();
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'ru-RU' });
  const page = await ctx.newPage();
  await page.goto(base + '/bitrix/admin/', { waitUntil: 'domcontentloaded' });
  await page.fill('input[name="USER_LOGIN"]', 'admin');
  await page.fill('input[name="USER_PASSWORD"]', pass);
  await Promise.all([page.waitForLoadState('networkidle').catch(() => {}), page.keyboard.press('Enter')]);
  await page.waitForTimeout(1500);
  return { browser, page, base };
};
