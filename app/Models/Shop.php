<?php

namespace App\Models;

use App\Support\Unit;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Shop extends Model
{
    use HasFactory;
    protected $fillable = [
        'user_id',
        'name',
        'slug',
        'description',
        'address',
        'city',
        'postal_code',
        'country',
        'phone',
        'email',
        'website',
        'logo',
        'tax_id',
        'currency',
        'locale',
        'default_tax_rate',
        'invoice_prefix',
        'invoice_footer',
        'receipt_width',
        'receipt_auto_print',
        'max_cashier_discount',
        'loyalty_enabled',
        'loyalty_earn_per',
        'loyalty_point_value',
        'loyalty_min_redeem',
        'is_active',
        'fne_enabled',
        'fne_environment',
        'fne_api_key',
        'fne_base_url',
        'fne_establishment',
        'fne_point_of_sale',
        'fne_zero_rate_code',
    ];

    /**
     * La clé FNE est celle de l'entreprise auprès de la DGI : elle signe des factures
     * fiscales en son nom. La boutique est sérialisée partout (factures, pages Inertia) —
     * sans ce masque, la clé déchiffrée partirait dans le HTML.
     */
    protected $hidden = [
        'fne_api_key',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'fne_enabled' => 'boolean',
        'fne_api_key' => 'encrypted',
        'fne_sticker_warning' => 'boolean',
        'receipt_width' => 'integer',
        'receipt_auto_print' => 'boolean',
        'max_cashier_discount' => 'decimal:2',
        'loyalty_enabled' => 'boolean',
        'loyalty_earn_per' => 'decimal:2',
        'loyalty_point_value' => 'decimal:2',
        'loyalty_min_redeem' => 'integer',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($shop) {
            if (empty($shop->slug)) {
                $shop->slug = Str::slug($shop->name);
            }
        });

        // Encaisser exige une session de caisse : une boutique neuve doit avoir sa caisse.
        static::created(function ($shop) {
            $shop->cashRegisters()->create(['name' => 'Caisse 1']);
        });
    }

    /**
     * La boutique dont les réglages font référence pour ce compte.
     *
     * Celle de rattachement de l'utilisateur d'abord : plusieurs boutiques peuvent
     * diverger, et celle où il travaille est la réponse qui a du sens. Sinon la dernière
     * créée. Null pour un compte tout neuf, qui n'a rien à hériter.
     */
    public static function settingsSourceFor(User $user): ?self
    {
        if ($user->shop_id && $source = static::find($user->shop_id)) {
            return $source;
        }

        return $user->accessibleShopsQuery()->orderByDesc('id')->first();
    }

    /**
     * La devise qu'une nouvelle boutique doit adopter.
     *
     * `shops.currency` vaut `MAD` par défaut en base : une boutique créée sans devise
     * explicite repartait sur le Maroc, quel que soit le pays du compte et quoi qu'ait
     * réglé son propriétaire. USD n'est le dernier recours que pour un compte tout neuf.
     */
    public static function defaultCurrencyFor(User $user): string
    {
        return static::settingsSourceFor($user)?->currency ?: 'USD';
    }

    /**
     * Les réglages d'entreprise qu'une nouvelle boutique reprend du compte.
     *
     * Ce sont ceux qui relèvent de la société, pas de l'établissement : la devise, le
     * régime de taxe, l'identifiant fiscal, les conventions de facturation. Le formulaire
     * de création n'en demande aucun — ils retombaient donc sur les défauts de la base, ou
     * restaient vides.
     *
     * Ce qui identifie l'établissement — nom, adresse, ville, téléphone — n'est
     * délibérément PAS repris : une succursale a les siens.
     *
     * Le logo non plus, et c'est un choix : les boutiques partageraient alors le même
     * fichier, or SettingsController supprime l'ancien fichier quand on en téléverse un
     * nouveau. La première boutique à changer de logo effacerait celui des autres.
     *
     * @return array<string, mixed> Réglages du compte, à compléter par ce que le
     *                              formulaire a réellement renseigné.
     */
    public static function inheritedSettingsFor(User $user): array
    {
        $source = static::settingsSourceFor($user);

        return [
            'currency' => $source?->currency ?: 'USD',
            'locale' => $source?->locale ?: 'fr',
            'default_tax_rate' => $source?->default_tax_rate,
            'tax_id' => $source?->tax_id,
            'invoice_prefix' => $source?->invoice_prefix,
            'invoice_footer' => $source?->invoice_footer,
            'website' => $source?->website,
        ];
    }

    /**
     * La langue des documents que cette boutique émet — mails et PDF.
     *
     * Distincte de `users.locale`, qui ne gouverne que l'interface : ce qu'un client reçoit
     * ne doit pas dépendre de la langue dans laquelle son fournisseur navigue.
     */
    public function documentLocale(): string
    {
        return $this->locale ?: 'fr';
    }

    /**
     * `country` est un nom localisé saisi à l'inscription, pas un code ISO : « Côte
     * d'Ivoire », « Côte-d'Ivoire » (i18n-iso-countries en français), « Ivory Coast »…
     * On compare donc des lettres nues.
     */
    public function isInCoteDIvoire(): bool
    {
        $letters = preg_replace('/[^a-z]/', '', strtolower(Str::ascii((string) $this->country)));

        return in_array($letters, ['cotedivoire', 'ivorycoast', 'ci', 'civ'], true);
    }

    /** Le nom du numéro fiscal sur les documents : le NCC en Côte d'Ivoire. */
    public function taxIdLabel(): string
    {
        return __($this->isInCoteDIvoire() ? 'documents.ncc' : 'documents.tax_id');
    }

    /**
     * La boutique fait certifier ses factures par la FNE.
     *
     * Le pays fait partie de la condition : une clé restée enregistrée après un changement
     * de pays ne doit pas continuer de consommer des stickers à la DGI.
     */
    public function fneActive(): bool
    {
        return $this->fne_enabled
            && filled($this->fne_api_key)
            && $this->isInCoteDIvoire();
    }

    /**
     * L'URL de test est publique et commune ; celle de production est transmise par la
     * DGI à chaque entreprise après validation de ses spécimens.
     */
    public function fneBaseUrl(): ?string
    {
        $url = $this->fne_environment === 'prod'
            ? $this->fne_base_url
            : config('services.fne.test_url');

        return $url ? rtrim($url, '/') : null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * Le stock de la boutique : nombre de produits, unités, valeur et alertes.
     *
     * @return array{products: int, stock_units: float, stock_value: float, low_stock: int}
     */
    public function stockStats(): array
    {
        return self::stockStatsFor([$this->id])[$this->id];
    }

    /**
     * La même chose pour plusieurs boutiques, en une requête.
     *
     * Une seule définition pour la fiche boutique et la vue « Mes boutiques » : seuls les
     * produits parents comptent, et unités comme valeur couvrent comptoir ET dépôts, au coût
     * du produit. C'est l'écriture SQL de Product::totalStock(), stockValue() et isLowStock(),
     * arrondis compris : charger chaque produit pour les additionner prenait plusieurs secondes
     * sur un gros catalogue. ShopStockStatsTest vérifie que les deux disent la même chose.
     *
     * @param  array<int, int>  $shopIds
     * @return array<int, array{products: int, stock_units: float, stock_value: float, low_stock: int}>
     */
    public static function stockStatsFor(array $shopIds): array
    {
        $depotStock = DB::table('depot_products')
            ->join('products', 'products.id', '=', 'depot_products.product_id')
            ->whereIn('products.shop_id', $shopIds)
            ->groupBy('depot_products.product_id')
            ->selectRaw('depot_products.product_id, SUM(depot_products.quantity) AS quantity');

        $units = 'ROUND(COALESCE(products.stock_quantity, 0) + COALESCE(depot_stock.quantity, 0), '.Unit::PRECISION.')';

        $rows = DB::table('products')
            ->leftJoinSub($depotStock, 'depot_stock', 'depot_stock.product_id', '=', 'products.id')
            ->whereIn('products.shop_id', $shopIds)
            ->whereNull('products.parent_id')
            ->groupBy('products.shop_id')
            ->selectRaw("products.shop_id, COUNT(*) AS products, SUM({$units}) AS stock_units,
                SUM(ROUND({$units} * COALESCE(products.average_cost, products.purchase_price, 0), 2)) AS stock_value,
                SUM(CASE WHEN products.track_stock AND products.stock_quantity <= products.min_stock_alert THEN 1 ELSE 0 END) AS low_stock")
            ->get()->keyBy('shop_id');

        $stats = [];
        foreach ($shopIds as $id) {
            $stats[$id] = [
                'products' => (int) ($rows[$id]->products ?? 0),
                'stock_units' => Unit::round((float) ($rows[$id]->stock_units ?? 0)),
                'stock_value' => round((float) ($rows[$id]->stock_value ?? 0), 2),
                'low_stock' => (int) ($rows[$id]->low_stock ?? 0),
            ];
        }

        return $stats;
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function cashRegisters(): HasMany
    {
        return $this->hasMany(CashRegister::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }
}
