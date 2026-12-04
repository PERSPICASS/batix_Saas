import { useLocale } from '@/contexts/LocaleContext';
import { Head, router } from '@inertiajs/react';
import { FormEvent, useEffect, useState } from 'react';

interface DisplayLine {
    name: string;
    quantity: number;
    unit?: string | null;
    unit_price: number;
    list_price?: number | null;
    total: number;
}

interface DisplayState {
    status: 'idle' | 'cart' | 'paid';
    lines?: DisplayLine[];
    subtotal?: number;
    discount?: number;
    total: number;
    change?: number;
    points_earned?: number;
}

interface Payload {
    shop: string | null;
    currency: string | null;
    register: string | null;
    state: DisplayState;
}

const POLL_MS = 1500;

/**
 * L'écran client (CustomerDisplayController) : une page publique, ouverte sur une
 * tablette ou un deuxième écran, qui relit l'état de la caisse toutes les 1,5 s.
 */
export default function CustomerDisplay({ code }: { code: string | null }) {
    const { t, locale } = useLocale();
    const D = t.cashRegister.display;
    const [input, setInput] = useState('');
    const [data, setData] = useState<Payload | null>(null);
    const [lost, setLost] = useState(false);

    useEffect(() => {
        if (!code) return;
        let stopped = false;
        let timer: ReturnType<typeof setTimeout>;

        const poll = async () => {
            try {
                const res = await fetch(`/ecran/${code}/etat`, { headers: { Accept: 'application/json' }, cache: 'no-store' });
                if (res.status === 404) {
                    setLost(true);
                    setData(null);
                } else if (res.ok) {
                    setLost(false);
                    setData(await res.json());
                }
            } catch {
                // Réseau coupé : on garde le dernier état affiché et on réessaie.
            }
            if (!stopped) timer = setTimeout(poll, document.visibilityState === 'visible' ? POLL_MS : POLL_MS * 4);
        };
        poll();

        return () => { stopped = true; clearTimeout(timer); };
    }, [code]);

    // Une tablette posée sur le comptoir ne doit pas se mettre en veille.
    useEffect(() => {
        if (!code || typeof navigator === 'undefined' || !('wakeLock' in navigator)) return;
        let lock: { release: () => Promise<void> } | null = null;
        const acquire = () => {
            (navigator as unknown as { wakeLock: { request: (t: string) => Promise<{ release: () => Promise<void> }> } })
                .wakeLock.request('screen').then((l) => { lock = l; }).catch(() => undefined);
        };
        acquire();
        const onVisible = () => document.visibilityState === 'visible' && acquire();
        document.addEventListener('visibilitychange', onVisible);
        return () => { document.removeEventListener('visibilitychange', onVisible); lock?.release().catch(() => undefined); };
    }, [code]);

    const money = (n: number) =>
        new Intl.NumberFormat(locale, { style: 'currency', currency: data?.currency || 'XOF', maximumFractionDigits: 2 }).format(n);
    const qty = (n: number) => new Intl.NumberFormat(locale, { maximumFractionDigits: 3 }).format(n);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const clean = input.replace(/[^A-Za-z0-9]/g, '').toUpperCase();
        if (clean.length === 6) router.visit(`/ecran/${clean}`);
    };

    if (!code || lost) {
        return (
            <div className="flex min-h-screen items-center justify-center bg-slate-950 p-6 text-slate-100">
                <Head title={D.title} />
                <form onSubmit={submit} className="w-full max-w-sm space-y-5 text-center">
                    <h1 className="text-2xl font-bold">{D.title}</h1>
                    <p className="text-slate-400">{lost ? D.lost : D.enterCode}</p>
                    <input
                        autoFocus
                        value={input}
                        onChange={(e) => setInput(e.target.value.toUpperCase().slice(0, 6))}
                        maxLength={6}
                        autoCapitalize="characters"
                        autoComplete="off"
                        aria-label={D.code}
                        placeholder="ABC234"
                        className="w-full rounded-2xl border-2 border-amber-300/70 bg-slate-900 px-4 py-4 text-center font-mono text-4xl tracking-[0.3em] text-white placeholder-slate-700 focus:border-amber-300 focus:outline-none focus:ring-0"
                    />
                    <button type="submit" disabled={input.replace(/[^A-Za-z0-9]/g, '').length !== 6}
                        className="w-full rounded-2xl bg-amber-300 py-4 text-lg font-bold text-slate-950 hover:bg-amber-200 disabled:opacity-40">
                        {D.connect}
                    </button>
                </form>
            </div>
        );
    }

    const state = data?.state;
    const lines = state?.lines ?? [];

    return (
        <div className="flex h-screen flex-col bg-slate-950 text-slate-100">
            <Head title={data?.shop ?? D.title} />
            <header className="flex items-center justify-between border-b border-white/10 px-6 py-4">
                <p className="text-xl font-bold">{data?.shop ?? ''}</p>
                <p className="text-sm text-slate-400">{data?.register ?? ''}</p>
            </header>

            {state?.status === 'paid' ? (
                <main className="flex flex-1 flex-col items-center justify-center gap-6 p-6 text-center">
                    <p className="text-3xl font-semibold">{D.thanks}</p>
                    <p className="text-lg text-slate-400">{D.total} {money(state.total)}</p>
                    {(state.change ?? 0) > 0 && (
                        <div>
                            <p className="text-lg text-slate-400">{D.change}</p>
                            <p className="text-7xl font-extrabold text-emerald-300">{money(state.change ?? 0)}</p>
                        </div>
                    )}
                    {(state.points_earned ?? 0) > 0 && <p className="text-xl text-amber-300">{D.pointsEarned(state.points_earned ?? 0)}</p>}
                </main>
            ) : lines.length === 0 ? (
                <main className="flex flex-1 items-center justify-center p-6">
                    <p className="text-3xl font-semibold text-slate-300">{D.welcome}</p>
                </main>
            ) : (
                <>
                    <main className="min-h-0 flex-1 overflow-y-auto px-6 py-4">
                        <ul className="divide-y divide-white/10">
                            {lines.map((l, i) => (
                                <li key={i} className="flex items-baseline justify-between gap-4 py-3 text-xl">
                                    <span className="min-w-0">
                                        <span className="block truncate font-medium">{l.name}</span>
                                        <span className="text-base text-slate-400">
                                            {qty(l.quantity)}{l.unit ? ` ${l.unit}` : ''} × {money(l.unit_price)}
                                            {l.list_price ? <span className="ml-2 text-slate-500 line-through">{money(l.list_price)}</span> : null}
                                        </span>
                                    </span>
                                    <span className="shrink-0 font-semibold tabular-nums">{money(l.total)}</span>
                                </li>
                            ))}
                        </ul>
                    </main>
                    <footer className="space-y-1 border-t border-white/10 px-6 py-5">
                        {(state?.discount ?? 0) > 0 && (
                            <p className="flex justify-between text-lg text-emerald-300">
                                <span>{D.discount}</span>
                                <span>−{money(state?.discount ?? 0)}</span>
                            </p>
                        )}
                        <p className="flex items-end justify-between">
                            <span className="text-2xl font-semibold">{D.total}</span>
                            <span className="text-6xl font-extrabold text-amber-300 tabular-nums">{money(state?.total ?? 0)}</span>
                        </p>
                    </footer>
                </>
            )}
        </div>
    );
}
