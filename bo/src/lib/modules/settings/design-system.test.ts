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
