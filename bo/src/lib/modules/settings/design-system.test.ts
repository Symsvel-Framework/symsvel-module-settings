import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

const source = readFileSync(new URL('./routes/settings/+page.svelte', import.meta.url), 'utf8');
const styles = source.split('<style>')[1];

describe('settings BO form design system', () => {
  it('uses the host primitives without overriding native specialized controls', () => {
    expect(source).toMatch(/<input\s+class="bo-control"\s+id=/);
    expect(source).toContain('bo-label');
    expect(source).toContain('<Dropdown');
    expect(styles).not.toMatch(/\.setting input\s*\{/);
  });
});

describe('settings BO page hierarchy', () => {
  for (const route of ["settings"]) {
    it('uses the host page hierarchy on ' + route, () => {
      const page = readFileSync(new URL('./routes/' + route + '/+page.svelte', import.meta.url), 'utf8');
      expect(page).toMatch(/class="[^"]*\bbo-page\b/);
      expect(page).toContain('bo-page-heading');
      expect(page).toMatch(/<h1\s+class="bo-page-title"/);
      expect(page).toMatch(/<p\s+class="bo-page-description"/);
      expect(page).not.toMatch(/max-width:\s*(?:1160|1200|1400|1440)px/);
      expect(page).not.toContain('bo-page-wide');
    });
  }
});
