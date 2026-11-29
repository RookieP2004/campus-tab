import { describe, expect, it } from 'vitest';
import { applyDocumentLanguage } from './index';
import { findLanguage, languages, shippedLanguages } from './languages';

// Every file of a language: common.json (both apps) and console.json (the console only).
const locales = import.meta.glob<Record<string, unknown>>('../locales/*/*.json', { eager: true, import: 'default' });
const files = (code: string) => Object.keys(locales).filter((k) => k.split('/').at(-2) === code);
const localeFor = (code: string) => (files(code).length ? Object.assign({}, ...files(code).map((k) => locales[k])) : undefined);

function keys(value: unknown, prefix = ''): string[] {
  if (value === null || typeof value !== 'object') {
    return [prefix];
  }

  return Object.entries(value).flatMap(([k, v]) => keys(v, prefix ? `${prefix}.${k}` : k));
}

describe('languages', () => {
  it('ships English and Hindi first', () => {
    expect(shippedLanguages.map((l) => l.code)).toEqual(['en', 'hi']);
  });

  it('falls back to English for unknown or unshipped languages', () => {
    expect(findLanguage('xx').code).toBe('en');
    expect(findLanguage('ur').code).toBe('en');
    expect(findLanguage(undefined).code).toBe('en');
  });

  it('marks Urdu as right-to-left', () => {
    expect(languages.find((l) => l.code === 'ur')?.dir).toBe('rtl');
  });

  it('gives every shipped language the same files as English', () => {
    const names = (code: string) => files(code).map((k) => k.split('/').at(-1)).sort();
    for (const language of shippedLanguages) expect(names(language.code), `${language.code} files`).toEqual(names('en'));
  });

  it('sets lang and dir on <html>', () => {
    applyDocumentLanguage('hi');
    expect(document.documentElement.lang).toBe('hi');
    expect(document.documentElement.dir).toBe('ltr');
  });

  it('has a locale file for every shipped language with the same keys as English', () => {
    const english = keys(localeFor('en')).sort();

    for (const language of shippedLanguages) {
      expect(localeFor(language.code), `${language.code} locale file`).toBeDefined();
      expect(keys(localeFor(language.code)).sort(), `${language.code} keys`).toEqual(english);
    }
  });
});
