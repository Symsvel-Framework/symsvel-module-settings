import { boAlerts } from './navigation';
import { describe, expect, it } from 'vitest';
import { moduleId } from './index';
import { applySavedSetting, groupSettings, settingsByModule, settingsCopy, localizeSetting, settingsModuleTitle, MAINTENANCE_GROUP } from './presentation';

describe('settings BO assembled', () => {
  it('keeps other drafts untouched and does not expose saved secrets', () => {
    const secret = {
      key: 'mails.password', group: 'mails', label: 'Password', type: 'string' as const,
      required: false, secret: true, configured: false, value: null, description: null
    };
    expect(applySavedSetting(secret, 'my-secret')).toMatchObject({
      configured: true, value: null
    });
    expect(applySavedSetting(secret, 'my-secret')).not.toHaveProperty('value', 'my-secret');
    const regular = { ...secret, secret: false, value: 'old' };
    expect(applySavedSetting(regular, 'new')).toMatchObject({ value: 'new', configured: true });
    expect(applySavedSetting(regular, '')).toMatchObject({ value: null, configured: false });
  });
  it('keeps the module identifier', () => expect(moduleId).toBe('settings'));
  it('localizes messages without embedding strings in Svelte', () => {
    expect(settingsCopy('fr-FR').save).toBe('Enregistrer');
    expect(settingsCopy('en-US').save).toBe('Save');
    expect(settingsCopy('es-ES').save).toBe('Save');
  });
  it('groups by declared group and retains null values', () => {
    const grouped = groupSettings([
      { key: 'mails.sender_name', group: 'mail', label: 'Sender', type: 'string', required: false, secret: false, configured: false, value: null, description: null },
      { key: 'auth.bo_reset_url', group: 'authentication', label: 'Reset', type: 'url', required: false, secret: false, configured: true, value: 'https://bo.test', description: null }
    ]);
    expect(Object.keys(grouped)).toEqual(['authentication', 'mail']);
    expect(grouped.mail[0].value).toBeNull();
  });
  it('groups the accordion by owning module instead of presentation category', () => {
    const grouped = settingsByModule([
      { key: 'auth.a', group: 'general', label: 'A', type: 'string', required: false, secret: false, configured: false, value: null, description: null },
      { key: 'auth.b', group: 'advanced', label: 'B', type: 'string', required: false, secret: false, configured: false, value: null, description: null },
      { key: 'mails.sender', group: 'general', label: 'Sender', type: 'string', required: false, secret: false, configured: false, value: null, description: null }
    ]);
    expect(Object.keys(grouped)).toEqual(['auth', 'mails']);
    expect(grouped.auth.map((s) => s.key).sort()).toEqual(['auth.a', 'auth.b']);
    expect(grouped.mails.map((s) => s.key)).toEqual(['mails.sender']);
  });
});

describe('native setting metadata dictionaries', () => {
  const setting = {
    key: 'qa-settings.delivery', group: 'transport', label: 'Legacy label', type: 'choice' as const,
    choices: { standard: 'Legacy choice', custom: 'Custom transport' },
    required: true, secret: false, configured: false, value: 'standard', description: 'Legacy description'
  };
  it('resolves module-owned FR/EN metadata and falls back to English', () => {
    expect(localizeSetting(setting, 'fr-FR')).toMatchObject({
      label: 'Livraison', description: 'Mode de livraison', choices: { standard: 'Standard FR', custom: 'Custom transport' }
    });
    expect(localizeSetting(setting, 'en-US')).toMatchObject({
      label: 'Delivery', description: 'Delivery method', choices: { standard: 'Standard EN', custom: 'Custom transport' }
    });
    expect(localizeSetting(setting, 'de-DE')).toEqual(localizeSetting(setting, 'en'));
    expect(settingsModuleTitle('qa-settings', 'fr')).toBe('Expédition');
    expect(settingsModuleTitle('qa-settings', 'de')).toBe('Shipping');
    expect(settingsModuleTitle('untranslated', 'fr')).toBe('untranslated');
  });
  it('preserves canonical identity, values, secrets, and legacy metadata', () => {
    const localized = localizeSetting(setting, 'fr');
    expect(localized).toMatchObject({ key: setting.key, group: setting.group, value: 'standard', required: true });
    expect(setting.label).toBe('Legacy label');
    expect(localizeSetting({ ...setting, key: 'legacy.delivery' }, 'fr').label).toBe('Legacy label');
    expect(localizeSetting({ ...setting, description: null, secret: true, value: null }, 'fr')).toMatchObject({ description: null, secret: true, value: null });
    expect(Object.keys(settingsByModule([localized]))).toEqual(['qa-settings']);
  });
  it('localizes required setting alerts using the same owner keys', async () => {
    const check = async <T>(path: string): Promise<T> => {
      expect(path).toBe('/apibo/settings');
      return { data: [setting] } as T;
    };
    expect(await boAlerts(check)).toEqual([{
      id: 'settings:qa-settings.delivery', path: '/settings',
      message: { fr: 'Configuration requise : Livraison', en: 'Required setting: Delivery' }
    }]);
  });
});


describe('functional maintenance metadata', () => {
  it('uses the native dictionaries for FR, EN and fallback', () => {
    const item = { key: 'settings.maintenance', group: 'general', label: 'Maintenance mode', type: 'boolean' as const, required: true, secret: false, configured: true, value: '0', description: 'Fallback' };
    expect(localizeSetting(item, 'fr')).toMatchObject({ label: 'Mode maintenance', description: 'Restreindre temporairement l’accès aux applications sans modifier la maintenance technique de livraison.', value: '0' });
    expect(localizeSetting(item, 'en')).toMatchObject({ label: 'Maintenance mode', description: 'Temporarily restrict application access without changing technical deployment maintenance.' });
    expect(localizeSetting(item, 'de')).toEqual(localizeSetting(item, 'en'));
    expect(settingsModuleTitle('settings', 'fr')).toBe('Paramètres généraux');
    expect(settingsModuleTitle('settings', 'en')).toBe('General settings');
    expect(settingsModuleTitle(MAINTENANCE_GROUP, 'fr')).toBe('Maintenance');
    expect(settingsModuleTitle(MAINTENANCE_GROUP, 'en')).toBe('Maintenance');
    expect(settingsModuleTitle(MAINTENANCE_GROUP, 'de')).toBe('Maintenance');
    const grouped = settingsByModule([item, { ...item, key: 'settings.other' }, { ...item, key: 'mails.other', group: 'maintenance' }]);
    expect(grouped[MAINTENANCE_GROUP].map(s => s.key)).toEqual(['settings.maintenance']);
    expect(grouped.settings.map(s => s.key)).toEqual(['settings.other']);
    expect(grouped.mails.map(s => s.key)).toEqual(['mails.other']);
  });
});
