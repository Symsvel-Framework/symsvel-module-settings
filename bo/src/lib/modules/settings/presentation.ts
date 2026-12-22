import { generatedTranslation } from '../../i18n/generated-translations';

export type BoSetting = {
  key: string;
  label: string;
  group: string;
  type: 'string' | 'boolean' | 'email' | 'url' | 'choice';
  choices?: Record<string, string>;
  editable?: boolean;
  required: boolean;
  secret: boolean;
  configured: boolean;
  value: string | null;
  description: string | null;
};
export type BoSettingsResponse = { data: BoSetting[] };

const texts = {
  fr: {
    title: 'Paramètres', heading: 'Configuration des modules', dashboard: 'Tableau de bord',
    intro: 'Seules les valeurs sont modifiables. Les définitions appartiennent aux modules.',
    load: 'Actualiser', loading: 'Chargement…', save: 'Enregistrer', saving: 'Enregistrement…',
    saved: 'Paramètre enregistré.', empty: 'Aucun paramètre déclaré.',
    enabled: 'Activé', disabled: 'Désactivé', notSet: 'Non renseigné',
    secret: 'Valeur confidentielle masquée', configured: 'Déjà configuré',
    required: 'Obligatoire', optional: 'Facultatif',
    invalid: 'Valeur invalide.', forbidden: 'Action interdite par les ACL.',
    committedWriteIncomplete: 'Modification enregistrée, mais une opération associée reste inachevée. Vérifiez la récupération avant de recommencer.',
    session: 'Session expirée. Reconnectez-vous.', failure: 'Impossible de charger ou enregistrer.',
    verifying: 'Vérification de la session…', readOnly: 'Défini à l’installation · Lecture seule'
  },
  en: {
    title: 'Settings', heading: 'Module configuration', dashboard: 'Dashboard',
    intro: 'Only values can be edited. Modules own their definitions.',
    load: 'Refresh', loading: 'Loading…', save: 'Save', saving: 'Saving…',
    saved: 'Setting updated.', empty: 'No settings are defined.',
    enabled: 'Enabled', disabled: 'Disabled', notSet: 'Not configured',
    secret: 'Secret value hidden', configured: 'Already configured',
    required: 'Required', optional: 'Optional',
    invalid: 'Invalid value.', forbidden: 'Permission denied.',
    committedWriteIncomplete: 'Change saved, but an associated operation is incomplete. Check recovery before retrying.',
    session: 'Session expired. Please sign in.', failure: 'Cannot load or save settings.',
    verifying: 'Checking session…', readOnly: 'Set during installation · Read-only'
  }
};
export type SettingsCopy = (typeof texts)['fr'];
export function settingsCopy(language: string | null): SettingsCopy {
  const base = language?.trim().toLowerCase().replace(/_/g, '-').split('-')[0] === 'fr' ? texts.fr : texts.en;
  return Object.fromEntries(Object.entries(base).map(([key, value]) => [
    key, generatedTranslation(language, 'bo.settings.' + key) ?? value
  ])) as SettingsCopy;
}
/** Update the confirmed BO value without reloading unrelated settings or leaking secrets. */
export function applySavedSetting(item: BoSetting, draft: string): BoSetting {
  if (item.secret) {
    return { ...item, value: null, configured: draft !== '' || item.configured };
  }
  return { ...item, value: draft === '' ? null : draft, configured: draft !== '' };
}

export function groupSettings(data: BoSetting[]): Record<string, BoSetting[]> {
  return [...data]
    .sort((a, b) => a.group.localeCompare(b.group) || a.label.localeCompare(b.label))
    .reduce<Record<string, BoSetting[]>>((groups, item) => {
      (groups[item.group] ??= []).push(item);
      return groups;
    }, {});
}


export const MAINTENANCE_KEY = 'settings.maintenance';
export const MAINTENANCE_GROUP = 'settings:maintenance';

/** Group by owner, except the native maintenance recovery block. */
export function settingsByModule(data: BoSetting[]): Record<string, BoSetting[]> {
  return [...data]
    .sort((a, b) => a.key.split('.')[0].localeCompare(b.key.split('.')[0]) ||
      a.group.localeCompare(b.group) || a.label.localeCompare(b.label))
    .reduce<Record<string, BoSetting[]>>((modules, item) => {
      const owner = item.key === MAINTENANCE_KEY ? MAINTENANCE_GROUP : item.key.split('.')[0];
      (modules[owner] ??= []).push(item);
      return modules;
    }, {});
}

// Metadata stays module-owned. Derive presentation keys from the canonical
// owner and parameter, never from translated labels or editable values.
function metadataPrefix(key: string): string | null {
  const match = /^([a-z][a-z0-9]*(?:-[a-z0-9]+)*)\.([a-zA-Z][a-zA-Z0-9_]*)$/.exec(key);
  return match ? 'bo.' + match[1] + '.settingMetadata.parameters.' + match[2] : null;
}

export function settingLabel(item: Pick<BoSetting, 'key' | 'label'>, language: string | null): string {
  const prefix = metadataPrefix(item.key);
  return (prefix && generatedTranslation(language, prefix + '.label')) || item.label;
}

export function settingsModuleTitle(owner: string, language: string | null): string {
  if (owner === MAINTENANCE_GROUP) {
    return generatedTranslation(language, 'bo.settings.settingMetadata.maintenanceTitle') ??
      generatedTranslation('en', 'bo.settings.settingMetadata.maintenanceTitle') ?? owner;
  }
  return generatedTranslation(language, 'bo.' + owner + '.settingMetadata.title') ?? owner;
}

/** Pure display projection: keep canonical keys, group IDs and choice values. */
export function localizeSetting(item: BoSetting, language: string | null): BoSetting {
  const prefix = metadataPrefix(item.key);
  if (!prefix) return item;
  return {
    ...item,
    label: settingLabel(item, language),
    description: item.description === null ? null : generatedTranslation(language, prefix + '.description') ?? item.description,
    ...(item.choices ? { choices: Object.fromEntries(Object.entries(item.choices).map(([value, label]) => [
      value, generatedTranslation(language, prefix + '.choices.' + value) ?? label
    ])) } : {})
  };
}
