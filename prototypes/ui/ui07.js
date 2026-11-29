// #7: чек-лист в карточке V2 — открыть, удалить пункт через интерфейс, сохранить; фиксируем запросы
const { open } = require('./lib');
(async () => {
  const [stand, port, task, mode] = process.argv.slice(2);
  const { browser, page, base } = await open(stand, port);
  const posts = [];
  page.on('request', r => { if (r.method() === 'POST' && /tasks/i.test(r.url())) posts.push(r.url().replace(base, '')); });
  await page.goto(`${base}/company/personal/user/1/tasks/task/view/${task}/`, { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(7000);
  await page.screenshot({ path: `p07-${stand}-card.png` });
  const f = page.frames().find(fr => /task\/view/.test(fr.url()) && fr !== page.mainFrame()) || page.mainFrame();
  if (mode === 'dump') {
    const html = await f.locator('body').innerHTML();
    require('fs').writeFileSync(`logs/p07-${stand}-card.html`, html.replace(/sessid=[0-9a-f]+/g, 'sessid=REDACTED'));
  }
  console.log('POSTs', JSON.stringify(posts));
  await browser.close();
})();
