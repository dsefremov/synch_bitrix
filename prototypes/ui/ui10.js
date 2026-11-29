// #10: видно ли UF_SYNC_UID в карточке задачи (блок «Пользовательские поля»)
const { open } = require('./lib');
(async () => {
  const [stand, port, task] = process.argv.slice(2);
  const { browser, page, base } = await open(stand, port);
  await page.goto(`${base}/company/personal/user/1/tasks/task/view/${task}/`, { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(7000);
  const f = page.frames().find(fr => /task\/view/.test(fr.url()) && fr !== page.mainFrame()) || page.mainFrame();
  await f.getByText('Пользовательские поля').first().click().catch(e => console.log('uf', e.message));
  await page.waitForTimeout(3000);
  await page.screenshot({ path: `p10-${stand}-card-uf.png` });
  const text = (await Promise.all(page.frames().map(fr => fr.locator('body').innerText().catch(() => '')))).join('\n');
  console.log(JSON.stringify({ guidVisible: /[0-9a-f]{8}-[0-9a-f]{4}-/.test(text), labelVisible: text.includes('GUID синхронизации') }));
  await browser.close();
})();
