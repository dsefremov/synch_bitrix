// #6: карточка задачи при tasks_old_form=Y (и ?OLD_FORM=Y) — какой интерфейс комментариев открывается
const { open } = require('./lib');
(async () => {
  const [stand, port, task] = process.argv.slice(2);
  const { browser, page, base } = await open(stand, port);
  for (const [suffix, q] of [['', ''], ['-param', '?OLD_FORM=Y']]) {
    await page.goto(`${base}/company/personal/user/1/tasks/task/view/${task}/${q}`, { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(6000);
    const forum = await page.locator('.feed-com-block, .feed-comments-block, [id^="forum-comments"]').count();
    const chat = await page.locator('.bx-im-message-base__scope, .bx-im-dialog-chat__scope, [class*="bx-im-"]').count();
    console.log(JSON.stringify({ url: page.url(), forumNodes: forum, imNodes: chat }));
    await page.screenshot({ path: `p06-${stand}-old-form${suffix}.png` });
  }
  await browser.close();
})();
