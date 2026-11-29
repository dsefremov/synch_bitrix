// #9: как чат задачи показывает сообщения с чужим автором и прошлой датой
const { open } = require('./lib');
(async () => {
  const [stand, port, task] = process.argv.slice(2);
  const { browser, page, base } = await open(stand, port);
  await page.goto(`${base}/company/personal/user/1/tasks/task/view/${task}/`, { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(8000);
  await page.screenshot({ path: `p09-${stand}-chat.png` });
  await browser.close();
})();
