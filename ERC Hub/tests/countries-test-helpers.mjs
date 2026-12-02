export async function selectCountryView(page, view) {
  const tab = page.locator(`[data-country-view="${view}"]`);
  if (!await tab.isVisible()) {
    const section = ['mine', 'all'].includes(view) ? 'countries' : 'manage';
    await page.locator(`[data-country-section="${section}"]`).click();
  }
  await tab.click();
  await page.waitForFunction((selected) => document.querySelector(`[data-country-view="${selected}"]`)?.getAttribute('aria-selected') === 'true', view);
}
