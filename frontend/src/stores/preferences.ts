import { create } from 'zustand';
import { createJSONStorage, persist } from 'zustand/middleware';
import { DEFAULT_LANGUAGE } from '@/i18n/languages';

/**
 * Per-person display preferences: the language (default English).
 *
 * Kept in this browser (localStorage key "campus-tab:preferences") and on
 * the signed-in user's account (GET /me, PATCH /me/preferences), so it
 * follows the person to every device. The look is fixed, so there is no
 * theme preference; version 1 drops the old stored one.
 */
interface PreferencesState {
  language: string;
  setLanguage: (language: string) => void;
}

export const PREFERENCES_STORAGE_KEY = 'campus-tab:preferences';

export const usePreferences = create<PreferencesState>()(
  persist(
    (set) => ({
      language: DEFAULT_LANGUAGE,
      setLanguage: (language) => set({ language }),
    }),
    {
      name: PREFERENCES_STORAGE_KEY,
      version: 1,
      storage: createJSONStorage(() => localStorage),
      partialize: ({ language }) => ({ language }),
      migrate: (stored) => {
        const language = (stored as { language?: unknown } | null)?.language;
        return { language: typeof language === 'string' ? language : DEFAULT_LANGUAGE };
      },
    },
  ),
);
