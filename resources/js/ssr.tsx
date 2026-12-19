import { createInertiaApp } from '@inertiajs/react';
import { renderToString } from 'react-dom/server';
import createServer from '@inertiajs/react/server';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { route } from 'ziggy-js';
import { LocaleProvider } from '@/contexts/LocaleContext';

// Plusieurs modules lisent `route` dès leur chargement (utils/route). Défini seulement au rendu,
// il manquait à l'import si la première page demandée au serveur était une page connectée :
// l'import échouait, et Node garde cet échec en mémoire pour toutes les pages concernées,
// jusqu'au redémarrage. La configuration Ziggy, elle, change à chaque page rendue.
let ziggy: any;
(global as any).route = (name: string, params?: any, absolute?: boolean) =>
    route(name, params, absolute, ziggy);

createServer((page: any) =>
    createInertiaApp({
        page,
        // renderToString est synchrone : aucun autre rendu ne peut changer `ziggy` entre-temps.
        render: (element: any) => {
            // Un objet URL, pas la chaîne : sinon route().current() ne reconnaît aucune page et le
            // menu sort sans entrée active, différent de celui du navigateur.
            ziggy = { ...page.props.ziggy, location: new URL(page.props.ziggy.location) };
            return renderToString(element);
        },
        resolve: (name) =>
            resolvePageComponent(
                `./Pages/${name}.tsx`,
                import.meta.glob('./Pages/**/*.tsx'),
            ),
        setup: ({ App, props }) => {
            return (
                <LocaleProvider serverLocale={props.initialPage.props.uiLocale as 'fr' | 'en' | undefined}>
                    <App {...props} />
                </LocaleProvider>
            );
        },
    }),
);
