// #12: живая лента после создания зеркальных пользователей (запись «Добавлен новый сотрудник»)
const { open } = require('./lib');
(async () => {
  const [stand, port] = process.argv.slice(2);
  const { browser, page, base } = await open(stand, port);
  await page.goto(`${base}/stream/`, { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(6000);
  await page.getByText('Решу позже', { exact: false }).first().click({ timeout: 2000 }).catch(() => {});
  await page.waitForTimeout(1000);
  await page.screenshot({ path: `p12-${stand}-feed.png` });
  await page.goto(`${base}/company/`, { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(6000);
  await page.screenshot({ path: `p12-${stand}-employees.png` });
  await browser.close();
})();
