import { createContext, useCallback, useContext, useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import type { Locale } from '@/types/types';
import { translations } from '@/i18n';
import axios from 'axios';

const STORAGE_KEY = 'dashboard_locale';
const DEFAULT_LOCALE: Locale = 'fr';
// Lu par SetGuestLocale : sans lui, un visiteur non connecté (connexion, inscription,
// mot de passe oublié) voyait l'interface en anglais et les erreurs du serveur en français.
const COOKIE_NAME = 'locale';

type Translations = typeof translations['fr'] | typeof translations['en'];

interface LocaleContextValue {
    locale: Locale;
    setLocale: (locale: Locale) => void;
    t: Translations;
}

const LocaleContext = createContext<LocaleContextValue | null>(null);

/** `serverLocale` : la langue du cookie, pour le rendu serveur où localStorage n'existe pas. */
export function LocaleProvider({ children, serverLocale }: { children: ReactNode; serverLocale?: Locale }) {
    const [locale, setLocaleState] = useState<Locale>(() => {
        if (typeof window === 'undefined') return serverLocale ?? DEFAULT_LOCALE;
        const stored = window.localStorage.getItem(STORAGE_KEY);
        return stored === 'fr' || stored === 'en' ? stored : DEFAULT_LOCALE;
    });

    useEffect(() => {
        document.cookie = `${COOKIE_NAME}=${locale}; path=/; max-age=31536000; SameSite=Lax`;
    }, [locale]);

    const setLocale = useCallback((next: Locale) => {
        setLocaleState(next);
        window.localStorage.setItem(STORAGE_KEY, next);
        // Best-effort sync so server-rendered content (emails, activity log, PDFs…) matches
        // the UI language. Silently ignored outside {code_user}-scoped pages (guest pages,
        // platform-admin…) where the route can't even be built, and when logged out.
        try {
            axios.post(route('locale.update'), { locale: next }).catch(() => {});
        } catch {
            // route() throws synchronously if {code_user} isn't resolvable here — nothing to sync.
        }
    }, []);

    return (
        <LocaleContext.Provider value={{ locale, setLocale, t: translations[locale] as Translations }}>
            {children}
        </LocaleContext.Provider>
    );
}

export function useLocale(): LocaleContextValue {
    const ctx = useContext(LocaleContext);
    if (!ctx) throw new Error('useLocale must be used inside <LocaleProvider>');
    return ctx;
}
