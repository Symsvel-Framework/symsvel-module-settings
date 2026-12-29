<script lang="ts">
  import { getProjectBrand } from '../../../../branding';
  const brandName = getProjectBrand();
  import { onMount, type Component } from 'svelte';
  import Button from '../../../../components/Button.svelte';
  import Alert from '../../../../components/Alert.svelte';
  import Dropdown from '../../../../components/Dropdown.svelte';
  import { goto } from '$app/navigation';
  import { resolve } from '$app/paths';
  import { ApiError, apiBaseUrl } from '../../../../api/client';
  import { maintenanceState, probeMaintenance } from '../../../../api/maintenance';
  import { uiLanguage } from '../../../../api/locales';
  import { boApi } from '../../../../api/session';
  import { settingsCopy, settingsByModule, applySavedSetting, localizeSetting, settingsModuleTitle, MAINTENANCE_KEY, MAINTENANCE_GROUP, type BoSetting, type BoSettingsResponse } from '../../presentation';

  // Optional modules own their UI and ACL probe; Settings never imports a specific module.
  type SettingsPanel = {
    id: string;
    title: (locale: string) => string;
    probe: string;
    component: Component<{ embedded?: boolean }>;
  };
  const declaredPanels = Object.values(import.meta.glob<{ settingsPanel?: SettingsPanel }>('../../../*/navigation.ts', { eager: true }))
    .flatMap(module => module.settingsPanel ? [module.settingsPanel] : []);
  let panels = $state<SettingsPanel[]>([]);
  let expandedPanels = $state<Record<string, boolean>>({});

  let loading = $state(false);
  let saving = $state<string | null>(null);
  let settings = $state<BoSetting[]>([]);
  let drafts = $state<Record<string, string>>({});
  let expandedGroups = $state<Record<string, boolean>>({});
  let error = $state('');
  let message = $state('');
  const language = $derived($uiLanguage ?? (typeof navigator === 'undefined' ? 'en' : navigator.language));
  const t = $derived(settingsCopy(language));
  const restricted = $derived($maintenanceState === 'functional' || settings.some(item => item.key === MAINTENANCE_KEY && item.value === '1'));
  const groups = $derived(settingsByModule(settings.filter(item => !restricted || item.key === MAINTENANCE_KEY).map(item => localizeSetting(item, language))));
  let loadRevision = 0;

  function explain(cause: unknown): string {
    if (cause instanceof ApiError) {
      if (cause.code === 'committed_write_incomplete') return t.committedWriteIncomplete;
      if (cause.status === 401) {
        void goto(resolve('/login'), { replaceState: true });
        return t.session;
      }
      if (cause.status === 403) return t.forbidden;
      if (cause.status === 400) return t.invalid;
    }
    return t.failure;
  }

  async function reload(): Promise<void> {
    const revision = ++loadRevision;
    loading = true;
    error = '';
    try {
      const response = await boApi<BoSettingsResponse>('/apibo/settings');
      if (revision !== loadRevision) return;
      settings = Array.isArray(response.data) ? response.data : [];
      if (restricted) {
        settings = settings.filter(item => item.key === MAINTENANCE_KEY);
        panels = [];
        expandedGroups = { [MAINTENANCE_GROUP]: true };
      }
      const groupNames = Object.keys(settingsByModule(settings));
      expandedGroups = Object.fromEntries(groupNames.map((name) => [
        name, expandedGroups[name] ?? false
      ]));
      const permitted = restricted ? [] : await Promise.all(declaredPanels.map(async (panel) => {
        try {
          await boApi(panel.probe);
          return panel;
        } catch {
          return null;
        }
      }));
      if (revision !== loadRevision) return;
      panels = restricted ? [] : permitted.filter((panel): panel is SettingsPanel => panel !== null);
      expandedPanels = Object.fromEntries(panels.map(panel => [panel.id, expandedPanels[panel.id] ?? false]));
      drafts = Object.fromEntries(settings.map((item) => [
        item.key, item.secret ? '' : (item.value ?? '')
      ]));
    } catch (cause) {
      if (revision === loadRevision) error = explain(cause);
    } finally {
      if (revision === loadRevision) loading = false;
    }
  }

  onMount(() => {
    let previous: boolean | undefined;
    const unsubscribe = maintenanceState.subscribe(state => {
      const active = state === 'functional';
      const changed = previous !== undefined && previous !== active;
      const initial = previous === undefined;
      previous = active;
      if (initial || (changed && saving === null)) {
        if (changed) window.dispatchEvent(new Event('symsvel:navigation-changed'));
        void reload();
      }
    });
    return () => { unsubscribe(); ++loadRevision; };
  });

  async function save(item: BoSetting): Promise<void> {
    if (saving !== null) return;
    saving = item.key;
    error = '';
    message = '';
    const draft = drafts[item.key] ?? '';
    try {
      await boApi<{ status: string }>('/apibo/settings/' + encodeURIComponent(item.key), {
        method: 'PUT',
        body: JSON.stringify({ value: item.type === 'boolean' ? draft === '1' : (draft === '' ? null : draft) })
      });
      settings = settings.map((current) => current.key === item.key
        ? applySavedSetting(current, draft)
        : current);
      if (item.secret) drafts = { ...drafts, [item.key]: '' };
      message = t.saved;
      window.dispatchEvent(new Event('symsvel:alerts-changed'));
      if (item.key === MAINTENANCE_KEY) {
        // Only a fresh health probe can lift an observed restriction in the host.
        await probeMaintenance(apiBaseUrl());
        await reload();
        window.dispatchEvent(new Event('symsvel:navigation-changed'));
      }
      if (item.key === 'languages.multilingual') {
        window.dispatchEvent(new Event('symsvel:navigation-changed'));
      }
    } catch (cause) {
      if (cause instanceof ApiError && cause.code === 'committed_write_incomplete') {
        await reload();
        window.dispatchEvent(new Event('symsvel:navigation-changed'));
        window.dispatchEvent(new Event('symsvel:alerts-changed'));
      }
      error = explain(cause);
    } finally {
      saving = null;
    }
  }
</script>

<svelte:head><title>{t.title} | {$brandName} BO</title></svelte:head>
<div class="settings">
        <section class="panel bo-panel">
          <div class="heading bo-cluster bo-u-between bo-u-start bo-u-gap-6"><div><h1>{t.heading}</h1><p>{t.intro}</p></div>
            <Button type="button" variant="secondary" onclick={reload} disabled={loading}>{t.load}</Button>
          </div>
          {#if error}<Alert kind="error">{error}</Alert>{/if}
          {#if message}<Alert kind="success">{message}</Alert>{/if}
          {#if loading}<p role="status">{t.loading}</p>{/if}
          {#if !loading && settings.length === 0 && panels.length === 0 && !error}<p>{t.empty}</p>{/if}
          {#each Object.entries(groups) as [group, items] (group)}
            <details class="module-group" name="symsvel-settings-groups" bind:open={expandedGroups[group]}>
              <summary><span>{settingsModuleTitle(group, language)}</span><small>{items.length}</small></summary>
              <div class="module-group-fields">
                {#each items as item (item.key)}
                  <form class="setting" onsubmit={(event) => { event.preventDefault(); void save(item); }}>
                <div>
                  {#if item.type === 'boolean' || item.type === 'choice'}
                    <span class="field-label">{item.label}</span>
                  {:else}
                    <label for={'setting-' + item.key}>{item.label}</label>
                  {/if}
                  <small>{item.key} · {item.required ? t.required : t.optional}</small>
                  {#if item.description}<p>{item.description}</p>{/if}
                  {#if item.secret && item.configured}<small>{t.secret} · {t.configured}</small>{/if}
                  {#if item.editable === false}<small>{t.readOnly}</small>{/if}
                </div>
                {#if item.type === 'boolean'}
                  <Dropdown value={drafts[item.key] ?? ''}
                    options={[{ value: '1', label: t.enabled }, { value: '0', label: t.disabled }]}
                    label={item.label} placeholder={t.notSet}
                    onChange={(value) => { drafts = { ...drafts, [item.key]: value }; }}
                    disabled={item.editable === false || saving !== null || loading} />
                {:else if item.type === 'choice'}
                  <Dropdown value={drafts[item.key] ?? ''}
                    options={[
                      { value: '', label: t.notSet },
                      ...Object.entries(item.choices ?? {}).map(([value, label]) => ({ value, label }))
                    ]}
                    label={item.label}
                    onChange={(value) => { drafts = { ...drafts, [item.key]: value }; }}
                    disabled={item.editable === false || Object.keys(item.choices ?? {}).length === 0 || saving !== null || loading} />
                {:else}
                  <input id={'setting-' + item.key}
                    type={item.secret ? 'password' : (item.type === 'email' ? 'email' : (item.type === 'url' ? 'url' : 'text'))}
                    autocomplete="off" bind:value={drafts[item.key]}
                    placeholder={item.secret && item.configured ? t.secret : t.notSet}
                    required={item.required} disabled={item.editable === false} />
                {/if}
                {#if item.editable !== false}
                  <Button variant="success" disabled={saving !== null || loading || (item.type === 'choice' && Object.keys(item.choices ?? {}).length === 0) || (item.secret && item.configured && (drafts[item.key] ?? '') === '') || (item.required && item.type === 'choice' && (drafts[item.key] ?? '') === '')} type="submit">
                    {saving === item.key ? t.saving : t.save}
                  </Button>
                {/if}
                  </form>
                {/each}
              </div>
            </details>
          {/each}
          {#each (restricted ? [] : panels) as panel (panel.id)}
            <details class="module-group" name="symsvel-settings-groups" bind:open={expandedPanels[panel.id]} data-settings-panel={panel.id}>
              <summary><span>{panel.title(language)}</span></summary>
              <div class="module-group-fields">
                <panel.component embedded />
              </div>
            </details>
          {/each}
        </section>
      </div>

<style>
  .settings { max-width: 1200px; margin: 0 auto; }
  h1 { margin: 0; }
  p, small { color: var(--bo-muted); }
  .module-group { position: relative; border: 1px solid var(--bo-border); border-radius: var(--bo-radius-surface); margin: var(--bo-space-3) 0; overflow: visible; }
  .module-group:focus-within { z-index: 1; }
  .module-group summary { display: flex; align-items: center; justify-content: space-between; cursor: pointer;
    padding: var(--bo-space-4); font-size: 1.05rem; font-weight: var(--bo-font-weight-bold); text-transform: capitalize; background: var(--bo-surface-muted); border-radius: var(--bo-radius-control); }
  .module-group summary:hover { background: var(--bo-surface); }
  .module-group summary:focus-visible { background: var(--bo-surface-muted); outline: var(--bo-focus-width) solid var(--bo-focus); outline-offset: calc(-1 * var(--bo-focus-offset)); }
  .module-group summary small { font-size: var(--bo-font-size-compact); font-weight: var(--bo-font-weight-medium); color: var(--bo-muted); }
  .module-group[open] summary { border-bottom: 1px solid var(--bo-border); border-radius: var(--bo-radius-control) var(--bo-radius-control) 0 0; }
  .module-group-fields { padding: 0 var(--bo-space-4); }
  .setting { display: grid; grid-template-columns: minmax(200px, 1fr) minmax(190px, 1fr) auto;
    gap: var(--bo-space-4); align-items: center; padding: var(--bo-space-4) 0; border-top: 1px solid var(--bo-border); }
  .setting label, .setting .field-label { display: block; font-weight: var(--bo-font-weight-bold); }
  .setting small { display: block; font-size: var(--bo-font-size-filter-label); margin-top: var(--bo-space-1-25); }
  .setting p { font-size: var(--bo-font-size-sm); margin: var(--bo-space-1-25) 0; }
  .setting input { width: 100%; padding: var(--bo-space-3); min-height: var(--bo-control-height); border: 1px solid var(--bo-border); border-radius: var(--bo-radius-control); font: inherit; min-width: 0; background: var(--bo-input); color: var(--bo-text); }
  .setting input:focus-visible { outline: var(--bo-focus-width) solid var(--bo-focus); outline-offset: var(--bo-focus-offset); }
  .setting :global(.bo-dropdown) { width: 100%; }
  @media (max-width: 800px) { .setting { grid-template-columns: 1fr; } .panel { padding: var(--bo-space-4); } }
</style>
