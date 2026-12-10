// #7: через интерфейс карточки V2 добавить пункт чек-листа, затем удалить его
const { open } = require('./lib');
(async () => {
  const [stand, port, task] = process.argv.slice(2);
  const { browser, page, base } = await open(stand, port);
  const posts = [];
  page.on('request', r => { if (r.method() === 'POST' && /tasks\.v2/.test(r.url())) posts.push(r.url().replace(base, '').replace('/bitrix/services/main/ajax.php?', '')); });
  await page.goto(`${base}/company/personal/user/1/tasks/task/view/${task}/`, { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(7000);
  const f = page.frames().find(fr => /task\/view/.test(fr.url()) && fr !== page.mainFrame()) || page.mainFrame();
  await f.getByText('Добавить пункт').first().click();
  await page.waitForTimeout(1500);
  await page.keyboard.type('UI пункт p07');
  await page.keyboard.press('Enter');
  await page.waitForTimeout(1500);
  await page.keyboard.press('Escape');
  await page.mouse.click(300, 200); // клик вне чек-листа — сохранение
  await page.waitForTimeout(4000);
  await page.screenshot({ path: `p07-${stand}-ui-added.png` });
  console.log('after add POSTs', JSON.stringify(posts));
  const row = f.locator('.check-list-widget-child-item-base').filter({ hasText: 'UI пункт p07' }).first();
  if (await row.count()) {
    await row.hover();
    await page.waitForTimeout(800);
    const html = await row.locator('xpath=..').innerHTML();
    require('fs').writeFileSync(`logs/p07-${stand}-row.html`, html);
    const del = row.locator('xpath=..').locator('[class*="remove"], [class*="delete"], [class*="--cross"], [class*="close"]').first();
    console.log('delete controls', await row.locator('xpath=..').locator('[class*="remove"], [class*="delete"], [class*="--cross"], [class*="close"]').count());
    if (await del.count()) {
      await del.click({ force: true });
      await page.waitForTimeout(1500);
      await page.mouse.click(300, 200);
      await page.waitForTimeout(4000);
    }
  } else {
    console.log('row not found');
  }
  await page.screenshot({ path: `p07-${stand}-ui-deleted.png` });
  console.log('all POSTs', JSON.stringify(posts));
  await browser.close();
})();
