import Modal from '@/Components/Modal';
import { useShopSettings } from '@/Components/Currency';
import { useLocale } from '@/contexts/LocaleContext';
import { MOBILE_MONEY_METHODS, MONEY_METHODS } from '@/utils/paymentMethods';
import { LoyaltyRules, PaymentLine, Settlement, STORE_CREDIT, loyaltyProblem, maxRedeemablePoints, pressKey, quickAmounts, settle } from '@/utils/checkout';
import { Delete, Gift, Plus, Wallet, X } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';

interface Line {
    method: string;
    /** Le texte tapé au pavé, pour garder les zéros. */
    amount: string;
    reference?: string;
}

export interface CheckoutResult {
    settlement: Settlement;
    keptAsCredit: number;
    dueDate: string;
    /** Les points de fidélité utilisés (0 : aucun). */
    loyaltyPoints: number;
}

interface Props {
    show: boolean;
    onClose: () => void;
    itemCount: number;
    /** Le total de la vente, avant l'avoir d'un échange. */
    total: number;
    /** L'avoir d'un échange en cours, déjà acquis. */
    exchangeCredit: number;
    /** Montant déjà acquis à proposer en espèces (acompte d'une pré-commande). */
    initialCash?: number;
    customer: { name: string; credit_balance: number; loyalty_points?: number } | null;
    /** Le barème de fidélité ; null quand la boutique ne l'a pas activée. */
    loyalty?: LoyaltyRules | null;
    isExchange: boolean;
    offline: boolean;
    processing: boolean;
    serverError?: string | null;
    onValidate: (result: CheckoutResult) => void;
}

const amountOf = (line: Line) => parseFloat(line.amount || '0') || 0;
const groupDigits = (n: number) => new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 2 }).format(n);

export default function CheckoutModal({
    show, onClose, itemCount, total, exchangeCredit, initialCash = 0, customer, loyalty = null, isExchange, offline, processing, serverError, onValidate,
}: Props) {
    const { t } = useLocale();
    const { formatCurrency } = useShopSettings();
    const labels = t.common.payment as Record<string, string>;

    // Les points paient avant tout le reste, comme un avoir : ce qui reste dû se règle ensuite.
    const dueBeforePoints = Math.round((total - exchangeCredit) * 100) / 100;
    const [pointsInput, setPointsInput] = useState('');
    const pointsBalance = customer?.loyalty_points ?? 0;
    const maxPoints = loyalty ? maxRedeemablePoints(pointsBalance, loyalty, dueBeforePoints) : 0;
    const points = loyalty ? Math.max(0, Math.floor(parseFloat(pointsInput || '0') || 0)) : 0;
    const pointsProblem = loyalty ? loyaltyProblem(points, pointsBalance, loyalty, dueBeforePoints) : null;
    const loyaltyAmount = loyalty && points > 0 && !pointsProblem ? Math.round(points * loyalty.point_value * 100) / 100 : 0;
    const showLoyalty = !!loyalty && !!customer && pointsBalance > 0 && !offline;

    const due = Math.round((dueBeforePoints - loyaltyAmount) * 100) / 100;
    const [lines, setLines] = useState<Line[]>([{ method: 'cash', amount: '' }]);
    const [active, setActive] = useState(0);
    const [keepInput, setKeepInput] = useState('');
    const [dueDate, setDueDate] = useState('');
    const [tried, setTried] = useState(false);

    // Chaque ouverture repart d'un encaissement vierge, en espèces.
    useEffect(() => {
        if (!show) return;
        setLines([{ method: 'cash', amount: initialCash > 0 ? String(initialCash) : '' }]);
        setActive(0);
        setKeepInput('');
        setDueDate('');
        setTried(false);
        setPointsInput('');
    }, [show, initialCash]);

    const parsed: PaymentLine[] = lines.map((l) => ({
        method: l.method,
        amount: amountOf(l),
        ...(MOBILE_MONEY_METHODS.includes(l.method) && l.reference?.trim() ? { reference: l.reference.trim() } : {}),
    }));
    const s = settle(due, parsed);
    const current = lines[active] ?? lines[0];
    const balance = customer?.credit_balance ?? 0;
    const canUseCredit = !!customer && balance > 0 && !offline;

    const kept = isExchange && customer ? Math.max(0, Math.min(parseFloat(keepInput || '0') || 0, s.change)) : 0;

    // Ce qu'il manque pour solder, sans compter la ligne en cours.
    const restFor = (index: number) =>
        Math.max(0, Math.round((due - parsed.reduce((sum, l, i) => (i === index ? sum : sum + l.amount), 0)) * 100) / 100);

    const problems = useMemo(() => {
        const list: string[] = [];
        if (s.nonCashOverflow > 0) list.push(t.sales.pos.nonCashOverflow(formatCurrency(s.nonCashOverflow)));
        if (s.storeCredit > 0 && !customer) list.push(t.sales.pos.storeCreditNeedsCustomer);
        else if (s.storeCredit > balance) list.push(t.sales.pos.creditExceeded(formatCurrency(balance)));
        // Pas avant la première frappe : tout encaissement commence avec un reste dû.
        if (s.remaining > 0 && !customer && (s.received > 0 || tried)) list.push(t.sales.pos.creditNeedsCustomer);
        if (pointsProblem && loyalty) {
            list.push(pointsProblem === 'min' ? t.cashRegister.pointsMin(loyalty.min_redeem)
                : pointsProblem === 'balance' ? t.cashRegister.pointsBalance(pointsBalance)
                : t.cashRegister.pointsOverDue);
        }
        return list;
    }, [s.nonCashOverflow, s.storeCredit, s.remaining, s.received, tried, customer, balance, t, formatCurrency, pointsProblem, loyalty, pointsBalance]);

    const blocked = problems.length > 0 || (s.remaining > 0 && !customer);
    const canValidate = itemCount > 0 && !blocked && !processing;

    const setAmount = (value: string) =>
        setLines((ls) => ls.map((l, i) => (i === active ? { ...l, amount: value } : l)));

    const press = (key: string) => setAmount(pressKey(current.amount, key));

    const setMethod = (method: string) =>
        setLines((ls) => ls.map((l, i) => {
            if (i !== active) return l;
            // L'avoir ne dépasse jamais le solde du client.
            if (method === STORE_CREDIT) {
                const cap = Math.min(balance, restFor(i) || balance);
                return { method, amount: String(Math.min(amountOf(l) || cap, cap)) };
            }
            return { ...l, method };
        }));

    const addLine = () => {
        const used = new Set(lines.map((l) => l.method));
        const method = MONEY_METHODS.find((m) => !used.has(m)) ?? 'cash';
        const rest = restFor(-1);
        setLines((ls) => [...ls, { method, amount: rest > 0 ? String(rest) : '' }]);
        setActive(lines.length);
    };

    const removeLine = (index: number) => {
        setLines((ls) => ls.filter((_, i) => i !== index));
        setActive((a) => (a >= index && a > 0 ? a - 1 : a));
    };

    const validate = () => {
        setTried(true);
        if (!canValidate) return;
        onValidate({ settlement: s, keptAsCredit: kept, dueDate, loyaltyPoints: loyaltyAmount > 0 ? points : 0 });
    };

    // Le pavé répond aussi au clavier physique ; F9 ou Entrée valident.
    useEffect(() => {
        if (!show) return;
        const onKey = (e: KeyboardEvent) => {
            const target = e.target as HTMLElement | null;
            if (target && ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName)) return;
            if (/^\d$/.test(e.key)) { e.preventDefault(); press(e.key); }
            else if (e.key === 'Backspace') { e.preventDefault(); press('back'); }
            else if (e.key === 'F9' || e.key === 'Enter') { e.preventDefault(); validate(); }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    });

    const methods = [...MONEY_METHODS, STORE_CREDIT];
    const quick = current.method === 'cash' ? quickAmounts(restFor(active)) : [];

    return (
        <Modal show={show} onClose={onClose} maxWidth="5xl">
            <div className="grid bg-slate-900 text-slate-100 md:grid-cols-[1.15fr_1fr]">
                {/* Gauche : total, paiements, récapitulatif */}
                <div className="space-y-5 p-6">
                    <div className="flex items-start justify-between">
                        <div>
                            <p className="text-sm text-slate-400">{t.sales.pos.items(itemCount)}</p>
                            <h2 className="text-2xl font-bold">{t.sales.pos.modalTitle}</h2>
                        </div>
                        <button type="button" onClick={onClose} aria-label={t.common.actions.close} className="rounded-xl bg-white/5 p-2.5 text-slate-300 hover:bg-white/10">
                            <X className="size-5" />
                        </button>
                    </div>

                    <div className="rounded-2xl bg-slate-950 px-6 py-5 ring-1 ring-white/10">
                        <p className="text-sm text-slate-400">{t.sales.pos.totalToPay}</p>
                        <p className="mt-1 text-4xl font-extrabold tracking-tight text-amber-300 sm:text-5xl">{formatCurrency(Math.abs(due))}</p>
                        {exchangeCredit > 0 && (
                            <p className="mt-2 text-xs text-emerald-400">{t.sales.exchange.credit} : −{formatCurrency(exchangeCredit)}</p>
                        )}
                        {loyaltyAmount > 0 && (
                            <p className="mt-2 text-xs text-emerald-400">{t.cashRegister.pointsUsed(points)} : −{formatCurrency(loyaltyAmount)}</p>
                        )}
                    </div>

                    {showLoyalty && loyalty && (
                        <div className="flex flex-wrap items-center gap-3 rounded-2xl border border-amber-300/30 bg-amber-300/5 px-4 py-3 text-sm">
                            <Gift className="size-5 shrink-0 text-amber-300" />
                            <span className="min-w-0 flex-1">
                                <span className="font-medium text-white">{t.cashRegister.pointsAvailable(pointsBalance)}</span>
                                <span className="block text-xs text-slate-400">
                                    {maxPoints > 0 ? t.cashRegister.pointsWorth(formatCurrency(maxPoints * loyalty.point_value)) : t.cashRegister.pointsMin(loyalty.min_redeem)}
                                </span>
                            </span>
                            <input
                                type="number" min="0" step="1" inputMode="numeric"
                                value={pointsInput} placeholder="0"
                                aria-label={t.cashRegister.pointsToUse}
                                onChange={(e) => setPointsInput(e.target.value)}
                                className="w-24 rounded-lg border border-white/15 bg-slate-950 px-2 py-1.5 text-right text-white"
                            />
                            {maxPoints > 0 && (
                                <button type="button" onClick={() => setPointsInput(points === maxPoints ? '' : String(maxPoints))}
                                    className="rounded-lg border border-amber-300/50 px-3 py-1.5 text-xs font-semibold text-amber-300 hover:bg-amber-300/10">
                                    {points === maxPoints ? t.common.actions.reset : t.cashRegister.pointsUseMax}
                                </button>
                            )}
                        </div>
                    )}

                    <div>
                        <p className="mb-2 text-sm font-medium text-slate-300">{t.sales.pos.payments}</p>
                        <div className="space-y-2">
                            {lines.map((line, i) => i === active ? (
                                <div key={i} className="rounded-2xl border-2 border-amber-300/80 bg-amber-300/5">
                                    <div className="flex items-center justify-between border-b border-white/10 px-4 py-3">
                                        <span className="font-semibold">{labels[line.method]}</span>
                                        <span className="flex items-center gap-2 font-semibold">
                                            {formatCurrency(amountOf(line))}
                                            {lines.length > 1 && (
                                                <button type="button" onClick={() => removeLine(i)} aria-label={t.sales.pos.removePayment} className="rounded p-1 text-slate-400 hover:bg-white/10 hover:text-white">
                                                    <X className="size-4" />
                                                </button>
                                            )}
                                        </span>
                                    </div>
                                    {MOBILE_MONEY_METHODS.includes(line.method) && (
                                        <label className="flex items-center gap-3 border-b border-white/10 px-4 py-2 text-sm">
                                            <span className="shrink-0 text-slate-400">{t.cashRegister.reference}</span>
                                            <input
                                                type="text"
                                                maxLength={60}
                                                value={line.reference ?? ''}
                                                onChange={(e) => setLines((ls) => ls.map((l, j) => (j === i ? { ...l, reference: e.target.value } : l)))}
                                                placeholder={t.cashRegister.referencePlaceholder}
                                                className="min-w-0 flex-1 rounded-lg border border-white/15 bg-slate-950 px-3 py-1.5 font-mono text-sm uppercase text-white placeholder:normal-case placeholder:font-sans placeholder-slate-500"
                                            />
                                        </label>
                                    )}
                                    <div className="flex flex-wrap gap-2 p-3">
                                        {methods.map((m) => {
                                            const disabled = m === STORE_CREDIT && !canUseCredit;
                                            return (
                                                <button
                                                    key={m}
                                                    type="button"
                                                    disabled={disabled}
                                                    onClick={() => setMethod(m)}
                                                    className={`rounded-full px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-30 ${
                                                        line.method === m ? 'bg-amber-300 text-slate-950' : 'border border-white/15 text-slate-200 hover:bg-white/10'
                                                    }`}
                                                >
                                                    {labels[m]}
                                                </button>
                                            );
                                        })}
                                    </div>
                                </div>
                            ) : (
                                <button
                                    key={i}
                                    type="button"
                                    onClick={() => setActive(i)}
                                    className="flex w-full items-center justify-between rounded-2xl border border-white/10 bg-white/5 px-4 py-3 text-left hover:bg-white/10"
                                >
                                    <span className="font-medium">
                                        {labels[line.method]}
                                        {line.reference?.trim() && <span className="ml-2 font-mono text-xs uppercase text-slate-400">{line.reference.trim()}</span>}
                                    </span>
                                    <span className="font-semibold">{formatCurrency(amountOf(line))}</span>
                                </button>
                            ))}
                        </div>
                        <button
                            type="button"
                            onClick={addLine}
                            className="mt-2 flex w-full items-center justify-center gap-2 rounded-2xl border-2 border-dashed border-white/15 py-3 text-sm font-medium text-slate-300 hover:bg-white/5"
                        >
                            <Plus className="size-4" />
                            {t.sales.pos.addPayment}
                        </button>
                    </div>

                    <div className="grid grid-cols-3 gap-2">
                        <div className="rounded-xl bg-white/5 px-4 py-3">
                            <p className="text-xs text-slate-400">{t.sales.pos.received}</p>
                            <p className="font-bold">{formatCurrency(s.received)}</p>
                        </div>
                        <div className={`rounded-xl px-4 py-3 ${s.remaining > 0 ? 'bg-amber-400/15 text-amber-300' : 'bg-white/5'}`}>
                            <p className={`text-xs ${s.remaining > 0 ? 'text-amber-300' : 'text-slate-400'}`}>{t.sales.pos.remaining}</p>
                            <p className="font-bold">{formatCurrency(s.remaining)}</p>
                        </div>
                        <div className={`rounded-xl px-4 py-3 ${s.change > 0 ? 'bg-emerald-400/15 text-emerald-300' : 'bg-white/5'}`}>
                            <p className={`text-xs ${s.change > 0 ? 'text-emerald-300' : 'text-slate-400'}`}>{isExchange ? t.sales.exchange.cashBack : t.sales.pos.change}</p>
                            <p className="font-bold">{formatCurrency(Math.max(0, s.change - kept))}</p>
                        </div>
                    </div>

                    {isExchange && s.change > 0 && (
                        <label className="flex items-center justify-between gap-3 rounded-xl border border-emerald-400/30 bg-emerald-500/10 px-4 py-3 text-sm">
                            <span className="text-slate-200">{t.sales.exchange.keepAsCredit}</span>
                            <input
                                type="number" min="0" max={s.change} step="any" inputMode="decimal"
                                value={keepInput} placeholder="0" disabled={!customer}
                                onChange={(e) => setKeepInput(e.target.value)}
                                className="w-32 rounded-lg border border-white/15 bg-slate-950 px-2 py-1 text-right text-white disabled:opacity-50"
                            />
                        </label>
                    )}
                </div>

                {/* Droite : montant reçu et pavé numérique */}
                <div className="flex flex-col gap-4 border-t border-white/10 bg-slate-950/60 p-6 md:border-l md:border-t-0">
                    <p className="text-sm font-medium text-slate-300">{t.sales.pos.amountReceived(labels[current.method])}</p>
                    <div className="rounded-2xl border-2 border-amber-300 bg-slate-950 px-5 py-4 text-right text-4xl font-bold tabular-nums">
                        {groupDigits(amountOf(current))}
                    </div>

                    <div className="flex flex-wrap gap-2">
                        <button type="button" onClick={() => setAmount(String(current.method === STORE_CREDIT ? Math.min(balance, restFor(active)) : restFor(active)))}
                            className="rounded-xl border border-white/15 px-4 py-3 text-sm font-semibold hover:bg-white/10">
                            {t.sales.pos.exact}
                        </button>
                        {quick.map((q) => (
                            <button key={q} type="button" onClick={() => setAmount(String(q))}
                                className="min-w-24 rounded-xl border border-white/15 px-4 py-3 text-sm font-semibold tabular-nums hover:bg-white/10">
                                {groupDigits(q)}
                            </button>
                        ))}
                    </div>

                    <div className="grid grid-cols-3 gap-2">
                        {['1', '2', '3', '4', '5', '6', '7', '8', '9', '00', '0'].map((k) => (
                            <button key={k} type="button" onClick={() => press(k)}
                                className="rounded-2xl border border-white/10 bg-white/5 py-4 text-2xl font-semibold hover:bg-white/10 active:bg-white/15">
                                {k}
                            </button>
                        ))}
                        <button type="button" onClick={() => press('back')} aria-label="⌫"
                            className="flex items-center justify-center rounded-2xl border border-white/10 bg-white/5 py-4 hover:bg-white/10 active:bg-white/15">
                            <Delete className="size-7" />
                        </button>
                    </div>

                    {s.remaining > 0 && customer && (
                        <label className="flex items-center justify-between gap-3 text-sm">
                            <span className="text-slate-300">{t.sales.pos.dueDate} {t.common.misc.optional}</span>
                            <input type="date" value={dueDate} min={new Date().toISOString().split('T')[0]}
                                onChange={(e) => setDueDate(e.target.value)}
                                className="rounded-lg border border-white/15 bg-slate-950 px-2 py-1 text-white" />
                        </label>
                    )}

                    {(problems.length > 0 || serverError) && (
                        <div className="space-y-1 rounded-xl border border-rose-400/30 bg-rose-500/10 px-4 py-3 text-sm text-rose-300">
                            {problems.map((p) => <p key={p}>{p}</p>)}
                            {serverError && <p>{serverError}</p>}
                        </div>
                    )}

                    <button
                        type="button"
                        onClick={validate}
                        disabled={processing || itemCount === 0}
                        aria-disabled={!canValidate}
                        className={`mt-auto flex items-center justify-center gap-3 rounded-2xl bg-amber-300 py-4 text-lg font-bold text-slate-950 hover:bg-amber-200 disabled:opacity-40 ${canValidate ? '' : 'opacity-40'}`}
                    >
                        <Wallet className="size-5" />
                        {processing
                            ? t.common.actions.processing
                            : isExchange ? t.sales.exchange.validate
                            : s.remaining > 0 && customer ? t.sales.pos.validateCredit : t.sales.pos.validate}
                        <kbd className="rounded-md bg-slate-950/20 px-2 py-0.5 text-xs font-semibold">F9</kbd>
                    </button>
                </div>
            </div>
        </Modal>
    );
}
