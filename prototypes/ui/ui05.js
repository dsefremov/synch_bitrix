// #5 через интерфейс: открыть карточку задачи, написать комментарий в чат задачи
const { open } = require('./lib');
(async () => {
  const [stand, port, taskId] = process.argv.slice(2);
  const { browser, page, base } = await open(stand, port);
  await page.goto(`${base}/company/personal/user/1/tasks/task/view/${taskId}/`, { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(8000);
  await page.screenshot({ path: `p05-${stand}-task-card.png` });
  const frames = page.frames().map(f => f.url());
  console.log('frames', frames);
  for (const f of page.frames()) {
    const n = await f.locator('textarea').count().catch(() => 0);
    const ce = await f.locator('[contenteditable="true"]').count().catch(() => 0);
    console.log(f.url().slice(0, 100), 'textarea', n, 'contenteditable', ce);
  }
  await browser.close();
})().catch(e => { console.error(e); process.exit(1); });
