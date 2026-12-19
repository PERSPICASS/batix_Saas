<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Un filtre illisible dans l'adresse (`date_from=abc`, `product_id=abc`) est ignoré, comme
 * s'il était absent : Postgres refuse ces valeurs et la page répondait par une erreur 500.
 * Un filtre vide aussi (`period=`) : présent mais nul, il écartait la valeur par défaut.
 *
 * Placé ici et non dans chaque contrôleur, pour que la prochaine liste en profite aussi.
 * Les paramètres inconnus ne sont pas touchés (retours de paiement, liens signés).
 */
class DropInvalidFilters
{
    private const IDS = [
        'shop_id', 'product_id', 'category_id', 'subcategory_id', 'user_id', 'supplier_id', 'customer_id',
        'plan_id', 'invoice_id', 'preorder_id', 'depot_id', 'from_shop_id', 'to_shop_id',
    ];

    private const DATES = ['date_from', 'date_to', 'start_date', 'end_date', 'date'];

    private const YEARS = ['year', 'year1', 'year2', 'month_year1', 'month_year2'];

    private const MONTHS = ['month', 'month1', 'month2'];

    private const WORDS = ['search', 'status', 'type', 'sort', 'period', 'category', 'payment_method', 'action', 'subject_type', 'page', 'credit_only'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET')) {
            // Un export valide ses dates lui-même : mieux vaut un refus qu'un fichier sans filtre.
            $export = str_contains($request->path(), 'export');

            foreach ($request->query->all() as $key => $value) {
                if ($export && in_array($key, self::DATES, true)) {
                    continue;
                }
                if (! $this->valid((string) $key, $value)) {
                    $request->query->remove($key);
                }
            }
        }

        return $next($request);
    }

    private function valid(string $key, mixed $value): bool
    {
        return match (true) {
            in_array($key, self::IDS, true) => $this->between($value, 1, PHP_INT_MAX),
            in_array($key, self::YEARS, true) => $this->between($value, 2000, 2100),
            in_array($key, self::MONTHS, true) => $this->between($value, 1, 12),
            in_array($key, self::DATES, true) => $this->isDate($value),
            // Une liste (`search[]=`), un octet nul ou un texte mal encodé.
            in_array($key, self::WORDS, true) => is_string($value) && ! str_contains($value, "\0") && mb_check_encoding($value, 'UTF-8'),
            default => true,
        };
    }

    private function between(mixed $value, int $min, int $max): bool
    {
        return is_scalar($value)
            && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]) !== false;
    }

    private function isDate(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1
            && (int) $m[1] >= 1900
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
