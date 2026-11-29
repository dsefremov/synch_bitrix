// #8: восстановление задачи из корзины через интерфейс
const { open } = require('./lib');
(async () => {
  const [stand, port, title] = process.argv.slice(2);
  const { browser, page, base } = await open(stand, port);
  const posts = [];
  page.on('request', r => { if (r.method() === 'POST') posts.push(r.url().replace(base, '')); });
  await page.goto(`${base}/company/personal/user/1/tasks/recyclebin/`, { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(5000);
  await page.getByText('Решу позже', { exact: false }).first().click({ timeout: 3000 }).catch(() => {});
  await page.waitForTimeout(1500);
  await page.screenshot({ path: `p08-${stand}-recyclebin.png` });
  const row = page.locator('tr.main-grid-row').filter({ hasText: title }).first();
  console.log('rows', await row.count());
  await row.locator('.main-grid-row-action-button').first().click({ timeout: 5000 }).catch(e => console.log('menu', e.message));
  await page.waitForTimeout(1000);
  await page.screenshot({ path: `p08-${stand}-recyclebin-menu.png` });
  await page.locator('.menu-popup-item').filter({ hasText: 'Восстановить' }).first().click({ timeout: 5000 }).catch(e => console.log('restore', e.message));
  await page.waitForTimeout(4000);
  await page.screenshot({ path: `p08-${stand}-restored.png` });
  console.log('POSTs', JSON.stringify(posts.filter(u => /recyclebin|tasks/i.test(u))));
  await browser.close();
})();
