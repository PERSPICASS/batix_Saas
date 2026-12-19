import { formatMoney } from '@/utils/money';
import { useCatalog } from '@/hooks/useCatalog';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import AddLineButton from '@/Components/AddLineButton';
import { Head, Link, useForm } from '@inertiajs/react';
import { FormEventHandler, useState, useMemo, useEffect, useRef } from 'react';
import { ArrowLeft, Plus, Trash2, Save, ShoppingCart, Package, Search, X, ChevronDown } from 'lucide-react';
import { useRoute } from '@/utils/route';
import InputLabel from '@/Components/InputLabel';
import TextInput from '@/Components/TextInput';
import InputError from '@/Components/InputError';
import PrimaryButton from '@/Components/PrimaryButton';
import { useLocale } from '@/contexts/LocaleContext';
import { matchesSearch } from '@/utils/search';
import QuantityInput from '@/Components/QuantityInput';

interface Supplier {
    id: number;
    name: string;
    company_name: string | null;
}

interface Category {
    id: number;
    name: string;
}

interface Product {
    id: number;
    name: string;
    sku: string | null;
    purchase_price: string;
    category: Category | null;
}

interface PurchaseItem {
    product_id: number | string;
    quantity: number | string;
    unit_price: number | string;
    notes: string;
}

interface ExistingPurchaseItem {
    id: number;
    product_id: number;
    product: Product | null;
    quantity_ordered: number;
    unit_price: string;
    tax_rate: string;
    discount_rate: string;
    notes: string | null;
}

interface Purchase {
    id: number;
    supplier_id: number;
    order_date: string;
    expected_date: string | null;
    shipping_cost: string;
    notes: string | null;
    internal_notes: string | null;
    show_unit_prices: boolean;
    show_amounts: boolean;
    items: ExistingPurchaseItem[];
}

interface Props {
    code_user: string;
    suppliers: Supplier[];
    products?: Product[];
    currency: string;
    purchase: Purchase;
}

// ── Combobox produit réutilisable par ligne ───────────────────────────────────
function PurchaseProductCombobox({
    products,
    loading,
    currency,
    value,
    onChange,
    usedIds = [],
}: {
    products: Product[];
    loading: boolean;
    currency: string;
    value: number | string;
    onChange: (id: string) => void;
    usedIds?: (number | string)[];
}) {
    const { t } = useLocale();
    const [search, setSearch] = useState('');
    const [open, setOpen]     = useState(false);
    const ref                 = useRef<HTMLDivElement>(null);

    const selected = products.find((p) => p.id === Number(value));

    const filtered = products.filter((p) => matchesSearch(search, [p.name, p.sku, p.category?.name]));

    useEffect(() => {
        const handler = (e: MouseEvent) => {
            if (ref.current && !ref.current.contains(e.target as Node)) setOpen(false);
        };
        document.addEventListener('mousedown', handler);
        return () => document.removeEventListener('mousedown', handler);
    }, []);

    const select = (product: Product) => {
        onChange(product.id.toString());
        setSearch('');
        setOpen(false);
    };

    const clear = () => {
        onChange('');
        setSearch('');
    };

    return (
        <div ref={ref} className="relative">
            {selected && !open ? (
                /* Produit sélectionné */
                <div className="mt-1 flex items-center justify-between rounded-lg border border-amber-300/40 bg-slate-900 px-3 py-2">
                    <div className="min-w-0 flex-1">
                        <span className="text-sm font-medium text-slate-900 dark:text-white">{selected.name}</span>
                        {selected.sku && (
                            <span className="ml-2 text-xs text-slate-500 dark:text-slate-400">({selected.sku})</span>
                        )}
                        {selected.category && (
                            <span className="ml-2 text-xs text-slate-500">{selected.category.name}</span>
                        )}
                    </div>
                    <div className="flex shrink-0 items-center gap-1 pl-2">
                        <button
                            type="button"
                            onClick={() => setOpen(true)}
                            className="rounded p-1 text-slate-500 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white transition-colors"
                            title={t.purchases.form.changeProduct || 'Changer'}
                        >
                            <ChevronDown className="h-3.5 w-3.5" />
                        </button>
                        <button
                            type="button"
                            onClick={clear}
                            className="rounded p-1 text-slate-500 hover:text-red-600 dark:text-slate-400 dark:hover:text-red-400 transition-colors"
                            title={t.purchases.form.clearProduct || 'Effacer'}
                        >
                            <X className="h-3.5 w-3.5" />
                        </button>
                    </div>
                </div>
            ) : (
                /* Champ de recherche */
                <div className="relative mt-1">
                    <Search className="absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400 pointer-events-none" />
                    <input
                        type="text"
                        value={search}
                        onChange={(e) => { setSearch(e.target.value); setOpen(true); }}
                        onFocus={() => setOpen(true)}
                        placeholder={t.purchases.form.search}
                        className="w-full rounded-lg border-gray-300 bg-white pl-9 pr-3 py-2 text-sm text-slate-900 placeholder-slate-400 focus:border-amber-300 focus:outline-none focus:ring-1 focus:ring-amber-300 dark:border-slate-700 dark:bg-slate-900 dark:text-white dark:placeholder-slate-500"
                        autoComplete="off"
                    />
                </div>
            )}

            {/* Dropdown */}
            {open && (
                <div className="absolute z-50 mt-1 w-full max-h-60 overflow-y-auto rounded-lg border border-white/10 bg-slate-900 shadow-2xl">
                    {filtered.length === 0 ? (
                        <div className="px-4 py-3 text-sm text-slate-500 text-center">
                            {loading ? t.common.misc.loading : t.purchases.form.noProducts}
                        </div>
                    ) : (
                        filtered.map((product) => {
                            const isUsed = usedIds.includes(product.id) && product.id !== Number(value);
                            return (
                                <button
                                    key={product.id}
                                    type="button"
                                    onClick={() => !isUsed && select(product)}
                                    disabled={isUsed}
                                    className={`w-full flex items-center justify-between px-4 py-2.5 text-left text-sm border-b border-white/5 last:border-0 transition-colors ${
                                        product.id === Number(value)
                                            ? 'bg-amber-300/10 text-amber-300'
                                            : isUsed
                                            ? 'opacity-40 cursor-not-allowed text-slate-400'
                                            : 'text-white hover:bg-white/5'
                                    }`}
                                >
                                    <div>
                                        <span className="font-medium">{product.name}</span>
                                        {product.sku && (
                                            <span className="ml-2 text-xs text-slate-500 dark:text-slate-400">{product.sku}</span>
                                        )}
                                        {product.category && (
                                            <span className="ml-2 text-xs text-slate-500">
                                                — {product.category.name}
                                            </span>
                                        )}
                                        {isUsed && (
                                            <span className="ml-2 text-xs text-slate-500 italic">{t.purchases.form.alreadyAdded}</span>
                                        )}
                                    </div>
                                    <span className="ml-3 shrink-0 text-xs text-slate-400">
                                        {parseFloat(product.purchase_price) > 0
                                            ? formatMoney(parseFloat(product.purchase_price), currency)
                                            : '—'}
                                    </span>
                                </button>
                            );
                        })
                    )}
                </div>
            )}
        </div>
    );
}
// ─────────────────────────────────────────────────────────────────────────────

export default function PurchasesEdit({ code_user, suppliers, products: deferredProducts, currency, purchase }: Props) {
    const ownProducts = useMemo(() => purchase.items.map((i) => i.product).filter((p): p is Product => p !== null), [purchase.items]);
    const { products, loading: catalogLoading } = useCatalog(deferredProducts, ownProducts);
    const { t } = useLocale();
    const route = useRoute();

    // Initialiser les items à partir du bon de commande existant
    const initialItems: PurchaseItem[] = purchase.items.map(item => ({
        product_id: item.product_id,
        quantity: item.quantity_ordered,
        unit_price: parseFloat(item.unit_price),
        notes: item.notes || '',
    }));

    const [items, setItems] = useState<PurchaseItem[]>(initialItems);

    const { data, setData, put, processing, errors} = useForm({
        supplier_id: purchase.supplier_id.toString(),
        order_date: purchase.order_date,
        expected_date: purchase.expected_date || '',
        // Nombre ou chaîne vide : `parseFloat(...) || 0` remettait un 0 dès que le champ
        // était effacé, impossible à supprimer. Le vide redevient 0 à l'envoi.
        shipping_cost: parseFloat(purchase.shipping_cost) as number | string,
        tax_rate: parseFloat(purchase.items[0]?.tax_rate || '0') as number | string,
        discount_rate: parseFloat(purchase.items[0]?.discount_rate || '0') as number | string,
        notes: purchase.notes || '',
        internal_notes: purchase.internal_notes || '',
        show_unit_prices: purchase.show_unit_prices ?? true,
        show_amounts: purchase.show_amounts ?? true,
        items: items,
    });

    const addItem = () => {
        setItems((prev) => [
            ...prev,
            {
                product_id: '',
                quantity: 1,
                unit_price: 0,
                notes: '',
            },
        ]);
    };

    const removeItem = (index: number) => {
        if (items.length > 1) {
            setItems((prev) => prev.filter((_, i) => i !== index));
        }
    };

    const updateItem = (index: number, field: keyof PurchaseItem, value: string | number) => {
        setItems((prev) =>
            prev.map((item, i) => {
                if (i !== index) return item;

                const updated = { ...item, [field]: value };

                // Auto-remplir le prix si un produit est sélectionné
                if (field === 'product_id' && value) {
                    const product = products.find((p) => p.id === Number(value));
                    if (product) {
                        updated.unit_price = parseFloat(product.purchase_price);
                    }
                }

                return updated;
            })
        );
    };

    // Calculer le total d'une ligne
    const calculateLineTotal = (item: PurchaseItem): number => {
        const qty = Number(item.quantity) || 0;
        const price = Number(item.unit_price) || 0;
        return qty * price;
    };

    // Calculer les totaux globaux
    const totals = useMemo(() => {
        const subtotal = items.reduce((sum, item) => {
            const qty = Number(item.quantity) || 0;
            const price = Number(item.unit_price) || 0;
            return sum + qty * price;
        }, 0);

        const discountRate = Number(data.discount_rate) || 0;
        const totalDiscount = subtotal * (discountRate / 100);

        const subtotalAfterDiscount = subtotal - totalDiscount;

        const taxRate = Number(data.tax_rate) || 0;
        const totalTax = subtotalAfterDiscount * (taxRate / 100);

        const shipping = Number(data.shipping_cost) || 0;
        const grandTotal = subtotalAfterDiscount + totalTax + shipping;

        return {
            subtotal,
            totalDiscount,
            totalTax,
            shipping,
            grandTotal,
        };
    }, [items, data.shipping_cost, data.tax_rate, data.discount_rate]);

    const formatCurrency = (amount: number) => formatMoney(amount, currency);

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        
        // Mettre à jour les items dans data avant de soumettre
        data.items = items;
        // Vide = 0, comme avant : envoyé vide, le taux de TVA prendrait celui de la boutique.
        data.shipping_cost = Number(data.shipping_cost) || 0;
        data.tax_rate = Number(data.tax_rate) || 0;
        data.discount_rate = Number(data.discount_rate) || 0;

        put(route('purchases.update', { code_user, purchase: purchase.id }));
    };

    return (
        <AuthenticatedLayout>
            <Head title={t.purchases.form.editTitle} />

            <div className="space-y-6">
                {/* En-tête */}
                <div className="flex items-center justify-between">
                    <div className="flex items-center gap-3">
                        <Link
                            href={route('purchases.show', { code_user, purchase: purchase.id })}
                            className="rounded-lg p-2 transition hover:bg-gray-100 dark:hover:bg-white/5"
                        >
                            <ArrowLeft className="size-5 text-slate-500 dark:text-slate-400" />
                        </Link>
                        <div>
                            <h1 className="text-2xl font-bold text-slate-900 dark:text-white">{t.purchases.form.editTitle}</h1>
                            <p className="mt-1 text-sm text-slate-500 dark:text-slate-400">
                                {t.purchases.form.subtitle}
                            </p>
                        </div>
                    </div>
                </div>

                <form onSubmit={submit} className="space-y-6">
                    {/* Section 1: Informations générales */}
                    <div className="rounded-xl bg-gray-100 p-6 dark:bg-slate-800/50">
                        <h2 className="mb-6 flex items-center gap-2 text-lg font-semibold text-white">
                            <ShoppingCart className="size-5 text-amber-300" />
                            Informations générales
                        </h2>

                        <div className="grid gap-6 md:grid-cols-2">
                            {/* Fournisseur */}
                            <div>
                                <InputLabel htmlFor="supplier_id" value={t.purchases.form.supplier} />
                                <select
                                    id="supplier_id"
                                    value={data.supplier_id}
                                    onChange={(e) => setData('supplier_id', e.target.value)}
                                    className="mt-1 block w-full rounded-lg border-gray-300 bg-white text-slate-900 shadow-sm focus:border-amber-300 focus:ring-amber-300 dark:border-white/10 dark:bg-slate-900/50 dark:text-white"
                                >
                                    <option value="">Sélectionnez un fournisseur</option>
                                    {suppliers.map((supplier) => (
                                        <option key={supplier.id} value={supplier.id}>
                                            {supplier.name}
                                            {supplier.company_name && ` - ${supplier.company_name}`}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={errors.supplier_id} className="mt-2" />
                            </div>

                            {/* Date de commande */}
                            <div>
                                <InputLabel htmlFor="order_date" value={t.purchases.form.orderDate} />
                                <TextInput
                                    id="order_date"
                                    type="date"
                                    value={data.order_date}
                                    onChange={(e) => setData('order_date', e.target.value)}
                                    className="mt-1 block w-full"
                                />
                                <InputError message={errors.order_date} className="mt-2" />
                            </div>

                            {/* Date de livraison prévue */}
                            <div>
                                <InputLabel htmlFor="expected_date" value={t.purchases.form.expectedDate} />
                                <TextInput
                                    id="expected_date"
                                    type="date"
                                    value={data.expected_date}
                                    onChange={(e) => setData('expected_date', e.target.value)}
                                    className="mt-1 block w-full"
                                />
                                <InputError message={errors.expected_date} className="mt-2" />
                            </div>

                            {/* Frais de port */}
                            <div>
                                <InputLabel htmlFor="shipping_cost" value={t.purchases.form.shippingCost} />
                                <TextInput
                                    id="shipping_cost"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    value={data.shipping_cost}
                                    onChange={(e) => setData('shipping_cost', e.target.value)}
                                    onFocus={(e) => e.target.select()}
                                    className="mt-1 block w-full"
                                />
                                <InputError message={errors.shipping_cost} className="mt-2" />
                            </div>
                        </div>
                    </div>

                    {/* Section 2: Articles */}
                    <div className="rounded-xl bg-gray-100 p-6 dark:bg-slate-800/50">
                        <div className="mb-6 flex items-center justify-between">
                            <h2 className="flex items-center gap-2 text-lg font-semibold text-slate-900 dark:text-white">
                                <Package className="size-5 text-amber-300" />
                                Articles
                            </h2>
                            <button
                                type="button"
                                onClick={addItem}
                                className="inline-flex items-center gap-2 rounded-lg bg-amber-300/10 px-4 py-2 text-sm font-semibold text-amber-300 transition hover:bg-amber-300/20"
                            >
                                <Plus className="size-4" />
                                {t.purchases.form.addItem}
                            </button>
                        </div>

                        <div className="space-y-4">
                            {items.map((item, index) => (
                                <div
                                    key={index}
                                    className="rounded-lg border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-slate-900/50"
                                >
                                    <div className="mb-3 flex items-center justify-between">
                                        <span className="text-sm font-medium text-slate-700 dark:text-slate-300">
                                            Article {index + 1}
                                        </span>
                                        {items.length > 1 && (
                                            <button
                                                type="button"
                                                onClick={() => removeItem(index)}
                                                className="rounded-lg p-1.5 text-red-400 transition hover:bg-red-500/10"
                                            >
                                                <Trash2 className="size-4" />
                                            </button>
                                        )}
                                    </div>

                                    <div className="grid gap-4 md:grid-cols-6">
                                        {/* Produit */}
                                        <div className="md:col-span-2">
                                            <InputLabel value="Produit *" />
                                            <PurchaseProductCombobox
                                                products={products}
                                                loading={catalogLoading}
                                                currency={currency}
                                                value={item.product_id}
                                                onChange={(id) => updateItem(index, 'product_id', id)}
                                                usedIds={items.map((it) => Number(it.product_id)).filter(Boolean)}
                                            />
                                            <InputError
                                                message={errors[`items.${index}.product_id`]}
                                                className="mt-2"
                                            />
                                        </div>

                                        {/* Quantité */}
                                        <div>
                                            <InputLabel value="Qté *" />
                                            <QuantityInput
                                                value={item.quantity}
                                                onChange={(quantity) => updateItem(index, 'quantity', quantity ?? '')}
                                                className="rounded-md border-gray-300 bg-white text-slate-900 shadow-sm placeholder:text-slate-400 focus:border-indigo-500 focus:ring-indigo-500 dark:border-slate-700 dark:bg-slate-900/50 dark:text-white dark:placeholder:text-slate-500 mt-1 block w-full"
                                            />
                                            <InputError
                                                message={errors[`items.${index}.quantity`]}
                                                className="mt-2"
                                            />
                                        </div>

                                        {/* Prix unitaire */}
                                        <div>
                                            <InputLabel value="Prix unitaire *" />
                                            <TextInput
                                                type="number"
                                                min="0"
                                                step="0.01"
                                                value={item.unit_price}
                                                onChange={(e) =>
                                                    updateItem(index, 'unit_price', e.target.value)
                                                }
                                                className="mt-1 block w-full"
                                            />
                                            <InputError
                                                message={errors[`items.${index}.unit_price`]}
                                                className="mt-2"
                                            />
                                        </div>
                                    </div>

                                    {/* Notes de ligne */}
                                    <div className="mt-3">
                                        <InputLabel value="Notes (optionnel)" />
                                        <textarea
                                            value={item.notes}
                                            onChange={(e) => updateItem(index, 'notes', e.target.value)}
                                            rows={2}
                                            className="mt-1 block w-full rounded-lg border-gray-300 bg-white text-slate-900 shadow-sm focus:border-amber-300 focus:ring-amber-300 dark:border-white/10 dark:bg-slate-900/50 dark:text-white"
                                        />
                                    </div>

                                    {/* Total de la ligne */}
                                    <div className="mt-3 flex justify-end">
                                        <div className="text-right">
                                            <span className="text-xs text-slate-500 dark:text-slate-400">Total ligne:</span>
                                            <div className="text-lg font-semibold text-amber-300">
                                                {formatCurrency(calculateLineTotal(item))}
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            ))}
                        </div>
                        <AddLineButton onClick={addItem} label={t.purchases.form.addItem} />
                    </div>

                    {/* Section 3: Récapitulatif */}
                    <div className="rounded-xl bg-gray-100 p-6 dark:bg-slate-800/50">
                        <h2 className="mb-6 text-lg font-semibold text-slate-900 dark:text-white">Récapitulatif</h2>

                        <div className="space-y-4">
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-500 dark:text-slate-400">{t.purchases.form.subtotal}:</span>
                                <span className="font-medium text-slate-900 dark:text-white">
                                    {formatCurrency(totals.subtotal)}
                                </span>
                            </div>

                            {/* Remise globale */}
                            <div className="grid gap-4 md:grid-cols-2">
                                <div>
                                    <InputLabel htmlFor="discount_rate" value={t.purchases.form.discountRate} />
                                    <TextInput
                                        id="discount_rate"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        max="100"
                                        value={data.discount_rate}
                                        onChange={(e) => setData('discount_rate', e.target.value)}
                                        onFocus={(e) => e.target.select()}
                                        className="mt-1 block w-full"
                                    />
                                </div>
                            </div>

                            <div className="flex justify-between text-sm">
                                <span className="text-slate-500 dark:text-slate-400">{t.purchases.form.discountAmount}:</span>
                                <span className="font-medium text-slate-900 dark:text-white">
                                    -{formatCurrency(totals.totalDiscount)}
                                </span>
                            </div>

                            {/* Taxe globale */}
                            <div className="grid gap-4 md:grid-cols-2">
                                <div>
                                    <InputLabel htmlFor="tax_rate" value={t.purchases.form.taxRate} />
                                    <TextInput
                                        id="tax_rate"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        max="100"
                                        value={data.tax_rate}
                                        onChange={(e) => setData('tax_rate', e.target.value)}
                                        onFocus={(e) => e.target.select()}
                                        className="mt-1 block w-full"
                                    />
                                </div>
                            </div>

                            <div className="flex justify-between text-sm">
                                <span className="text-slate-500 dark:text-slate-400">{t.purchases.form.taxAmount}:</span>
                                <span className="font-medium text-slate-900 dark:text-white">
                                    {formatCurrency(totals.totalTax)}
                                </span>
                            </div>

                            <div className="flex justify-between text-sm">
                                <span className="text-slate-500 dark:text-slate-400">Frais de port:</span>
                                <span className="font-medium text-slate-900 dark:text-white">
                                    {formatCurrency(totals.shipping)}
                                </span>
                            </div>

                            <div className="border-t border-gray-200 dark:border-white/10 pt-3">
                                <div className="flex justify-between">
                                    <span className="text-lg font-semibold text-slate-900 dark:text-white">Total général:</span>
                                    <span className="text-2xl font-bold text-amber-300">
                                        {formatCurrency(totals.grandTotal)}
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>

                    {/* Section 4: Notes */}
                    <div className="rounded-xl bg-gray-100 p-6 dark:bg-slate-800/50">
                        <h2 className="mb-6 text-lg font-semibold text-slate-900 dark:text-white">Notes</h2>

                        <div className="space-y-6">
                            {/* Notes publiques */}
                            <div>
                                <InputLabel htmlFor="notes" value={t.purchases.form.visibleNotes} />
                                <textarea
                                    id="notes"
                                    value={data.notes}
                                    onChange={(e) => setData('notes', e.target.value)}
                                    rows={3}
                                    className="mt-1 block w-full rounded-lg border-gray-300 bg-white text-slate-900 shadow-sm focus:border-amber-300 focus:ring-amber-300 dark:border-white/10 dark:bg-slate-900/50 dark:text-white"
                                    placeholder="Notes qui apparaîtront sur le bon de commande..."
                                />
                            </div>

                            {/* Notes internes */}
                            <div>
                                <InputLabel
                                    htmlFor="internal_notes"
                                    value="Notes internes (usage interne uniquement)"
                                />
                                <textarea
                                    id="internal_notes"
                                    value={data.internal_notes}
                                    onChange={(e) => setData('internal_notes', e.target.value)}
                                    rows={3}
                                    className="mt-1 block w-full rounded-lg border-gray-300 bg-white text-slate-900 shadow-sm focus:border-amber-300 focus:ring-amber-300 dark:border-white/10 dark:bg-slate-900/50 dark:text-white"
                                    placeholder="Notes privées, non visibles sur le document..."
                                />
                            </div>
                            <div className="border-t border-gray-200 pt-4 dark:border-white/10">
                                <p className="mb-2 text-sm font-medium text-slate-700 dark:text-slate-200">{t.purchases.form.pdfDisplay}</p>
                                <div className="space-y-2">
                                    <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
                                        <input
                                            type="checkbox"
                                            checked={data.show_unit_prices}
                                            onChange={(e) => setData('show_unit_prices', e.target.checked)}
                                            className="rounded border-gray-300 text-amber-500 focus:ring-amber-300 dark:border-white/20 dark:bg-slate-900/70"
                                        />
                                        {t.purchases.form.showUnitPrices}
                                    </label>
                                    <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
                                        <input
                                            type="checkbox"
                                            checked={data.show_amounts}
                                            onChange={(e) => setData('show_amounts', e.target.checked)}
                                            className="rounded border-gray-300 text-amber-500 focus:ring-amber-300 dark:border-white/20 dark:bg-slate-900/70"
                                        />
                                        {t.purchases.form.showAmounts}
                                    </label>
                                </div>
                                <p className="mt-2 text-xs text-slate-500 dark:text-slate-400">{t.purchases.form.pdfDisplayHint}</p>
                            </div>
                        </div>
                    </div>

                    {/* Actions */}
                    <div className="flex justify-end gap-3">
                        <Link
                            href={route('purchases.show', { code_user, purchase: purchase.id })}
                            className="inline-flex items-center rounded-lg border border-white/10 px-6 py-3 text-sm font-semibold text-white transition hover:bg-white/5"
                        >
                            Annuler
                        </Link>
                        <PrimaryButton disabled={processing} className="gap-2">
                            <Save className="size-4" />
                            {processing ? 'Enregistrement...' : 'Enregistrer les modifications'}
                        </PrimaryButton>
                    </div>
                </form>
            </div>
        </AuthenticatedLayout>
    );
}
