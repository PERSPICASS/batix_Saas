import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { showToast } from '@/utils/toast';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Plus, Minus, Trash2, CloudOff, RefreshCw, AlertTriangle, Repeat, Search, ScanLine, MapPin, UserRound, X, Banknote, Pause, ListChecks, ArrowUpFromLine, LockKeyhole, Percent, Undo2, MonitorSmartphone, Gift } from 'lucide-react';
import axios from 'axios';
import Modal from '@/Components/Modal';
import CustomerDisplayModal from '@/Components/Pos/CustomerDisplayModal';
import { useManagerApproval } from '@/hooks/useManagerApproval';
import Currency, { useShopSettings } from '@/Components/Currency';
import ProductImage from '@/Components/ProductImage';
import QuantityInput from '@/Components/QuantityInput';
import CheckoutModal, { CheckoutResult } from '@/Components/Pos/CheckoutModal';
import { useRoute } from '@/utils/route';
import { useLocale } from '@/contexts/LocaleContext';
import { formatTime } from '@/utils/dateFormat';
import { enqueue, newClientUuid } from '@/offline/outbox';
import { useOfflineSales } from '@/offline/useOfflineSales';
import { cacheCatalog, readCatalog } from '@/offline/catalog';
import { matchesSearch } from '@/utils/search';
import { discountFromInput, documentTotals } from '@/utils/totals';
import { formatQuantity, roundQuantity } from '@/utils/quantity';
import { LoyaltyRules, summarizeMethod } from '@/utils/checkout';
import { findByCode, useBarcodeWedge } from '@/hooks/useBarcodeWedge';
import {
    CashOutModal, CloseRegisterModal, HeldSale, HeldSalesModal, LastSale, OpenRegisterCard, RegisterOption,
    SaleDoneModal, SessionSale, SessionSalesModal, SessionSummary,
} from '@/Components/Pos/RegisterPanels';
import { printReceipt } from '@/utils/printReceipt';
import PosReturnModal from '@/Components/Pos/PosReturnModal';

/**
 * Format attendu par la validation `date` de Laravel côté synchronisation.
 * `toISOString()` produirait de l'UTC et décalerait toutes les ventes hors ligne d'un
 * fuseau — ici on transmet l'heure locale de la boutique, celle du ticket.
 */
function formatSaleDate(date: Date): string {
    const pad = (n: number) => String(n).padStart(2, '0');

    return (
        `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ` +
        `${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`
    );
}

interface Shop {
    id: number;
    name: string;
}

interface Customer {
    id: number;
    name: string;
    credit_balance: number;
    loyalty_points?: number;
}

interface CatalogFields {
    id: number;
    name: string;
    sku: string;
    barcode?: string | null;
    category_id?: number | null;
    image: string | null;
    selling_price: string;
    tax_rate: string;
    stock_quantity: number;
    track_stock?: boolean;
    min_stock_alert?: number | null;
    unit?: string | null;
    has_variations: boolean;
}

interface Product extends CatalogFields {
    variations: Array<CatalogFields & { variations: [] }>;
}

/** Une tuile de la grille : un produit simple, ou une déclinaison à part entière. */
interface Tile extends CatalogFields {
    label: string;
    parentName?: string;
}

interface Category {
    id: number;
    name: string;
}

interface PreorderPrefill {
    id: number;
    customer_id: number | null;
    product_id: number;
    quantity: number;
    unit_price: number;
    deposit_amount: number;
    remaining_balance: number;
}

/** Un échange en cours, calculé par le serveur (SaleController::exchangePreview). */
interface ExchangePreview {
    sale_id: number;
    ticket_number: string;
    customer_id: number | null;
    customer_name: string | null;
    lines: { sale_item_id: number; product_name: string; quantity: number; reason: string }[];
    credit: number;
}

interface Props {
    shops: Shop[];
    customers: Customer[];
    products: Product[];
    categories?: Category[];
    preorder?: PreorderPrefill | null;
    exchange?: ExchangePreview | null;
    registers: RegisterOption[];
    session: SessionSummary | null;
    heldSales: HeldSale[];
    sessionSales?: SessionSale[];
    receipt?: { width: 58 | 80; auto_print: boolean };
    canReturn?: boolean;
    /** Remise maximale de ce vendeur en % sous le prix catalogue ; null = libre. */
    discountCap?: number | null;
    /** Ce vendeur fait valider par un gérant (code PIN) remise hors plafond, retour, sortie, ligne supprimée. */
    needsApproval?: boolean;
    /** Le barème de fidélité ; null quand la boutique ne l'a pas activée. */
    loyalty?: LoyaltyRules | null;
}

type RegisterPanel = 'held' | 'sales' | 'cashOut' | 'close' | 'return' | 'display' | null;

interface CartItem {
    product_id: number;
    product_name: string;
    image: string | null;
    quantity: number;
    unit?: string | null;
    unit_price: number;
    /** Le prix catalogue : la remise par ligne se lit par rapport à lui. */
    list_price: number;
    tax_rate: number;
    subtotal: number;
}

/** Les déclinaisons deviennent des tuiles : on les scanne et on les vend une par une. */
function toTiles(products: Product[]): Tile[] {
    return products.flatMap((p) =>
        p.has_variations && p.variations.length > 0
            ? p.variations.map((v) => ({
                  ...v,
                  image: v.image ?? p.image,
                  category_id: v.category_id ?? p.category_id,
                  label: v.name,
                  parentName: p.name,
              }))
            : [{ ...p, label: p.name }],
    );
}

function stockTone(tile: Tile): 'out' | 'low' | 'ok' {
    if (tile.track_stock === false) return 'ok';
    if (tile.stock_quantity <= 0) return 'out';
    if (tile.min_stock_alert && tile.stock_quantity <= tile.min_stock_alert) return 'low';
    return 'ok';
}

export default function SalesCreate({ shops, customers, products, categories = [], preorder, exchange, registers = [], session = null, heldSales = [], sessionSales, receipt, canReturn = false, discountCap = null, needsApproval = false, loyalty = null }: Props) {
    const { t, locale } = useLocale();
    const route = useRoute();
    const { formatCurrency, currencySymbol } = useShopSettings();

    const { props } = usePage();
    const activeShop = props.activeShop as { id: number; name: string } | null;

    const [cart, setCart] = useState<CartItem[]>([]);
    const [justQueued, setJustQueued] = useState(false);
    const {
        pendingCount,
        rejected,
        syncing,
        needsLogin,
        syncNow,
        refresh: refreshQueue,
    } = useOfflineSales(route('sales.sync-offline'));
    const [searchProduct, setSearchProduct] = useState('');
    const [categoryId, setCategoryId] = useState<number | null>(null);
    const [inStockOnly, setInStockOnly] = useState(false);
    const [customerSearch, setCustomerSearch] = useState('');
    const [customerPickerOpen, setCustomerPickerOpen] = useState(false);
    const [checkoutOpen, setCheckoutOpen] = useState(false);
    const searchRef = useRef<HTMLInputElement>(null);

    const { data, setData, post, transform, processing, errors, clearErrors } = useForm({
        shop_id: activeShop?.id.toString() || shops[0]?.id.toString() || '',
        customer_id: exchange?.customer_id
            ? exchange.customer_id.toString()
            : preorder?.customer_id ? preorder.customer_id.toString() : '',
        notes: preorder
            ? `Vente issue de la pré-commande #${preorder.id}${preorder.deposit_amount > 0 ? ` — acompte déjà versé : ${formatCurrency(preorder.deposit_amount)}` : ''}`
            : '',
        preorder_id: preorder?.id.toString() || '',
    });

    // Pré-remplir le panier avec la pré-commande, une seule fois au montage.
    useEffect(() => {
        if (!preorder) return;

        const product = products.find((p) => p.id === preorder.product_id);
        if (product) {
            setCart([
                {
                    product_id: product.id,
                    product_name: product.name,
                    image: product.image,
                    unit: product.unit,
                    quantity: preorder.quantity,
                    unit_price: preorder.unit_price,
                    list_price: parseFloat(product.selling_price),
                    tax_rate: parseFloat(product.tax_rate || '0'),
                    subtotal: preorder.quantity * preorder.unit_price,
                },
            ]);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const addToCart = (tile: Tile) => {
        const name = tile.parentName ? `${tile.parentName} › ${tile.label}` : tile.label;
        setCart((current) => {
            const existing = current.find((item) => item.product_id === tile.id);
            if (existing) {
                return current.map((item) => {
                    if (item.product_id !== tile.id) return item;
                    const quantity = roundQuantity(item.quantity + 1);
                    return { ...item, quantity, subtotal: quantity * item.unit_price };
                });
            }
            const price = parseFloat(tile.selling_price);
            return [
                ...current,
                {
                    product_id: tile.id,
                    product_name: name,
                    image: tile.image,
                    unit: tile.unit,
                    quantity: 1,
                    unit_price: price,
                    list_price: price,
                    tax_rate: parseFloat(tile.tax_rate || '0'),
                    subtotal: price,
                },
            ];
        });
    };

    // La validation par le gérant (remise hors plafond, ligne supprimée) : saisie du PIN
    // dans une fenêtre de la caisse.
    const approval = useManagerApproval(needsApproval, Number(activeShop?.id ?? shops[0]?.id ?? 0));

    // Retirer un article du ticket : pour un caissier, le gérant valide. Sans quoi un
    // article encaissé en espèces pouvait disparaître du ticket avant validation.
    const removeFromCart = async (productId: number) => {
        const item = cart.find((i) => i.product_id === productId);
        if (!item) return;
        const token = await approval.request('remove_line', item.product_name);
        if (token === undefined) return;
        setCart((current) => current.filter((i) => i.product_id !== productId));
    };

    const clearCart = async () => {
        if (cart.length === 0) return;
        const token = await approval.request('remove_line', t.cashRegister.wholeTicket(cart.length));
        if (token === undefined) return;
        setCart([]);
    };

    // Les boutons + et − : descendre à zéro retire la ligne.
    const updateQuantity = (productId: number, quantity: number) => {
        if (quantity <= 0) {
            removeFromCart(productId);
            return;
        }

        setLineQuantity(productId, quantity);
    };

    // La saisie au clavier, elle, ne retire jamais la ligne : effacer « 2 » pour taper
    // « 2,5 » passe par un champ vide, et le panier perdait l'article à ce moment-là.
    const setLineQuantity = (productId: number, quantity: number) => {
        quantity = roundQuantity(quantity);
        setCart((current) => current.map((item) =>
            item.product_id === productId ? { ...item, quantity, subtotal: quantity * item.unit_price } : item,
        ));
    };

    const updateUnitPrice = (productId: number, newPrice: number) => {
        setCart((current) => current.map((item) =>
            item.product_id === productId ? { ...item, unit_price: newPrice, subtotal: item.quantity * newPrice } : item,
        ));
    };

    // Remise saisie en montant ou en pourcentage ; seul le montant part au serveur.
    const [discountMode, setDiscountMode] = useState<'amount' | 'percent'>('amount');
    const [discountInput, setDiscountInput] = useState('');

    // Même calcul que le serveur (SaleCreationService + GlobalDiscount) : la remise est
    // plafonnée au sous-total et réduit la base de la TVA.
    const totals = useMemo(() => {
        const lines = cart.map((item) => ({ quantity: item.quantity, unit_price: item.unit_price, tax_rate: item.tax_rate }));
        const subtotal = lines.reduce((sum, l) => sum + l.quantity * l.unit_price, 0);
        return documentTotals(lines, discountFromInput(subtotal, discountInput, discountMode));
    }, [cart, discountInput, discountMode]);

    // Le plafond de remise d'un caissier, miroir de SaleController::enforceDiscountCap :
    // par ligne sous le prix catalogue, puis sur le total une fois la remise globale ôtée.
    // Le prix d'une pré-commande a été négocié en amont : pas de plafond.
    const cap = preorder ? null : discountCap;
    const capLabel = cap === null ? '' : new Intl.NumberFormat(locale).format(cap);
    const floorOf = (list: number) => (cap === null ? 0 : Math.round(list * (1 - cap / 100) * 100) / 100 - 0.01);
    // Le serveur refuse de vendre plus que le stock : le dire sur la ligne, pas au paiement.
    const overStock = (item: CartItem): number | null => {
        const tile = tiles.find((x) => x.id === item.product_id);
        return tile && tile.track_stock !== false && item.quantity > Number(tile.stock_quantity) ? Number(tile.stock_quantity) : null;
    };
    const lineOverCap = (item: CartItem) => cap !== null && item.list_price > 0 && item.unit_price < floorOf(item.list_price);
    // Moitié prix ou moins : plus souvent une faute de frappe qu'une remise.
    const suspiciousPrice = (item: CartItem) => item.list_price > 0 && item.unit_price <= item.list_price / 2;
    const listTotal = cart.reduce((sum, i) => sum + i.list_price * i.quantity, 0);
    const overCap = cap !== null && (cart.some(lineOverCap) || (listTotal > 0 && totals.subtotal - totals.discount < floorOf(listTotal)));
    const [discountLine, setDiscountLine] = useState<number | null>(null);
    const setLineDiscountPercent = (productId: number, percent: number) => {
        setCart((current) => current.map((item) => {
            if (item.product_id !== productId) return item;
            const p = Math.min(100, Math.max(0, percent || 0));
            const unit_price = Math.round(item.list_price * (1 - p / 100) * 100) / 100;
            return { ...item, unit_price, subtotal: item.quantity * unit_price };
        }));
    };

    const selectedCustomer = customers.find((c) => c.id.toString() === data.customer_id) ?? null;
    const exchangeCredit = exchange?.credit ?? 0;
    const itemCount = cart.length;
    const offline = typeof navigator !== 'undefined' && navigator.onLine === false;

    // Le catalogue local sert de filet : si la page se charge sans produits alors que le
    // réseau est absent, le vendeur travaille sur la dernière version connue.
    const [cachedProducts, setCachedProducts] = useState<Product[]>([]);
    const shopId = Number(data.shop_id);

    useEffect(() => {
        if (!shopId) return;

        if (products.length > 0) {
            cacheCatalog(products, shopId);
            return;
        }

        readCatalog(shopId).then(setCachedProducts);
    }, [products, shopId]);

    const tiles = useMemo(() => toTiles(products.length > 0 ? products : cachedProducts), [products, cachedProducts]);

    const visibleTiles = useMemo(() => tiles.filter((tile) =>
        (categoryId === null || tile.category_id === categoryId)
        && (!inStockOnly || stockTone(tile) !== 'out')
        && matchesSearch(searchProduct, [tile.label, tile.parentName ?? '', tile.sku, tile.barcode ?? '']),
    ), [tiles, categoryId, inStockOnly, searchProduct]);

    // Un code lu à la douchette : ajouté au ticket s'il correspond exactement à un article.
    const scan = (code: string) => {
        const tile = findByCode(tiles, code);
        if (tile) {
            addToCart(tile);
            showToast('success', t.sales.pos.scanned(tile.parentName ? `${tile.parentName} › ${tile.label}` : tile.label));
        } else {
            showToast('warning', t.sales.pos.unknownCode(code));
        }
    };


    // Entrée dans la recherche : un code exact (douchette ou saisie) ou un seul résultat.
    const onSearchEnter = () => {
        const code = searchProduct.trim();
        if (!code) return;
        const exact = findByCode(tiles, code);
        const tile = exact ?? (visibleTiles.length === 1 ? visibleTiles[0] : undefined);
        if (tile) {
            addToCart(tile);
            setSearchProduct('');
        } else {
            showToast('warning', t.sales.pos.unknownCode(code));
        }
    };

    // Une remise au-delà du plafond passe si le gérant l'a validée. Le jeton tombe dès
    // que le ticket change : le gérant a validé CE ticket, pas le suivant.
    const [discountToken, setDiscountToken] = useState<string | null>(null);
    useEffect(() => { setDiscountToken(null); }, [cart, discountInput, discountMode]);

    const openCheckout = async () => {
        if (cart.length === 0) {
            showToast('warning', t.sales.form.addProductValidation);
            return;
        }
        if (cart.some((item) => !(item.quantity > 0))) {
            showToast('warning', t.sales.form.invalidQuantity);
            return;
        }
        if (overCap && !discountToken) {
            const token = await approval.request('discount', formatCurrency(totals.total));
            if (!token) {
                if (token === null) showToast('warning', t.cashRegister.overCap(capLabel));
                return;
            }
            setDiscountToken(token);
        }
        clearErrors();
        setCheckoutOpen(true);
    };

    const items = () => cart.map((item) => ({
        product_id: item.product_id,
        quantity: item.quantity,
        unit_price: item.unit_price, // le prix négocié
    }));

    const onValidate = ({ settlement, keptAsCredit, dueDate, loyaltyPoints }: CheckoutResult) => {
        const amountPaid = settlement.money.reduce((sum, l) => sum + l.amount, 0);
        const paymentMethod = summarizeMethod(settlement.money, settlement.remaining);

        // Un échange ou un avoir s'appuient sur l'état du serveur (retours, solde) : hors
        // ligne, on refuse franchement plutôt que de mettre en file une vente incohérente.
        if (offline && (exchange || settlement.storeCredit > 0 || loyaltyPoints > 0)) {
            showToast('error', exchange ? t.sales.exchange.offline : loyaltyPoints > 0 ? t.cashRegister.pointsOffline : t.sales.storeCredit.offline);
            return;
        }

        // Hors ligne : la vente part dans la file locale. Elle sera rejouée au retour du
        // réseau, avec son heure réelle et un identifiant stable (aucun double).
        if (offline) {
            queueOffline(settlement.money, amountPaid, paymentMethod);
            return;
        }

        transform((form) => ({
            ...form,
            items: items(),
            payment_method: paymentMethod,
            payments: settlement.money,
            amount_paid: amountPaid,
            discount_amount: totals.discount,
            credit_due_date: settlement.remaining > 0 ? dueDate : '',
            store_credit_used: settlement.storeCredit,
            store_credit_kept: keptAsCredit,
            loyalty_points_used: loyaltyPoints,
            approval_token: discountToken,
            // La caisse reste à l'écran après la vente (SaleController::afterSale).
            pos: true,
            lines: exchange
                ? exchange.lines.map((l) => ({ sale_item_id: l.sale_item_id, quantity: l.quantity, reason: l.reason }))
                : [],
        }));

        post(exchange ? route('sales.exchange', { sale: exchange.sale_id }) : route('sales.store'), {
            preserveScroll: true,
            // Le jeton a servi (ou été refusé) : une nouvelle tentative redemande le PIN.
            onError: () => setDiscountToken(null),
        });
    };

    const queueOffline = async (money: { method: string; amount: number }[], amountPaid: number, paymentMethod: string) => {
        await enqueue({
            client_uuid: newClientUuid(),
            shop_id: Number(data.shop_id),
            customer_id: data.customer_id ? Number(data.customer_id) : null,
            payment_method: paymentMethod,
            payments: money,
            amount_paid: amountPaid,
            discount_amount: totals.discount,
            // L'heure de la vente, pas celle de la synchronisation.
            sale_date: formatSaleDate(new Date()),
            notes: data.notes || null,
            items: items(),
            label: cart.map((i) => i.product_name).join(', '),
            total: totals.total,
        });

        setCart([]);
        setDiscountInput('');
        setCheckoutOpen(false);
        await refreshQueue();
        setJustQueued(true);
    };

    // Encaisser exige une session ouverte dans CETTE boutique ; hors ligne, la vente est
    // rattachée à la session à la synchronisation (par son heure).
    const [panel, setPanel] = useState<RegisterPanel>(null);
    const sessionHere = session !== null && session.shop_id === shopId;
    const canSell = offline || sessionHere;

    const holdSale = () => {
        if (cart.length === 0) return;
        router.post(route('cash-registers.hold'), {
            cash_register_id: session?.register?.id ?? null,
            customer_id: data.customer_id || null,
            total: totals.total,
            cart: {
                items: cart.map((i) => ({ product_id: i.product_id, product_name: i.product_name, quantity: i.quantity, unit_price: i.unit_price })),
                discount_input: discountInput || null,
                discount_mode: discountMode,
            },
        }, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                setCart([]);
                setDiscountInput('');
                setData('customer_id', '');
            },
        });
    };

    const releaseHeld = (held: HeldSale, onSuccess?: () => void) => {
        router.delete(route('cash-registers.release', { held: held.id }), { preserveScroll: true, preserveState: true, onSuccess });
    };

    // Reprendre : le ticket revient tel qu'il était (prix négociés compris) ; l'image et
    // la TVA viennent du catalogue actuel. Le ticket n'est retiré de l'attente qu'une
    // fois rechargé ici.
    const resumeHeld = (held: HeldSale) => {
        setCart(held.cart.items.map((item) => {
            const tile = tiles.find((t) => t.id === item.product_id);
            return {
                product_id: item.product_id,
                product_name: item.product_name,
                image: tile?.image ?? null,
                unit: tile?.unit,
                quantity: item.quantity,
                unit_price: item.unit_price,
                list_price: tile ? parseFloat(tile.selling_price) : item.unit_price,
                tax_rate: parseFloat(tile?.tax_rate || '0'),
                subtotal: item.quantity * item.unit_price,
            };
        }));
        setDiscountInput(held.cart.discount_input ?? '');
        setDiscountMode(held.cart.discount_mode ?? 'amount');
        setData('customer_id', held.customer_id ? held.customer_id.toString() : '');
        setPanel(null);
        releaseHeld(held);
    };

    // La vente qui vient d'être encaissée : montrée une fois, ticket imprimé si la
    // boutique le veut. Le ref empêche de la remontrer quand une autre requête renvoie
    // encore la même valeur.
    const lastSale = ((props.flash as { lastSale?: LastSale | null } | undefined)?.lastSale) ?? null;
    const [doneSale, setDoneSale] = useState<LastSale | null>(null);
    const shownSale = useRef<number | null>(null);
    const printSale = (id: number) => printReceipt(route('sales.receipt', { sale: id }));

    useEffect(() => {
        if (!lastSale || shownSale.current === lastSale.id) return;
        shownSale.current = lastSale.id;
        setDoneSale(lastSale);
        if (receipt?.auto_print ?? true) printSale(lastSale.id);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [lastSale?.id]);

    // La douchette n'ajoute au ticket que lorsque la caisse est au premier plan : dans la
    // fenêtre de retour, le code lu est celui du ticket à retrouver.
    useBarcodeWedge(scan, !checkoutOpen && panel === null && doneSale === null);

    const nextCustomer = () => {
        setDoneSale(null);
        setTimeout(() => searchRef.current?.focus(), 50);
    };

    // Raccourcis du comptoir. Les fenêtres gèrent elles-mêmes Échap (Modal) et la
    // fenêtre d'encaissement F9 / Entrée.
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (doneSale) {
                if (e.key === 'F9') { e.preventDefault(); nextCustomer(); }
                return;
            }
            if (checkoutOpen || panel) return;
            if (e.key === 'F2') { e.preventDefault(); searchRef.current?.focus(); }
            else if (e.key === 'F4') { e.preventDefault(); if (!exchange && !preorder && !offline) holdSale(); }
            else if (e.key === 'F9') { e.preventDefault(); if (canSell) openCheckout(); }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    });

    const openSessionSales = () => {
        setPanel('sales');
        router.reload({ only: ['sessionSales', 'session'] });
    };

    // La barre de session (≈ 5rem) s'ajoute au-dessus : sans la retrancher, le bouton
    // Encaisser passait sous les boutons flottants.
    const panelHeight = sessionHere || heldSales.length > 0 ? 'lg:h-[calc(100vh-18.5rem)]' : 'lg:h-[calc(100vh-13.5rem)]';

    // L'écran client : la caisse pousse ce que voit le client à chaque changement
    // (CustomerDisplayController), l'écran le relit seul.
    const [displayCode, setDisplayCode] = useState<string | null>(session?.display_code ?? null);
    useEffect(() => {
        if (!displayCode || !session || !sessionHere) return;
        const state = doneSale
            ? {
                  status: 'paid', lines: [], total: doneSale.total,
                  change: doneSale.change, points_earned: doneSale.loyalty_points_earned ?? 0,
              }
            : cart.length === 0
              ? { status: 'idle', lines: [], total: 0 }
              : {
                    status: 'cart',
                    lines: cart.map((i) => ({
                        name: i.product_name, quantity: i.quantity, unit: i.unit ?? null,
                        unit_price: i.unit_price, list_price: i.list_price > i.unit_price ? i.list_price : null, total: i.subtotal,
                    })),
                    subtotal: totals.subtotal, discount: totals.discount, total: totals.total,
                };
        const timer = setTimeout(() => {
            axios.post(route('customer-display.push', { session: session.id }), state).catch(() => undefined);
        }, 300);
        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [displayCode, cart, totals, doneSale, sessionHere]);

    const serverError = (Object.values(errors) as string[])[0] ?? null;
    const filteredCustomers = customers.filter((c) => matchesSearch(customerSearch, [c.name]));

    return (
        <AuthenticatedLayout hideSidebar header={<h1 className="text-xl font-semibold text-slate-900 dark:text-white">{t.sales.checkout}</h1>}>
            <Head title={t.sales.checkout} />

            {justQueued && (
                <div className="mb-4 flex items-start gap-3 rounded-xl border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm text-amber-200">
                    <CloudOff className="mt-0.5 size-5 shrink-0" />
                    <p>{t.layout.offline.savedLocally}</p>
                </div>
            )}

            {pendingCount > 0 && (
                <div className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-white/10 bg-white/5 px-4 py-3">
                    <p className="text-sm font-medium text-slate-200">{t.layout.offline.queued(pendingCount)}</p>
                    <button
                        type="button"
                        onClick={syncNow}
                        disabled={syncing}
                        className="inline-flex items-center gap-2 rounded-lg bg-white px-3 py-1.5 text-xs font-semibold text-slate-900 disabled:opacity-60"
                    >
                        <RefreshCw className={`size-4 ${syncing ? 'animate-spin' : ''}`} />
                        {syncing ? t.layout.offline.syncing : t.layout.offline.syncNow}
                    </button>
                </div>
            )}

            {needsLogin && (
                <div className="mb-4 rounded-xl border border-orange-500/40 bg-orange-500/10 px-4 py-3 text-sm text-orange-200">
                    {t.layout.offline.needsLogin}
                </div>
            )}

            {/* Une vente refusée a pourtant été encaissée au comptoir : elle doit rester
                visible jusqu'à ce qu'un humain tranche, jamais disparaître en silence. */}
            {rejected.length > 0 && (
                <div className="mb-4 rounded-xl border border-red-500/40 bg-red-500/10 px-4 py-3">
                    <p className="flex items-center gap-2 text-sm font-semibold text-red-200">
                        <AlertTriangle className="size-4" />
                        {t.layout.offline.rejectedTitle}
                    </p>
                    <p className="mt-1 text-xs text-red-300">{t.layout.offline.rejectedHelp}</p>
                    <ul className="mt-2 space-y-1 text-xs text-red-200">
                        {rejected.map((sale) => (
                            <li key={sale.client_uuid}>
                                <span className="font-medium">{sale.label ?? sale.client_uuid}</span>
                                {sale.error ? ` — ${sale.error}` : null}
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {exchange && (
                <div className="mb-4 rounded-xl border border-amber-400/30 bg-amber-500/10 px-4 py-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <p className="flex items-center gap-2 text-sm font-semibold text-amber-200">
                            <Repeat className="size-4" />
                            {t.sales.exchange.banner(exchange.ticket_number)}
                        </p>
                        <Link href={route('sales.show', { sale: exchange.sale_id })} className="text-xs text-amber-300 underline">
                            {t.sales.exchange.changeItems}
                        </Link>
                    </div>
                    <ul className="mt-2 space-y-0.5 text-sm text-slate-200">
                        {exchange.lines.map((line) => (
                            <li key={line.sale_item_id}>{line.product_name} × {line.quantity}</li>
                        ))}
                    </ul>
                    <p className="mt-2 text-sm font-semibold text-amber-200">
                        {t.sales.exchange.credit} : <Currency amount={exchangeCredit} />
                    </p>
                </div>
            )}

            {session && !sessionHere && (
                <div className="mb-4 rounded-xl border border-rose-400/40 bg-rose-400/10 px-4 py-3 text-sm text-rose-200">
                    {t.cashRegister.otherShop(session.register?.name ?? '')}
                </div>
            )}

            {!session && !offline && (
                <div className="mb-4">
                    <OpenRegisterCard registers={registers} />
                </div>
            )}

            {(sessionHere || heldSales.length > 0) && (
                <div className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-white/10 bg-white/5 px-4 py-3">
                    {sessionHere && session ? (
                        <p className="flex items-center gap-2 text-sm text-slate-300">
                            <span className="size-2 rounded-full bg-emerald-400" />
                            {t.cashRegister.sessionLine(session.opened_by_name ?? '', formatTime(session.opened_at, locale), session.register?.name ?? '')}
                        </p>
                    ) : <span />}
                    <div className="flex flex-wrap gap-2">
                        <button type="button" onClick={() => setPanel('held')} className="inline-flex items-center gap-1.5 rounded-lg border border-white/15 px-3 py-2 text-sm text-slate-200 hover:bg-white/10">
                            <Pause className="size-4" />
                            {t.cashRegister.held(heldSales.length)}
                        </button>
                        {sessionHere && (
                            <>
                                {canReturn && (
                                    <button type="button" onClick={() => setPanel('return')} className="inline-flex items-center gap-1.5 rounded-lg border border-white/15 px-3 py-2 text-sm text-slate-200 hover:bg-white/10">
                                        <Undo2 className="size-4" />
                                        {t.cashRegister.returnButton}
                                    </button>
                                )}
                                <button type="button" onClick={() => setPanel('display')} className={`inline-flex items-center gap-1.5 rounded-lg border px-3 py-2 text-sm hover:bg-white/10 ${displayCode ? 'border-emerald-400/40 text-emerald-300' : 'border-white/15 text-slate-200'}`}>
                                    <MonitorSmartphone className="size-4" />
                                    {t.cashRegister.customerDisplay}
                                </button>
                                <button type="button" onClick={openSessionSales} className="inline-flex items-center gap-1.5 rounded-lg border border-white/15 px-3 py-2 text-sm text-slate-200 hover:bg-white/10">
                                    <ListChecks className="size-4" />
                                    {t.cashRegister.sessionSales}
                                </button>
                                <button type="button" onClick={() => setPanel('cashOut')} className="inline-flex items-center gap-1.5 rounded-lg border border-white/15 px-3 py-2 text-sm text-slate-200 hover:bg-white/10">
                                    <ArrowUpFromLine className="size-4" />
                                    {t.cashRegister.cashOut}
                                </button>
                                <button type="button" onClick={() => setPanel('close')} className="inline-flex items-center gap-1.5 rounded-lg border border-amber-300/50 px-3 py-2 text-sm font-medium text-amber-300 hover:bg-amber-300/10">
                                    <LockKeyhole className="size-4" />
                                    {t.cashRegister.close}
                                </button>
                            </>
                        )}
                    </div>
                </div>
            )}

            <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_380px] xl:grid-cols-[minmax(0,1fr)_420px]">
                {/* Catalogue */}
                <section className={`flex min-h-0 flex-col rounded-2xl border border-white/10 bg-white/5 ${panelHeight}`}>
                    <div className="space-y-3 border-b border-white/10 p-4">
                        <div className="flex items-center gap-3 rounded-xl border-2 border-amber-300/70 bg-slate-950/60 px-4 py-3 focus-within:border-amber-300">
                            <Search className="size-5 shrink-0 text-slate-400" />
                            <input
                                ref={searchRef}
                                type="text"
                                value={searchProduct}
                                onChange={(e) => setSearchProduct(e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter') {
                                        e.preventDefault();
                                        onSearchEnter();
                                    }
                                }}
                                placeholder={t.sales.pos.search}
                                autoFocus
                                className="min-w-0 flex-1 border-0 bg-transparent p-0 text-base text-white placeholder-slate-500 focus:outline-none focus:ring-0"
                            />
                            {searchProduct ? (
                                <button type="button" onClick={() => setSearchProduct('')} aria-label={t.common.actions.reset} className="rounded p-1 text-slate-400 hover:text-white">
                                    <X className="size-4" />
                                </button>
                            ) : (
                                <span className="hidden shrink-0 items-center gap-1.5 text-sm font-medium text-emerald-400 sm:flex">
                                    <ScanLine className="size-4" />
                                    {t.sales.pos.scannerReady}
                                </span>
                            )}
                        </div>

                        <div className="flex gap-2 overflow-x-auto pb-1">
                            <button
                                type="button"
                                onClick={() => setInStockOnly((v) => !v)}
                                aria-pressed={inStockOnly}
                                className={`flex shrink-0 items-center gap-1.5 rounded-full border px-4 py-2 text-sm font-medium transition ${
                                    inStockOnly ? 'border-amber-300 bg-amber-300/15 text-amber-300' : 'border-amber-300/40 text-amber-300/80 hover:bg-amber-200/10'
                                }`}
                            >
                                <MapPin className="size-4" />
                                {t.sales.pos.inStock(activeShop?.name ?? shops[0]?.name ?? '')}
                            </button>
                            {[{ id: null as number | null, name: t.sales.pos.all }, ...categories].map((c) => (
                                <button
                                    key={c.id ?? 'all'}
                                    type="button"
                                    onClick={() => setCategoryId(c.id)}
                                    aria-pressed={categoryId === c.id}
                                    className={`shrink-0 rounded-full px-4 py-2 text-sm font-medium transition ${
                                        categoryId === c.id ? 'bg-white text-slate-950' : 'border border-white/15 text-slate-200 hover:bg-white/10'
                                    }`}
                                >
                                    {c.name}
                                </button>
                            ))}
                        </div>
                    </div>

                    <div className="min-h-0 flex-1 overflow-y-auto p-4">
                        {visibleTiles.length === 0 ? (
                            <p className="py-12 text-center text-sm text-slate-400">{t.sales.pos.noResult}</p>
                        ) : (
                            <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-5">
                                {visibleTiles.map((tile) => {
                                    const tone = stockTone(tile);
                                    return (
                                        <button
                                            key={tile.id}
                                            type="button"
                                            onClick={() => addToCart(tile)}
                                            className="group flex flex-col overflow-hidden rounded-xl border border-white/10 bg-slate-900/60 text-left transition hover:border-amber-300/60 hover:bg-slate-900 active:scale-[0.98]"
                                        >
                                            {/* Pas de ProductImage ici : son bouton de zoom, imbriqué dans la tuile,
                                                volait le toucher qui doit ajouter l'article. */}
                                            <div className="flex aspect-[4/3] w-full items-center justify-center overflow-hidden bg-slate-800">
                                                {tile.image ? (
                                                    <img src={`/storage/${tile.image}`} alt="" loading="lazy" className="h-full w-full object-cover transition-transform duration-200 group-hover:scale-105" />
                                                ) : (
                                                    <span className="text-3xl font-bold uppercase text-slate-600">{tile.label.charAt(0)}</span>
                                                )}
                                            </div>
                                            <div className="flex flex-1 flex-col gap-1 p-3">
                                                {tile.parentName && <p className="truncate text-xs text-slate-400">{tile.parentName}</p>}
                                                <p className="line-clamp-2 text-sm font-medium text-white">{tile.label}</p>
                                                <p className="mt-auto pt-1 font-bold text-white">
                                                    <Currency amount={parseFloat(tile.selling_price)} />
                                                </p>
                                                {tile.track_stock !== false && (
                                                    <p className={`text-xs ${tone === 'out' ? 'text-rose-400' : tone === 'low' ? 'font-medium text-amber-300' : 'text-slate-400'}`}>
                                                        {tone === 'out' ? t.sales.pos.outOfStock : t.sales.pos.inStockCount(formatQuantity(tile.stock_quantity, tile.unit, locale))}
                                                    </p>
                                                )}
                                            </div>
                                        </button>
                                    );
                                })}
                            </div>
                        )}
                    </div>
                    <p className="flex flex-wrap justify-between gap-x-4 gap-y-1 border-t border-white/10 px-4 py-2 text-xs text-slate-400">
                        <span>{t.sales.pos.tapHint}</span>
                        <span className="hidden lg:inline">{t.cashRegister.shortcuts}</span>
                    </p>
                </section>

                {/* Ticket */}
                <aside className={`flex min-h-0 flex-col rounded-2xl border border-white/10 bg-white/5 lg:sticky lg:top-4 ${panelHeight}`}>
                    <div className="flex items-center justify-between border-b border-white/10 px-5 py-4">
                        <p className="text-lg font-semibold text-white">
                            {t.sales.pos.ticket}
                            <span className="ml-1 text-sm font-normal text-slate-400">· {itemCount ? t.sales.pos.items(itemCount) : t.sales.pos.noItem}</span>
                        </p>
                        {itemCount > 0 && (
                            <button type="button" onClick={clearCart} className="text-sm text-slate-400 hover:text-white">
                                {t.sales.pos.clear}
                            </button>
                        )}
                    </div>

                    {/* Client */}
                    <div className="relative border-b border-white/10 px-5 py-3">
                        {selectedCustomer ? (
                            <div className="flex items-center justify-between gap-2">
                                <span className="flex min-w-0 items-center gap-2 text-sm font-medium text-white">
                                    <UserRound className="size-4 shrink-0 text-slate-400" />
                                    <span className="truncate">{selectedCustomer.name}</span>
                                    {selectedCustomer.credit_balance > 0 && (
                                        <span className="shrink-0 rounded-full bg-emerald-400/15 px-2 py-0.5 text-xs text-emerald-300">
                                            {t.sales.storeCredit.available(formatCurrency(selectedCustomer.credit_balance))}
                                        </span>
                                    )}
                                    {loyalty && (selectedCustomer.loyalty_points ?? 0) > 0 && (
                                        <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-amber-300/15 px-2 py-0.5 text-xs text-amber-300">
                                            <Gift className="size-3" />
                                            {t.cashRegister.pointsShort(selectedCustomer.loyalty_points ?? 0)}
                                        </span>
                                    )}
                                </span>
                                {!exchange?.customer_id && (
                                    <button type="button" onClick={() => setData('customer_id', '')} aria-label={t.sales.pos.walkIn} className="rounded p-1 text-slate-400 hover:text-white">
                                        <X className="size-4" />
                                    </button>
                                )}
                            </div>
                        ) : (
                            <button type="button" onClick={() => setCustomerPickerOpen((v) => !v)} className="flex items-center gap-2 text-sm font-medium text-white hover:text-amber-300">
                                <UserRound className="size-4" />
                                {t.sales.pos.attachCustomer}
                            </button>
                        )}

                        {customerPickerOpen && !selectedCustomer && (
                            <div className="absolute left-3 right-3 top-full z-20 mt-1 rounded-xl border border-white/15 bg-slate-800 p-2 shadow-xl">
                                <input
                                    type="text"
                                    autoFocus
                                    value={customerSearch}
                                    onChange={(e) => setCustomerSearch(e.target.value)}
                                    placeholder={t.sales.pos.searchCustomer}
                                    className="mb-1 w-full rounded-lg border border-white/15 bg-slate-950 px-3 py-2 text-sm text-white"
                                />
                                <div className="max-h-56 overflow-y-auto">
                                    {filteredCustomers.map((c) => (
                                        <button
                                            key={c.id}
                                            type="button"
                                            onClick={() => {
                                                setData('customer_id', c.id.toString());
                                                setCustomerPickerOpen(false);
                                                setCustomerSearch('');
                                            }}
                                            className="flex w-full items-center justify-between rounded-lg px-3 py-2 text-left text-sm text-slate-200 hover:bg-white/10"
                                        >
                                            <span>{c.name}</span>
                                            <span className="flex gap-2">
                                                {loyalty && (c.loyalty_points ?? 0) > 0 && <span className="text-xs text-amber-300">{t.cashRegister.pointsShort(c.loyalty_points ?? 0)}</span>}
                                                {c.credit_balance > 0 && <span className="text-xs text-emerald-300">{formatCurrency(c.credit_balance)}</span>}
                                            </span>
                                        </button>
                                    ))}
                                </div>
                            </div>
                        )}
                    </div>

                    {/* Lignes */}
                    <div className="min-h-0 flex-1 overflow-y-auto">
                        {cart.length === 0 ? (
                            <p className="px-6 py-10 text-center text-sm text-slate-400">{t.sales.pos.emptyTicket}</p>
                        ) : (
                            <ul className="divide-y divide-white/5">
                                {cart.map((item) => (
                                    <li key={item.product_id} className="space-y-2 px-5 py-3">
                                        <div className="flex items-start gap-3">
                                            <ProductImage src={item.image} name={item.product_name} thumbnailClass="size-10 shrink-0" />
                                            <p className="min-w-0 flex-1 text-sm font-medium text-white">{item.product_name}</p>
                                            <p className="shrink-0 text-sm font-semibold text-white"><Currency amount={item.subtotal} /></p>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <button
                                                type="button"
                                                onClick={() => updateQuantity(item.product_id, roundQuantity(item.quantity - 1))}
                                                aria-label="−"
                                                className="rounded-lg border border-white/15 p-1.5 text-white hover:bg-white/10"
                                            >
                                                <Minus className="size-4" />
                                            </button>
                                            <QuantityInput
                                                value={item.quantity}
                                                unit={item.unit}
                                                onChange={(quantity) => setLineQuantity(item.product_id, quantity ?? 0)}
                                                className="w-16 rounded-lg border border-white/15 bg-slate-950 px-2 py-1.5 text-center text-sm text-white"
                                            />
                                            <button
                                                type="button"
                                                onClick={() => updateQuantity(item.product_id, roundQuantity(item.quantity + 1))}
                                                aria-label="+"
                                                className="rounded-lg border border-white/15 p-1.5 text-white hover:bg-white/10"
                                            >
                                                <Plus className="size-4" />
                                            </button>
                                            <span className="text-xs text-slate-500">×</span>
                                            <input
                                                type="number"
                                                min="0"
                                                step="any"
                                                inputMode="decimal"
                                                value={item.unit_price}
                                                aria-label={t.common.form.unitPrice}
                                                title={t.common.form.unitPrice}
                                                onChange={(e) => updateUnitPrice(item.product_id, parseFloat(e.target.value) || 0)}
                                                className="w-24 min-w-0 flex-1 rounded-lg border border-white/15 bg-slate-950 px-2 py-1.5 text-right text-sm text-white"
                                            />
                                            <button
                                                type="button"
                                                onClick={() => setDiscountLine((id) => (id === item.product_id ? null : item.product_id))}
                                                aria-label={t.cashRegister.lineDiscount}
                                                title={t.cashRegister.lineDiscount}
                                                aria-pressed={discountLine === item.product_id}
                                                className={`rounded-lg p-1.5 hover:bg-white/10 ${discountLine === item.product_id || item.unit_price < item.list_price ? 'text-amber-300' : 'text-slate-400'}`}
                                            >
                                                <Percent className="size-4" />
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => removeFromCart(item.product_id)}
                                                aria-label={t.common.actions.delete}
                                                className="rounded-lg p-1.5 text-slate-400 hover:bg-rose-400/10 hover:text-rose-300"
                                            >
                                                <Trash2 className="size-4" />
                                            </button>
                                        </div>
                                        {discountLine === item.product_id && (
                                            <div className="flex flex-wrap items-center gap-2 text-xs text-slate-300">
                                                <span>{t.cashRegister.lineDiscount}</span>
                                                {[5, 10, 15].filter((p) => cap === null || p <= cap).map((p) => (
                                                    <button key={p} type="button" onClick={() => setLineDiscountPercent(item.product_id, p)}
                                                        className="rounded-full border border-white/15 px-2.5 py-1 font-semibold hover:bg-white/10">
                                                        −{p} %
                                                    </button>
                                                ))}
                                                <input
                                                    type="number" min="0" max={cap ?? 100} step="any" inputMode="decimal"
                                                    aria-label={`${t.cashRegister.lineDiscount} (%)`}
                                                    placeholder="%"
                                                    onChange={(e) => setLineDiscountPercent(item.product_id, parseFloat(e.target.value))}
                                                    className="w-16 rounded-lg border border-white/15 bg-slate-950 px-2 py-1 text-right text-white"
                                                />
                                                {item.unit_price !== item.list_price && (
                                                    <button type="button" onClick={() => setLineDiscountPercent(item.product_id, 0)} className="text-slate-400 underline hover:text-white">
                                                        {t.common.actions.reset}
                                                    </button>
                                                )}
                                                {cap !== null && <span className="text-slate-500">{t.cashRegister.capHint(capLabel)}</span>}
                                            </div>
                                        )}
                                        {overStock(item) !== null && (
                                            <p className="text-xs font-medium text-rose-300">{t.cashRegister.overStock(formatQuantity(overStock(item)!, item.unit, locale))}</p>
                                        )}
                                        {item.list_price > 0 && item.unit_price < item.list_price && (
                                            <p className={`text-xs ${lineOverCap(item) || suspiciousPrice(item) ? 'font-medium text-rose-300' : 'text-amber-300'}`}>
                                                {t.cashRegister.listPrice(formatCurrency(item.list_price))} · −{new Intl.NumberFormat(locale, { maximumFractionDigits: 1 }).format((1 - item.unit_price / item.list_price) * 100)} %
                                                {lineOverCap(item) && <> — {t.cashRegister.overCap(capLabel)}</>}
                                                {!lineOverCap(item) && suspiciousPrice(item) && <> — {t.cashRegister.checkPrice}</>}
                                            </p>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>

                    {/* Totaux */}
                    <div className="space-y-3 border-t border-white/10 px-5 py-4">
                        <div className="flex justify-between text-sm text-slate-300">
                            <span>{t.common.form.subtotal}</span>
                            <Currency amount={totals.subtotal} />
                        </div>
                        <div className="flex items-center justify-between gap-3 text-sm text-slate-300">
                            <label htmlFor="discount">{t.sales.pos.discount}</label>
                            <div className="flex items-center gap-1">
                                <input
                                    id="discount"
                                    type="number"
                                    min="0"
                                    max={discountMode === 'percent' ? 100 : undefined}
                                    step="any"
                                    inputMode="decimal"
                                    value={discountInput}
                                    onChange={(e) => setDiscountInput(e.target.value)}
                                    placeholder="0"
                                    className="w-24 rounded-lg border border-white/15 bg-slate-950 px-2 py-1.5 text-right text-sm text-white"
                                />
                                <div className="flex overflow-hidden rounded-lg border border-white/15 text-xs">
                                    {(['percent', 'amount'] as const).map((mode) => (
                                        <button
                                            key={mode}
                                            type="button"
                                            onClick={() => setDiscountMode(mode)}
                                            aria-pressed={discountMode === mode}
                                            title={mode === 'percent' ? t.sales.form.discountInPercent : t.sales.form.discountInAmount}
                                            className={`px-2.5 py-1.5 font-semibold ${discountMode === mode ? 'bg-white text-slate-950' : 'text-slate-300'}`}
                                        >
                                            {mode === 'percent' ? '%' : currencySymbol}
                                        </button>
                                    ))}
                                </div>
                            </div>
                        </div>
                        {overCap && !cart.some(lineOverCap) && (
                            <p className="text-xs text-rose-300">{t.cashRegister.overCap(capLabel)}</p>
                        )}
                        {overCap && <p className="text-xs text-amber-300">{discountToken ? t.cashRegister.discountApproved : t.cashRegister.needsManager}</p>}
                        {totals.discount > 0 && (
                            <div className="flex justify-between text-sm text-emerald-400">
                                <span />
                                <span>−<Currency amount={totals.discount} /></span>
                            </div>
                        )}
                        {totals.tax > 0 && (
                            <div className="flex justify-between text-sm text-slate-300">
                                <span>{t.sales.form.tax}</span>
                                <Currency amount={totals.tax} />
                            </div>
                        )}
                        <div className="flex items-end justify-between">
                            <span className="text-base font-semibold text-white">{t.sales.pos.totalToPay}</span>
                            <span className="text-3xl font-extrabold text-white"><Currency amount={totals.total} /></span>
                        </div>
                        {/* Répété ici : sur un petit écran, la ligne concernée est souvent hors de vue. */}
                        {cart.filter((item) => suspiciousPrice(item) || overStock(item) !== null).slice(0, 2).map((item) => (
                            <p key={item.product_id} className="text-xs font-medium text-rose-300">
                                {item.product_name} : {overStock(item) !== null
                                    ? t.cashRegister.overStock(formatQuantity(overStock(item)!, item.unit, locale))
                                    : `${t.cashRegister.listPrice(formatCurrency(item.list_price))}, ${t.cashRegister.checkPrice}`}
                            </p>
                        ))}
                        {offline && !sessionHere && <p className="text-xs text-slate-400">{t.cashRegister.offlineAllowed}</p>}
                        <div className="flex gap-2">
                            {!exchange && !preorder && (
                                <button
                                    type="button"
                                    onClick={holdSale}
                                    disabled={cart.length === 0 || offline}
                                    title={t.cashRegister.hold}
                                    aria-label={t.cashRegister.hold}
                                    className="flex shrink-0 items-center justify-center rounded-xl border border-white/15 px-4 text-slate-200 hover:bg-white/10 disabled:opacity-40"
                                >
                                    <Pause className="size-5" />
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={openCheckout}
                                disabled={cart.length === 0 || !canSell}
                                className="flex w-full items-center justify-center gap-2 rounded-xl bg-amber-300 py-4 text-lg font-bold text-slate-950 hover:bg-amber-200 disabled:opacity-40"
                            >
                                {canSell ? <Banknote className="size-5" /> : <LockKeyhole className="size-5" />}
                                {canSell ? t.sales.pos.checkout(formatCurrency(Math.max(0, totals.total - exchangeCredit))) : t.cashRegister.mustOpen}
                            </button>
                        </div>
                    </div>
                </aside>
            </div>

            <CheckoutModal
                show={checkoutOpen}
                onClose={() => setCheckoutOpen(false)}
                itemCount={itemCount}
                total={totals.total}
                exchangeCredit={exchangeCredit}
                initialCash={preorder?.deposit_amount ?? 0}
                customer={selectedCustomer}
                loyalty={loyalty}
                isExchange={!!exchange}
                offline={offline}
                processing={processing}
                serverError={serverError}
                onValidate={onValidate}
            />

            <PosReturnModal show={panel === 'return'} onClose={() => setPanel(null)} needsApproval={needsApproval} shopId={shopId} />

            {/* La saisie du PIN pour la caisse elle-même (remise, ligne supprimée). */}
            <Modal show={approval.pending && panel === null} onClose={approval.cancel} maxWidth="sm">
                <div className="bg-slate-900 p-6">{approval.prompt}</div>
            </Modal>

            <SaleDoneModal sale={doneSale} onClose={nextCustomer} onPrint={() => doneSale && printSale(doneSale.id)} />

            <HeldSalesModal
                show={panel === 'held'}
                onClose={() => setPanel(null)}
                heldSales={heldSales}
                ticketInProgress={cart.length > 0}
                onResume={resumeHeld}
                onDiscard={(held) => releaseHeld(held)}
            />
            {session && sessionHere && (
                <>
                    <SessionSalesModal show={panel === 'sales'} onClose={() => setPanel(null)} sales={sessionSales} session={session} />
                    <CashOutModal show={panel === 'cashOut'} onClose={() => setPanel(null)} session={session} needsApproval={needsApproval} />
                    <CustomerDisplayModal show={panel === 'display'} onClose={() => setPanel(null)} sessionId={session.id} code={displayCode} onCode={setDisplayCode} />
                    <CloseRegisterModal show={panel === 'close'} onClose={() => setPanel(null)} session={session} needsApproval={needsApproval} />
                </>
            )}
        </AuthenticatedLayout>
    );
}
