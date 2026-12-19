import Modal from '@/Components/Modal';
import { useShopSettings } from '@/Components/Currency';
import { useLocale } from '@/contexts/LocaleContext';
import { formatTime } from '@/utils/dateFormat';
import { useRoute } from '@/utils/route';
import { useForm } from '@inertiajs/react';
import { FormEvent, ReactNode, useState } from 'react';
import { AlertTriangle, CheckCircle2, Lock, X } from 'lucide-react';
import { breakdownTotal, cleanBreakdown, denominationsFor } from '@/utils/denominations';
import { useManagerApproval } from '@/hooks/useManagerApproval';

export interface RegisterOption {
    id: number;
    name: string;
    open_by: string | null;
}

export interface SessionSummary {
    id: number;
    shop_id: number;
    register: { id: number; name: string } | null;
    opened_by_name: string | null;
    opened_at: string;
    opening_float: number;
    totals_by_method: Record<string, number>;
    cash_out: number;
    cash_refunds: number;
    expected_now: number;
    closing_approval_above: number;
    sales_count: number;
    mobile_money?: MomoCheckData;
    counted_breakdown?: Record<string, number> | null;
    display_code?: string | null;
}

export interface MomoCheckData {
    payments: {
        id: number; ticket_number: string | null; sale_id: number; method: string; amount: number;
        reference: string | null; missing: boolean; duplicate: boolean; created_at: string;
    }[];
    missing: number;
    duplicates: number;
}

export interface HeldSaleItem {
    product_id: number;
    product_name: string;
    quantity: number;
    unit_price: number;
}

export interface HeldSale {
    id: number;
    label: string;
    total: string;
    customer_id: number | null;
    user_id: number | null;
    created_at: string;
    cart: { items: HeldSaleItem[]; discount_input?: string | null; discount_mode?: 'amount' | 'percent' | null };
}

export interface SessionSale {
    id: number;
    ticket_number: string;
    total: string;
    status: string;
    payment_method: string;
    remaining_amount: string;
    created_at: string;
    payments: { id: number; method: string; amount: string }[];
}

const input = 'w-full rounded-xl border border-white/15 bg-slate-950 px-4 py-3 text-white placeholder-slate-500 focus:border-amber-300 focus:outline-none focus:ring-0';
const primary = 'w-full rounded-xl bg-amber-300 py-3 text-base font-bold text-slate-950 hover:bg-amber-200 disabled:opacity-40';

function Panel({ show, onClose, title, children, wide = false }: { show: boolean; onClose: () => void; title: string; children: ReactNode; wide?: boolean }) {
    const { t } = useLocale();
    return (
        <Modal show={show} onClose={onClose} maxWidth={wide ? '2xl' : 'md'}>
            <div className="space-y-4 bg-slate-900 p-6 text-slate-100">
                <div className="flex items-center justify-between">
                    <h2 className="text-xl font-bold">{title}</h2>
                    <button type="button" onClick={onClose} aria-label={t.common.actions.close} className="rounded-lg bg-white/5 p-2 text-slate-300 hover:bg-white/10">
                        <X className="size-5" />
                    </button>
                </div>
                {children}
            </div>
        </Modal>
    );
}

/** Ouvrir la caisse : on choisit la caisse et on compte le fond du tiroir. */
export function OpenRegisterCard({ registers }: { registers: RegisterOption[] }) {
    const { t } = useLocale();
    const route = useRoute();
    const free = registers.find((r) => !r.open_by);
    const { data, setData, post, processing, errors } = useForm({
        cash_register_id: free ? String(free.id) : '',
        opening_float: '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        post(route('cash-registers.sessions.open'), { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className="space-y-4 rounded-2xl border border-amber-300/40 bg-amber-300/5 p-5">
            <div className="flex items-start gap-3">
                <Lock className="mt-0.5 size-5 shrink-0 text-amber-300" />
                <div>
                    <p className="font-semibold text-white">{t.cashRegister.openTitle}</p>
                    <p className="text-sm text-slate-400">{t.cashRegister.openHelp}</p>
                </div>
            </div>
            <div className="grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                <label className="space-y-1 text-sm text-slate-300">
                    <span>{t.cashRegister.register}</span>
                    <select value={data.cash_register_id} onChange={(e) => setData('cash_register_id', e.target.value)} className={input}>
                        {registers.map((r) => (
                            <option key={r.id} value={r.id} disabled={!!r.open_by}>
                                {r.name}{r.open_by ? ` — ${t.cashRegister.busy(r.open_by)}` : ''}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="space-y-1 text-sm text-slate-300">
                    <span>{t.cashRegister.openingFloat}</span>
                    <input type="number" min="0" step="any" inputMode="decimal" value={data.opening_float}
                        onChange={(e) => setData('opening_float', e.target.value)} placeholder="0" className={input} />
                </label>
                <button type="submit" disabled={processing || !data.cash_register_id} className="rounded-xl bg-amber-300 px-5 py-3 font-bold text-slate-950 hover:bg-amber-200 disabled:opacity-40">
                    {t.cashRegister.open}
                </button>
            </div>
            {(errors.cash_register_id || errors.opening_float) && (
                <p className="text-sm text-rose-300">{errors.cash_register_id || errors.opening_float}</p>
            )}
        </form>
    );
}

export function CashOutModal({ show, onClose, session, needsApproval = false }: { show: boolean; onClose: () => void; session: SessionSummary; needsApproval?: boolean }) {
    const { t } = useLocale();
    const route = useRoute();
    const { formatCurrency } = useShopSettings();
    const { data, setData, post, transform, processing, errors, reset } = useForm({ amount: '', reason: '', as_expense: true });
    const approval = useManagerApproval(needsApproval, session.shop_id);

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        // Un caissier fait valider la sortie par le gérant (code PIN) avant de l'envoyer.
        const token = await approval.request('cash_out', formatCurrency(parseFloat(data.amount) || 0));
        if (token === undefined) return;
        transform((form) => ({ ...form, approval_token: token }));
        post(route('cash-registers.sessions.cash-out', { session: session.id }), {
            preserveScroll: true,
            onSuccess: () => { reset(); onClose(); },
        });
    };

    const close = () => { approval.cancel(); onClose(); };

    return (
        <Panel show={show} onClose={close} title={t.cashRegister.cashOut}>
            {approval.prompt ?? (
            <form onSubmit={submit} className="space-y-4">
                <p className="text-sm text-slate-400">{t.cashRegister.inDrawer(formatCurrency(session.expected_now))}</p>
                <label className="block space-y-1 text-sm text-slate-300">
                    <span>{t.cashRegister.amount}</span>
                    <input type="number" min="0" step="any" inputMode="decimal" required autoFocus value={data.amount}
                        onChange={(e) => setData('amount', e.target.value)} className={input} />
                    {errors.amount && <span className="text-rose-300">{errors.amount}</span>}
                </label>
                <label className="block space-y-1 text-sm text-slate-300">
                    <span>{t.cashRegister.reason}</span>
                    <input type="text" required maxLength={255} value={data.reason} placeholder={t.cashRegister.reasonPlaceholder}
                        onChange={(e) => setData('reason', e.target.value)} className={input} />
                    {errors.reason && <span className="text-rose-300">{errors.reason}</span>}
                </label>
                <label className="flex items-start gap-3 rounded-xl bg-white/5 p-3 text-sm">
                    <input type="checkbox" checked={data.as_expense} onChange={(e) => setData('as_expense', e.target.checked)}
                        className="mt-0.5 rounded border-white/20 bg-slate-950 text-amber-300 focus:ring-amber-300" />
                    <span>
                        <span className="font-medium text-white">{t.cashRegister.asExpense}</span>
                        <span className="block text-slate-400">{t.cashRegister.asExpenseHelp}</span>
                    </span>
                </label>
                {(errors as Record<string, string>).approval && <p className="text-sm text-rose-300">{(errors as Record<string, string>).approval}</p>}
                <button type="submit" disabled={processing} className={primary}>{t.cashRegister.save}</button>
            </form>
            )}
        </Panel>
    );
}

/** Le détail des espèces attendues, partagé par la clôture et le rapport. */
export function CashBreakdown({ session }: { session: SessionSummary }) {
    const { t } = useLocale();
    const { formatCurrency } = useShopSettings();
    const labels = t.common.payment as Record<string, string>;
    const others = Object.entries(session.totals_by_method).filter(([m]) => m !== 'cash');

    const row = (label: string, amount: number, sign = '') => (
        <div className="flex justify-between text-sm">
            <span className="text-slate-400">{label}</span>
            <span className="tabular-nums text-white">{sign}{formatCurrency(amount)}</span>
        </div>
    );

    return (
        <div className="space-y-2">
            {row(t.cashRegister.float, session.opening_float)}
            {row(t.cashRegister.cashTaken, session.totals_by_method.cash ?? 0, '+ ')}
            {session.cash_out > 0 && row(t.cashRegister.cashOuts, session.cash_out, '− ')}
            {session.cash_refunds > 0 && row(t.cashRegister.refunds, session.cash_refunds, '− ')}
            <div className="flex justify-between border-t border-white/10 pt-2 font-semibold">
                <span>{t.cashRegister.expected}</span>
                <span className="tabular-nums">{formatCurrency(session.expected_now)}</span>
            </div>
            {others.length > 0 && (
                <div className="space-y-1 pt-2">
                    <p className="text-xs uppercase tracking-wide text-slate-500">{t.cashRegister.otherMethods}</p>
                    {others.map(([m, v]) => <div key={m}>{row(labels[m] ?? m, v)}</div>)}
                </div>
            )}
        </div>
    );
}

/**
 * Le rapprochement mobile money de la session : chaque paiement, sa référence, et les
 * oublis ou doublons à vérifier sur le relevé de l'opérateur.
 */
export function MomoCheck({ data, dark = true, detailed = false }: { data?: MomoCheckData; dark?: boolean; detailed?: boolean }) {
    const { t, locale } = useLocale();
    const { formatCurrency } = useShopSettings();
    const labels = t.common.payment as Record<string, string>;
    if (!data) return null;

    const muted = dark ? 'text-slate-400' : 'text-slate-500 dark:text-slate-400';
    const flagged = data.missing > 0 || data.duplicates > 0;
    const rows = detailed ? data.payments : data.payments.filter((p) => p.missing || p.duplicate);

    return (
        <div className="space-y-2">
            <p className={`text-xs uppercase tracking-wide ${muted}`}>{t.cashRegister.momoCheck}</p>
            {data.payments.length === 0 ? (
                <p className={`text-sm ${muted}`}>{t.cashRegister.momoNone}</p>
            ) : flagged ? (
                <p className="flex items-start gap-2 text-sm font-medium text-amber-600 dark:text-amber-300">
                    <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                    {[data.missing > 0 && t.cashRegister.momoMissing(data.missing), data.duplicates > 0 && t.cashRegister.momoDuplicates(data.duplicates)].filter(Boolean).join(' · ')}
                </p>
            ) : (
                <p className="flex items-center gap-2 text-sm text-emerald-600 dark:text-emerald-300">
                    <CheckCircle2 className="size-4" />
                    {t.cashRegister.momoAllGood(data.payments.length)}
                </p>
            )}
            {rows.length > 0 && (
                <ul className="max-h-48 space-y-1 overflow-y-auto text-sm">
                    {rows.map((p) => (
                        <li key={p.id} className="flex items-center justify-between gap-3">
                            <span className="min-w-0 truncate">
                                <span className={muted}>{formatTime(p.created_at, locale)} · {p.ticket_number} · {labels[p.method] ?? p.method}</span>
                                {' '}
                                {p.reference
                                    ? <span className={`font-mono ${p.duplicate ? 'text-rose-600 dark:text-rose-300' : ''}`}>{p.reference}{p.duplicate && ` (${t.cashRegister.duplicate})`}</span>
                                    : <span className="text-amber-600 dark:text-amber-300">{t.cashRegister.noReference}</span>}
                            </span>
                            <span className="shrink-0 tabular-nums">{formatCurrency(p.amount)}</span>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

export function CloseRegisterModal({ show, onClose, session, needsApproval = false }: { show: boolean; onClose: () => void; session: SessionSummary; needsApproval?: boolean }) {
    const { t } = useLocale();
    const route = useRoute();
    const { formatCurrency, currency } = useShopSettings();
    const denominations = denominationsFor(currency);
    const [byDenomination, setByDenomination] = useState(denominations !== null);
    const [counts, setCounts] = useState<Record<string, string>>({});
    const { data, setData, post, processing, errors, transform } = useForm({ counted_cash: '', closing_notes: '' });

    const counted = byDenomination ? breakdownTotal(counts) : parseFloat(data.counted_cash);
    const hasCount = byDenomination ? Object.values(counts).some((c) => c !== '') : data.counted_cash !== '';
    const diff = hasCount && Number.isFinite(counted) ? Math.round((counted - session.expected_now) * 100) / 100 : null;
    const bigDifference = diff !== null && Math.abs(diff) > session.closing_approval_above;
    const approval = useManagerApproval(needsApproval, session.shop_id);

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        // Un écart important : le gérant le valide (code PIN) avant l'envoi.
        const token = bigDifference ? await approval.request('close_difference', `${diff > 0 ? '+' : ''}${formatCurrency(diff)}`) : null;
        if (token === undefined) return;
        // Le billetage fait foi : le serveur en recalcule le total.
        transform((form) => byDenomination
            ? { closing_notes: form.closing_notes, counted_cash: counted, counted_breakdown: cleanBreakdown(counts), approval_token: token }
            : { ...form, approval_token: token });
        post(route('cash-registers.sessions.close', { session: session.id }));
    };

    const close = () => { approval.cancel(); onClose(); };

    return (
        <Panel show={show} onClose={close} title={t.cashRegister.closeTitle} wide>
            {approval.prompt ?? (
            <form onSubmit={submit} className="grid gap-6 md:grid-cols-2">
                <div className="space-y-4">
                    <CashBreakdown session={session} />
                    <div className="border-t border-white/10 pt-3">
                        <MomoCheck data={session.mobile_money} />
                    </div>
                </div>

                <div className="space-y-4">
                    {denominations && (
                        <div className="flex overflow-hidden rounded-lg border border-white/15 text-sm">
                            {[true, false].map((mode) => (
                                <button key={String(mode)} type="button" onClick={() => setByDenomination(mode)} aria-pressed={byDenomination === mode}
                                    className={`flex-1 px-3 py-2 font-medium ${byDenomination === mode ? 'bg-amber-300 text-slate-950' : 'text-slate-300 hover:bg-white/10'}`}>
                                    {mode ? t.cashRegister.countByDenomination : t.cashRegister.countTotalOnly}
                                </button>
                            ))}
                        </div>
                    )}

                    {byDenomination && denominations ? (
                        <div className="space-y-2">
                            <div className="max-h-72 space-y-1.5 overflow-y-auto pr-1">
                                {denominations.map((d) => {
                                    const n = Math.max(0, Math.floor(Number(counts[d]) || 0));
                                    return (
                                        <label key={d} className="flex items-center gap-3 rounded-lg bg-white/5 px-3 py-1.5 text-sm">
                                            <span className="w-16 shrink-0 text-right font-semibold tabular-nums">{new Intl.NumberFormat('fr-FR').format(d)}</span>
                                            <span className="text-slate-500">×</span>
                                            <input type="number" min="0" step="1" inputMode="numeric" value={counts[d] ?? ''} placeholder="0"
                                                onChange={(e) => setCounts((c) => ({ ...c, [d]: e.target.value }))}
                                                className="w-20 shrink-0 rounded-md border border-white/15 bg-slate-950 px-2 py-1 text-right text-white focus:border-amber-300 focus:outline-none focus:ring-0" />
                                            <span className="ml-auto truncate text-right tabular-nums text-slate-400">{n > 0 ? new Intl.NumberFormat('fr-FR').format(d * n) : ''}</span>
                                        </label>
                                    );
                                })}
                            </div>
                            <div className="flex justify-between rounded-xl bg-slate-950 px-4 py-3 text-lg font-bold">
                                <span>{t.cashRegister.denominationTotal}</span>
                                <span className="tabular-nums">{formatCurrency(counted)}</span>
                            </div>
                        </div>
                    ) : (
                        <label className="block space-y-1 text-sm text-slate-300">
                            <span>{t.cashRegister.counted}</span>
                            <input type="number" min="0" step="any" inputMode="decimal" required autoFocus value={data.counted_cash}
                                onChange={(e) => setData('counted_cash', e.target.value)} className={`${input} text-right text-2xl font-bold`} />
                        </label>
                    )}
                    {(errors.counted_cash || (errors as Record<string, string>).counted_breakdown) && (
                        <p className="text-sm text-rose-300">{errors.counted_cash || (errors as Record<string, string>).counted_breakdown}</p>
                    )}

                    {diff !== null && (
                        <div className={`flex justify-between rounded-xl px-4 py-3 font-semibold ${diff === 0 ? 'bg-emerald-400/15 text-emerald-300' : 'bg-rose-400/15 text-rose-300'}`}>
                            <span>{t.cashRegister.difference}</span>
                            <span className="tabular-nums">{diff > 0 ? '+' : ''}{formatCurrency(diff)}</span>
                        </div>
                    )}
                    <label className="block space-y-1 text-sm text-slate-300">
                        <span>{diff ? `${t.cashRegister.differenceReason} *` : `${t.cashRegister.notes} ${t.common.misc.optional}`}</span>
                        <textarea rows={2} required={Boolean(diff)} maxLength={500} value={data.closing_notes} onChange={(e) => setData('closing_notes', e.target.value)} className={input} />
                        {errors.closing_notes && <span className="block text-rose-300">{errors.closing_notes}</span>}
                    </label>
                    {needsApproval && bigDifference && (
                        <p className="text-sm text-amber-300">{t.cashRegister.differenceNeedsManager(formatCurrency(session.closing_approval_above))}</p>
                    )}
                    {(errors as Record<string, string>).approval && <p className="text-sm text-rose-300">{(errors as Record<string, string>).approval}</p>}
                    <button type="submit" disabled={processing || !hasCount} className={primary}>{t.cashRegister.confirmClose}</button>
                </div>
            </form>
            )}
        </Panel>
    );
}

export function HeldSalesModal({ show, onClose, heldSales, onResume, onDiscard, ticketInProgress }: {
    show: boolean; onClose: () => void; heldSales: HeldSale[];
    onResume: (held: HeldSale) => void; onDiscard: (held: HeldSale) => void; ticketInProgress: boolean;
}) {
    const { t, locale } = useLocale();
    const { formatCurrency } = useShopSettings();

    return (
        <Panel show={show} onClose={onClose} title={t.cashRegister.held(heldSales.length)} wide>
            {ticketInProgress && heldSales.length > 0 && <p className="text-sm text-amber-300">{t.cashRegister.replaceTicket}</p>}
            {heldSales.length === 0 ? (
                <p className="py-6 text-center text-sm text-slate-400">{t.cashRegister.heldEmpty}</p>
            ) : (
                <ul className="divide-y divide-white/5">
                    {heldSales.map((h) => (
                        <li key={h.id} className="flex items-center justify-between gap-3 py-3">
                            <div className="min-w-0">
                                <p className="truncate font-medium text-white">{h.label}</p>
                                <p className="text-xs text-slate-400">{formatTime(h.created_at, locale)} · {formatCurrency(parseFloat(h.total))}</p>
                            </div>
                            <div className="flex shrink-0 gap-2">
                                <button type="button" onClick={() => onDiscard(h)} className="rounded-lg px-3 py-2 text-sm text-slate-400 hover:bg-white/10 hover:text-white">
                                    {t.cashRegister.discard}
                                </button>
                                <button type="button" onClick={() => onResume(h)} className="rounded-lg bg-amber-300 px-4 py-2 text-sm font-semibold text-slate-950 hover:bg-amber-200">
                                    {t.cashRegister.resume}
                                </button>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </Panel>
    );
}

export function SessionSalesModal({ show, onClose, sales, session }: { show: boolean; onClose: () => void; sales: SessionSale[] | undefined; session: SessionSummary }) {
    const { t, locale } = useLocale();
    const { formatCurrency } = useShopSettings();
    const labels = t.common.payment as Record<string, string>;

    return (
        <Panel show={show} onClose={onClose} title={t.cashRegister.sessionSales} wide>
            <div className="flex flex-wrap gap-2">
                {Object.entries(session.totals_by_method).map(([m, v]) => (
                    <span key={m} className="rounded-full bg-white/5 px-3 py-1 text-sm text-slate-200">
                        {labels[m] ?? m} · <span className="font-semibold">{formatCurrency(v)}</span>
                    </span>
                ))}
            </div>
            {sales === undefined ? (
                <p className="py-6 text-center text-sm text-slate-400">{t.common.actions.processing}</p>
            ) : sales.length === 0 ? (
                <p className="py-6 text-center text-sm text-slate-400">{t.cashRegister.noSales}</p>
            ) : (
                <ul className="max-h-[60vh] divide-y divide-white/5 overflow-y-auto">
                    {sales.map((s) => (
                        <li key={s.id} className="flex items-center justify-between gap-3 py-2.5 text-sm">
                            <span className="min-w-0">
                                <span className="font-medium text-white">{s.ticket_number}</span>
                                <span className="ml-2 text-slate-400">{formatTime(s.created_at, locale)} · {labels[s.payment_method] ?? s.payment_method}</span>
                                {s.status === 'cancelled' && <span className="ml-2 text-rose-300">{t.cashRegister.cancelled}</span>}
                            </span>
                            <span className={`shrink-0 tabular-nums font-semibold ${s.status === 'cancelled' ? 'text-slate-500 line-through' : 'text-white'}`}>
                                {formatCurrency(parseFloat(s.total))}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </Panel>
    );
}

export interface LastSale {
    id: number;
    ticket_number: string;
    total: number;
    change: number;
    remaining: number;
    store_credit_kept: number;
    loyalty_points_earned?: number;
}

/** Après l'encaissement : la monnaie à rendre en grand, le ticket, le client suivant. */
export function SaleDoneModal({ sale, onClose, onPrint }: { sale: LastSale | null; onClose: () => void; onPrint: () => void }) {
    const { t } = useLocale();
    const { formatCurrency } = useShopSettings();

    return (
        <Panel show={sale !== null} onClose={onClose} title={sale ? `${t.cashRegister.saleDone} · ${sale.ticket_number}` : ''}>
            {sale && (
                <div className="space-y-5">
                    <div className="rounded-2xl bg-amber-300/10 p-6 text-center">
                        {sale.change > 0 ? (
                            <>
                                <p className="text-sm uppercase tracking-wide text-amber-200">{t.cashRegister.changeDue}</p>
                                <p className="mt-1 text-5xl font-extrabold tabular-nums text-amber-300">{formatCurrency(sale.change)}</p>
                            </>
                        ) : (
                            <p className="text-lg font-semibold text-slate-200">{t.cashRegister.noChange}</p>
                        )}
                        <p className="mt-2 text-sm text-slate-400">{t.cashRegister.total} : {formatCurrency(sale.total)}</p>
                    </div>
                    {sale.remaining > 0 && <p className="text-center text-sm font-medium text-rose-300">{t.cashRegister.remainingDue(formatCurrency(sale.remaining))}</p>}
                    {sale.store_credit_kept > 0 && <p className="text-center text-sm font-medium text-emerald-300">{t.cashRegister.keptCredit(formatCurrency(sale.store_credit_kept))}</p>}
                    {(sale.loyalty_points_earned ?? 0) > 0 && <p className="text-center text-sm font-medium text-amber-300">{t.cashRegister.pointsEarned(sale.loyalty_points_earned ?? 0)}</p>}
                    <div className="grid grid-cols-2 gap-3">
                        <button type="button" onClick={onPrint} className="rounded-xl border border-white/15 py-3 font-semibold text-slate-100 hover:bg-white/10">
                            {t.cashRegister.printReceipt}
                        </button>
                        <button type="button" autoFocus onClick={onClose} className={primary}>
                            {t.cashRegister.newSale}
                        </button>
                    </div>
                </div>
            )}
        </Panel>
    );
}
