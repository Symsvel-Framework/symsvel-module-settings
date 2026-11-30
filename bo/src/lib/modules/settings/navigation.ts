import { generatedTranslation } from '../../i18n/generated-translations';
import { settingLabel } from './presentation';

/** BO navigation belongs to the module; authorization remains in its PHP controller. */
export const boNavigation = {
  path: '/settings',
  label: { fr: 'Paramètres', en: 'Settings' },
  resource: 'settings',
  action: 'list',
  probe: '/apibo/settings'
} as const;

/** Optional, read-only alert provider; the host never interprets Settings rules. */
export async function boAlerts(
  check: <T>(path: string) => Promise<T>
): Promise<{ id: string; path: string; message: { fr: string; en: string } }[]> {
  const response = await check<{ data: { key: string; label: string; required: boolean; configured: boolean }[] }>('/apibo/settings');
  return (response.data ?? [])
    .filter((setting) => setting.required && !setting.configured)
    .map((setting) => ({
      id: 'settings:' + setting.key,
      path: '/settings',
      message: {
        fr: requiredMessage(setting, 'fr'),
        en: requiredMessage(setting, 'en')
      }
    }));
}

// Preserve the historic message if a project has not yet assembled the dictionary.
function requiredMessage(setting: { key: string; label: string }, language: 'fr' | 'en'): string {
  const label = settingLabel(setting, language);
  const template = generatedTranslation(language, 'bo.settings.requiredSetting');
  return template ? template.replaceAll('{label}', () => label)
    : (language === 'fr' ? 'Configuration requise : ' : 'Required setting: ') + label;
}
