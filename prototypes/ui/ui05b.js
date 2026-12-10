// #5 через интерфейс: отправить, изменить (стрелка вверх), удалить (контекстное меню) комментарий в чате задачи
const { open } = require('./lib');
(async () => {
  const [stand, port, taskId] = process.argv.slice(2);
  const { browser, page, base } = await open(stand, port);
  await page.goto(`${base}/company/personal/user/1/tasks/task/view/${taskId}/`, { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(7000);
  const box = page.locator('textarea').last();
  await box.click();
  await box.fill('UI-комментарий из браузера');
  await page.keyboard.press('Enter');
  await page.waitForTimeout(3000);
  await page.screenshot({ path: `p05-${stand}-ui-sent.png` });
  // правка: стрелка вверх в пустом поле открывает редактирование последнего своего сообщения
  await box.click();
  await page.keyboard.press('ArrowUp');
  await page.waitForTimeout(800);
  await box.fill('UI-комментарий из браузера (изменён)');
  await page.keyboard.press('Enter');
  await page.waitForTimeout(3000);
  await page.screenshot({ path: `p05-${stand}-ui-edited.png` });
  // удаление: контекстное меню сообщения
  const msg = page.getByText('UI-комментарий из браузера (изменён)').last();
  await msg.click({ button: 'right' });
  await page.waitForTimeout(800);
  await page.screenshot({ path: `p05-${stand}-ui-menu.png` });
  const del = page.getByText('Удалить', { exact: true }).last();
  if (await del.count()) {
    await del.click();
    await page.waitForTimeout(1000);
    const confirm = page.getByRole('button', { name: /Удалить/ }).last();
    if (await confirm.count()) { await confirm.click().catch(() => {}); }
    await page.waitForTimeout(3000);
  } else { console.log('no delete item'); }
  await page.screenshot({ path: `p05-${stand}-ui-deleted.png` });
  await browser.close();
})().catch(e => { console.error(e); process.exit(1); });
