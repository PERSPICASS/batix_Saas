import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { useShopSettings } from '@/Components/Currency';
import { useLocale } from '@/contexts/LocaleContext';
import { formatDateTime, formatTime } from '@/utils/dateFormat';
import { useRoute } from '@/utils/route';
import { MomoCheck, SessionSale, SessionSummary } from '@/Components/Pos/RegisterPanels';
import { Head, Link } from '@inertiajs/react';
import { Printer } from 'lucide-react';

interface ReportSession extends SessionSummary {
    closed_at: string | null;
    closed_by_name: string | null;
    expected_cash: number | null;
    counted_cash: number | null;
    closing_notes: string | null;
    closing_approved_by_name: string | null;
}

interface Movement {
    id: number;
    amount: string;
    type: 'out' | 'in';
    reason: string;
    expense_id: number | null;
    user: { id: number; name: string } | null;
    created_at: string;
}

interface Props {
    session: ReportSession;
    sales: SessionSale[];
    movements: Movement[];
}

const card = 'rounded-2xl border border-gray-200 bg-white p-5 dark:border-white/10 dark:bg-white/5 print:border-0 print:p-0';

export default function CashRegistersShow({ session, sales, movements }: Props) {
    const { t, locale } = useLocale();
    const route = useRoute();
    const { formatCurrency } = useShopSettings();
    const labels = t.common.payment as Record<string, string>;

    const expected = session.expected_cash ?? session.expected_now;
    const diff = session.counted_cash !== null ? Math.round((session.counted_cash - expected) * 100) / 100 : null;
    const others = Object.entries(session.totals_by_method).filter(([m]) => m !== 'cash');

    const row = (label: string, value: string, strong = false) => (
        <div className={`flex justify-between py-1 text-sm ${strong ? 'font-semibold text-slate-900 dark:text-white' : 'text-slate-600 dark:text-slate-300'}`}>
            <span>{label}</span>
            <span className="tabular-nums">{value}</span>
        </div>
    );

    return (
        <AuthenticatedLayout header={<h1 className="text-xl font-semibold text-slate-900 dark:text-white">{t.cashRegister.report}</h1>}>
            <Head title={`${t.cashRegister.report} — ${session.register?.name ?? ''}`} />

            <div className="mx-auto max-w-3xl space-y-4">
                <div className="flex items-center justify-between gap-3 print:hidden">
                    <Link href={route('cash-registers.sessions.index')} className="text-sm text-slate-500 hover:underline dark:text-slate-400">
                        ← {t.cashRegister.history}
                    </Link>
                    <button type="button" onClick={() => window.print()} className="inline-flex items-center gap-2 rounded-lg bg-amber-300 px-4 py-2 text-sm font-semibold text-slate-950 hover:bg-amber-200">
                        <Printer className="size-4" />
                        {t.cashRegister.print}
                    </button>
                </div>

                <section className={card}>
                    <div className="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <h2 className="text-lg font-bold text-slate-900 dark:text-white">{session.register?.name}</h2>
                            <p className="text-sm text-slate-500 dark:text-slate-400">
                                {t.cashRegister.openedBy} {session.opened_by_name} · {formatDateTime(session.opened_at, locale)}
                            </p>
                            {session.closed_at && (
                                <p className="text-sm text-slate-500 dark:text-slate-400">
                                    {t.cashRegister.closedBy} {session.closed_by_name} · {formatDateTime(session.closed_at, locale)}
                                </p>
                            )}
                        </div>
                        <span className={`rounded-full px-3 py-1 text-xs font-medium ${session.closed_at ? 'bg-gray-100 text-slate-600 dark:bg-white/10 dark:text-slate-300' : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-400/15 dark:text-emerald-300'}`}>
                            {session.closed_at ? t.cashRegister.closed : t.cashRegister.openNow} · {t.cashRegister.salesCount(session.sales_count)}
                        </span>
                    </div>

                    <div className="mt-4 grid gap-6 sm:grid-cols-2">
                        <div>
                            {row(t.cashRegister.float, formatCurrency(session.opening_float))}
                            {row(t.cashRegister.cashTaken, `+ ${formatCurrency(session.totals_by_method.cash ?? 0)}`)}
                            {session.cash_out !== 0 && row(t.cashRegister.cashOuts, `− ${formatCurrency(session.cash_out)}`)}
                            {session.cash_refunds > 0 && row(t.cashRegister.refunds, `− ${formatCurrency(session.cash_refunds)}`)}
                            <div className="mt-1 border-t border-gray-200 pt-1 dark:border-white/10">
                                {row(t.cashRegister.expected, formatCurrency(expected), true)}
                                {session.counted_cash !== null && row(t.cashRegister.counted, formatCurrency(session.counted_cash), true)}
                            </div>
                            {diff !== null && (
                                <div className={`mt-2 flex justify-between rounded-lg px-3 py-2 text-sm font-semibold ${diff === 0 ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-400/15 dark:text-emerald-300' : 'bg-rose-50 text-rose-700 dark:bg-rose-400/15 dark:text-rose-300'}`}>
                                    <span>{t.cashRegister.difference}</span>
                                    <span className="tabular-nums">{diff > 0 ? '+' : ''}{formatCurrency(diff)}</span>
                                </div>
                            )}
                        </div>
                        <div>
                            {others.length > 0 && (
                                <>
                                    <p className="mb-1 text-xs uppercase tracking-wide text-slate-500">{t.cashRegister.otherMethods}</p>
                                    {others.map(([m, v]) => <div key={m}>{row(labels[m] ?? m, formatCurrency(v))}</div>)}
                                </>
                            )}
                            {session.closing_notes && (
                                <p className="mt-3 rounded-lg bg-gray-50 p-3 text-sm text-slate-600 dark:bg-white/5 dark:text-slate-300">
                                    <span className="font-medium">{t.cashRegister.notes} :</span> {session.closing_notes}
                                </p>
                            )}
                            {session.closing_approved_by_name && (
                                <p className="mt-2 text-sm text-slate-600 dark:text-slate-300">
                                    <span className="font-medium">{t.cashRegister.differenceApprovedBy} :</span> {session.closing_approved_by_name}
                                </p>
                            )}
                        </div>
                    </div>
                </section>

                {(session.counted_breakdown || (session.mobile_money && session.mobile_money.payments.length > 0)) && (
                    <section className={`${card} grid gap-6 sm:grid-cols-2`}>
                        {session.counted_breakdown && Object.keys(session.counted_breakdown).length > 0 && (
                            <div>
                                <p className="mb-1 text-xs uppercase tracking-wide text-slate-500">{t.cashRegister.breakdown}</p>
                                {Object.entries(session.counted_breakdown)
                                    .sort(([a], [b]) => Number(b) - Number(a))
                                    .map(([d, n]) => <div key={d}>{row(`${new Intl.NumberFormat('fr-FR').format(Number(d))} × ${n}`, formatCurrency(Number(d) * n))}</div>)}
                            </div>
                        )}
                        <div className="text-slate-700 dark:text-slate-200">
                            <MomoCheck data={session.mobile_money} dark={false} detailed />
                        </div>
                    </section>
                )}

                {movements.length > 0 && (
                    <section className={card}>
                        <h3 className="mb-2 font-semibold text-slate-900 dark:text-white">{t.cashRegister.movements}</h3>
                        <ul className="divide-y divide-gray-100 text-sm dark:divide-white/5">
                            {movements.map((m) => (
                                <li key={m.id} className="flex justify-between gap-3 py-2 text-slate-700 dark:text-slate-200">
                                    <span>
                                        {formatTime(m.created_at, locale)} · {m.reason}
                                        {m.expense_id && <span className="ml-2 rounded bg-amber-100 px-1.5 text-xs text-amber-800 dark:bg-amber-300/15 dark:text-amber-300">{t.cashRegister.expense}</span>}
                                        {m.user && <span className="ml-2 text-xs text-slate-500">{m.user.name}</span>}
                                    </span>
                                    <span className="tabular-nums">{m.type === 'out' ? '−' : '+'} {formatCurrency(parseFloat(m.amount))}</span>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                <section className={card}>
                    <h3 className="mb-2 font-semibold text-slate-900 dark:text-white">{t.cashRegister.sessionSales}</h3>
                    {sales.length === 0 ? (
                        <p className="py-4 text-sm text-slate-500">{t.cashRegister.noSales}</p>
                    ) : (
                        <table className="min-w-full text-sm">
                            <thead className="text-left text-xs uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th className="py-2">{t.cashRegister.ticket}</th>
                                    <th className="py-2">{t.cashRegister.status}</th>
                                    <th className="py-2 text-right">{t.cashRegister.total}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100 dark:divide-white/5">
                                {sales.map((s) => (
                                    <tr key={s.id} className="text-slate-700 dark:text-slate-200">
                                        <td className="py-2">
                                            <Link href={route('sales.show', { sale: s.id })} className="font-medium hover:underline print:no-underline">{s.ticket_number}</Link>
                                            <span className="ml-2 text-xs text-slate-500">{formatTime(s.created_at, locale)}</span>
                                        </td>
                                        <td className="py-2 text-xs">
                                            {s.status === 'cancelled'
                                                ? <span className="text-rose-600 dark:text-rose-300">{t.cashRegister.cancelled}</span>
                                                : s.payments.map((p) => labels[p.method] ?? p.method).join(' + ') || (labels[s.payment_method] ?? s.payment_method)}
                                        </td>
                                        <td className={`py-2 text-right tabular-nums ${s.status === 'cancelled' ? 'text-slate-400 line-through' : ''}`}>
                                            {formatCurrency(parseFloat(s.total))}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
