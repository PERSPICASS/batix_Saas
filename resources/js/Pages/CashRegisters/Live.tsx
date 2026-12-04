import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { useLocale } from '@/contexts/LocaleContext';
import { useRoute } from '@/utils/route';
import { Head, Link, router } from '@inertiajs/react';
import { Activity, AlertTriangle, Clock, RefreshCw } from 'lucide-react';
import { useEffect } from 'react';

interface OpenRow {
    id: number;
    shop: string | null;
    currency: string | null;
    register: string | null;
    opened_by_name: string | null;
    opened_at: string;
    sales_count: number;
    last_sale_at: string | null;
    revenue: number;
    totals_by_method: Record<string, number>;
    expected_cash: number;
    cash_out: number;
    cash_refunds: number;
    discount: number;
    discount_rate: number;
    momo_missing: number;
    momo_duplicates: number;
    approvals: number;
    alerts: string[];
}

interface ClosedRow {
    id: number;
    shop: string | null;
    currency: string | null;
    register: string | null;
    opened_by_name: string | null;
    closed_at: string;
    expected_cash: number;
    counted_cash: number;
    difference: number;
}

const REFRESH_MS = 30_000;

/** Le suivi des caisses ouvertes, rechargé toutes les 30 secondes (LiveRegistersController). */
export default function Live({ open, closedToday, refreshedAt }: { open: OpenRow[]; closedToday: ClosedRow[]; refreshedAt: string }) {
    const { t, locale } = useLocale();
    const route = useRoute();
    const L = t.cashRegister.live;

    useEffect(() => {
        const timer = setInterval(() => {
            if (document.visibilityState === 'visible') {
                router.reload({ only: ['open', 'closedToday', 'refreshedAt'] });
            }
        }, REFRESH_MS);
        return () => clearInterval(timer);
    }, []);

    // Plusieurs boutiques, plusieurs devises possibles : chaque ligne porte la sienne.
    const money = (amount: number, currency: string | null) =>
        new Intl.NumberFormat(locale, { style: 'currency', currency: currency || 'XOF', maximumFractionDigits: 0 }).format(amount);
    const time = (iso: string | null) => (iso ? new Date(iso).toLocaleTimeString(locale, { hour: '2-digit', minute: '2-digit' }) : '—');
    const labels = t.common.payment as Record<string, string>;

    return (
        <AuthenticatedLayout header={<h1 className="text-xl font-semibold text-slate-900 dark:text-white">{L.title}</h1>}>
            <Head title={L.title} />

            <div className="mx-auto max-w-7xl space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className="flex items-center gap-2 text-sm text-slate-500 dark:text-slate-400">
                        <span className="relative flex size-2.5">
                            <span className="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-400 opacity-60" />
                            <span className="relative inline-flex size-2.5 rounded-full bg-emerald-400" />
                        </span>
                        {L.refreshed(time(refreshedAt))}
                    </p>
                    <button
                        type="button"
                        onClick={() => router.reload({ only: ['open', 'closedToday', 'refreshedAt'] })}
                        className="inline-flex items-center gap-2 rounded-lg border border-white/15 px-3 py-2 text-sm text-slate-200 hover:bg-white/10"
                    >
                        <RefreshCw className="size-4" />
                        {L.refresh}
                    </button>
                </div>

                {open.length === 0 ? (
                    <div className="rounded-2xl border border-white/10 bg-white/5 px-6 py-12 text-center text-slate-400">
                        <Activity className="mx-auto mb-3 size-8 text-slate-500" />
                        {L.none}
                    </div>
                ) : (
                    <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                        {open.map((s) => (
                            <Link
                                key={s.id}
                                href={route('cash-registers.sessions.show', { session: s.id })}
                                className={`block space-y-4 rounded-2xl border bg-white/5 p-5 transition hover:bg-white/10 ${s.alerts.length ? 'border-orange-400/40' : 'border-white/10'}`}
                            >
                                <div className="flex items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <p className="truncate text-lg font-semibold text-white">{s.register ?? '—'}</p>
                                        <p className="truncate text-sm text-slate-400">{s.shop} · {s.opened_by_name}</p>
                                    </div>
                                    <span className="flex shrink-0 items-center gap-1 text-xs text-slate-400">
                                        <Clock className="size-3.5" />
                                        {L.since(time(s.opened_at))}
                                    </span>
                                </div>

                                <div className="grid grid-cols-2 gap-3">
                                    <div className="rounded-xl bg-slate-950/60 px-3 py-2">
                                        <p className="text-xs text-slate-400">{L.revenue}</p>
                                        <p className="text-lg font-bold text-amber-300">{money(s.revenue, s.currency)}</p>
                                        <p className="text-xs text-slate-500">{L.sales(s.sales_count)} · {L.lastSale(time(s.last_sale_at))}</p>
                                    </div>
                                    <div className="rounded-xl bg-slate-950/60 px-3 py-2">
                                        <p className="text-xs text-slate-400">{L.expectedCash}</p>
                                        <p className="text-lg font-bold text-white">{money(s.expected_cash, s.currency)}</p>
                                        {(s.cash_out > 0 || s.cash_refunds > 0) && (
                                            <p className="text-xs text-slate-500">{L.outflows(money(s.cash_out + s.cash_refunds, s.currency))}</p>
                                        )}
                                    </div>
                                </div>

                                {Object.keys(s.totals_by_method).length > 0 && (
                                    <ul className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-400">
                                        {Object.entries(s.totals_by_method).map(([method, amount]) => (
                                            <li key={method}>{labels[method] ?? method} <span className="text-slate-200">{money(amount, s.currency)}</span></li>
                                        ))}
                                    </ul>
                                )}

                                {s.discount > 0 && (
                                    <p className="text-xs text-slate-400">{L.discount(money(s.discount, s.currency), new Intl.NumberFormat(locale, { maximumFractionDigits: 1 }).format(s.discount_rate))}</p>
                                )}

                                {s.alerts.length > 0 && (
                                    <ul className="space-y-1 rounded-xl border border-orange-400/30 bg-orange-500/10 px-3 py-2 text-xs text-orange-200">
                                        {s.alerts.map((a) => (
                                            <li key={a} className="flex items-center gap-1.5">
                                                <AlertTriangle className="size-3.5 shrink-0" />
                                                {a === 'momo_missing' ? L.alerts.momoMissing(s.momo_missing)
                                                    : a === 'momo_duplicate' ? L.alerts.momoDuplicate(s.momo_duplicates)
                                                    : a === 'big_discount' ? L.alerts.bigDiscount
                                                    : L.alerts.approvals(s.approvals)}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </Link>
                        ))}
                    </div>
                )}

                {closedToday.length > 0 && (
                    <section className="rounded-2xl border border-white/10 bg-white/5">
                        <h2 className="border-b border-white/10 px-5 py-3 font-semibold text-white">{L.closedToday}</h2>
                        <ul className="divide-y divide-white/5">
                            {closedToday.map((c) => (
                                <li key={c.id}>
                                    <Link href={route('cash-registers.sessions.show', { session: c.id })} className="flex flex-wrap items-center justify-between gap-2 px-5 py-3 text-sm hover:bg-white/5">
                                        <span className="text-slate-200">{c.register} · {c.shop} · {c.opened_by_name}</span>
                                        <span className="flex items-center gap-4">
                                            <span className="text-slate-400">{L.closedAt(time(c.closed_at))}</span>
                                            <span className={`font-semibold ${c.difference === 0 ? 'text-emerald-300' : 'text-orange-300'}`}>
                                                {c.difference === 0 ? L.balanced : `${c.difference > 0 ? '+' : ''}${money(c.difference, c.currency)}`}
                                            </span>
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
