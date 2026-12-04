import Modal from '@/Components/Modal';
import { useShopSettings } from '@/Components/Currency';
import { useLocale } from '@/contexts/LocaleContext';
import { useRoute } from '@/utils/route';
import { useForm } from '@inertiajs/react';
import { FormEvent, ReactNode } from 'react';
import { Lock, X } from 'lucide-react';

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
    sales_count: number;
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

export const timeOf = (iso: string) => new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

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

export function CashOutModal({ show, onClose, session }: { show: boolean; onClose: () => void; session: SessionSummary }) {
    const { t } = useLocale();
    const route = useRoute();
    const { formatCurrency } = useShopSettings();
    const { data, setData, post, processing, errors, reset } = useForm({ amount: '', reason: '', as_expense: true });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        post(route('cash-registers.sessions.cash-out', { session: session.id }), {
            preserveScroll: true,
            onSuccess: () => { reset(); onClose(); },
        });
    };

    return (
        <Panel show={show} onClose={onClose} title={t.cashRegister.cashOut}>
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
                <button type="submit" disabled={processing} className={primary}>{t.cashRegister.save}</button>
            </form>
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
                    {others.map(([m, v]) => row(labels[m] ?? m, v))}
                </div>
            )}
        </div>
    );
}

export function CloseRegisterModal({ show, onClose, session }: { show: boolean; onClose: () => void; session: SessionSummary }) {
    const { t } = useLocale();
    const route = useRoute();
    const { formatCurrency } = useShopSettings();
    const { data, setData, post, processing, errors } = useForm({ counted_cash: '', closing_notes: '' });

    const counted = parseFloat(data.counted_cash);
    const diff = Number.isFinite(counted) ? Math.round((counted - session.expected_now) * 100) / 100 : null;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        post(route('cash-registers.sessions.close', { session: session.id }));
    };

    return (
        <Panel show={show} onClose={onClose} title={t.cashRegister.closeTitle}>
            <form onSubmit={submit} className="space-y-4">
                <CashBreakdown session={session} />
                <label className="block space-y-1 text-sm text-slate-300">
                    <span>{t.cashRegister.counted}</span>
                    <input type="number" min="0" step="any" inputMode="decimal" required autoFocus value={data.counted_cash}
                        onChange={(e) => setData('counted_cash', e.target.value)} className={`${input} text-right text-2xl font-bold`} />
                    {errors.counted_cash && <span className="text-rose-300">{errors.counted_cash}</span>}
                </label>
                {diff !== null && (
                    <div className={`flex justify-between rounded-xl px-4 py-3 font-semibold ${diff === 0 ? 'bg-emerald-400/15 text-emerald-300' : 'bg-rose-400/15 text-rose-300'}`}>
                        <span>{t.cashRegister.difference}</span>
                        <span className="tabular-nums">{diff > 0 ? '+' : ''}{formatCurrency(diff)}</span>
                    </div>
                )}
                <label className="block space-y-1 text-sm text-slate-300">
                    <span>{t.cashRegister.notes} {t.common.misc.optional}</span>
                    <textarea rows={2} maxLength={500} value={data.closing_notes} onChange={(e) => setData('closing_notes', e.target.value)} className={input} />
                </label>
                <button type="submit" disabled={processing || data.counted_cash === ''} className={primary}>{t.cashRegister.confirmClose}</button>
            </form>
        </Panel>
    );
}

export function HeldSalesModal({ show, onClose, heldSales, onResume, onDiscard, ticketInProgress }: {
    show: boolean; onClose: () => void; heldSales: HeldSale[];
    onResume: (held: HeldSale) => void; onDiscard: (held: HeldSale) => void; ticketInProgress: boolean;
}) {
    const { t } = useLocale();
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
                                <p className="text-xs text-slate-400">{timeOf(h.created_at)} · {formatCurrency(parseFloat(h.total))}</p>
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
    const { t } = useLocale();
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
                                <span className="ml-2 text-slate-400">{timeOf(s.created_at)} · {labels[s.payment_method] ?? s.payment_method}</span>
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
