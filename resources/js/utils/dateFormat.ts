/**
 * La langue de l'interface, jamais celle du navigateur : `toLocaleString()` sans langue
 * suit le poste de l'utilisateur, et le rendu serveur en choisit encore une autre.
 */
export const intlLocale = (locale: string) => (locale === 'en' ? 'en-GB' : 'fr-FR');

export const formatDate = (iso: string | null | undefined, locale: string) =>
    iso ? new Date(iso).toLocaleDateString(intlLocale(locale)) : '—';

export const formatDateTime = (iso: string, locale: string) =>
    new Date(iso).toLocaleString(intlLocale(locale), { dateStyle: 'short', timeStyle: 'short' });

export const formatTime = (iso: string, locale: string) =>
    new Date(iso).toLocaleTimeString(intlLocale(locale), { hour: '2-digit', minute: '2-digit' });
