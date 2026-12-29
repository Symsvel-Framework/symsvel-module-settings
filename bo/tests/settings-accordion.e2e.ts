import { expect, test } from '@playwright/test';

test('all settings accordions start closed and keep the selected group on refresh', async ({ page }) => {
  await page.route('**/apibo/auth/browser/refresh?*', route => route.fulfill({ json: { access_token: 'a'.repeat(43), expires_at: '2099-01-01T00:00:00Z', token_type: 'Bearer' } }));
  await page.route('**/apibo/auth/me?*', route => route.fulfill({ json: { id: 1, context: 'bo' } }));
  await page.route('**/apiopen/project', route => route.fulfill({ json: { data: { name: 'QA' } } }));
  await page.route('**/apibo/settings?*', route => route.fulfill({ json: { data: ['auth', 'mails'].map(group => ({ key: group + '.name', group, label: group, type: 'string', required: false, secret: false, configured: true, value: 'test', description: null })) } }));
  await page.goto('http://localhost:4173/settings');
  const groups = page.locator('details.module-group');
  await expect(groups).toHaveCount(2);
  await expect(page.locator('.settings .bo-panel')).toHaveCSS('border-radius', '6px');
  await expect(page.locator('details.module-group[open]')).toHaveCount(0);
  await groups.nth(0).locator('summary').click();
  await expect(groups.nth(0)).toHaveAttribute('open', '');
  await expect(groups.nth(0).locator('input')).toHaveCSS('min-height', '44px');
  await expect(groups.nth(0).locator('input')).toHaveCSS('border-radius', '4px');
  await groups.nth(1).locator('summary').click();
  await expect(groups.nth(0)).not.toHaveAttribute('open', '');
  await expect(groups.nth(1)).toHaveAttribute('open', '');
  await page.getByRole('button', { name: /Actualiser|Refresh/ }).click();
  await expect(groups.nth(1)).toHaveAttribute('open', '');
  await expect(page.locator('[data-settings-panel]')).toHaveCount(0);
});


test('maintenance is isolated and only its block remains until recovery', async ({ page }) => {
  let active = false;
  const state = () => ({ maintenance: active, ...(active ? { maintenance_mode: 'functional' } : {}) });
  const settings = () => [
    { key: 'settings.maintenance', group: 'maintenance', label: 'Maintenance mode', type: 'boolean', required: true, secret: false, configured: true, value: active ? '1' : '0', description: null },
    { key: 'mails.sender', group: 'general', label: 'Sender', type: 'string', required: false, secret: false, configured: true, value: 'test', description: null }
  ];
  await page.route('**/api/health', route => route.fulfill({ json: { ...state(), data: { status: 'ok' } } }));
  await page.route('**/apibo/auth/browser/refresh?*', route => route.fulfill({ json: { ...state(), access_token: 'a'.repeat(43), expires_at: '2099-01-01T00:00:00Z', token_type: 'Bearer' } }));
  await page.route('**/apibo/auth/me?*', route => route.fulfill({ json: { ...state(), id: 1, context: 'bo' } }));
  await page.route('**/apiopen/project', route => route.fulfill({ json: { data: { name: 'QA' } } }));
  await page.route('**/apibo/settings?*', route => route.fulfill({ json: { ...state(), data: active ? settings().slice(0, 1) : settings() } }));
  await page.route('**/apibo/settings/settings.maintenance?*', async route => {
    active = route.request().postDataJSON().value === true;
    await route.fulfill({ json: { ...state(), status: 'updated' } });
  });
  await page.goto('http://localhost:4173/settings');
  const groups = page.locator('details.module-group');
  await expect(groups).toHaveCount(2);
  const maintenance = groups.filter({ has: page.locator('summary').filter({ hasText: /^Maintenance\s*1$/ }) });
  await maintenance.locator('summary').click();
  await maintenance.locator('[aria-haspopup="listbox"]').click();
  await maintenance.getByRole('option', { name: /^(Enabled|Activé)$/ }).click();
  await maintenance.getByRole('button', { name: /^(Save|Enregistrer)$/ }).click();
  await expect(groups).toHaveCount(1);
  await expect(maintenance).toHaveAttribute('open', '');
  await maintenance.locator('[aria-haspopup="listbox"]').click();
  await maintenance.getByRole('option', { name: /^(Disabled|Désactivé)$/ }).click();
  await maintenance.getByRole('button', { name: /^(Save|Enregistrer)$/ }).click();
  await expect(groups).toHaveCount(2);
  await expect(maintenance).toHaveAttribute('open', '');
});
