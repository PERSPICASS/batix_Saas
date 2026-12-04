import Modal from '@/Components/Modal';
import { useShopSettings } from '@/Components/Currency';
import { useLocale } from '@/contexts/LocaleContext';
import { useRoute } from '@/utils/route';
import { formatQuantity } from '@/utils/quantity';
import { router } from '@inertiajs/react';
import axios from 'axios';
import { useManagerApproval } from '@/hooks/useManagerApproval';
import { Repeat, Search, X } from 'lucide-react';
import { FormEvent, useEffect, useState } from 'react';

interface ReturnSale {
    id: number;
    ticket_number: string;
    sale_date: string | null;
    status: string;
    total: number;
    customer: { id: number; name: string } | null;
    items: { id: number; product_name: string; quantity: number; unit_price: number; returnable: number }[];
}

type Reason = 'defective' | 'wrong_item' | 'not_satisfied' | 'other';
const REASONS: Reason[] = ['defective', 'wrong_item', 'not_satisfied', 'other'];

/**
 * Le retour depuis la caisse : retrouver le ticket (douchette ou saisie), choisir ce qui
 * est rendu, puis rembourser (espèces du tiroir ou avoir) ou échanger. L'échange rouvre la
 * caisse avec les articles rendus, comme depuis la fiche de la vente.
 */
export default function PosReturnModal({ show, onClose, needsApproval = false, shopId }: { show: boolean; onClose: () => void; needsApproval?: boolean; shopId: number }) {
    const { t, locale } = useLocale();
    const route = useRoute();
    const { formatCurrency } = useShopSettings();
    const [ticket, setTicket] = useState('');
    const [sale, setSale] = useState<ReturnSale | null>(null);
    const [quantities, setQuantities] = useState<Record<number, string>>({});
    const [reason, setReason] = useState<Reason>('defective');
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const approval = useManagerApproval(needsApproval, shopId);

    useEffect(() => {
        if (show) return;
        setTicket(''); setSale(null); setQuantities({}); setReason('defective'); setError(null); setBusy(false);
    }, [show]);

    const find = async (e?: FormEvent) => {
        e?.preventDefault();
        if (!ticket.trim()) return;
        setBusy(true); setError(null); setSale(null); setQuantities({});
        try {
            const { data } = await axios.get(route('pos-returns.lookup'), { params: { ticket: ticket.trim() } });
            setSale(data.sale);
        } catch (err) {
            setError((axios.isAxiosError(err) && err.response?.data?.message) || t.cashRegister.lookupFailed);
        } finally {
            setBusy(false);
        }
    };

    const lines = sale
        ? sale.items
              .map((item) => ({ sale_item_id: item.id, quantity: Math.min(parseFloat(quantities[item.id] || '0') || 0, item.returnable), reason }))
              .filter((l) => l.quantity > 0)
        : [];
    const refundPreview = sale ? lines.reduce((sum, l) => sum + l.quantity * (sale.items.find((i) => i.id === l.sale_item_id)?.unit_price ?? 0), 0) : 0;
    const returnable = sale ? sale.items.some((i) => i.returnable > 0) && sale.status !== 'cancelled' : false;

    const refund = async (method: 'cash' | 'store_credit') => {
        if (!sale || lines.length === 0) return;
        // Un caissier ne rembourse pas seul : le gérant valide avec son code PIN.
        const token = await approval.request('return', `${sale.ticket_number} · ${formatCurrency(refundPreview)}`);
        if (token === undefined) return;
        setBusy(true); setError(null);
        router.post(route('pos-returns.store', { sale: sale.id }), { refund_method: method, lines, approval_token: token }, {
            preserveScroll: true,
            onSuccess: () => onClose(),
            onError: (errors) => setError(Object.values(errors)[0] as string),
            onFinish: () => setBusy(false),
        });
    };

    const exchange = () => {
        if (!sale || lines.length === 0) return;
        // Indices explicites : sinon PHP range chaque champ dans une ligne distincte.
        router.get(route('sales.create'), { exchange: sale.id, lines }, { queryStringArrayFormat: 'indices' });
    };

    return (
        <Modal show={show} onClose={() => { approval.cancel(); onClose(); }} maxWidth="2xl">
            <div className="space-y-4 bg-slate-900 p-6 text-slate-100">
                <div className="flex items-center justify-between">
                    <h2 className="text-xl font-bold">{t.cashRegister.returnTitle}</h2>
                    <button type="button" onClick={onClose} aria-label={t.common.actions.close} className="rounded-lg bg-white/5 p-2 text-slate-300 hover:bg-white/10">
                        <X className="size-5" />
                    </button>
                </div>

                {approval.prompt}
                {/* Masqué, pas démonté : le ticket et les quantités survivent à la saisie du PIN. */}
                <div className={approval.pending ? 'hidden' : 'space-y-4'}>
                <form onSubmit={find} className="flex gap-2">
                    <label className="flex flex-1 items-center gap-2 rounded-xl border-2 border-amber-300/70 bg-slate-950 px-3 focus-within:border-amber-300">
                        <Search className="size-5 text-slate-400" />
                        <input autoFocus value={ticket} onChange={(e) => setTicket(e.target.value)} placeholder={t.cashRegister.ticketPlaceholder}
                            aria-label={t.cashRegister.ticketToFind}
                            className="min-w-0 flex-1 border-0 bg-transparent py-3 font-mono uppercase text-white placeholder:font-sans placeholder:normal-case placeholder-slate-500 focus:outline-none focus:ring-0" />
                    </label>
                    <button type="submit" disabled={busy || !ticket.trim()} className="rounded-xl bg-amber-300 px-5 font-bold text-slate-950 hover:bg-amber-200 disabled:opacity-40">
                        {t.cashRegister.find}
                    </button>
                </form>

                {error && <p className="rounded-xl border border-rose-400/30 bg-rose-500/10 px-4 py-3 text-sm text-rose-300">{error}</p>}

                {sale && (
                    <div className="space-y-4">
                        <div className="flex flex-wrap items-baseline justify-between gap-2 text-sm">
                            <p className="font-semibold">
                                {sale.ticket_number}
                                <span className="ml-2 font-normal text-slate-400">
                                    {sale.sale_date && new Date(sale.sale_date).toLocaleString(locale, { dateStyle: 'short', timeStyle: 'short' })}
                                    {sale.customer && ` · ${sale.customer.name}`}
                                </span>
                            </p>
                            <p className="text-slate-300">{t.cashRegister.total} : {formatCurrency(sale.total)}</p>
                        </div>

                        {sale.status === 'cancelled' ? (
                            <p className="text-sm text-rose-300">{t.cashRegister.cancelledSale}</p>
                        ) : !returnable ? (
                            <p className="text-sm text-slate-400">{t.cashRegister.nothingReturnable}</p>
                        ) : (
                            <>
                                <ul className="max-h-64 divide-y divide-white/5 overflow-y-auto">
                                    {sale.items.map((item) => (
                                        <li key={item.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                                            <span className="min-w-0">
                                                <span className="block truncate font-medium text-white">{item.product_name}</span>
                                                <span className="text-xs text-slate-400">
                                                    {formatCurrency(item.unit_price)} · {t.cashRegister.returnable(formatQuantity(item.returnable, null, locale))}
                                                </span>
                                            </span>
                                            <input type="number" min="0" max={item.returnable} step="any" inputMode="decimal"
                                                disabled={item.returnable <= 0} value={quantities[item.id] ?? ''} placeholder="0"
                                                aria-label={`${t.cashRegister.returnQty} — ${item.product_name}`}
                                                onChange={(e) => setQuantities((q) => ({ ...q, [item.id]: e.target.value }))}
                                                className="w-20 rounded-lg border border-white/15 bg-slate-950 px-2 py-1.5 text-right text-white disabled:opacity-30" />
                                        </li>
                                    ))}
                                </ul>

                                <label className="flex items-center justify-between gap-3 text-sm">
                                    <span className="text-slate-300">{t.cashRegister.reasonLabel}</span>
                                    <select value={reason} onChange={(e) => setReason(e.target.value as Reason)}
                                        className="rounded-lg border border-white/15 bg-slate-950 py-1.5 text-white">
                                        {REASONS.map((r) => <option key={r} value={r}>{t.cashRegister.reasons[r]}</option>)}
                                    </select>
                                </label>

                                {lines.length > 0 && (
                                    <p className="text-right text-sm text-slate-400">≈ {formatCurrency(refundPreview)}</p>
                                )}

                                <div className="grid gap-2 sm:grid-cols-3">
                                    <button type="button" onClick={() => refund('cash')} disabled={busy || lines.length === 0}
                                        className="rounded-xl bg-amber-300 py-3 font-bold text-slate-950 hover:bg-amber-200 disabled:opacity-40">
                                        {t.cashRegister.refundCash}
                                    </button>
                                    <button type="button" onClick={() => refund('store_credit')} disabled={busy || lines.length === 0 || !sale.customer}
                                        title={sale.customer ? undefined : t.cashRegister.noCustomerCredit}
                                        className="rounded-xl border border-white/15 py-3 font-semibold hover:bg-white/10 disabled:opacity-40">
                                        {t.cashRegister.refundCredit}
                                    </button>
                                    <button type="button" onClick={exchange} disabled={busy || lines.length === 0}
                                        className="flex items-center justify-center gap-2 rounded-xl border border-white/15 py-3 font-semibold hover:bg-white/10 disabled:opacity-40">
                                        <Repeat className="size-4" />
                                        {t.cashRegister.exchangeInstead}
                                    </button>
                                </div>
                                {!sale.customer && <p className="text-xs text-slate-500">{t.cashRegister.noCustomerCredit}</p>}
                            </>
                        )}
                    </div>
                )}
                </div>
            </div>
        </Modal>
    );
}
