import { useEffect, useRef } from 'react';

/** Une douchette tape un code en quelques millisecondes ; un humain, jamais sous 35 ms. */
const MAX_GAP_MS = 35;
const MIN_LENGTH = 3;

/**
 * Lit une douchette (lecteur de codes-barres « clavier ») quand le focus n'est dans aucun
 * champ : après un clic sur une tuile ou sur le ticket, un scan ne doit pas se perdre.
 * Dans la barre de recherche, c'est la recherche elle-même qui traite le code (Entrée).
 */
export function useBarcodeWedge(onScan: (code: string) => void, enabled = true) {
    const buffer = useRef('');
    const last = useRef(0);
    const handler = useRef(onScan);
    handler.current = onScan;

    useEffect(() => {
        if (!enabled) return;

        const onKeyDown = (e: KeyboardEvent) => {
            const target = e.target as HTMLElement | null;
            if (target && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))) {
                return;
            }

            const now = e.timeStamp || performance.now();
            const gap = now - last.current;
            last.current = now;

            if (e.key === 'Enter') {
                const code = buffer.current;
                buffer.current = '';
                if (code.length >= MIN_LENGTH && gap <= MAX_GAP_MS * 3) {
                    e.preventDefault();
                    handler.current(code);
                }
                return;
            }

            if (e.key.length !== 1 || e.ctrlKey || e.metaKey || e.altKey) return;

            buffer.current = gap <= MAX_GAP_MS ? buffer.current + e.key : e.key;
        };

        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [enabled]);
}

/** Le produit dont le code-barres ou la référence est exactement `code`. */
export function findByCode<T extends { barcode?: string | null; sku?: string | null }>(items: T[], code: string): T | undefined {
    const wanted = code.trim().toLowerCase();
    if (!wanted) return undefined;
    return items.find((p) => p.barcode?.toLowerCase() === wanted) ?? items.find((p) => p.sku?.toLowerCase() === wanted);
}
