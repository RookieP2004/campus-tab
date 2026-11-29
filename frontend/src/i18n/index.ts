import i18n from 'i18next';
import resourcesToBackend from 'i18next-resources-to-backend';
import { initReactI18next } from 'react-i18next';
import { DEFAULT_LANGUAGE, findLanguage } from './languages';

type LocaleFile = () => Promise<{ default: Record<string, unknown> }>;

/**
 * i18next setup. Every language, English included, is its own chunk loaded
 * on demand: the app waits for the person's language (and English, the
 * fallback) before the first render, so the main bundle does not grow as
 * each phase adds strings, and a Hindi reader never downloads English text
 * they do not need beyond the fallback.
 *
 * Only `locales/<code>/common.json` is part of this module. The console
 * adds its own strings (`locales/<code>/console.json`) with addLocaleFiles,
 * so the school app's build never contains them.
 */
const common = import.meta.glob<{ default: Record<string, unknown> }>('../locales/*/common.json');
const extra: Record<string, LocaleFile>[] = [];

/**
 * Adds more strings to every language, merged into the "common" namespace.
 * Keys are `locales/<code>/<file>.json` globs. Call it before the first
 * render (the first language loads on the next tick after start-up).
 */
export function addLocaleFiles(files: Record<string, LocaleFile>): void {
  extra.push(files);
}

async function load(language: string): Promise<Record<string, unknown>> {
  const parts = [common, ...extra].map((files) => {
    const key = Object.keys(files).find((k) => k.split('/').at(-2) === language);
    return key ? files[key]!().then((m) => m.default) : Promise.resolve({});
  });
  return Object.assign({}, ...(await Promise.all(parts)));
}

export const i18nReady = i18n
  .use(initReactI18next)
  .use(resourcesToBackend((language: string, namespace: string) => (namespace === 'common' ? load(language) : Promise.resolve({}))))
  .init({
    lng: DEFAULT_LANGUAGE,
    fallbackLng: DEFAULT_LANGUAGE,
    supportedLngs: false,
    ns: ['common'],
    defaultNS: 'common',
    interpolation: { escapeValue: false },
    returnNull: false,
  });

/** Keeps <html lang> and <html dir> in step with the chosen language. */
export function applyDocumentLanguage(code: string): void {
  const language = findLanguage(code);
  document.documentElement.lang = language.code;
  document.documentElement.dir = language.dir;
}

i18n.on('languageChanged', applyDocumentLanguage);

export default i18n;
