import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router, usePage } from '@inertiajs/react';
import { useRoute } from '@/utils/route';
import { useLocale } from '@/contexts/LocaleContext';
import {
    ArrowDownRight,
    ArrowUpRight,
    BarChart3,
    CreditCard,
    Download,
    Package,
    Percent,
    ShoppingCart,
    Store,
    TrendingUp,
    Users,
    Wallet,
} from 'lucide-react';
import { BarChart, Bar, XAxis, YAxis, Tooltip, Legend, ResponsiveContainer, CartesianGrid } from 'recharts';
import ProductImage from '@/Components/ProductImage';
import { useState } from 'react';
import { shopLabel } from '@/utils/shop';

interface KPI {
    value: number;
    growth?: number | null;
    previousValue?: number;
    margin?: number;
}

interface ChartItem {
    label: string;
    value: number;
}

interface TopProduct {
    id: number;
    name: string;
    sku: string;
    image: string | null;
    quantity: number;
    revenue: number;
}

interface CategorySales {
    name: string;
    revenue: number;
    percentage: number;
}

interface TopCustomer {
    id: number;
    name: string;
    email: string;
    phone: string;
    salesCount: number;
    totalSpent: number;
}

interface PaymentMethod {
    method: string;
    count: number;
    total: number;
    percentage: number;
}

interface ShopPerformance {
    id: number;
    name: string;
    city: string | null;
    salesCount: number;
    revenue: number;
}

interface ComparisonPoint {
    label: string;
    revenue1: number;
    revenue2: number;
    sales1: number;
    sales2: number;
}

interface ComparisonMetric {
    v1: number;
    v2: number;
    growth: number | null;
}

interface ComparisonData {
    mode: 'year' | 'month';
    label1: string;
    label2: string;
    chart: ComparisonPoint[];
    totals: {
        revenue: ComparisonMetric;
        sales: ComparisonMetric;
        profit: ComparisonMetric;
    };
}

interface AnalyticsProps {
    kpis: {
        revenue: KPI;
        salesCount: KPI;
        avgBasket: KPI;
        marginRate: KPI;
        newCustomers: KPI;
    };
    salesChart: ChartItem[];
    topProducts: TopProduct[];
    salesByCategory: CategorySales[];
    topCustomers: TopCustomer[];
    paymentMethods: PaymentMethod[];
    shopPerformance: ShopPerformance[];
    comparisonData: ComparisonData;
    currentPeriod: string;
    currencySymbol: string;
    activeShopId: number | null;
    firstYear: number;
}

// Periods array defined in component to use i18n context

function formatNumber(value: number): string {
    if (value >= 1000000) {
        return (value / 1000000).toFixed(1).replace('.', ',') + 'M';
    }
    if (value >= 1000) {
        return Math.round(value / 1000) + 'k';
    }
    return value.toLocaleString('fr-FR');
}

function formatCurrency(value: number, symbol: string): string {
    return formatNumber(value) + ' ' + symbol;
}

/** « — » sans période de comparaison (null côté serveur). */
const formatGrowth = (growth: number | null): string => (growth === null ? '—' : `${growth >= 0 ? '+' : ''}${growth}%`);
const growthColor = (growth: number | null): string =>
    growth === null ? 'text-slate-400' : growth >= 0 ? 'text-emerald-400' : 'text-red-400';

// Couleurs pour les graphiques
const chartColors = [
    'bg-amber-400',
    'bg-orange-400',
    'bg-rose-400',
    'bg-purple-400',
    'bg-blue-400',
    'bg-cyan-400',
    'bg-emerald-400',
    'bg-lime-400',
];

export default function Index({
    kpis,
    salesChart,
    topProducts,
    salesByCategory,
    topCustomers,
    paymentMethods,
    shopPerformance,
    comparisonData,
    currentPeriod,
    currencySymbol,
    firstYear,
}: AnalyticsProps) {
    const { t } = useLocale();
    const route = useRoute();
    // L'export reprend la période et la comparaison affichées, donc la query string de la
    // page. usePage().url plutôt que window.location : la page est aussi rendue en SSR.
    const pageUrl = usePage().url;
    const exportUrl = route('analytics.export', {}) + (pageUrl.includes('?') ? pageUrl.slice(pageUrl.indexOf('?')) : '');
    const [compareMode, setCompareMode] = useState<'year' | 'month'>(comparisonData.mode);
    const [year1, setYear1] = useState(parseInt(comparisonData.label1));
    const [year2, setYear2] = useState(parseInt(comparisonData.label2));

    const currentYear = new Date().getFullYear();
    const currentMonth = new Date().getMonth() + 1;
    // Month names for comparison selectors
    const monthNames = [
        'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin',
        'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'
    ];

    const monthOptions = monthNames.map((label, index) => ({
        value: index + 1,
        label,
    }));

    const [month1, setMonth1] = useState(currentMonth);
    const [monthYear1, setMonthYear1] = useState(currentYear);
    const [month2, setMonth2] = useState(currentMonth === 1 ? 12 : currentMonth - 1);
    const [monthYear2, setMonthYear2] = useState(currentMonth === 1 ? currentYear - 1 : currentYear);

    // Depuis la création du compte. Les années déjà choisies (l'an dernier par défaut) restent
    // dans la liste, sinon le sélecteur en afficherait une autre que celle comparée.
    const yearOptions = [...new Set([
        ...Array.from({ length: Math.max(1, currentYear - firstYear + 1) }, (_, i) => firstYear + i),
        year1, year2, monthYear1, monthYear2,
    ])].filter(Number.isFinite).sort((a, b) => a - b);

    const handlePeriodChange = (period: string) => {
        router.get(window.location.pathname, { period }, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const handleCompareChange = () => {
        const params: Record<string, any> = {
            period: currentPeriod,
            compare_mode: compareMode,
        };

        if (compareMode === 'year') {
            params.year1 = year1;
            params.year2 = year2;
        } else {
            params.month1 = month1;
            params.month_year1 = monthYear1;
            params.month2 = month2;
            params.month_year2 = monthYear2;
        }

        router.get(window.location.pathname, params, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    // Calculer le max pour le graphique
    const maxChartValue = Math.max(...salesChart.map(item => item.value), 1);

    // Periods array for selector
    const periods = [
        { value: 'today', label: t.analytics.periods.today },
        { value: 'week', label: t.analytics.periods.week },
        { value: 'month', label: t.analytics.periods.month },
        { value: 'quarter', label: t.analytics.periods.quarter },
        { value: 'year', label: t.analytics.periods.year },
    ];

    return (
        <AuthenticatedLayout
            header={<h1 className="text-xl font-semibold text-slate-900 dark:text-white">{t.analytics.title}</h1>}
        >
            <Head title={t.analytics.title} />

            <div className="space-y-6">
                {/* Sélecteur de période */}
                <div className="flex flex-wrap items-center gap-2">
                    {periods.map((period) => (
                        <button
                            key={period.value}
                            onClick={() => handlePeriodChange(period.value)}
                            className={`rounded-lg px-4 py-2 text-sm font-medium transition-all ${
                                currentPeriod === period.value
                                    ? 'bg-amber-300 text-slate-900'
                                    : 'border border-white/10 bg-white/5 text-slate-300 hover:bg-white/10'
                            }`}
                        >
                            {period.label}
                        </button>
                    ))}
                    {/* Téléchargement de fichier : un lien plein, pas une visite Inertia. */}
                    <a
                        href={exportUrl}
                        className="inline-flex items-center gap-2 rounded-lg border border-amber-300/40 px-4 py-2 text-sm font-medium text-amber-700 transition hover:bg-amber-300/10 dark:text-amber-300 sm:ml-auto"
                    >
                        <Download className="size-4" />
                        {t.analytics.export}
                    </a>
                </div>
                {/* KPIs */}
                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                    <KPICard
                        label={t.analytics.kpis.revenue}
                        value={formatCurrency(kpis.revenue.value, currencySymbol)}
                        growth={kpis.revenue.growth}
                        icon={Wallet}
                        color="amber"
                    />
                    <KPICard
                        label={t.analytics.kpis.salesCount}
                        value={kpis.salesCount.value.toString()}
                        growth={kpis.salesCount.growth}
                        icon={ShoppingCart}
                        color="emerald"
                    />
                    <KPICard
                        label={t.analytics.kpis.avgBasket}
                        value={formatCurrency(kpis.avgBasket.value, currencySymbol)}
                        growth={kpis.avgBasket.growth}
                        icon={TrendingUp}
                        color="blue"
                    />
                    <KPICard
                        label={t.analytics.kpis.marginRate}
                        value={`${kpis.marginRate.value}%`}
                        subValue={kpis.marginRate.margin ? formatCurrency(kpis.marginRate.margin, currencySymbol) : undefined}
                        icon={Percent}
                        color="purple"
                    />
                    <KPICard
                        label={t.analytics.kpis.newCustomers}
                        value={kpis.newCustomers.value.toString()}
                        icon={Users}
                        color="rose"
                    />
                </div>

                {/* Graphique des ventes */}
                <div className="rounded-2xl border border-gray-200 bg-white p-6 backdrop-blur-xl dark:border-white/10 dark:bg-white/5">
                    <div className="flex items-center gap-3 mb-6">
                        <div className="rounded-lg bg-amber-300/15 p-2">
                            <BarChart3 className="size-5 text-amber-300" />
                        </div>
                        <div>
                            <h2 className="text-lg font-semibold text-slate-900 dark:text-white">{t.analytics.sections.salesEvolution}</h2>
                            <p className="text-sm text-slate-500 dark:text-slate-400">
                                Total: {formatCurrency(salesChart.reduce((sum, item) => sum + item.value, 0), currencySymbol)}
                            </p>
                        </div>
                    </div>
                    
                    <div className="flex items-end gap-2 h-48">
                        {salesChart.map((item, index) => (
                            <div key={index} className="flex-1 flex flex-col items-center gap-2">
                                <div className="w-full flex items-end justify-center h-40 bg-slate-900/40 rounded-lg p-1">
                                    <div
                                        className="w-full max-w-[40px] rounded-md bg-gradient-to-t from-amber-400 to-orange-300 transition-all duration-300"
                                        style={{ height: `${Math.max((item.value / maxChartValue) * 100, 3)}%` }}
                                        title={formatCurrency(item.value, currencySymbol)}
                                    />
                                </div>
                                <span className="text-[10px] text-slate-400 truncate max-w-full">{item.label}</span>
                            </div>
                        ))}
                    </div>
                </div>

                {/* Section Comparaison */}
                <div className="space-y-4">
                    <div className="rounded-2xl border border-gray-200 bg-white p-6 backdrop-blur-xl dark:border-white/10 dark:bg-white/5">
                        <h2 className="text-lg font-semibold text-slate-900 dark:text-white mb-4">{t.analytics.sections.comparison}</h2>

                        {/* Contrôles */}
                        <div className="space-y-4 mb-6">
                            {/* Toggle Mode */}
                            <div className="flex gap-2">
                                <button
                                    onClick={() => { setCompareMode('year'); }}
                                    className={`px-4 py-2 rounded-lg text-sm font-medium transition-all ${
                                        compareMode === 'year'
                                            ? 'bg-amber-300 text-slate-900'
                                            : 'bg-white/10 text-slate-300 hover:bg-white/20'
                                    }`}
                                >
                                    {t.analytics.comparison.year}
                                </button>
                                <button
                                    onClick={() => { setCompareMode('month'); }}
                                    className={`px-4 py-2 rounded-lg text-sm font-medium transition-all ${
                                        compareMode === 'month'
                                            ? 'bg-amber-300 text-slate-900'
                                            : 'bg-white/10 text-slate-300 hover:bg-white/20'
                                    }`}
                                >
                                    {t.analytics.comparison.month}
                                </button>
                            </div>

                            {/* Sélecteurs */}
                            {compareMode === 'year' && (
                                <div className="flex gap-4 items-end">
                                    <div className="flex-1">
                                        <label className="block text-xs text-slate-500 dark:text-slate-400 mb-1">{t.analytics.comparison.year1Label}</label>
                                        <select
                                            value={year1}
                                            onChange={(e) => setYear1(parseInt(e.target.value))}
                                            className="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-slate-900 text-sm dark:border-white/15 dark:bg-slate-800 dark:text-white"
                                        >
                                            {yearOptions.map(year => (
                                                <option key={year} value={year}>{year}</option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="flex-1">
                                        <label className="block text-xs text-slate-500 dark:text-slate-400 mb-1">{t.analytics.comparison.year2Label}</label>
                                        <select
                                            value={year2}
                                            onChange={(e) => setYear2(parseInt(e.target.value))}
                                            className="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-slate-900 text-sm dark:border-white/15 dark:bg-slate-800 dark:text-white"
                                        >
                                            {yearOptions.map(year => (
                                                <option key={year} value={year}>{year}</option>
                                            ))}
                                        </select>
                                    </div>
                                    <button
                                        onClick={handleCompareChange}
                                        className="px-4 py-2 rounded-lg bg-amber-300 text-slate-900 text-sm font-medium hover:bg-amber-200 transition"
                                    >
                                        {t.analytics.comparison.compareButton}
                                    </button>
                                </div>
                            )}

                            {compareMode === 'month' && (
                                <div className="space-y-4">
                                    <div className="grid gap-4 sm:grid-cols-4">
                                        <div>
                                            <label className="block text-xs text-slate-500 dark:text-slate-400 mb-1">{t.analytics.comparison.month1Label}</label>
                                            <select
                                                value={month1}
                                                onChange={(e) => setMonth1(parseInt(e.target.value))}
                                                className="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-slate-900 text-sm dark:border-white/15 dark:bg-slate-800 dark:text-white"
                                            >
                                                {monthOptions.map(m => (
                                                    <option key={m.value} value={m.value}>{m.label}</option>
                                                ))}
                                            </select>
                                        </div>
                                        <div>
                                            <label className="block text-xs text-slate-500 dark:text-slate-400 mb-1">{t.analytics.comparison.year1Label}</label>
                                            <select
                                                value={monthYear1}
                                                onChange={(e) => setMonthYear1(parseInt(e.target.value))}
                                                className="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-slate-900 text-sm dark:border-white/15 dark:bg-slate-800 dark:text-white"
                                            >
                                                {yearOptions.map(year => (
                                                    <option key={year} value={year}>{year}</option>
                                                ))}
                                            </select>
                                        </div>
                                        <div>
                                            <label className="block text-xs text-slate-500 dark:text-slate-400 mb-1">{t.analytics.comparison.month2Label}</label>
                                            <select
                                                value={month2}
                                                onChange={(e) => setMonth2(parseInt(e.target.value))}
                                                className="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-slate-900 text-sm dark:border-white/15 dark:bg-slate-800 dark:text-white"
                                            >
                                                {monthOptions.map(m => (
                                                    <option key={m.value} value={m.value}>{m.label}</option>
                                                ))}
                                            </select>
                                        </div>
                                        <div>
                                            <label className="block text-xs text-slate-500 dark:text-slate-400 mb-1">{t.analytics.comparison.year2Label}</label>
                                            <select
                                                value={monthYear2}
                                                onChange={(e) => setMonthYear2(parseInt(e.target.value))}
                                                className="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-slate-900 text-sm dark:border-white/15 dark:bg-slate-800 dark:text-white"
                                            >
                                                {yearOptions.map(year => (
                                                    <option key={year} value={year}>{year}</option>
                                                ))}
                                            </select>
                                        </div>
                                    </div>
                                    <button
                                        onClick={handleCompareChange}
                                        className="px-4 py-2 rounded-lg bg-amber-300 text-slate-900 text-sm font-medium hover:bg-amber-200 transition"
                                    >
                                        {t.analytics.comparison.compareButton}
                                    </button>
                                </div>
                            )}
                        </div>

                        {/* Cartes métriques */}
                        <div className="grid gap-4 sm:grid-cols-3 mb-6">
                            {/* CA */}
                            <div className="rounded-lg border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-slate-900/50">
                                <p className="text-xs text-slate-500 dark:text-slate-400 mb-2">{t.analytics.comparison.revenueLabel}</p>
                                <div className="space-y-2">
                                    <div>
                                        <span className="text-xs text-slate-500">{comparisonData.label1}</span>
                                        <p className="text-lg font-bold text-amber-300">
                                            {formatCurrency(comparisonData.totals.revenue.v1, currencySymbol)}
                                        </p>
                                    </div>
                                    <div>
                                        <span className="text-xs text-slate-500">{comparisonData.label2}</span>
                                        <p className="text-lg font-bold text-slate-700 dark:text-slate-300">
                                            {formatCurrency(comparisonData.totals.revenue.v2, currencySymbol)}
                                        </p>
                                    </div>
                                    <div className={`text-sm font-semibold ${growthColor(comparisonData.totals.revenue.growth)}`}>
                                        {formatGrowth(comparisonData.totals.revenue.growth)}
                                    </div>
                                </div>
                            </div>

                            {/* Ventes */}
                            <div className="rounded-lg border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-slate-900/50">
                                <p className="text-xs text-slate-500 dark:text-slate-400 mb-2">{t.analytics.comparison.salesLabel}</p>
                                <div className="space-y-2">
                                    <div>
                                        <span className="text-xs text-slate-500">{comparisonData.label1}</span>
                                        <p className="text-lg font-bold text-amber-300">
                                            {comparisonData.totals.sales.v1}
                                        </p>
                                    </div>
                                    <div>
                                        <span className="text-xs text-slate-500">{comparisonData.label2}</span>
                                        <p className="text-lg font-bold text-slate-700 dark:text-slate-300">
                                            {comparisonData.totals.sales.v2}
                                        </p>
                                    </div>
                                    <div className={`text-sm font-semibold ${growthColor(comparisonData.totals.sales.growth)}`}>
                                        {formatGrowth(comparisonData.totals.sales.growth)}
                                    </div>
                                </div>
                            </div>

                            {/* Bénéfice */}
                            <div className="rounded-lg border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-slate-900/50">
                                <p className="text-xs text-slate-500 dark:text-slate-400 mb-2">{t.analytics.comparison.profitLabel}</p>
                                <div className="space-y-2">
                                    <div>
                                        <span className="text-xs text-slate-500">{comparisonData.label1}</span>
                                        <p className="text-lg font-bold text-amber-300">
                                            {formatCurrency(comparisonData.totals.profit.v1, currencySymbol)}
                                        </p>
                                    </div>
                                    <div>
                                        <span className="text-xs text-slate-500">{comparisonData.label2}</span>
                                        <p className="text-lg font-bold text-slate-700 dark:text-slate-300">
                                            {formatCurrency(comparisonData.totals.profit.v2, currencySymbol)}
                                        </p>
                                    </div>
                                    <div className={`text-sm font-semibold ${growthColor(comparisonData.totals.profit.growth)}`}>
                                        {formatGrowth(comparisonData.totals.profit.growth)}
                                    </div>
                                </div>
                            </div>
                        </div>

                        {/* Graphique recharts */}
                        <div className="mt-6">
                            <p className="text-sm text-slate-500 dark:text-slate-400 mb-4">{t.analytics.comparison.revenueLabel} {t.analytics.comparison.byMonthOrDay(compareMode)}</p>
                            <ResponsiveContainer width="100%" height={300}>
                                <BarChart data={comparisonData.chart} barGap={4} barSize={14}>
                                    <CartesianGrid strokeDasharray="3 3" stroke="#334155" />
                                    <XAxis
                                        dataKey="label"
                                        tick={{ fill: '#94a3b8', fontSize: 11 }}
                                    />
                                    <YAxis
                                        tickFormatter={formatNumber}
                                        tick={{ fill: '#94a3b8', fontSize: 11 }}
                                    />
                                    <Tooltip
                                        formatter={(value: number | undefined) => value ? formatCurrency(value, currencySymbol) : '-'}
                                        contentStyle={{
                                            background: '#1e293b',
                                            border: '1px solid #334155',
                                            borderRadius: 8,
                                        }}
                                        labelStyle={{ color: '#cbd5e1' }}
                                    />
                                    <Legend wrapperStyle={{ color: '#cbd5e1', fontSize: 12 }} />
                                    <Bar
                                        dataKey="revenue1"
                                        name={comparisonData.label1}
                                        fill="#fbbf24"
                                        radius={[4, 4, 0, 0]}
                                    />
                                    <Bar
                                        dataKey="revenue2"
                                        name={comparisonData.label2}
                                        fill="#60a5fa"
                                        radius={[4, 4, 0, 0]}
                                    />
                                </BarChart>
                            </ResponsiveContainer>
                        </div>
                    </div>
                </div>

                {/* Grille des analyses */}
                <div className="grid gap-6 lg:grid-cols-2">
                    {/* Top Produits */}
                    <div className="rounded-2xl border border-gray-200 bg-white p-6 backdrop-blur-xl dark:border-white/10 dark:bg-white/5">
                        <div className="flex items-center gap-3 mb-4">
                            <div className="rounded-lg bg-emerald-400/15 p-2">
                                <Package className="size-5 text-emerald-400" />
                            </div>
                            <h2 className="text-lg font-semibold text-slate-900 dark:text-white">{t.analytics.sections.topProducts}</h2>
                        </div>

                        {topProducts.length === 0 ? (
                            <p className="text-sm text-slate-500 dark:text-slate-400 text-center py-8">{t.analytics.noSales}</p>
                        ) : (
                            <div className="space-y-3">
                                {topProducts.map((product, index) => (
                                    <div key={product.id} className="flex items-center gap-3">
                                        <span className={`flex shrink-0 items-center justify-center size-6 rounded-full text-xs font-bold ${
                                            index < 3 ? 'bg-amber-400 text-slate-900' : 'bg-slate-700 text-slate-300'
                                        }`}>
                                            {index + 1}
                                        </span>
                                        <ProductImage src={product.image} name={product.name} thumbnailClass="size-9" />
                                        <div className="flex-1 min-w-0">
                                            <p className="text-sm font-medium text-slate-900 dark:text-white truncate">{product.name}</p>
                                            <p className="text-xs text-slate-500 dark:text-slate-400">{product.quantity} vendus</p>
                                        </div>
                                        <span className="text-sm font-semibold text-emerald-400 shrink-0">
                                            {formatCurrency(product.revenue, currencySymbol)}
                                        </span>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>

                    {/* Ventes par catégorie */}
                    <div className="rounded-2xl border border-gray-200 bg-white p-6 backdrop-blur-xl dark:border-white/10 dark:bg-white/5">
                        <div className="flex items-center gap-3 mb-4">
                            <div className="rounded-lg bg-purple-400/15 p-2">
                                <BarChart3 className="size-5 text-purple-400" />
                            </div>
                            <h2 className="text-lg font-semibold text-slate-900 dark:text-white">{t.analytics.sections.byCategory}</h2>
                        </div>

                        {salesByCategory.length === 0 ? (
                            <p className="text-sm text-slate-500 dark:text-slate-400 text-center py-8">{t.analytics.noSales}</p>
                        ) : (
                            <div className="space-y-3">
                                {salesByCategory.map((category, index) => (
                                    <div key={category.name} className="space-y-1">
                                        <div className="flex items-center justify-between">
                                            <span className="text-sm text-slate-900 dark:text-white">{category.name}</span>
                                            <span className="text-sm text-slate-500 dark:text-slate-400">
                                                {formatCurrency(category.revenue, currencySymbol)} ({category.percentage}%)
                                            </span>
                                        </div>
                                        <div className="h-2 bg-slate-800 rounded-full overflow-hidden">
                                            <div
                                                className={`h-full ${chartColors[index % chartColors.length]} transition-all duration-500`}
                                                style={{ width: `${category.percentage}%` }}
                                            />
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>

                    {/* Top Clients */}
                    <div className="rounded-2xl border border-gray-200 bg-white p-6 backdrop-blur-xl dark:border-white/10 dark:bg-white/5">
                        <div className="flex items-center gap-3 mb-4">
                            <div className="rounded-lg bg-blue-400/15 p-2">
                                <Users className="size-5 text-blue-400" />
                            </div>
                            <h2 className="text-lg font-semibold text-slate-900 dark:text-white">{t.analytics.sections.topCustomers}</h2>
                        </div>

                        {topCustomers.length === 0 ? (
                            <p className="text-sm text-slate-500 dark:text-slate-400 text-center py-8">{t.analytics.noCustomers}</p>
                        ) : (
                            <div className="space-y-3">
                                {topCustomers.slice(0, 5).map((customer, index) => (
                                    <div key={customer.id} className="flex items-center gap-3">
                                        <span className={`flex items-center justify-center size-6 rounded-full text-xs font-bold ${
                                            index < 3 ? 'bg-blue-400 text-slate-900' : 'bg-slate-700 text-slate-300'
                                        }`}>
                                            {index + 1}
                                        </span>
                                        <div className="flex-1 min-w-0">
                                            <p className="text-sm font-medium text-slate-900 dark:text-white truncate">{customer.name}</p>
                                            <p className="text-xs text-slate-500 dark:text-slate-400">{customer.salesCount} achats</p>
                                        </div>
                                        <span className="text-sm font-semibold text-blue-400">
                                            {formatCurrency(customer.totalSpent, currencySymbol)}
                                        </span>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>

                    {/* Méthodes de paiement */}
                    <div className="rounded-2xl border border-gray-200 bg-white p-6 backdrop-blur-xl dark:border-white/10 dark:bg-white/5">
                        <div className="flex items-center gap-3 mb-4">
                            <div className="rounded-lg bg-rose-400/15 p-2">
                                <CreditCard className="size-5 text-rose-400" />
                            </div>
                            <h2 className="text-lg font-semibold text-slate-900 dark:text-white">{t.analytics.sections.paymentMethods}</h2>
                        </div>

                        {paymentMethods.length === 0 ? (
                            <p className="text-sm text-slate-500 dark:text-slate-400 text-center py-8">{t.analytics.noSales}</p>
                        ) : (
                            <div className="space-y-3">
                                {paymentMethods.map((method, index) => (
                                    <div key={method.method} className="space-y-1">
                                        <div className="flex items-center justify-between">
                                            <span className="text-sm text-slate-900 dark:text-white">{method.method}</span>
                                            <span className="text-sm text-slate-500 dark:text-slate-400">
                                                {method.count} ({method.percentage}%)
                                            </span>
                                        </div>
                                        <div className="h-2 bg-slate-800 rounded-full overflow-hidden">
                                            <div
                                                className={`h-full ${chartColors[index % chartColors.length]} transition-all duration-500`}
                                                style={{ width: `${method.percentage}%` }}
                                            />
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>
                </div>

                {/* Performance par boutique */}
                {shopPerformance.length > 1 && (
                    <div className="rounded-2xl border border-gray-200 bg-white p-6 backdrop-blur-xl dark:border-white/10 dark:bg-white/5">
                        <div className="flex items-center gap-3 mb-4">
                            <div className="rounded-lg bg-cyan-400/15 p-2">
                                <Store className="size-5 text-cyan-400" />
                            </div>
                            <h2 className="text-lg font-semibold text-slate-900 dark:text-white">{t.analytics.sections.shopPerformance}</h2>
                        </div>
                        
                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            {shopPerformance.map((shop, index) => (
                                <div 
                                    key={shop.id}
                                    className="rounded-xl border border-white/10 bg-slate-900/50 p-4"
                                >
                                    <div className="flex items-center gap-2 mb-3">
                                        <span className={`flex items-center justify-center size-6 rounded-full text-xs font-bold ${
                                            index === 0 ? 'bg-amber-400 text-slate-900' : 'bg-slate-700 text-slate-300'
                                        }`}>
                                            {index + 1}
                                        </span>
                                        <h3 className="font-medium text-white truncate">{shopLabel(shop, shopPerformance)}</h3>
                                    </div>
                                    <div className="space-y-1">
                                        <div className="flex justify-between text-sm">
                                            <span className="text-slate-500 dark:text-slate-400">CA</span>
                                            <span className="font-semibold text-emerald-400">
                                                {formatCurrency(shop.revenue, currencySymbol)}
                                            </span>
                                        </div>
                                        <div className="flex justify-between text-sm">
                                            <span className="text-slate-500 dark:text-slate-400">Ventes</span>
                                            <span className="text-slate-900 dark:text-white">{shop.salesCount}</span>
                                        </div>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>
                )}
            </div>
        </AuthenticatedLayout>
    );
}

// Composant KPI Card
function KPICard({
    label,
    value,
    growth,
    subValue,
    icon: Icon,
    color,
}: {
    label: string;
    value: string;
    growth?: number | null;
    subValue?: string;
    icon: React.ElementType;
    color: 'amber' | 'emerald' | 'blue' | 'purple' | 'rose';
}) {
    const colorClasses = {
        amber: 'bg-amber-400/15 text-amber-400',
        emerald: 'bg-emerald-400/15 text-emerald-400',
        blue: 'bg-blue-400/15 text-blue-400',
        purple: 'bg-purple-400/15 text-purple-400',
        rose: 'bg-rose-400/15 text-rose-400',
    };

    return (
        <article className="rounded-2xl border border-white/10 bg-white/5 p-4 backdrop-blur-xl">
            <div className="flex items-start justify-between">
                <p className="text-xs text-slate-500 dark:text-slate-400">{label}</p>
                <div className={`rounded-lg p-2 ${colorClasses[color]}`}>
                    <Icon className="size-4" />
                </div>
            </div>
            <p className="mt-2 text-2xl font-bold text-slate-900 dark:text-white">{value}</p>
            {subValue && (
                <p className="mt-0.5 text-xs text-slate-500 dark:text-slate-400">{subValue}</p>
            )}
            {growth !== undefined && (
                <p className={`mt-1 inline-flex items-center gap-1 text-xs ${growthColor(growth)}`}>
                    {growth !== null && (growth >= 0 ? <ArrowUpRight className="size-3" /> : <ArrowDownRight className="size-3" />)}
                    {formatGrowth(growth)}
                </p>
            )}
        </article>
    );
}
