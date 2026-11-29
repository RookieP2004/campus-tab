import { addLocaleFiles } from '@/i18n';

// The console's own strings, in every language. Only the console imports
// this file, so the school app's build never contains them.
addLocaleFiles(import.meta.glob<{ default: Record<string, unknown> }>('../locales/*/console.json'));
