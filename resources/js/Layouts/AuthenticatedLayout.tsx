import { shopLabel } from '@/utils/shop';
import { Link, usePage, router } from '@inertiajs/react';
import {
    PropsWithChildren,
    ReactNode,
    useEffect,
    useLayoutEffect,
    useRef,
    useState,
} from 'react';
import {
    AlertTriangle,
    BarChart3,
    BookOpen,
    Building2,
    Boxes,
    Box,
    Calendar,
    ChevronDown,
    ChevronRight,
    ClipboardList,
    CreditCard,
    Crown,
    FileText,
    Folder,
    FolderTree,
    History,
    Key,
    LayoutDashboard,
    LayoutGrid,
    ArrowRightLeft,
    Lock,
    LogOut,
    Menu,
    Receipt,
    ReceiptText,
    Search,
    ShoppingCart,
    Settings,
    Shield,
    Star,
    Store,
    Truck,
    User,
    Users,
    TrendingDown,
    TrendingUp,
    Warehouse,
    X,
    Calculator,
    Activity,
} from 'lucide-react';
import ApplicationLogo from '@/Components/ApplicationLogo';
import ToastContainer from '@/Components/ToastContainer';
import ReadOnlyAccountGuard from '@/Components/ReadOnlyAccountGuard';
import OfflineBanner from '@/Components/OfflineBanner';
import LanguageSwitcher from '@/Components/LanguageSwitcher';
import AiChatWidget from '@/Components/AiChatWidget';
import { clearAiChatSession } from '@/utils/aiChatSession';
import ReviewModal, { type MyReview } from '@/Components/ReviewModal';
import { useLocale } from '@/contexts/LocaleContext';

/**
 * Groupes du menu latéral, dans leur ordre d'affichage. Une entrée sans groupe (tableau de
 * bord, vue d'ensemble, tout le menu plateforme) reste à plat, au-dessus des groupes.
 */
type NavGroup = 'sales' | 'invoicing' | 'catalog' | 'stock' | 'purchasing' | 'insights' | 'admin';

const NAV_GROUPS: Array<{ id: NavGroup; icon: typeof ShoppingCart }> = [
    { id: 'sales', icon: ShoppingCart },
    { id: 'invoicing', icon: FileText },
    { id: 'catalog', icon: Box },
    { id: 'stock', icon: Boxes },
    { id: 'purchasing', icon: Truck },
    { id: 'insights', icon: BarChart3 },
    { id: 'admin', icon: Settings },
];

const OPEN_GROUP_KEY = 'sidebar.openGroup';

// Le layout est remonté à chaque navigation (aucun layout persistant) : le dernier groupe
// ouvert vit donc dans localStorage. Lu dans un effet de mise en page, jamais à
// l'initialisation du state — le rendu serveur n'a pas localStorage, et le lire plus tôt
// casserait l'hydratation. useLayoutEffect s'exécute avant la peinture : pas de clignotement.
const useIsomorphicLayoutEffect = typeof window !== 'undefined' ? useLayoutEffect : useEffect;

export default function Authenticated({
    header,
    hideSidebar = false,
    children,
}: PropsWithChildren<{
    header?: ReactNode;
    /** Écrans plein espace (la caisse) : le menu se replie aussi sur grand écran et
     *  s'ouvre en tiroir par le bouton menu, comme sur mobile. */
    hideSidebar?: boolean;
}>) {
    const page = usePage();
    const { t } = useLocale();
    const user = page.props.auth?.user;
    const routeParams = page.props.routeParams as { code_user: string | null; shop_slug: string | null };
    const shopsFromProps = page.props.shops as Array<{ id: number; name: string; city?: string | null; slug: string; is_active: boolean }> || [];
    const activeShopFromProps = page.props.activeShop as { id: number; name: string; slug: string } | null;
    const lowStockCount = (page.props.lowStockCount as number | null) ?? 0;

    const subscription = page.props.subscription as {
        plan_name: string | null;
        has_subscription: boolean;
        expires_at: string | null;
        status: string | null;
        has_ai_assistant: boolean;
    } | null;

    const daysUntilExpiry = subscription?.expires_at
        ? Math.ceil((new Date(subscription.expires_at).getTime() - Date.now()) / (1000 * 60 * 60 * 24))
        : null;
    const showExpiryBanner = daysUntilExpiry !== null && daysUntilExpiry <= 7 && user?.role === 'super_admin';
    const [mobileSidebarOpen, setMobileSidebarOpen] = useState(false);
    // Les classes qui fixent le menu à partir de lg ; vides quand il se replie partout.
    const lgHidden = hideSidebar ? '' : 'lg:hidden';
    const [menuSearch, setMenuSearch] = useState('');
    // Accordéon : un seul groupe ouvert. `undefined` = pas encore touché sur cette page, on
    // suit alors le groupe de la page en cours, ou à défaut le dernier ouvert (mémorisé).
    const [openGroupChoice, setOpenGroupChoice] = useState<NavGroup | null | undefined>(undefined);
    const [lastOpenGroup, setLastOpenGroup] = useState<NavGroup | null>(null);
    useIsomorphicLayoutEffect(() => {
        try {
            const stored = window.localStorage.getItem(OPEN_GROUP_KEY);
            if (stored && NAV_GROUPS.some((g) => g.id === stored)) setLastOpenGroup(stored as NavGroup);
        } catch {
            // Stockage indisponible : on suit simplement la page en cours.
        }
    }, []);
    const [reviewOpen, setReviewOpen] = useState(false);
    const myReview = (page.props.myReview as MyReview | null) ?? null;
    const [userMenuOpen, setUserMenuOpen] = useState(false);
    const [shopMenuOpen, setShopMenuOpen] = useState(false);
    const isPlatformAdmin = user?.role === 'admin_platforme';
    const isSuperAdmin = user?.role === 'super_admin';
    // Propriétaire ou co-gérant : toutes les boutiques du compte. Abonnement, tokens API et
    // gestion des boutiques restent au seul propriétaire (isSuperAdmin).
    const isAccountAdmin = user?.is_account_admin === true;
    const userMenuRef = useRef<HTMLDivElement>(null);
    const shopMenuRef = useRef<HTMLDivElement>(null);

    const canViewModule = (module: string): boolean => {
        if (isAccountAdmin) return true;
        const permission = user?.permissions?.find((p: any) => p.module === module);
        return permission ? permission.can_view : false;
    };

    const isCashier = (): boolean => {
        return user?.role === 'cashier' || user?.role === 'caisse';
    };

    const isAdmin = (): boolean => {
        return isAccountAdmin || user?.role === 'manager';
    };

    const getAccountCode = (): string | null => {
        if (!user) return null;
        if (user.role === 'admin_platforme') return null;
        if (user.role === 'super_admin') return user.code_user;
        const urlParts = (typeof window !== 'undefined' ? window.location.pathname : '').split('/').filter(Boolean);
        const codeFromUrl = urlParts[0] || null;
        return routeParams.code_user || codeFromUrl;
    };

    const accountCode = getAccountCode();

    const buildRoute = (name: string, params: Record<string, any> = {}) => {
        if (user?.role === 'admin_platforme') return route(name, params);
        if (!accountCode) {
            console.warn('Account code not available for route:', name);
            return '#';
        }
        return route(name, { code_user: accountCode, ...params });
    };

    if (!accountCode && user?.role !== 'admin_platforme') {
        return (
            <div className="flex h-screen items-center justify-center bg-slate-950">
                <div className="text-center">
                    <div className="mb-4 inline-block h-8 w-8 animate-spin rounded-full border-4 border-amber-300 border-r-transparent"></div>
                    <p className="text-slate-400">{t.layout.loading}</p>
                </div>
            </div>
        );
    }

    const shops = Array.isArray(shopsFromProps)
        ? shopsFromProps.filter(shop => shop.is_active).map(shop => ({
            id: shop.id.toString(),
            name: shop.name,
            city: shop.city,
            slug: shop.slug,
        }))
        : [];

    const activeShop = activeShopFromProps
        ? { id: activeShopFromProps.id.toString(), name: activeShopFromProps.name, slug: activeShopFromProps.slug }
        : (shops.length > 0 ? shops[0] : null);

    const handleShopChange = (shopId: string) => {
        const [currentPath] = page.url.split('?');
        router.visit(`${currentPath}?shop=${shopId}`, {
            preserveState: false,
            preserveScroll: true,
        });
        setShopMenuOpen(false);
    };

    // Le thème sombre est désormais le seul thème de l'application : il est posé sur
    // <html> par app.blade.php, avant la première peinture. Plus rien à faire ici.

    useEffect(() => {
        const onClickOutside = (event: MouseEvent) => {
            if (userMenuRef.current && !userMenuRef.current.contains(event.target as Node)) {
                setUserMenuOpen(false);
            }
            if (shopMenuRef.current && !shopMenuRef.current.contains(event.target as Node)) {
                setShopMenuOpen(false);
            }
        };
        window.addEventListener('mousedown', onClickOutside);
        return () => window.removeEventListener('mousedown', onClickOutside);
    }, []);

    const allNavItems = [
        ...(user?.role === 'admin_platforme' ? [
            {
                label: t.nav.platformDashboard,
                href: route('platform.dashboard'),
                active: route().current('platform.dashboard'),
                icon: Crown,
                module: null,
            },
            {
                label: t.nav.accounts,
                href: route('platform.accounts'),
                active: route().current('platform.accounts'),
                icon: Users,
                module: null,
            },
            {
                label: t.nav.shops,
                href: route('platform.shops'),
                active: route().current('platform.shops'),
                icon: Store,
                module: null,
            },
            {
                label: t.nav.plans,
                href: route('platform.subscriptions.index'),
                active: route().current('platform.subscriptions.*'),
                icon: Crown,
                module: null,
            },
            {
                label: t.nav.subscriptions,
                href: route('platform.active-subscriptions'),
                active: route().current('platform.active-subscriptions*'),
                icon: Calendar,
                module: null,
            },
            {
                label: t.nav.settings,
                href: route('platform.settings'),
                active: route().current('platform.settings*'),
                icon: Settings,
                module: null,
            },
            {
                label: t.nav.mrr,
                href: route('platform.mrr'),
                active: route().current('platform.mrr*'),
                icon: TrendingUp,
                module: null,
            },
            {
                label: t.nav.charges,
                href: route('platform.fixed-costs.index'),
                active: route().current('platform.fixed-costs.*'),
                icon: CreditCard,
                module: null,
            },
            {
                label: t.nav.blog,
                href: route('platform.blog.index'),
                active: route().current('platform.blog.*'),
                icon: BookOpen,
                module: null,
            },
            {
                label: t.nav.platformReviews,
                href: route('platform.reviews.index'),
                active: route().current('platform.reviews.*'),
                icon: Star,
                module: null,
            },
        ] : [
            {
                label: t.nav.dashboard,
                href: buildRoute('dashboard'),
                active: route().current('dashboard'),
                icon: LayoutDashboard,
                module: null,
            },
            // Comparer n'a de sens qu'à partir de deux boutiques, et seuls le propriétaire
            // et ses co-gérants les voient toutes (comme le sélecteur de boutique de l'en-tête).
            ...(isAccountAdmin && shops.length >= 2 ? [{
                label: t.nav.shopsOverview,
                href: buildRoute('shops.overview'),
                active: route().current('shops.overview*'),
                icon: LayoutGrid,
                module: null,
            }] : []),
            {
                label: t.nav.shops,
                href: buildRoute('shops.index'),
                group: 'admin' as NavGroup,
                active: route().current('shops.*') && !route().current('shops.overview*'),
                icon: Store,
                module: 'shops',
            },
            {
                label: t.nav.products,
                href: buildRoute('products.index'),
                group: 'catalog' as NavGroup,
                active: route().current('products.*'),
                icon: Box,
                module: 'products',
                badge: lowStockCount > 0 ? lowStockCount : null,
            },
            {
                label: t.nav.categories,
                href: buildRoute('categories.index'),
                group: 'catalog' as NavGroup,
                active: route().current('categories.*'),
                icon: Folder,
                module: 'categories',
            },
            {
                label: t.nav.subcategories,
                href: buildRoute('subcategories.index'),
                group: 'catalog' as NavGroup,
                active: route().current('subcategories.*'),
                icon: FolderTree,
                module: 'categories',
            },
            {
                label: t.nav.stocks,
                href: buildRoute('stocks.index'),
                group: 'stock' as NavGroup,
                active: route().current('stocks.*'),
                icon: Boxes,
                module: 'stocks',
            },
            {
                label: t.nav.stockTransfers,
                href: buildRoute('stock-transfers.index'),
                group: 'stock' as NavGroup,
                active: route().current('stock-transfers.*'),
                icon: ArrowRightLeft,
                module: 'stocks',
            },
            {
                label: t.nav.inventory,
                href: buildRoute('inventory.index'),
                group: 'stock' as NavGroup,
                active: route().current('inventory.*'),
                icon: ClipboardList,
                module: 'inventory',
            },
            {
                label: t.nav.purchases,
                href: buildRoute('purchases.index'),
                group: 'purchasing' as NavGroup,
                active: route().current('purchases.*'),
                icon: ShoppingCart,
                module: 'purchases',
            },
            {
                label: t.nav.expenses,
                href: buildRoute('expenses.index'),
                group: 'purchasing' as NavGroup,
                active: route().current('expenses.*'),
                icon: TrendingDown,
                module: 'expenses',
            },
            {
                label: t.nav.sales,
                href: buildRoute('sales.index'),
                group: 'sales' as NavGroup,
                active: route().current('sales.*') && !route().current('sales.credits*'),
                icon: ShoppingCart,
                module: 'sales',
            },
            {
                label: t.nav.credits,
                href: buildRoute('sales.credits'),
                group: 'sales' as NavGroup,
                active: route().current('sales.credits*'),
                icon: CreditCard,
                module: 'credits',
            },
            {
                label: t.nav.registerSessions,
                href: buildRoute('cash-registers.sessions.index'),
                group: 'sales' as NavGroup,
                active: route().current('cash-registers.*') && !route().current('cash-registers.live'),
                icon: Calculator,
                module: 'cash_register',
            },
            ...(isAccountAdmin || user?.role === 'manager' ? [{
                label: t.nav.liveRegisters,
                href: buildRoute('cash-registers.live'),
                group: 'sales' as NavGroup,
                active: route().current('cash-registers.live'),
                icon: Activity,
                module: 'cash_register',
            }] : []),
            ...(isCashier() ? [] : [{
                label: t.nav.returnedInventory,
                href: buildRoute('returned-inventory.index'),
                group: 'sales' as NavGroup,
                active: route().current('returned-inventory.*'),
                icon: ClipboardList,
                module: 'returned_inventory',
            }]),
            {
                label: t.nav.suppliers,
                href: buildRoute('suppliers.index'),
                group: 'purchasing' as NavGroup,
                active: route().current('suppliers.*'),
                icon: Truck,
                module: 'suppliers',
            },
            {
                label: t.nav.users,
                href: buildRoute('users.index'),
                group: 'admin' as NavGroup,
                active: route().current('users.*'),
                icon: Users,
                module: 'users',
            },
            ...(isAdmin() ? [{
                label: t.nav.permissions,
                href: buildRoute('permissions.index'),
                group: 'admin' as NavGroup,
                active: route().current('permissions.*'),
                icon: Shield,
                module: null,
            }] : []),
            {
                label: t.nav.customers,
                href: buildRoute('customers.index'),
                group: 'sales' as NavGroup,
                active: route().current('customers.*'),
                icon: User,
                module: 'customers',
            },
            {
                label: t.nav.quotes,
                href: buildRoute('quotes.index'),
                group: 'invoicing' as NavGroup,
                active: route().current('quotes.*'),
                icon: Receipt,
                module: 'quotes',
            },
            ...(isCashier() ? [] : [{
                label: t.nav.preorders,
                href: buildRoute('preorders.index'),
                group: 'invoicing' as NavGroup,
                active: route().current('preorders.*'),
                icon: Calendar,
                module: 'preorders',
            }]),
            ...(isCashier() ? [] : [{
                label: t.nav.invoices,
                href: buildRoute('invoices.index'),
                group: 'invoicing' as NavGroup,
                active: route().current('invoices.*'),
                icon: FileText,
                module: 'invoices',
            }]),
            ...(isCashier() ? [] : [{
                label: t.nav.recurringInvoices,
                href: buildRoute('recurring-invoices.index'),
                group: 'invoicing' as NavGroup,
                active: route().current('recurring-invoices.*'),
                icon: Receipt,
                module: 'recurring_invoices',
            }]),
            // Les avoirs relèvent du module `invoices` : émettre un avoir fait partie de
            // la facturation, et aucun module de permission dédié n'a été créé.
            ...(isCashier() ? [] : [{
                label: t.nav.creditNotes,
                href: buildRoute('credit-notes.index'),
                group: 'invoicing' as NavGroup,
                active: route().current('credit-notes.*'),
                icon: ReceiptText,
                module: 'invoices',
            }]),
            {
                label: t.nav.analytics,
                href: buildRoute('analytics.index'),
                group: 'insights' as NavGroup,
                active: route().current('analytics.*'),
                icon: BarChart3,
                module: 'analytics',
            },
            {
                label: t.nav.history,
                href: buildRoute('activity-logs.index'),
                group: 'insights' as NavGroup,
                active: route().current('activity-logs.*'),
                icon: History,
                module: 'activity_logs',
            },
            {
                label: t.nav.settings,
                href: buildRoute('settings.index'),
                group: 'admin' as NavGroup,
                active: route().current('settings.*'),
                icon: Settings,
                module: 'settings',
            },
            ...(isSuperAdmin ? [{
                label: t.apiTokens.title,
                href: buildRoute('api-tokens.index'),
                group: 'admin' as NavGroup,
                active: route().current('api-tokens.*'),
                icon: Key,
                module: null,
            }] : []),
            ...(isCashier() ? [] : [{
                label: t.nav.billing,
                href: buildRoute('billing.index'),
                group: 'admin' as NavGroup,
                active: route().current('billing.*'),
                icon: Receipt,
                module: null,
            }]),
        ]),
    ];

    const navItems = (allNavItems as Array<(typeof allNavItems)[number] & { group?: NavGroup; badge?: number | null }>)
        .filter(item => {
            if (!item.module) return true;
            return canViewModule(item.module);
        });

    const ungroupedItems = navItems.filter((item) => !item.group);
    // Un groupe dont les permissions masquent toutes les entrées disparaît.
    const groupedSections = NAV_GROUPS
        .map((group) => ({ ...group, items: navItems.filter((item) => item.group === group.id) }))
        .filter((group) => group.items.length > 0);
    const activeGroup = navItems.find((item) => item.active && item.group)?.group ?? null;

    const openGroup: NavGroup | null = openGroupChoice !== undefined
        ? openGroupChoice
        : activeGroup ?? lastOpenGroup;

    // Ouvrir un groupe referme le précédent ; recliquer sur le groupe ouvert le referme.
    const toggleGroup = (id: NavGroup) => {
        const next = openGroup === id ? null : id;
        setOpenGroupChoice(next);
        try {
            if (next) window.localStorage.setItem(OPEN_GROUP_KEY, next);
            else window.localStorage.removeItem(OPEN_GROUP_KEY);
        } catch {
            // Sans stockage, le choix vaut jusqu'à la prochaine page.
        }
    };

    // Recherche insensible à la casse ET aux accents : « depot » doit trouver « Dépôts »,
    // « categorie » trouver « Catégories ». C'est la première chose qu'on tape.
    const fold = (value: string) =>
        value.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase();

    // Dans la langue courante uniquement : les libellés sont déjà ceux de l'interface, donc
    // l'utilisateur cherche ce qu'il voit.
    const needle = fold(menuSearch.trim());
    const visibleNavItems = needle
        ? navItems.filter((item) => fold(item.label).includes(needle))
        : navItems;

    const renderNavLink = (item: (typeof navItems)[number]) => (
        <Link
            key={item.label}
            href={item.href}
            className={`group flex items-center justify-between rounded-xl px-3 py-2.5 text-sm transition ${
                item.active
                    ? 'bg-amber-300 text-slate-950'
                    : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-300 dark:hover:bg-white/10 dark:hover:text-white'
            }`}
            onClick={() => {
                setMobileSidebarOpen(false);
                setMenuSearch('');
            }}
        >
            <span className="flex items-center gap-3">
                <item.icon className="size-4" />
                {item.label}
            </span>
            {item.badge ? (
                <span className="rounded-full bg-rose-500 px-1.5 py-0.5 text-[10px] font-bold text-white">
                    {item.badge}
                </span>
            ) : (
                <ChevronRight className="size-4 opacity-60" />
            )}
        </Link>
    );

    return (
        <div className="min-h-screen bg-white text-slate-900 dark:bg-slate-950 dark:text-slate-100">
            <div className="absolute inset-0 -z-10 overflow-hidden">
                <div className="absolute -top-28 left-1/2 h-80 w-80 -translate-x-1/2 rounded-full bg-amber-500/10 blur-3xl dark:bg-amber-500/15" />
                <div className="absolute bottom-0 right-0 h-72 w-72 rounded-full bg-cyan-500/5 blur-3xl dark:bg-cyan-500/10" />
            </div>

            {mobileSidebarOpen && (
                <button
                    type="button"
                    onClick={() => setMobileSidebarOpen(false)}
                    className={`fixed inset-0 z-40 bg-slate-900/50 dark:bg-slate-950/70 ${lgHidden}`}
                    aria-label={t.layout.closeMenu}
                />
            )}

            <aside
                className={`print:hidden fixed inset-y-0 left-0 z-50 w-72 border-r border-slate-200 bg-white/95 p-5 backdrop-blur-xl transition-transform duration-300 dark:border-white/10 dark:bg-slate-900/95 ${hideSidebar ? '' : 'lg:translate-x-0'} ${
                    mobileSidebarOpen ? 'translate-x-0' : '-translate-x-full'
                }`}
            >
                <div className="flex h-full flex-col">
                    <div className="mb-8 flex items-center justify-between">
                        <Link href="/" className="flex min-w-0 flex-col gap-1">
                            <ApplicationLogo className="h-9 w-auto" />
                            <p className="text-xs text-slate-500 dark:text-slate-400">
                                {t.layout.brandSubtitle}
                            </p>
                        </Link>
                        <button
                            type="button"
                            onClick={() => setMobileSidebarOpen(false)}
                            className={`rounded-lg p-2 text-slate-700 transition hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-white/10 ${lgHidden}`}
                        >
                            <X className="size-5" />
                        </button>
                    </div>

                    <div className="min-h-0 flex-1 space-y-4 overflow-y-auto pr-1">
                        {/* Le menu a suffisamment grandi pour qu'on ne le parcoure plus des
                            yeux. */}
                        <div className="relative">
                            <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-slate-400" />
                            <input
                                type="search"
                                value={menuSearch}
                                onChange={(e) => setMenuSearch(e.target.value)}
                                placeholder={t.layout.searchMenu}
                                className="w-full rounded-xl border border-gray-200 bg-white py-2 pl-9 pr-3 text-sm text-slate-900 placeholder-slate-400 focus:border-amber-300 focus:outline-none focus:ring-1 focus:ring-amber-300 dark:border-white/10 dark:bg-white/5 dark:text-slate-200 dark:placeholder-slate-500"
                            />
                        </div>

                        <nav className="space-y-1">
                            {visibleNavItems.length === 0 && (
                                <p className="px-3 py-2 text-sm text-slate-500 dark:text-slate-400">
                                    {t.layout.noMenuMatch}
                                </p>
                            )}
                            {/* Pendant une recherche, liste à plat : on cherche une entrée, pas un groupe. */}
                            {(needle ? visibleNavItems : ungroupedItems).map(renderNavLink)}

                            {!needle && groupedSections.map((group) => {
                                const open = openGroup === group.id;
                                // Groupe fermé : son badge (stock bas) remonte sur l'en-tête.
                                const badge = group.items.reduce((sum, item) => sum + (item.badge ?? 0), 0);
                                const containsActive = group.id === activeGroup;

                                return (
                                    <div key={group.id} className="pt-1">
                                        <button
                                            type="button"
                                            onClick={() => toggleGroup(group.id)}
                                            aria-expanded={open}
                                            className={`flex w-full items-center justify-between rounded-xl px-3 py-2.5 text-sm font-medium transition hover:bg-slate-100 dark:hover:bg-white/10 ${
                                                containsActive && !open
                                                    ? 'text-amber-600 dark:text-amber-300'
                                                    : 'text-slate-700 dark:text-slate-200'
                                            }`}
                                        >
                                            <span className="flex items-center gap-3">
                                                <group.icon className="size-4" />
                                                {t.layout.navGroups[group.id]}
                                            </span>
                                            <span className="flex items-center gap-2">
                                                {!open && badge > 0 && (
                                                    <span className="rounded-full bg-rose-500 px-1.5 py-0.5 text-[10px] font-bold text-white">
                                                        {badge}
                                                    </span>
                                                )}
                                                <ChevronDown className={`size-4 opacity-60 transition-transform ${open ? 'rotate-180' : ''}`} />
                                            </span>
                                        </button>
                                        {/* Animation de hauteur sans la mesurer : une grille dont la
                                            ligne passe de 0fr à 1fr. Le contenu reste monté ; fermé, il
                                            est `inert` pour sortir du clavier et des lecteurs d'écran. */}
                                        <div
                                            className={`grid transition-[grid-template-rows,opacity] duration-300 ease-in-out motion-reduce:transition-none ${
                                                open ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'
                                            }`}
                                            {...(open ? {} : { inert: '' } as Record<string, string>)}
                                        >
                                            <div className="overflow-hidden">
                                                <div className="ml-4 mt-1 space-y-1 border-l border-slate-200 pl-2 dark:border-white/10">
                                                    {group.items.map(renderNavLink)}
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                );
                            })}
                        </nav>
                    </div>

                    <div className="space-y-3 pt-4">
                        {user?.role === 'super_admin' && (
                        <div className="rounded-xl border border-amber-300/40 bg-gradient-to-br from-amber-200/70 via-orange-200/40 to-transparent p-4 dark:border-amber-200/25 dark:from-amber-300/20 dark:via-orange-300/10">
                            <div className="flex items-center gap-2 text-amber-700 dark:text-amber-100">
                                <Crown className="size-4" />
                                <p className="text-xs font-semibold uppercase tracking-wider">
                                    {t.layout.subscription.title}
                                </p>
                            </div>
                            <p className="mt-2 text-lg font-bold text-slate-900 dark:text-white">
                                {subscription?.plan_name ?? t.layout.subscription.noPlan}
                            </p>
                            <p className="mt-1 text-xs text-slate-700 dark:text-slate-300">
                                {subscription?.has_subscription
                                    ? t.layout.subscription.active
                                    : t.layout.subscription.noActive}
                            </p>
                            <Link
                                href="/plans"
                                className="mt-3 inline-flex w-full items-center justify-center rounded-lg bg-amber-300 px-3 py-2 text-sm font-semibold text-slate-950 transition hover:bg-amber-200"
                            >
                                {t.layout.subscription.upgrade}
                            </Link>
                        </div>
                        )}
                    </div>
                </div>
            </aside>

            <div className={`min-w-0 print:pl-0 ${hideSidebar ? '' : 'lg:pl-72'}`}>
                <header className="print:hidden sticky top-0 z-30 border-b border-slate-200 bg-white/90 px-4 py-4 backdrop-blur-xl dark:border-white/10 dark:bg-slate-950/80 sm:px-6 lg:px-8">
                    {/* Sur mobile, le titre de la page (souvent accompagné de boutons)
                        passe sous la barre d'icônes : sur une seule ligne, l'ensemble
                        dépassait l'écran et élargissait toute la page. */}
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <button
                            type="button"
                            onClick={() => setMobileSidebarOpen(true)}
                            aria-label={t.layout.openMenu}
                            className={`rounded-lg border border-slate-200 p-2 text-slate-700 transition hover:bg-slate-100 dark:border-white/15 dark:text-slate-200 dark:hover:bg-white/10 ${lgHidden}`}
                        >
                            <Menu className="size-5" />
                        </button>
                        <div className="order-last w-full min-w-0 sm:order-none sm:w-auto sm:flex-1">
                            {header ?? (
                                <h1 className="text-lg font-semibold text-slate-900 dark:text-white">
                                    {t.nav.dashboard}
                                </h1>
                            )}
                        </div>

                        <div className="flex min-w-0 items-center gap-1.5 sm:gap-2">
                            {/* Sur mobile, il passe dans le menu utilisateur : la barre dépassait l'écran. */}
                            <div className="hidden sm:block">
                                <LanguageSwitcher />
                            </div>

                            {lowStockCount > 0 && user?.role !== 'admin_platforme' && (
                                <Link
                                    href={buildRoute('products.index') + '?status=low_stock'}
                                    className="inline-flex items-center gap-1.5 rounded-lg border border-rose-400/30 bg-rose-500/10 px-2 py-2 sm:px-3 text-xs font-semibold text-rose-400 transition hover:bg-rose-500/20"
                                >
                                    <AlertTriangle className="size-3.5" />
                                    <span className="hidden sm:inline">{t.layout.lowStock(lowStockCount)}</span>
                                    <span className="sm:hidden">{lowStockCount}</span>
                                </Link>
                            )}

                            {user?.role === 'super_admin' && (
                                <Link
                                    href={buildRoute('billing.index')}
                                    className="inline-flex items-center gap-1.5 rounded-lg border border-amber-300/40 bg-amber-300/10 px-2 py-2 sm:px-3 text-xs font-semibold text-amber-600 transition hover:bg-amber-300/20 dark:border-amber-300/30 dark:text-amber-300"
                                >
                                    <Crown className="size-3.5" />
                                    <span className="hidden sm:inline">
                                        {subscription?.plan_name ?? t.layout.subscription.noPlan}
                                    </span>
                                </Link>
                            )}

                            {user?.role !== 'admin_platforme' && isAccountAdmin && (
                                <Link
                                    href={buildRoute('depots.index')}
                                    className="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-2 py-2 sm:px-3 text-xs text-slate-800 transition hover:bg-slate-300 dark:border-white/10 dark:bg-white/5 dark:text-slate-300 dark:hover:bg-white/10"
                                >
                                    <Warehouse className="size-4 text-amber-400" />
                                    <span className="hidden sm:inline">{t.layout.depot}</span>
                                </Link>
                            )}

                            {user?.role !== 'admin_platforme' && (
                            <div className="relative" ref={shopMenuRef}>
                                <button
                                    type="button"
                                    onClick={() => isAccountAdmin && setShopMenuOpen((prev) => !prev)}
                                    className={`relative inline-flex items-center gap-2 rounded-lg border px-2 py-2 sm:px-3 text-left text-xs transition ${
                                        isAccountAdmin && shops.length > 0
                                            ? 'border-slate-300 bg-white text-slate-800 hover:bg-slate-300 dark:border-white/10 dark:bg-white/5 dark:text-slate-300 dark:hover:bg-white/10 cursor-pointer'
                                            : 'border-slate-400 bg-white text-slate-600 dark:border-slate-700 dark:bg-slate-800/40 dark:text-slate-500 cursor-not-allowed'
                                    }`}
                                    disabled={shops.length === 0 || !isAccountAdmin}
                                >
                                    <Building2 className="size-4 text-amber-200" />
                                    <span className="hidden sm:block">
                                        <span className="block text-[11px] text-slate-500 dark:text-slate-400">
                                            {t.layout.activeShop}
                                        </span>
                                        <span className="block font-semibold text-slate-900 dark:text-white">
                                            {shops.length > 0 ? activeShop?.name : t.layout.noShop}
                                        </span>
                                    </span>
                                    {shops.length > 0 && (
                                        <ChevronDown className="size-4 text-slate-500 dark:text-slate-300" />
                                    )}
                                </button>

                                {shopMenuOpen && shops.length > 0 && isAccountAdmin && (
                                    <div className="absolute right-0 z-20 mt-2 w-56 rounded-xl border border-slate-200 bg-white p-1 shadow-2xl backdrop-blur-xl dark:border-white/10 dark:bg-slate-900/95">
                                        {shops.map((shop) => (
                                            <button
                                                key={shop.id}
                                                type="button"
                                                onClick={() => handleShopChange(shop.id)}
                                                className={`w-full text-left block rounded-lg px-3 py-2 text-sm transition ${
                                                    shop.id === activeShop?.id
                                                        ? 'bg-amber-300 text-slate-950'
                                                        : 'text-slate-800 hover:bg-slate-200 dark:text-slate-200 dark:hover:bg-white/10'
                                                }`}
                                            >
                                                {shopLabel(shop, shops)}
                                            </button>
                                        ))}
                                        <hr className="my-1 border-slate-300 dark:border-white/10" />
                                        {isSuperAdmin ? (
                                            <Link
                                                href={buildRoute('shops.index')}
                                                className="flex items-center gap-2 rounded-lg px-3 py-2 text-sm text-slate-800 transition hover:bg-slate-200 dark:text-slate-200 dark:hover:bg-white/10"
                                                onClick={() => setShopMenuOpen(false)}
                                            >
                                                <Store className="size-4" />
                                                {t.layout.manageShops}
                                            </Link>
                                        ) : (
                                            <div className="flex items-center gap-2 rounded-lg px-3 py-2 text-sm text-slate-400 dark:text-slate-600 cursor-not-allowed">
                                                <Store className="size-4" />
                                                {t.layout.manageShops}
                                            </div>
                                        )}
                                    </div>
                                )}
                            </div>
                            )}

                            <div className="relative" ref={userMenuRef}>
                                <button
                                    type="button"
                                    onClick={() => setUserMenuOpen((prev) => !prev)}
                                    className="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-slate-200 px-2 py-2 sm:px-3 text-left text-xs text-slate-800 transition hover:bg-slate-300 dark:border-white/10 dark:bg-white/5 dark:text-slate-300 dark:hover:bg-white/10"
                                >
                                    <User className="size-4 sm:hidden" />
                                    <span className="hidden sm:block">
                                        <span className="block font-semibold text-amber-600 dark:text-amber-200">
                                            {user?.name ?? 'Visiteur'}
                                        </span>
                                        <span className="block text-[11px] text-slate-500 dark:text-slate-400">
                                            {user?.email ?? 'Mode public'}
                                        </span>
                                    </span>
                                    <ChevronDown className="size-4 text-slate-500 dark:text-slate-300" />
                                </button>

                                {userMenuOpen && (
                                    <div className="absolute right-0 z-20 mt-2 w-48 rounded-xl border border-slate-200 bg-white/95 p-1 shadow-2xl backdrop-blur-xl dark:border-white/10 dark:bg-slate-900/95">
                                        {user ? (
                                            <>
                                                <div className="border-b border-slate-200 px-3 py-2 dark:border-white/10 sm:hidden">
                                                    <p className="truncate text-sm font-semibold text-amber-600 dark:text-amber-200">{user.name}</p>
                                                    <p className="truncate text-[11px] text-slate-500 dark:text-slate-400">{user.email}</p>
                                                    <div className="mt-2">
                                                        <LanguageSwitcher />
                                                    </div>
                                                </div>
                                                {user.role !== 'admin_platforme' && (
                                                    <>
                                                        <Link
                                                            href={buildRoute('profile.edit')}
                                                            className="flex items-center gap-2 rounded-lg px-3 py-2 text-sm text-slate-800 transition hover:bg-slate-200 dark:text-slate-200 dark:hover:bg-white/10"
                                                            onClick={() => setUserMenuOpen(false)}
                                                        >
                                                            <User className="size-4" />
                                                            <span>{t.layout.userMenu.profile}</span>
                                                        </Link>
                                                        {canViewModule('settings') && (
                                                            <Link
                                                                href={buildRoute('settings.index')}
                                                                className="flex items-center gap-2 rounded-lg px-3 py-2 text-sm text-slate-800 transition hover:bg-slate-200 dark:text-slate-200 dark:hover:bg-white/10"
                                                                onClick={() => setUserMenuOpen(false)}
                                                            >
                                                                <Settings className="size-4" />
                                                                <span>{t.layout.userMenu.settings}</span>
                                                            </Link>
                                                        )}
                                                        <Link
                                                            href={buildRoute('two-factor.index')}
                                                            className="flex items-center gap-2 rounded-lg px-3 py-2 text-sm text-slate-800 transition hover:bg-slate-200 dark:text-slate-200 dark:hover:bg-white/10"
                                                            onClick={() => setUserMenuOpen(false)}
                                                        >
                                                            <Shield className="size-4" />
                                                            <span>Authentification 2FA</span>
                                                        </Link>
                                                        <div className="my-1 border-t border-slate-300 dark:border-white/10"></div>
                                                    </>
                                                )}
                                                <Link
                                                    href={route('lock-screen.lock')}
                                                    method="post"
                                                    as="button"
                                                    className="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm text-amber-300 transition hover:bg-amber-300/10"
                                                    onClick={() => setUserMenuOpen(false)}
                                                >
                                                    <Lock className="size-4" />
                                                    <span>{t.layout.userMenu.lock}</span>
                                                </Link>
                                                <Link
                                                    href={route('logout')}
                                                    method="post"
                                                    as="button"
                                                    className="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm text-rose-200 transition hover:bg-rose-300/10"
                                                    onClick={() => {
                                                        setUserMenuOpen(false);
                                                        // La conversation IA survit à la navigation
                                                        // (sessionStorage) : elle ne doit pas survivre
                                                        // au départ de l'utilisateur.
                                                        clearAiChatSession();
                                                    }}
                                                >
                                                    <LogOut className="size-4" />
                                                    <span>{t.layout.userMenu.logout}</span>
                                                </Link>
                                            </>
                                        ) : (
                                            <Link
                                                href={route('login')}
                                                className="block rounded-lg px-3 py-2 text-sm text-slate-800 transition hover:bg-slate-200 dark:text-slate-200 dark:hover:bg-white/10"
                                                onClick={() => setUserMenuOpen(false)}
                                            >
                                                {t.layout.userMenu.login}
                                            </Link>
                                        )}
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>

                    {showExpiryBanner && (
                        <div className={`flex items-center justify-between gap-3 px-4 py-2.5 text-sm sm:px-6 lg:px-8 ${
                            daysUntilExpiry! <= 1
                                ? 'bg-rose-500/20 border-t border-rose-500/30 text-rose-300'
                                : 'bg-amber-400/15 border-t border-amber-400/25 text-amber-300'
                        }`}>
                            <div className="flex items-center gap-2">
                                <AlertTriangle className="size-4 shrink-0" />
                                <span className="font-medium">
                                    {daysUntilExpiry! <= 0
                                        ? t.layout.expiryBanner.expired
                                        : daysUntilExpiry === 1
                                        ? t.layout.expiryBanner.tomorrow
                                        : t.layout.expiryBanner.days(daysUntilExpiry!)}
                                </span>
                            </div>
                            <Link
                                href={buildRoute('billing.index')}
                                className={`shrink-0 rounded-lg px-3 py-1 text-xs font-semibold transition ${
                                    daysUntilExpiry! <= 1
                                        ? 'bg-rose-500/30 hover:bg-rose-500/50 text-rose-200'
                                        : 'bg-amber-400/20 hover:bg-amber-400/35 text-amber-200'
                                }`}
                            >
                                {t.layout.expiryBanner.renew}
                            </Link>
                        </div>
                    )}
                </header>

                {/* pb-24 : la place des boutons flottants (Avis, IA) — sans elle, ils couvraient
                    la dernière ligne des tableaux et le « Suivant » de la pagination. */}
                <main className="min-w-0 px-4 pt-6 pb-24 print:p-0 sm:px-6 lg:px-8">
                    <ReadOnlyAccountGuard />
                    {children}
                </main>
            </div>

            <div className="print:hidden">
                <ToastContainer />
                <OfflineBanner />
                {!isPlatformAdmin && (
                    <AiChatWidget
                        onLeft={hideSidebar}
                        codeUser={routeParams.code_user ?? ''}
                        hasAccess={subscription?.has_ai_assistant ?? false}
                    />
                )}
                {/* Pas à la caisse (hideSidebar) : il y cachait la remise du ticket. */}
                {!isPlatformAdmin && !hideSidebar && (
                    <>
                        {/*
                          * Bouton Avis : à GAUCHE du bouton IA, pas au-dessus. Empilé en
                          * bottom-24, il retombait dans le panneau de chat ouvert
                          * (bottom-20, h-96) juste à hauteur du champ de saisie, qu'il
                          * rendait inatteignable. right-20 dégage les 48px du bouton IA
                          * (right-6) et 8px d'écart. Icône seule, comme le bouton IA :
                          * avec son libellé, il recouvrait le contenu.
                          */}
                        <button
                            type="button"
                            onClick={() => setReviewOpen(true)}
                            title={t.nav.reviews}
                            aria-label={t.nav.reviews}
                            className="fixed bottom-6 right-20 z-40 rounded-full bg-amber-300 p-3 text-slate-950 shadow-lg transition hover:bg-amber-200"
                        >
                            <Star size={24} />
                        </button>
                        <ReviewModal show={reviewOpen} onClose={() => setReviewOpen(false)} review={myReview} />
                    </>
                )}
            </div>
        </div>
    );
}
