// #7: удаление пункта чек-листа через интерфейс (режим редактирования чек-листа)
const { open } = require('./lib');
(async () => {
  const [stand, port, task, title] = process.argv.slice(2);
  const { browser, page, base } = await open(stand, port);
  const posts = [];
  page.on('request', r => { if (r.method() === 'POST' && /tasks\.v2/.test(r.url())) posts.push(r.url().replace(base, '').replace('/bitrix/services/main/ajax.php?', '')); });
  await page.goto(`${base}/company/personal/user/1/tasks/task/view/${task}/`, { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(7000);
  const f = page.frames().find(fr => /task\/view/.test(fr.url()) && fr !== page.mainFrame()) || page.mainFrame();
  await f.getByText(title, { exact: true }).first().click();
  await page.waitForTimeout(2500);
  await page.screenshot({ path: `p07-${stand}-ui-edit.png` });
  const all = await Promise.all(page.frames().map(fr => fr.locator('[class*="remove"], [class*="delete"], [class*="--cross"], [class*="trash"]').evaluateAll(n => n.filter(e => e.offsetParent).map(e => e.className))));
  console.log('controls', JSON.stringify(all.flat().slice(0, 30)));
  const frames = page.frames();
  for (const fr of frames) {
    const del = fr.locator('.check-list-widget-item-panel-section.--delete').first();
    if (await del.count() && await del.isVisible()) {
      await del.click();
      console.log('clicked delete in', fr === page.mainFrame() ? 'main' : 'iframe');
      break;
    }
  }
  await page.waitForTimeout(1500);
  await page.screenshot({ path: `p07-${stand}-ui-delete-clicked.png` });
  await page.waitForTimeout(6000); // таймер «Пункт удалится через 5» с отменой
  for (const fr of page.frames()) {
    const save = fr.getByRole('button', { name: 'Сохранить' }).first();
    if (await save.count() && await save.isVisible()) { await save.click(); console.log('clicked save'); break; }
  }
  await page.waitForTimeout(4000);
  await page.screenshot({ path: `p07-${stand}-ui-deleted.png` });
  console.log('POSTs', JSON.stringify(posts));
  await browser.close();
})();
