import { expect, test } from '@playwright/test';

test('all settings accordions start closed and keep the selected group on refresh', async ({ page }) => {
  await page.route('**/apibo/auth/browser/refresh?*', route => route.fulfill({ json: { access_token: 'a'.repeat(43), expires_at: '2099-01-01T00:00:00Z', token_type: 'Bearer' } }));
  await page.route('**/apibo/auth/me?*', route => route.fulfill({ json: { id: 1, context: 'bo' } }));
  await page.route('**/apiopen/project', route => route.fulfill({ json: { data: { name: 'QA' } } }));
  await page.route('**/apibo/settings?*', route => route.fulfill({ json: { data: ['auth', 'mails'].map(group => ({ key: group + '.name', group, label: group, type: 'string', required: false, secret: false, configured: true, value: 'test', description: null })) } }));
  await page.goto('http://localhost:4173/settings');
  const groups = page.locator('details.module-group');
  await expect(groups).toHaveCount(2);
  await expect(page.locator('details.module-group[open]')).toHaveCount(0);
  await groups.nth(0).locator('summary').click();
  await expect(groups.nth(0)).toHaveAttribute('open', '');
  await groups.nth(1).locator('summary').click();
  await expect(groups.nth(0)).not.toHaveAttribute('open', '');
  await expect(groups.nth(1)).toHaveAttribute('open', '');
  await page.getByRole('button', { name: /Actualiser|Refresh/ }).click();
  await expect(groups.nth(1)).toHaveAttribute('open', '');
  await expect(page.locator('[data-settings-panel]')).toHaveCount(0);
});
