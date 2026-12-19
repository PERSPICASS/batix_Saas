<?php

use App\Models\Shop;

if (!function_exists('get_shop_settings')) {
    /**
     * Get the current shop settings for the authenticated user
     */
    function get_shop_settings(): ?Shop
    {
        $user = auth()->user();
        
        if (!$user) {
            return null;
        }

        // Utiliser accessibleShopsQuery pour tous les rôles
        return $user->accessibleShopsQuery()->first();
    }
}

if (!function_exists('format_currency')) {
    /**
     * Format a number as currency using shop settings
     */
    function format_currency(float $amount, ?string $currency = null): string
    {
        $currencyCode = $currency ?? get_shop_settings()?->currency ?? 'USD';

        return format_amount($amount) . ' ' . get_currency_symbol($currencyCode);
    }
}

if (!function_exists('format_amount')) {
    /**
     * Un montant sans sa devise : « 24 350 », décimales seulement s'il y en a (« 24 350,50 »).
     * Le pendant de formatAmount() dans resources/js/utils/money.ts.
     */
    function format_amount(float|int|string|null $amount): string
    {
        $value = round((float) $amount, 2) + 0.0;

        return number_format($value, fmod($value, 1.0) === 0.0 ? 0 : 2, ',', ' ');
    }
}

if (!function_exists('calculate_tax')) {
    /**
     * Calculate tax amount for a given price
     */
    function calculate_tax(float $price, ?float $taxRate = null): float
    {
        $shop = get_shop_settings();
        $rate = $taxRate ?? $shop?->default_tax_rate ?? 0;
        
        return $price * ($rate / 100);
    }
}

if (!function_exists('price_with_tax')) {
    /**
     * Calculate price including tax
     */
    function price_with_tax(float $price, ?float $taxRate = null): float
    {
        return $price + calculate_tax($price, $taxRate);
    }
}

if (!function_exists('get_currency_symbol')) {
    /**
     * Get currency symbol for shop
     */
    function get_currency_symbol(?string $currency = null): string
    {
        $currencyCode = $currency ?? get_shop_settings()?->currency ?? 'USD';
        
        $symbols = [
            'USD' => '$',
            'EUR' => '€',
            'XOF' => 'FCFA',
            'XAF' => 'FCFA',
            'GBP' => '£',
            'MAD' => 'DH',
            'TND' => 'DT',
        ];

        return $symbols[$currencyCode] ?? $currencyCode;
    }
}

if (!function_exists('get_active_shop')) {
    /**
     * Get the currently active shop from session
     */
    function get_active_shop(): ?Shop
    {
        $shopId = session('active_shop_id');
        
        if (!$shopId || !auth()->check()) {
            return null;
        }
        
        return auth()->user()->accessibleShopsQuery()->where('id', $shopId)->first();
    }
}

if (!function_exists('get_active_shop_id')) {
    /**
     * Get the currently active shop ID from session
     */
    function get_active_shop_id(): ?int
    {
        return session('active_shop_id');
    }
}
