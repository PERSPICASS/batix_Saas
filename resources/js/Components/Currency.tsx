import { usePage } from '@inertiajs/react';
import { PageProps } from '@/types';
import { formatMoney } from '@/utils/money';

interface CurrencyProps {
    amount: number;
    className?: string;
}

export default function Currency({ amount, className = '' }: CurrencyProps) {
    const { shopSettings } = usePage<PageProps>().props;

    return <span className={className}>{formatMoney(amount, shopSettings?.currency || 'USD')}</span>;
}

// Hook personnalisé pour accéder aux paramètres de la boutique
export function useShopSettings() {
    const { shopSettings } = usePage<PageProps>().props;
    
    return {
        currency: shopSettings?.currency || 'USD',
        currencySymbol: shopSettings?.currency_symbol || '$',
        defaultTaxRate: shopSettings?.default_tax_rate || 0,
        invoicePrefix: shopSettings?.invoice_prefix || 'INV',
        
        formatCurrency: (amount: number): string => formatMoney(amount, shopSettings?.currency || 'USD'),

        calculateTax: (price: number, customRate?: number): number => {
            const rate = customRate ?? shopSettings?.default_tax_rate ?? 0;
            return price * (rate / 100);
        },

        priceWithTax: (price: number, customRate?: number): number => {
            const rate = customRate ?? shopSettings?.default_tax_rate ?? 0;
            return price + (price * (rate / 100));
        },
    };
}
