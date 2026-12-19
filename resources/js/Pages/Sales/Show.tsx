import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import axios from 'axios';
import { ArrowLeft, Printer, CreditCard, CheckCircle, Trash2, Download, RotateCcw, Repeat } from 'lucide-react';
import WhatsAppShareButton from '@/Components/WhatsAppShareButton';
import Currency, { useShopSettings } from '@/Components/Currency';
import { useRoute } from '@/utils/route';
import { useState, useEffect } from 'react';
import { PageProps } from '@/types';
import { MONEY_METHODS } from '@/utils/paymentMethods';
import { useLocale } from '@/contexts/LocaleContext';
import { formatDate } from '@/utils/dateFormat';
import { discountPercent, refundPreview } from '@/utils/saleReturn';
import QuantityInput from '@/Components/QuantityInput';

interface Shop {
    id: number;
    name: string;
    address: string;
    phone: string;
    logo?: string;
}

interface User {
    id: number;
    name: string;
}

interface Customer {
    id: number;
    name: string;
    phone?: string | null;
}

interface Product {
    id: number;
    name: string;
    parent: { id: number; name: string } | null;
}

interface SaleReturn {
    id: number;
    quantity_returned: number;
    refund_amount: string;
}

interface SaleItem {
    id: number;
    product_name: string;
    quantity: number;
    unit_price: string;
    tax_rate: string;
    tax_amount: string;
    total: string;
    product: Product | null;
    returns?: SaleReturn[];
}

interface Sale {
    id: number;
    ticket_number: string;
    sale_date: string;
    payment_method: string;
    status: string;
    subtotal: string;
    tax_amount: string;
    discount_amount: string;
    // Remise accordée au comptoir, gardée au premier retour (qui réduit la remise au prorata).
    original_discount_amount: string | null;
    total: string;
    amount_paid: string;
    change_amount: string;
    remaining_amount: string;
    credit_due_date: string | null;
    notes: string | null;
    // Échange : ce qui a payé la vente sans être de l'argent remis ce jour-là.
    exchange_credit?: string;
    store_credit_used?: string;
    payments?: { id: number; method: string; amount: string; kind: 'sale' | 'credit_repayment'; created_at: string }[];
    store_credit_kept?: string;
    exchanged_sale?: { id: number; ticket_number: string } | null;
    replacement_sales?: { id: number; ticket_number: string }[];
    shop: Shop;
    user: User;
    customer: Customer | null;
    items: SaleItem[];
}

interface Props extends PageProps {
    sale: Sale;
    /** Lien signé du ticket, transmis tel quel par le partage WhatsApp. */
    shareUrl: string;
}

const statusLabels: Record<string, string> = {
    completed: 'Terminée',
    pending: 'En attente',
    cancelled: 'Annulée',
    returned: 'Retournée',
};

export default function SalesShow({ sale, auth, shareUrl }: Props) {
    const { t, locale } = useLocale();
    const route = useRoute();
    const [displayedSale, setDisplayedSale] = useState<Sale>(sale);
    const { formatCurrency } = useShopSettings();
    const returnedQuantity = (item: SaleItem) => (item.returns || []).reduce((sum, ret) => sum + ret.quantity_returned, 0);
    const keptQuantity = (item: SaleItem) => item.quantity - returnedQuantity(item);
    const [showCreditModal, setShowCreditModal] = useState(false);
    const [showCancelModal, setShowCancelModal] = useState(false);
    const [cancelling, setCancelling] = useState(false);

    const isAdmin = auth.user?.is_account_admin === true || auth.user?.role === 'manager';
    // Comme le serveur : la permission « Annuler une vente », quel que soit le rôle.
    const canCancel = sale.status !== 'cancelled'
        && (auth.user?.is_account_admin === true
            || auth.user?.permissions?.find((p) => p.module === 'sales_delete')?.can_delete === true)
        && (isAdmin || sale.status === 'completed');

    const canCreateReturn = auth.user?.is_account_admin === true
        || auth.user?.role === 'admin_platforme'
        || auth.user?.permissions?.find(p => p.module === 'returns')?.can_create === true;
    const [showReturnPermissionDenied, setShowReturnPermissionDenied] = useState(false);

    const handleCancelSale = () => {
        setCancelling(true);
        router.delete(route('sales.destroy', { sale: sale.id }), {
            onSuccess: () => { setShowCancelModal(false); setCancelling(false); },
            onError: () => setCancelling(false),
        });
    };

    const creditForm = useForm({
        payment_amount: displayedSale.remaining_amount,
        payment_method: 'cash',
        notes: '',
    });

    const [showReturnModal, setShowReturnModal] = useState(false);
    // Le même choix d'articles sert au retour et à l'échange ; seul l'aboutissement change.
    const [modalMode, setModalMode] = useState<'return' | 'exchange'>('return');
    const canExchange = !['cancelled', 'returned'].includes(displayedSale.status);
    const openModal = (mode: 'return' | 'exchange') => {
        if (!canCreateReturn) {
            setShowReturnPermissionDenied(true);
            return;
        }
        setModalMode(mode);
        setShowReturnModal(true);
    };
    const [selectedItemIds, setSelectedItemIds] = useState<Set<number>>(new Set());
    const [itemQuantities, setItemQuantities] = useState<{[key: number]: number}>({});
    const [showItemsDropdown, setShowItemsDropdown] = useState(false);
    const [isSubmittingReturn, setIsSubmittingReturn] = useState(false);
    const [returnMessage, setReturnMessage] = useState<{type: 'success' | 'error', text: string} | null>(null);

    useEffect(() => {
        const params = new URLSearchParams(window.location.search);
        if (params.get('print') === '1') {
            const timer = setTimeout(() => window.print(), 400);
            return () => clearTimeout(timer);
        }
    }, []);

    useEffect(() => {
        const handleClickOutside = (e: MouseEvent) => {
            const target = e.target as HTMLElement;
            if (!target.closest('[data-dropdown-items]')) {
                setShowItemsDropdown(false);
            }
        };

        if (showItemsDropdown) {
            document.addEventListener('click', handleClickOutside);
            return () => document.removeEventListener('click', handleClickOutside);
        }
    }, [showItemsDropdown]);
    const handlePrint = () => {
        window.print();
    };

    const handlePayCredit = (e: React.FormEvent) => {
        e.preventDefault();
        creditForm.post(route('sales.pay-credit', { sale: sale.id }), {
            onSuccess: () => setShowCreditModal(false),
        });
    };

    const returnForm = useForm({
        refund_method: 'cash',
        reason: 'other',
        condition: 'good',
        notes: '',
    });

    const handleCreateReturn = (e: React.FormEvent) => {
        e.preventDefault();

        if (selectedItemIds.size === 0) {
            setReturnMessage({ type: 'error', text: 'Sélectionnez au moins un article' });
            return;
        }

        // L'échange n'écrit rien ici : la caisse s'ouvre avec les articles rendus, et tout
        // est enregistré d'un coup quand le caissier valide la nouvelle vente.
        if (modalMode === 'exchange') {
            router.get(route('sales.create'), {
                exchange: sale.id,
                lines: Array.from(selectedItemIds).map((id) => ({
                    sale_item_id: id,
                    quantity: itemQuantities[id] || 1,
                    reason: returnForm.data.reason,
                })),
            // Par défaut Inertia écrit `lines[][sale_item_id]=…&lines[][quantity]=…`, que PHP
            // range dans trois lignes distinctes : la caisse ne recevait aucun article rendu.
            }, { queryStringArrayFormat: 'indices' });
            return;
        }

        setReturnMessage(null);
        setIsSubmittingReturn(true);
        const itemsArray = Array.from(selectedItemIds);
        let index = 0;
        let successCount = 0;
        let refunded = 0;
        let lastError = '';

        const submitNextItem = () => {
            if (index >= itemsArray.length) {
                setIsSubmittingReturn(false);
                if (successCount === itemsArray.length) {
                    setReturnMessage({
                        type: 'success',
                        text: `${successCount} retour${successCount > 1 ? 's' : ''} enregistré${successCount > 1 ? 's' : ''}. À rembourser : ${formatCurrency(refunded)}`
                    });
                    setTimeout(() => {
                        setShowReturnModal(false);
                        setSelectedItemIds(new Set());
                        setItemQuantities({});
                        setReturnMessage(null);
                        router.reload();
                    }, 1500);
                } else if (successCount === 0) {
                    setReturnMessage({
                        type: 'error',
                        text: lastError || 'Erreur lors de la création des retours'
                    });
                } else {
                    setReturnMessage({
                        type: 'error',
                        text: `${successCount}/${itemsArray.length} retour(s) enregistré(s). Des erreurs se sont produites.`
                    });
                }
                return;
            }

            const itemId = itemsArray[index];
            index++;

            const postData = {
                sale_item_id: itemId,
                quantity_returned: itemQuantities[itemId] || 1,
                refund_method: returnForm.data.refund_method,
                reason: returnForm.data.reason,
                notes: returnForm.data.notes,
            };

            axios.post(route('returns.store', { sale: sale.id }), postData)
            .then(({ data }) => {
                if (data.success && data.sale) {
                    setDisplayedSale(data.sale);
                    successCount++;
                    refunded += Number(data.refund_amount) || 0;
                    submitNextItem();
                } else {
                    console.error('Erreur: pas de données retournées', data);
                    submitNextItem();
                }
            })
            .catch(error => {
                // Le motif du refus (avoir sans client, quantité dépassée…) était avalé :
                // le caissier ne voyait qu'« Erreur ».
                const errors = error?.response?.data?.errors;
                lastError = (errors && (Object.values(errors)[0] as string[])?.[0]) || error?.response?.data?.message || lastError;
                submitNextItem();
            });
        };

        submitNextItem();
    };

    return (
        <AuthenticatedLayout
            header={
                <div className="print:hidden flex flex-wrap items-center justify-between gap-2">
                    <h1 className="min-w-0 truncate text-xl font-semibold text-slate-900 dark:text-white">{t.sales.title} {displayedSale.ticket_number}</h1>
                    <div className="flex items-center gap-2">

                        <button
                            onClick={handlePrint}
                            className="inline-flex items-center gap-2 rounded-lg border border-gray-300 px-4 py-2 text-sm text-slate-700 hover:bg-gray-100 dark:border-white/15 dark:text-slate-200 dark:hover:bg-white/10"
                        >
                            <Printer className="size-4" /> {t.common.actions.print || "Imprimer"}
                        </button>

                    </div>
                </div>
            }
        >
            <Head title={`Ticket ${displayedSale.ticket_number}`} />

            <style>{`
                @page {
                    size: 88mm auto;
                    margin: 5mm;
                }
                @media print {
                    #ticket-print * { color: #000 !important; background: #fff !important; }
                    #ticket-print { max-width: 78mm; margin: 0 auto; }
                    #ticket-print table th,
                    #ticket-print table td { border-color: #ccc !important; }
                    #ticket-print .border-white\\/10,
                    #ticket-print .border-white\\/5 { border-color: #ddd !important; }
                    #ticket-print .credit-block { display: none !important; }
                    #ticket-print .total-line { color: #000 !important; font-weight: 800; }
                    #ticket-print .monnaie-line { color: #166534 !important; }
                    #ticket-print .credit-line { color: #991b1b !important; }
                    #ticket-print .footer-msg { color: #6b7280 !important; }
                }
            `}</style>

            <div className="space-y-4">
                <div className='w-full print:hidden flex flex-wrap justify-between items-center gap-3'>
                    <Link
                        href={route('sales.index')}
                        className="inline-flex items-center gap-2 text-sm text-slate-600 hover:text-slate-900 dark:text-slate-300 dark:hover:text-white"
                    >
                        <ArrowLeft className="size-4" /> {t.sales.title}
                    </Link>
                    <div className='flex flex-wrap items-center gap-2'>
                        {canCancel && (
                            <button
                                onClick={() => setShowCancelModal(true)}
                                className="inline-flex items-center gap-2 rounded-lg border border-rose-400/40 bg-rose-400/10 px-4 py-2 text-sm font-medium text-rose-300 hover:bg-rose-400/20"
                            >
                                <Trash2 className="size-4" /> Annuler la vente
                            </button>
                        )}
                        <WhatsAppShareButton
                            shareUrl={shareUrl}
                            phone={sale.customer?.phone}
                            message={t.documents.share.ticketMessage
                                .replace(':number', sale.ticket_number)
                                .replace(':shop', sale.shop?.name ?? '')}
                        />
                        {/* Pointait sur `sales.receipt`, une route qui n'a jamais existé —
                            ni route, ni méthode de contrôleur — donc le bouton ne faisait
                            rien. Il sert maintenant le ticket PDF. */}
                        <a
                            href={route('sales.pdf', { sale: sale.id })}
                            target="_blank"
                            rel="noopener"
                            className="inline-flex items-center gap-2 rounded-lg border border-blue-400/40 bg-blue-400/10 px-4 py-2 text-sm font-medium text-blue-300 hover:bg-blue-400/20"
                        >
                            <Download className="size-4" /> {t.common.actions.download || "Télécharger"}
                        </a>
                        {canExchange && (
                            <button
                                onClick={() => openModal('exchange')}
                                className="inline-flex items-center gap-2 rounded-lg border border-emerald-400/40 bg-emerald-400/10 px-4 py-2 text-sm font-medium text-emerald-600 hover:bg-emerald-400/20 dark:text-emerald-300"
                            >
                                <Repeat className="size-4" /> {t.sales.exchange.button}
                            </button>
                        )}
                        <button
                            onClick={() => openModal('return')}
                            className="inline-flex items-center gap-2 rounded-lg border border-amber-400/40 bg-amber-400/10 px-4 py-2 text-sm font-medium text-amber-300 hover:bg-amber-400/20"
                        >
                            <RotateCcw className="size-4" /> Retourner
                        </button>
                    </div>
                </div>
                <div id="ticket-print" className="rounded-2xl border border-white/10 bg-white/5 p-4 sm:p-8 print:rounded-none print:border-0 print:bg-white print:p-0 print:text-black">
                    {/* En-tête du ticket */}
                    <div className="mb-8 text-center">
                        {displayedSale.shop.logo && (
                            <div className="mb-4 flex justify-center">
                                <img 
                                    src={`/storage/${displayedSale.shop.logo}`} 
                                    alt={displayedSale.shop.name}
                                    className="h-20 w-auto object-contain print:h-16"
                                />
                            </div>
                        )}
                        <h2 className="text-2xl font-bold text-slate-900 dark:text-white">{displayedSale.shop.name}</h2>
                        <p className="text-sm text-slate-500 dark:text-slate-400">{displayedSale.shop.address}</p>
                        <p className="text-sm text-slate-500 dark:text-slate-400">{displayedSale.shop.phone}</p>
                    </div>

                    <div className="mb-6 space-y-2 border-y border-white/10 py-4">
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-500 dark:text-slate-400">{t.sales.title}:</span>
                            <span className="font-mono font-semibold text-white">
                                {displayedSale.ticket_number}
                            </span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-500 dark:text-slate-400">{t.sales.columns.date}:</span>
                            <span className="text-slate-900 dark:text-white">
                                {new Date(displayedSale.sale_date).toLocaleString('fr-FR')}
                            </span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-500 dark:text-slate-400">Vendeur:</span>
                            <span className="text-slate-900 dark:text-white">{displayedSale.user.name}</span>
                        </div>
                        {displayedSale.customer && (
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-500 dark:text-slate-400">{t.sales.columns.customer || "Client"}:</span>
                                <span className="text-slate-900 dark:text-white">{displayedSale.customer?.name}</span>
                            </div>
                        )}
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-500 dark:text-slate-400">{t.sales.columns.status}:</span>
                            <span
                                className={`font-semibold ${
                                    displayedSale.status === 'completed'
                                        ? 'text-green-400'
                                        : displayedSale.status === 'cancelled'
                                          ? 'text-red-400'
                                          : 'text-slate-300'
                                }`}
                            >
                                {statusLabels[displayedSale.status] || displayedSale.status}
                            </span>
                        </div>
                        {displayedSale.exchanged_sale && (
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-500 dark:text-slate-400">{t.sales.exchange.originOf}:</span>
                                <Link href={route('sales.show', { sale: displayedSale.exchanged_sale.id })} className="font-mono text-amber-600 underline dark:text-amber-300">
                                    {displayedSale.exchanged_sale.ticket_number}
                                </Link>
                            </div>
                        )}
                        {(displayedSale.replacement_sales ?? []).map((replacement) => (
                            <div key={replacement.id} className="flex justify-between text-sm">
                                <span className="text-slate-500 dark:text-slate-400">{t.sales.exchange.replacedBy}:</span>
                                <Link href={route('sales.show', { sale: replacement.id })} className="font-mono text-amber-600 underline dark:text-amber-300">
                                    {replacement.ticket_number}
                                </Link>
                            </div>
                        ))}
                    </div>

                    {/* Articles */}
                    <div className="mb-6">
                        <table className="w-full text-sm">
                            <thead className="border-b border-gray-200 dark:border-white/10">
                                <tr>
                                    <th className="pb-2 text-left text-slate-400">Article</th>
                                    <th className="pb-2 text-center text-slate-400">Qté</th>
                                    <th className="pb-2 text-right text-slate-400">P.U.</th>
                                    <th className="pb-2 text-right text-slate-400">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                {/* Ce que le client garde : les lignes s'additionnent au sous-total, les
                                    retours sont listés à part plutôt que mêlés à chaque ligne. */}
                                {displayedSale.items.filter((item) => keptQuantity(item) > 0).map((item) => (
                                    <tr key={item.id} className="border-b border-white/5">
                                        <td className="py-2">
                                            {item.product?.parent ? (
                                                <span className="text-slate-900 dark:text-white">
                                                    <span className="text-slate-500 dark:text-slate-400">{item.product.parent.name}</span>
                                                    <span className="mx-1 text-slate-500">›</span>
                                                    <span>{item.product.name}</span>
                                                </span>
                                            ) : (
                                                <span className="text-slate-900 dark:text-white">{item.product_name}</span>
                                            )}
                                        </td>
                                        <td className="py-2 text-center text-slate-300">{keptQuantity(item)}</td>
                                        <td className="py-2 text-right text-slate-300">
                                            <Currency amount={parseFloat(item.unit_price)} />
                                        </td>
                                        <td className="py-2 text-right font-semibold text-white">
                                            <Currency amount={parseFloat(item.unit_price) * keptQuantity(item)} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>

                        {displayedSale.items.some((item) => returnedQuantity(item) > 0) && (
                            <div className="mt-3 text-sm">
                                <p className="mb-1 font-semibold text-slate-500 dark:text-slate-400">Retours</p>
                                {displayedSale.items.filter((item) => returnedQuantity(item) > 0).map((item) => (
                                    <div key={item.id} className="flex justify-between gap-3 text-slate-600 dark:text-slate-300">
                                        <span>{item.product_name} × {returnedQuantity(item)}</span>
                                        <span className="whitespace-nowrap text-red-400">
                                            {/* Le montant réellement remboursé (TVA et remise comprises). */}
                                            -<Currency amount={(item.returns || []).reduce((sum, ret) => sum + parseFloat(ret.refund_amount), 0)} />
                                        </span>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>

                    {/* Totaux */}
                    <div className="space-y-2 border-t border-white/10 pt-4">
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-500 dark:text-slate-400">Sous-total:</span>
                            <span className="text-slate-900 dark:text-white">
                                <Currency amount={parseFloat(displayedSale.subtotal)} />
                            </span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-500 dark:text-slate-400">TVA:</span>
                            <span className="text-slate-900 dark:text-white">
                                <Currency amount={parseFloat(displayedSale.tax_amount)} />
                            </span>
                        </div>
                        {parseFloat(displayedSale.discount_amount) > 0 && (
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-500 dark:text-slate-400">Remise:</span>
                                <span className="text-right text-red-400">
                                    -<Currency amount={parseFloat(displayedSale.discount_amount)} />
                                    {/* `!= null` : le champ manque tant que la migration n'est pas passée (-NaN).
                                        À l'écran seulement : sur le ticket du client, c'était trop chargé. */}
                                    {displayedSale.original_discount_amount != null
                                        && parseFloat(displayedSale.original_discount_amount) !== parseFloat(displayedSale.discount_amount) && (
                                        <span className="block text-xs text-slate-500 dark:text-slate-400 print:hidden">
                                            initiale : -<Currency amount={parseFloat(displayedSale.original_discount_amount)} />, réduite par les retours
                                        </span>
                                    )}
                                </span>
                            </div>
                        )}
                        <div className="total-line flex justify-between border-t border-white/10 pt-2 text-lg font-bold">
                            <span className="text-slate-900 dark:text-white">TOTAL:</span>
                            <span className="text-amber-300">
                                <Currency amount={parseFloat(displayedSale.total)} />
                            </span>
                        </div>
                    </div>

                    {/* Paiement */}
                    <div className="mt-6 space-y-2 border-t border-white/10 pt-4">
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-500 dark:text-slate-400">Mode de paiement:</span>
                            <span className="text-slate-900 dark:text-white">
                                {(t.common.payment as Record<string, string>)[displayedSale.payment_method] || displayedSale.payment_method}
                            </span>
                        </div>
                        {/* Le détail par moyen, dès qu'il y en a plus d'un (paiement mixte,
                            remboursements de créance). Montants nets de la monnaie rendue. */}
                        {(displayedSale.payments?.length ?? 0) > 1 && (
                            <ul className="space-y-1 rounded-lg bg-white/5 px-3 py-2 text-sm">
                                {displayedSale.payments!.map((p) => (
                                    <li key={p.id} className="flex justify-between">
                                        <span className="text-slate-400">
                                            {(t.common.payment as Record<string, string>)[p.method] ?? p.method}
                                            {p.kind === 'credit_repayment' && ` · ${formatDate(p.created_at, locale)}`}
                                        </span>
                                        <span className="text-white"><Currency amount={parseFloat(p.amount)} /></span>
                                    </li>
                                ))}
                            </ul>
                        )}
                        {/* Comment la vente a été réglée : les avoirs d'abord, puis l'argent réellement
                            remis. `amount_paid` additionne les deux ; affiché tel quel suivi de
                            l'avoir en négatif, il laissait croire à une soustraction. */}
                        {parseFloat(displayedSale.exchange_credit ?? '0') > 0 && (
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-500 dark:text-slate-400">{t.sales.exchange.paidByCredit}:</span>
                                <span className="text-slate-900 dark:text-white"><Currency amount={parseFloat(displayedSale.exchange_credit ?? '0')} /></span>
                            </div>
                        )}
                        {parseFloat(displayedSale.store_credit_used ?? '0') > 0 && (
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-500 dark:text-slate-400">{t.sales.storeCredit.paidBy}:</span>
                                <span className="text-slate-900 dark:text-white"><Currency amount={parseFloat(displayedSale.store_credit_used ?? '0')} /></span>
                            </div>
                        )}
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-500 dark:text-slate-400">Montant payé:</span>
                            <span className="text-slate-900 dark:text-white">
                                <Currency amount={Math.max(0, parseFloat(displayedSale.amount_paid) - parseFloat(displayedSale.exchange_credit ?? '0') - parseFloat(displayedSale.store_credit_used ?? '0'))} />
                            </span>
                        </div>
                        {parseFloat(displayedSale.store_credit_kept ?? '0') > 0 && (
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-500 dark:text-slate-400">{t.sales.storeCredit.kept}:</span>
                                <span className="font-semibold text-emerald-600 dark:text-emerald-400"><Currency amount={parseFloat(displayedSale.store_credit_kept ?? '0')} /></span>
                            </div>
                        )}
                        {parseFloat(displayedSale.change_amount) > 0 && (
                            <div className="monnaie-line flex justify-between text-sm">
                                <span className="text-slate-500 dark:text-slate-400">Monnaie rendue:</span>
                                <span className="font-semibold text-emerald-400">
                                    <Currency amount={parseFloat(displayedSale.change_amount)} />
                                </span>
                            </div>
                        )}
                        {parseFloat(displayedSale.remaining_amount) > 0 && (
                            <div className="flex justify-between text-sm font-semibold border-t border-white/10 pt-2">
                                <span className="text-rose-400">Reste à payer:</span>
                                <span className="text-rose-400">
                                    <Currency amount={parseFloat(displayedSale.remaining_amount)} />
                                </span>
                            </div>
                        )}
                        {displayedSale.credit_due_date && parseFloat(displayedSale.remaining_amount) > 0 && (
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-500 dark:text-slate-400">Échéance:</span>
                                <span className="text-amber-300">
                                    {new Date(displayedSale.credit_due_date || '').toLocaleDateString('fr-FR')}
                                </span>
                            </div>
                        )}
                    </div>

                    {/* Bouton Encaisser le reste */}
                    {parseFloat(displayedSale.remaining_amount) > 0 && (
                        <div className="credit-block mt-6 rounded-xl border border-rose-400/30 bg-rose-500/10 p-4">
                            <div className="flex items-center justify-between">
                                <div className="flex items-center gap-2">
                                    <CreditCard className="size-5 text-rose-400" />
                                    <div>
                                        <p className="text-sm font-semibold text-rose-300">Vente à crédit</p>
                                        <p className="text-xs text-slate-500 dark:text-slate-400">
                                            Reste : <Currency amount={parseFloat(displayedSale.remaining_amount)} />
                                        </p>
                                    </div>
                                </div>
                                <button
                                    onClick={() => setShowCreditModal(true)}
                                    className="inline-flex items-center gap-2 rounded-lg bg-rose-500 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-400"
                                >
                                    <CheckCircle className="size-4" />
                                    Encaisser le reste
                                </button>
                            </div>
                        </div>
                    )}

                    {displayedSale.notes && (
                        <div className="mt-6 rounded-lg bg-slate-900/50 p-4">
                            <p className="text-sm text-slate-500 dark:text-slate-400">Notes:</p>
                            <p className="text-slate-900 dark:text-white">{displayedSale.notes}</p>
                        </div>
                    )}

                    <div className="footer-msg mt-8 text-center text-xs text-slate-500">
                        <p>Merci de votre visite</p>
                        <p>À bientôt !</p>
                    </div>
                </div>
            </div>

            {/* Modal: Encaisser le reste */}
            {showCreditModal && (
                <div className="print:hidden fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4">
                    <div className="w-full max-w-sm rounded-2xl bg-slate-900 border border-white/10 p-6 shadow-2xl">
                        <div className="mb-4 flex items-center gap-3">
                            <CreditCard className="size-5 text-rose-400" />
                            <h3 className="text-lg font-semibold text-slate-900 dark:text-white">Encaisser le reste</h3>
                        </div>
                        <div className="mb-4 rounded-lg bg-white/5 p-3 text-center">
                            <p className="text-xs text-slate-500 dark:text-slate-400">Reste à payer</p>
                            <p className="text-2xl font-bold text-rose-400">
                                <Currency amount={parseFloat(displayedSale.remaining_amount)} />
                            </p>
                        </div>
                        <form onSubmit={handlePayCredit} className="space-y-4">
                            <div>
                                <label className="mb-1 block text-sm text-slate-300">Montant encaissé *</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    max={displayedSale.remaining_amount}
                                    value={creditForm.data.payment_amount}
                                    onChange={e => creditForm.setData('payment_amount', e.target.value)}
                                    className="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-slate-900 focus:border-amber-300 focus:outline-none dark:border-white/15 dark:bg-slate-800 dark:text-white"
                                    required
                                />
                                {creditForm.errors.payment_amount && (
                                    <p className="mt-1 text-xs text-red-400">{creditForm.errors.payment_amount}</p>
                                )}
                            </div>
                            <div>
                                <label className="mb-1 block text-sm text-slate-300">Mode de paiement *</label>
                                <select
                                    value={creditForm.data.payment_method}
                                    onChange={e => creditForm.setData('payment_method', e.target.value)}
                                    className="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-slate-900 focus:border-amber-300 focus:outline-none dark:border-white/15 dark:bg-slate-800 dark:text-white"
                                >
                                    {MONEY_METHODS.map((m) => <option key={m} value={m}>{(t.common.payment as Record<string, string>)[m]}</option>)}
                                </select>
                            </div>
                            <div className="flex gap-3 pt-1">
                                <button
                                    type="submit"
                                    disabled={creditForm.processing}
                                    className="flex-1 rounded-xl bg-rose-500 py-2.5 text-sm font-semibold text-white hover:bg-rose-400 disabled:opacity-50"
                                >
                                    {creditForm.processing ? 'Traitement...' : 'Confirmer'}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setShowCreditModal(false)}
                                    className="flex-1 rounded-xl border border-gray-300 py-2.5 text-sm text-slate-600 hover:bg-gray-100 dark:border-white/15 dark:text-slate-300 dark:hover:bg-white/5"
                                >
                                    Annuler
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* Modal: Confirmer annulation */}
            {showCancelModal && (
                <div className="print:hidden fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4">
                    <div className="w-full max-w-sm rounded-2xl bg-slate-900 p-6 shadow-xl border border-white/10">
                        <div className="mb-4 flex items-center gap-3">
                            <div className="flex size-10 items-center justify-center rounded-full bg-rose-400/10">
                                <Trash2 className="size-5 text-rose-400" />
                            </div>
                            <h3 className="text-lg font-semibold text-slate-900 dark:text-white">Annuler la vente</h3>
                        </div>
                        <p className="mb-2 text-sm text-slate-300">
                            Voulez-vous vraiment annuler la vente <strong className="text-slate-900 dark:text-white">{displayedSale.ticket_number}</strong> ?
                        </p>
                        <p className="mb-6 text-xs text-slate-400">
                            Le stock des produits tracés sera automatiquement remis à jour. Cette action est irréversible.
                        </p>
                        <div className="flex gap-3">
                            <button
                                onClick={handleCancelSale}
                                disabled={cancelling}
                                className="flex-1 rounded-xl bg-rose-500 py-2.5 text-sm font-semibold text-white hover:bg-rose-400 disabled:opacity-50"
                            >
                                {cancelling ? 'Annulation...' : 'Confirmer'}
                            </button>
                            <button
                                onClick={() => setShowCancelModal(false)}
                                className="flex-1 rounded-xl border border-gray-300 py-2.5 text-sm text-slate-600 hover:bg-gray-100 dark:border-white/15 dark:text-slate-300 dark:hover:bg-white/5"
                            >
                                Fermer
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {showReturnPermissionDenied && (
                <div className="print:hidden fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4">
                    <div className="w-full max-w-sm rounded-2xl bg-slate-900 p-6 shadow-xl border border-white/10">
                        <div className="mb-4 flex items-center gap-3">
                            <div className="flex size-10 items-center justify-center rounded-full bg-amber-400/10">
                                <RotateCcw className="size-5 text-amber-400" />
                            </div>
                            <h3 className="text-lg font-semibold text-slate-900 dark:text-white">Accès refusé</h3>
                        </div>
                        <p className="mb-6 text-sm text-slate-300">
                            Vous n'avez pas la permission d'effectuer un retour. Contactez votre administrateur si vous pensez qu'il s'agit d'une erreur.
                        </p>
                        <button
                            onClick={() => setShowReturnPermissionDenied(false)}
                            className="w-full rounded-xl border border-gray-300 py-2.5 text-sm text-slate-600 hover:bg-gray-100 dark:border-white/15 dark:text-slate-300 dark:hover:bg-white/5"
                        >
                            Fermer
                        </button>
                    </div>
                </div>
            )}

            {/* Modal de retour */}
            {showReturnModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
                    <div className="rounded-xl border border-white/10 bg-slate-900 p-6 max-w-md w-full max-h-[90vh] overflow-y-auto">
                        <h3 className="text-lg font-semibold text-slate-900 dark:text-white mb-2">
                            {modalMode === 'exchange' ? t.sales.exchange.modalTitle : 'Créer un retour'}
                        </h3>
                        {modalMode === 'exchange' && (
                            <p className="mb-4 text-sm text-slate-500 dark:text-slate-400">{t.sales.exchange.modalHint}</p>
                        )}

                        {/* Message de feedback */}
                        {returnMessage && (
                            <div className={`mb-4 p-3 rounded-lg text-sm ${
                                returnMessage.type === 'success'
                                    ? 'bg-green-500/10 border border-green-500/20 text-green-300'
                                    : 'bg-red-500/10 border border-red-500/20 text-red-300'
                            }`}>
                                {returnMessage.text}
                            </div>
                        )}

                        <form onSubmit={handleCreateReturn} className="space-y-4">
                            {/* Sélection des articles avec dropdown */}
                            <div className="relative" data-dropdown-items>
                                <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">
                                    Articles à retourner *
                                </label>
                                <button
                                    type="button"
                                    onClick={() => setShowItemsDropdown(!showItemsDropdown)}
                                    className={`w-full rounded-lg border px-3 py-2 text-left text-white hover:bg-slate-800 focus:border-amber-500 focus:outline-none focus:ring-2 focus:ring-amber-500/20 ${selectedItemIds.size === 0 ? 'border-red-500/50 bg-red-500/10' : 'border-white/10 bg-slate-800/50'}`}
                                >
                                    <span className="text-sm">
                                        {selectedItemIds.size === 0
                                            ? 'Sélectionner les articles...'
                                            : `${selectedItemIds.size} article${selectedItemIds.size > 1 ? 's' : ''} sélectionné${selectedItemIds.size > 1 ? 's' : ''}`}
                                    </span>
                                </button>
                                {selectedItemIds.size === 0 && (
                                    <p className="mt-1 text-xs text-red-400">Au moins un article doit être sélectionné</p>
                                )}

                                {/* Dropdown avec checkboxes */}
                                {showItemsDropdown && (
                                    <div className="absolute top-full left-0 right-0 z-50 mt-1 rounded-lg border border-white/10 bg-slate-900 shadow-lg" data-dropdown-items>
                                        <div className="max-h-48 overflow-y-auto p-2 space-y-1">
                                            {displayedSale.items.map((item) => {
                                                const alreadyReturned = (item.returns || []).reduce((sum, ret) => sum + ret.quantity_returned, 0);
                                                const available = item.quantity - alreadyReturned;
                                                const canReturn = available > 0;

                                                return (
                                                    <label key={item.id} className={`flex items-start gap-2 p-2 rounded ${canReturn ? 'hover:bg-white/5 cursor-pointer' : 'opacity-50 cursor-not-allowed'}`}>
                                                        <input
                                                            type="checkbox"
                                                            disabled={!canReturn}
                                                            checked={canReturn && selectedItemIds.has(item.id)}
                                                            onChange={(e) => {
                                                                const newSelected = new Set(selectedItemIds);
                                                                if (e.target.checked) {
                                                                    newSelected.add(item.id);
                                                                    setItemQuantities({...itemQuantities, [item.id]: 1});
                                                                } else {
                                                                    newSelected.delete(item.id);
                                                                    const newQty = {...itemQuantities};
                                                                    delete newQty[item.id];
                                                                    setItemQuantities(newQty);
                                                                }
                                                                setSelectedItemIds(newSelected);
                                                            }}
                                                            className="mt-1"
                                                        />
                                                        <div className="flex-1 min-w-0">
                                                            <p className="text-sm text-slate-900 dark:text-white font-medium">{item.product_name}</p>
                                                            <p className="text-xs text-slate-500 dark:text-slate-400">
                                                                Vendu: {item.quantity} | Retourné: {alreadyReturned} | Disponible: {available}
                                                            </p>
                                                        </div>
                                                    </label>
                                                );
                                            })}
                                        </div>
                                    </div>
                                )}
                            </div>

                            {/* Quantités à retourner */}
                            {selectedItemIds.size > 0 && (
                                <div className="bg-slate-800/30 rounded-lg p-3 space-y-2">
                                    {displayedSale.items
                                        .filter(item => selectedItemIds.has(item.id))
                                        .map((item) => {
                                            const alreadyReturned = (item.returns || []).reduce((sum, ret) => sum + ret.quantity_returned, 0);
                                            const available = item.quantity - alreadyReturned;

                                            return (
                                                <div key={item.id} className="space-y-1">
                                                    <div className="flex items-center justify-between">
                                                        <span className="text-xs text-slate-500 dark:text-slate-400">{item.product_name}</span>
                                                        <QuantityInput
                                                            value={Math.min(itemQuantities[item.id] ?? 1, available)}
                                                            onChange={(quantity) =>
                                                                setItemQuantities({...itemQuantities, [item.id]: Math.min(quantity ?? 0, available)})
                                                            }
                                                            className="w-12 text-xs rounded border border-white/10 bg-slate-800 px-2 py-1 text-white focus:border-amber-500 focus:outline-none"
                                                        />
                                                    </div>
                                                    <p className="text-xs text-slate-500 ml-0">Max: {available}</p>
                                                </div>
                                            );
                                        })}
                                </div>
                            )}

                            {/* Montant à rendre, calculé comme le serveur : sans lui, le caissier ne
                                découvrait qu'après validation qu'une remise réduit le remboursement. */}
                            {selectedItemIds.size > 0 && (() => {
                                const lines = displayedSale.items
                                    .filter((item) => selectedItemIds.has(item.id))
                                    .map((item) => {
                                        const available = item.quantity - (item.returns || []).reduce((sum, ret) => sum + ret.quantity_returned, 0);
                                        return { unit_price: item.unit_price, quantity: Math.min(itemQuantities[item.id] || 1, available) };
                                    });
                                const percent = discountPercent(displayedSale);
                                return (
                                    <div className="rounded-lg border border-amber-500/30 bg-amber-500/10 p-3">
                                        <div className="flex items-center justify-between gap-3">
                                            <span className="text-sm font-medium text-slate-700 dark:text-slate-200">{modalMode === 'exchange' ? t.sales.exchange.creditValue : 'Montant à rembourser'}</span>
                                            <span className="text-lg font-bold text-amber-600 dark:text-amber-300">
                                                <Currency amount={refundPreview(displayedSale, lines)} />
                                            </span>
                                        </div>
                                        {(percent > 0 || parseFloat(displayedSale.tax_amount) > 0) && (
                                            <p className="mt-1 text-xs text-slate-600 dark:text-slate-300">
                                                {percent > 0 && `Remise de ${String(percent).replace('.', ',')} % déduite`}
                                                {percent > 0 && parseFloat(displayedSale.tax_amount) > 0 && ' · '}
                                                {parseFloat(displayedSale.tax_amount) > 0 && 'TVA incluse'}
                                            </p>
                                        )}
                                    </div>
                                );
                            })()}

                            {/* Raison */}
                            <div>
                                <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">
                                    Raison *
                                </label>
                                <select
                                    value={returnForm.data.reason}
                                    onChange={(e) => returnForm.setData('reason', e.target.value)}
                                    className="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-slate-900 focus:border-amber-500 focus:outline-none focus:ring-2 focus:ring-amber-500/20 dark:border-white/10 dark:bg-slate-800/50 dark:text-white"
                                >
                                    <option value="defective">Défectueux</option>
                                    <option value="wrong_item">Mauvais article</option>
                                    <option value="not_satisfied">Non satisfait</option>
                                    <option value="other">Autre</option>
                                </select>
                            </div>

                            {/* Condition */}
                            <div className={modalMode === 'exchange' ? 'hidden' : ''}>
                                <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">
                                    État de l'article *
                                </label>
                                <select
                                    value={returnForm.data.condition}
                                    onChange={(e) => returnForm.setData('condition', e.target.value)}
                                    className="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-slate-900 focus:border-amber-500 focus:outline-none focus:ring-2 focus:ring-amber-500/20 dark:border-white/10 dark:bg-slate-800/50 dark:text-white"
                                >
                                    <option value="good">Bon état</option>
                                    <option value="defective">Défectueux</option>
                                </select>
                            </div>

                            {/* Méthode de remboursement */}
                            <div className={modalMode === 'exchange' ? 'hidden' : ''}>
                                <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">
                                    Mode de remboursement *
                                </label>
                                <select
                                    value={returnForm.data.refund_method}
                                    onChange={(e) => returnForm.setData('refund_method', e.target.value)}
                                    className="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-slate-900 focus:border-amber-500 focus:outline-none focus:ring-2 focus:ring-amber-500/20 dark:border-white/10 dark:bg-slate-800/50 dark:text-white"
                                >
                                    <option value="cash">Espèces</option>
                                    <option value="card">Carte</option>
                                    {/* Un avoir s'attache à un client ; l'échange a son propre bouton. */}
                                    <option value="store_credit" disabled={!displayedSale.customer}>
                                        Avoir client{!displayedSale.customer ? ' (vente sans client)' : ''}
                                    </option>
                                </select>
                            </div>

                            {/* Notes */}
                            <div className={modalMode === 'exchange' ? 'hidden' : ''}>
                                <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">
                                    Notes
                                </label>
                                <textarea
                                    value={returnForm.data.notes}
                                    onChange={(e) => returnForm.setData('notes', e.target.value)}
                                    rows={2}
                                    placeholder="Ajouter des détails sur le retour..."
                                    className="w-full rounded-lg border border-white/10 bg-slate-800/50 px-3 py-2 text-white placeholder-slate-500 focus:border-amber-500 focus:outline-none focus:ring-2 focus:ring-amber-500/20"
                                />
                            </div>

                            <div className="flex gap-3 pt-4">
                                <button
                                    type="button"
                                    onClick={() => setShowReturnModal(false)}
                                    className="flex-1 rounded-xl border border-gray-300 py-2.5 text-sm text-slate-600 hover:bg-gray-100 dark:border-white/15 dark:text-slate-300 dark:hover:bg-white/5"
                                >
                                    Annuler
                                </button>
                                <button
                                    type="submit"
                                    disabled={isSubmittingReturn || selectedItemIds.size === 0}
                                    className="flex-1 rounded-xl bg-amber-500 py-2.5 text-sm font-semibold text-white hover:bg-amber-600 disabled:opacity-50"
                                >
                                    {isSubmittingReturn ? 'Traitement...' : modalMode === 'exchange' ? t.sales.exchange.continue : 'Créer le retour'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </AuthenticatedLayout>
    );
}
