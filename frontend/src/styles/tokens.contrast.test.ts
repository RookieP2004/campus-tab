/// <reference types="node" />
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

/**
 * Keeps the fixed design at WCAG AA: reads the colour tokens from
 * packages/ui/src/tokens.css and checks the text/background pairs the
 * screens and the dark menu use. A token change that breaks AA fails here.
 */

/** The `--ct-*: #rrggbb` values of the :root block. */
function readTokens(css: string): Record<string, string> {
  const root = /:root\s*\{([^}]*)\}/.exec(css)?.[1] ?? '';
  const tokens: Record<string, string> = {};
  for (const [, name = '', hex = ''] of root.matchAll(/--ct-([a-z0-9-]+):\s*(#[0-9a-f]{6})\b/gi)) {
    tokens[name] = hex.toLowerCase();
  }
  return tokens;
}

/** WCAG relative luminance of #rrggbb. */
function luminance(hex: string): number {
  const channel = (i: number) => {
    const c = parseInt(hex.slice(i, i + 2), 16) / 255;
    return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
  };
  return 0.2126 * channel(1) + 0.7152 * channel(3) + 0.0722 * channel(5);
}

/** WCAG contrast ratio, 1 to 21. */
function contrast(a = '', b = ''): number {
  const x = luminance(a);
  const y = luminance(b);
  return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
}

// Read from disk (Vitest runs in frontend/): CSS imports reach tests as empty strings.
const tokens = readTokens(readFileSync(resolve(process.cwd(), '../packages/ui/src/tokens.css'), 'utf8'));
const TEXT = 4.5;
const UI = 3;

/** [foreground token, background token, minimum ratio] */
const pairs: [string, string, number][] = [
  // Light main area and the sign-in pages.
  ['text', 'bg', TEXT],
  ['text', 'surface', TEXT],
  ['text', 'surface-muted', TEXT],
  ['text-muted', 'bg', TEXT],
  ['text-muted', 'surface', TEXT],
  ['text-muted', 'surface-muted', TEXT],
  ['primary-text', 'surface', TEXT],
  ['primary-text', 'bg', TEXT],
  ['primary-text', 'primary-soft', TEXT],
  ['on-solid', 'primary-solid', TEXT],
  ['on-solid', 'primary-solid-hover', TEXT],
  ['on-solid', 'success-solid', TEXT],
  ['on-solid', 'warning-solid', TEXT],
  ['on-solid', 'danger-solid', TEXT],
  ['on-solid', 'info-solid', TEXT],
  ['success-text', 'surface', TEXT],
  ['warning-text', 'surface', TEXT],
  ['danger-text', 'surface', TEXT],
  ['info-text', 'surface', TEXT],
  ['focus-ring', 'surface', UI],
  ['focus-ring', 'bg', UI],
  ...['draft', 'pending', 'verified', 'approved', 'returned', 'rejected', 'locked', 'published'].map(
    (s): [string, string, number] => [`status-${s}-fg`, `status-${s}-bg`, TEXT],
  ),

  // The dark menu: normal, muted, hover, active, focus.
  ['nav-text', 'nav-bg', TEXT],
  ['nav-text-muted', 'nav-bg', TEXT],
  ['nav-text', 'nav-surface', TEXT],
  ['nav-text-muted', 'nav-surface', TEXT],
  ['nav-accent-text', 'nav-bg', TEXT],
  ['nav-accent-text', 'nav-surface', TEXT],
  ['nav-active-text', 'nav-active-bg', TEXT],
  ['nav-border', 'nav-bg', UI],
  ['nav-focus-ring', 'nav-bg', UI],
  ['nav-focus-ring', 'nav-surface', UI],
  ['nav-focus-ring', 'nav-active-bg', UI],
  ['on-solid', 'nav-active-bg', TEXT],
  // The rail's tooltip inverts the menu colours.
  ['nav-surface', 'nav-text', TEXT],
];

describe('theme tokens', () => {
  it('reads every token a pair uses', () => {
    for (const [fg, bg] of pairs) {
      expect(tokens[fg], `--ct-${fg}`).toMatch(/^#[0-9a-f]{6}$/);
      expect(tokens[bg], `--ct-${bg}`).toMatch(/^#[0-9a-f]{6}$/);
    }
  });

  it.each(pairs)('--ct-%s on --ct-%s meets %s:1', (fg, bg, min) => {
    expect(contrast(tokens[fg], tokens[bg])).toBeGreaterThanOrEqual(min);
  });

  it('computes the WCAG ratio', () => {
    expect(contrast('#000000', '#ffffff')).toBeCloseTo(21, 5);
    expect(contrast('#777777', '#ffffff')).toBeCloseTo(4.48, 2);
  });
});
