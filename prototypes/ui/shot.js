// node shot.js <stand> <port> <out.png> <path> [waitMs]   — логин admin (пароль из файла стенда), скриншот страницы
const { chromium } = require('/workspace/ci-check/node_modules/playwright');
const fs = require('fs');
(async () => {
  const [stand, port, out, path, wait] = process.argv.slice(2);
  const base = `http://172.30.0.2:${port}`;
  const pass = fs.readFileSync(`/workspace/b24-stands/${stand}/.bx-admin-password`, 'utf8').trim();
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 }, locale: 'ru-RU' });
  await page.goto(base + '/bitrix/admin/', { waitUntil: 'domcontentloaded' });
  await page.fill('input[name="USER_LOGIN"]', 'admin');
  await page.fill('input[name="USER_PASSWORD"]', pass);
  await Promise.all([page.waitForLoadState('networkidle').catch(() => {}), page.keyboard.press('Enter')]);
  await page.waitForTimeout(2000);
  await page.goto(base + path, { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(Number(wait || 4000));
  await page.screenshot({ path: out });
  const text = (await page.innerText('body').catch(() => '')).replace(/\s+/g, ' ');
  console.log(out, '|', page.url(), '|', text.slice(0, 400));
  await browser.close();
})().catch(e => { console.error(e); process.exit(1); });
