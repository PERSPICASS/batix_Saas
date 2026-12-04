import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { useShopSettings } from '@/Components/Currency';
import { useLocale } from '@/contexts/LocaleContext';
import { useRoute } from '@/utils/route';
import { Head, Link, router } from '@inertiajs/react';
import { AlertTriangle, Printer } from 'lucide-react';

interface ZSession {
    id: number;
    register: { id: number; name: string } | null;
    opened_by_name: string | null;
    opened_at: string;
    closed_at: string | null;
    closed_by_name: string | null;
    opening_float: number;
    expected_cash: number | null;
    counted_cash: number | null;
    expected_now: number;
    sales_count: number;
    revenue: number;
}

interface Props {
    date: string;
    shop: { id: number; name: string };
    sessions: ZSession[];
    totals: {
        sales_count: number;
        revenue: number;
        by_method: Record<string, number>;
        opening_float: number;
        cash_out: number;
        cash_refunds: number;
        expected_cash: number;
        counted_cash: number;
        difference: number;
        open_sessions: number;
    };
    outside: { count: number; revenue: number };
}

const card = 'rounded-2xl border border-gray-200 bg-white p-5 dark:border-white/10 dark:bg-white/5 print:border-0 print:p-0';
const time = (iso: string) => new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

export default function ZReport({ date, shop, sessions, totals, outside }: Props) {
    const { t, locale } = useLocale();
    const route = useRoute();
    const { formatCurrency } = useShopSettings();
    const labels = t.common.payment as Record<string, string>;
    const longDate = new Date(`${date}T12:00:00`).toLocaleDateString(locale, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });

    const row = (label: string, value: string, strong = false) => (
        <div className={`flex justify-between py-1 text-sm ${strong ? 'font-semibold text-slate-900 dark:text-white' : 'text-slate-600 dark:text-slate-300'}`}>
            <span>{label}</span>
            <span className="tabular-nums">{value}</span>
        </div>
    );

    return (
        <AuthenticatedLayout header={<h1 className="text-xl font-semibold text-slate-900 dark:text-white">{t.cashRegister.zReport}</h1>}>
            <Head title={t.cashRegister.zTitle(date)} />

            <div className="mx-auto max-w-4xl space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3 print:hidden">
                    <Link href={route('cash-registers.sessions.index')} className="text-sm text-slate-500 hover:underline dark:text-slate-400">
                        ← {t.cashRegister.history}
                    </Link>
                    <div className="flex items-center gap-2">
                        <label className="text-sm text-slate-600 dark:text-slate-300" htmlFor="z-date">{t.cashRegister.day}</label>
                        <input
                            id="z-date"
                            type="date"
                            value={date}
                            max={new Date().toLocaleDateString('sv')}
                            onChange={(e) => e.target.value && router.get(route('cash-registers.z-report'), { date: e.target.value }, { preserveScroll: true })}
                            className="rounded-lg border-gray-300 text-sm dark:border-white/15 dark:bg-slate-950 dark:text-white"
                        />
                        <button type="button" onClick={() => window.print()} className="inline-flex items-center gap-2 rounded-lg bg-amber-300 px-4 py-2 text-sm font-semibold text-slate-950 hover:bg-amber-200">
                            <Printer className="size-4" />
                            {t.cashRegister.print}
                        </button>
                    </div>
                </div>

                <section className={card}>
                    <h2 className="text-lg font-bold text-slate-900 dark:text-white">{shop.name}</h2>
                    <p className="text-sm capitalize text-slate-500 dark:text-slate-400">{longDate}</p>

                    <div className="mt-4 grid gap-6 sm:grid-cols-2">
                        <div>
                            {row(t.cashRegister.sessionsRevenue, formatCurrency(totals.revenue))}
                            {outside.count > 0 && row(t.cashRegister.outsideSessions(outside.count), formatCurrency(outside.revenue))}
                            <div className="mt-1 border-t border-gray-200 pt-1 dark:border-white/10">
                                {row(`${t.cashRegister.dayRevenue} · ${t.cashRegister.salesCount(totals.sales_count + outside.count)}`, formatCurrency(totals.revenue + outside.revenue), true)}
                            </div>

                            <p className="mb-1 mt-4 text-xs uppercase tracking-wide text-slate-500">{t.cashRegister.byMethod}</p>
                            {Object.keys(totals.by_method).length === 0
                                ? <p className="text-sm text-slate-500">—</p>
                                : Object.entries(totals.by_method).map(([m, v]) => <div key={m}>{row(labels[m] ?? m, formatCurrency(v))}</div>)}
                        </div>
                        <div>
                            {row(t.cashRegister.float, formatCurrency(totals.opening_float))}
                            {row(t.cashRegister.cashOuts, formatCurrency(totals.cash_out))}
                            {totals.cash_refunds > 0 && row(t.cashRegister.refunds, formatCurrency(totals.cash_refunds))}
                            <div className="mt-1 border-t border-gray-200 pt-1 dark:border-white/10">
                                {row(t.cashRegister.expected, formatCurrency(totals.expected_cash), true)}
                                {row(t.cashRegister.counted, formatCurrency(totals.counted_cash), true)}
                            </div>
                            <div className={`mt-2 flex justify-between rounded-lg px-3 py-2 text-sm font-semibold ${totals.difference === 0 ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-400/15 dark:text-emerald-300' : 'bg-rose-50 text-rose-700 dark:bg-rose-400/15 dark:text-rose-300'}`}>
                                <span>{t.cashRegister.difference}</span>
                                <span className="tabular-nums">{totals.difference > 0 ? '+' : ''}{formatCurrency(totals.difference)}</span>
                            </div>
                            {totals.open_sessions > 0 && (
                                <p className="mt-2 flex items-start gap-2 text-xs text-amber-700 dark:text-amber-300">
                                    <AlertTriangle className="mt-0.5 size-3.5 shrink-0" />
                                    {t.cashRegister.openSessions(totals.open_sessions)}
                                </p>
                            )}
                        </div>
                    </div>
                </section>

                <section className={`${card} overflow-x-auto`}>
                    <h3 className="mb-2 font-semibold text-slate-900 dark:text-white">{t.cashRegister.sessions}</h3>
                    {sessions.length === 0 ? (
                        <p className="py-4 text-sm text-slate-500">{t.cashRegister.noSessionsDay}</p>
                    ) : (
                        <table className="min-w-full text-sm">
                            <thead className="text-left text-xs uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th className="py-2 pr-3">{t.cashRegister.register}</th>
                                    <th className="py-2 pr-3">{t.cashRegister.openedBy}</th>
                                    <th className="py-2 pr-3 text-right">{t.cashRegister.total}</th>
                                    <th className="py-2 pr-3 text-right">{t.cashRegister.expected}</th>
                                    <th className="py-2 pr-3 text-right">{t.cashRegister.counted}</th>
                                    <th className="py-2 text-right">{t.cashRegister.difference}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100 dark:divide-white/5">
                                {sessions.map((s) => {
                                    const diff = s.counted_cash !== null && s.expected_cash !== null ? Math.round((s.counted_cash - s.expected_cash) * 100) / 100 : null;
                                    return (
                                        <tr key={s.id} className="text-slate-700 dark:text-slate-200">
                                            <td className="py-2 pr-3">
                                                <Link href={route('cash-registers.sessions.show', { session: s.id })} className="font-medium hover:underline print:no-underline">{s.register?.name ?? '—'}</Link>
                                                <span className="block text-xs text-slate-500">
                                                    {time(s.opened_at)} – {s.closed_at ? time(s.closed_at) : t.cashRegister.openNow}
                                                </span>
                                            </td>
                                            <td className="py-2 pr-3">{s.opened_by_name}<span className="block text-xs text-slate-500">{t.cashRegister.salesCount(s.sales_count)}</span></td>
                                            <td className="py-2 pr-3 text-right tabular-nums">{formatCurrency(s.revenue)}</td>
                                            <td className="py-2 pr-3 text-right tabular-nums">{formatCurrency(s.expected_cash ?? s.expected_now)}</td>
                                            <td className="py-2 pr-3 text-right tabular-nums">{s.counted_cash !== null ? formatCurrency(s.counted_cash) : '—'}</td>
                                            <td className={`py-2 text-right font-semibold tabular-nums ${diff === null ? '' : diff === 0 ? 'text-emerald-600 dark:text-emerald-300' : 'text-rose-600 dark:text-rose-300'}`}>
                                                {diff === null ? '—' : `${diff > 0 ? '+' : ''}${formatCurrency(diff)}`}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    )}
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
