// #6: попытка оставить комментарий в старой форме (?OLD_FORM=Y)
const { open } = require('./lib');
(async () => {
  const [stand, port, task] = process.argv.slice(2);
  const { browser, page, base } = await open(stand, port);
  const posts = [];
  page.on('request', r => { if (r.method() === 'POST') posts.push(r.url().replace(base, '')); });
  await page.goto(`${base}/company/personal/user/1/tasks/task/view/${task}/?OLD_FORM=Y`, { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(5000);
  const f = page.frames().find(fr => /task\/view/.test(fr.url()) && fr !== page.mainFrame()) || page.mainFrame();
  console.log('frame', f.url().replace(base, ''));
  await f.getByText('Комментарии', { exact: false }).first().click().catch(e => console.log('tab', e.message));
  await page.waitForTimeout(2000);
  const links = await f.locator('a, span, button').filter({ hasText: /комментар/i }).allInnerTexts();
  console.log('links', JSON.stringify(links.slice(0, 15)));
  const add = f.locator('a, span, button').filter({ hasText: /Добавить комментарий|Комментировать/i }).first();
  if (await add.count()) {
    await add.click();
    await page.waitForTimeout(2500);
    const frame = f.frameLocator('iframe.bx-editor-iframe').first();
    await frame.locator('body').click();
    await page.keyboard.type('p06 комментарий из старой формы');
    await page.waitForTimeout(500);
    await page.screenshot({ path: `p06-${stand}-old-form-typing.png` });
    const send = f.locator('button, a, span').filter({ hasText: /^Отправить$/ }).first();
    await send.click().catch(e => console.log('send', e.message));
    await page.waitForTimeout(5000);
  } else {
    console.log('no add-comment control');
  }
  await page.screenshot({ path: `p06-${stand}-old-form-after.png` });
  console.log('POSTs', JSON.stringify([...new Set(posts)].filter(u => !/pull|analytics|counter/i.test(u))));
  await browser.close();
})();
