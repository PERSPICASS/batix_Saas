import { Search, X } from 'lucide-react';
import { ChangeEvent, useEffect, useRef } from 'react';
import { useLocale } from '@/contexts/LocaleContext';

interface Props {
    value: string;
    onChange: (value: string) => void;
    placeholder?: string;
    /** Classes du conteneur (largeur, marges). */
    className?: string;
    /** Classes du champ lui-même. */
    inputClassName?: string;
}

/**
 * Champ de recherche que React ne réécrit jamais pendant la frappe.
 *
 * Les recherches qui interrogent le serveur (dépôt, produits) ré-affichent la page à
 * chaque réponse. Sur tablette Android on tape lentement : la réponse arrive entre deux
 * lettres, en pleine composition du clavier, et un champ contrôlé y perdait le curseur —
 * « Colle » s'écrivait « elloC ». Ici le texte appartient au navigateur : React ne le
 * touche que lorsque le parent change la valeur lui-même (effacer les filtres).
 */
export default function SearchInput({ value, onChange, placeholder, className = '', inputClassName = '' }: Props) {
    const { t } = useLocale();
    const inputRef = useRef<HTMLInputElement>(null);
    // Dernière valeur signalée au parent : quand elle revient en prop, c'est notre écho,
    // pas une demande de réécriture.
    const lastReported = useRef(value);
    const composing = useRef(false);

    useEffect(() => {
        if (value === lastReported.current) return;
        lastReported.current = value;
        if (inputRef.current && inputRef.current.value !== value) {
            inputRef.current.value = value;
        }
    }, [value]);

    const report = (next: string) => {
        if (next === lastReported.current) return;
        lastReported.current = next;
        onChange(next);
    };

    const handleChange = (e: ChangeEvent<HTMLInputElement>) => {
        if (composing.current || (e.nativeEvent as InputEvent).isComposing) return;
        report(e.target.value);
    };

    const clear = () => {
        if (inputRef.current) inputRef.current.value = '';
        report('');
    };

    return (
        <div className={`relative ${className}`}>
            <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-slate-400" />
            <input
                ref={inputRef}
                type="text"
                defaultValue={value}
                onChange={handleChange}
                onCompositionStart={() => { composing.current = true; }}
                onCompositionEnd={(e) => {
                    composing.current = false;
                    report(e.currentTarget.value);
                }}
                placeholder={placeholder}
                className={`w-full rounded-lg border py-2 pl-9 pr-8 text-sm focus:outline-none ${inputClassName}`}
            />
            {value && (
                <button
                    type="button"
                    onClick={clear}
                    aria-label={t.common.actions.reset}
                    className="absolute right-2 top-1/2 -translate-y-1/2 rounded p-0.5 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200"
                >
                    <X className="size-3.5" />
                </button>
            )}
        </div>
    );
}
