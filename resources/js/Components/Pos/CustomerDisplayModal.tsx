import Modal from '@/Components/Modal';
import { useLocale } from '@/contexts/LocaleContext';
import { useRoute } from '@/utils/route';
import axios from 'axios';
import { ExternalLink, MonitorSmartphone, RefreshCw, X } from 'lucide-react';
import { useEffect, useState } from 'react';

/**
 * L'écran client vu de la caisse : le code à taper sur la tablette (ou le lien à ouvrir
 * sur un deuxième écran), et un nouveau code si l'ancien a circulé.
 */
export default function CustomerDisplayModal({ show, onClose, sessionId, code, onCode }: {
    show: boolean;
    onClose: () => void;
    sessionId: number;
    code: string | null;
    onCode: (code: string) => void;
}) {
    const { t } = useLocale();
    const route = useRoute();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const fetchCode = async (rotate: boolean) => {
        setBusy(true);
        setError(null);
        try {
            const { data } = await axios.post(route('customer-display.code', { session: sessionId }), { rotate });
            onCode(data.code);
        } catch {
            setError(t.cashRegister.displayFailed);
        } finally {
            setBusy(false);
        }
    };

    // Le premier affichage crée le code s'il n'existe pas encore.
    useEffect(() => {
        if (show && !code) fetchCode(false);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [show]);

    const path = code ? `/ecran/${code}` : null;
    const url = path && typeof window !== 'undefined' ? `${window.location.origin}${path}` : '';

    return (
        <Modal show={show} onClose={onClose} maxWidth="md">
            <div className="space-y-5 bg-slate-900 p-6 text-slate-100">
                <div className="flex items-center justify-between">
                    <h2 className="flex items-center gap-2 text-xl font-bold">
                        <MonitorSmartphone className="size-5 text-amber-300" />
                        {t.cashRegister.customerDisplay}
                    </h2>
                    <button type="button" onClick={onClose} aria-label={t.common.actions.close} className="rounded-lg bg-white/5 p-2 text-slate-300 hover:bg-white/10">
                        <X className="size-5" />
                    </button>
                </div>

                <p className="text-sm text-slate-400">{t.cashRegister.displayHelp}</p>

                <div className="rounded-2xl bg-slate-950 px-6 py-5 text-center ring-1 ring-white/10">
                    <p className="text-xs uppercase tracking-wide text-slate-400">{t.cashRegister.displayCode}</p>
                    <p className="mt-1 font-mono text-5xl font-extrabold tracking-[0.3em] text-amber-300">{code ?? '······'}</p>
                    {url && <p className="mt-3 break-all text-sm text-slate-300">{url}</p>}
                </div>

                {error && <p className="text-sm text-rose-300">{error}</p>}

                <div className="flex gap-2">
                    <a
                        href={path ?? '#'}
                        target="_blank"
                        rel="noopener"
                        aria-disabled={!path}
                        className="flex flex-1 items-center justify-center gap-2 rounded-xl bg-amber-300 py-3 font-bold text-slate-950 hover:bg-amber-200 aria-disabled:pointer-events-none aria-disabled:opacity-40"
                    >
                        <ExternalLink className="size-4" />
                        {t.cashRegister.displayOpenHere}
                    </a>
                    <button
                        type="button"
                        onClick={() => fetchCode(true)}
                        disabled={busy}
                        className="flex items-center justify-center gap-2 rounded-xl border border-white/15 px-4 py-3 text-sm font-semibold text-slate-200 hover:bg-white/10 disabled:opacity-40"
                    >
                        <RefreshCw className={`size-4 ${busy ? 'animate-spin' : ''}`} />
                        {t.cashRegister.displayNewCode}
                    </button>
                </div>
            </div>
        </Modal>
    );
}
