<?php

use App\Http\Controllers\CashRegisterController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\ApiTokenController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\PlatformAdminController;
use App\Http\Controllers\ProductAttributeController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductVariationController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicDocumentController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\OfflineSaleSyncController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\StockMovementController;
use App\Http\Controllers\StockTransferController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\ShopsOverviewController;
use App\Http\Controllers\SubcategoryController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\CreditController;
use App\Http\Controllers\CreditNoteController;
use App\Http\Controllers\SubscriptionPlanController;
use App\Http\Controllers\DepotController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\JekoController;
use App\Http\Controllers\PawaPayController;
use App\Http\Controllers\PlatformSettingsController;
use App\Http\Controllers\WelcomeController;
use App\Http\Controllers\SitePageController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\BlogAdminController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\ReturnsController;
use App\Http\Controllers\ReturnedInventoryController;
use App\Http\Controllers\AiChatController;
use App\Http\Controllers\LemonSqueezyController;
use App\Http\Controllers\ChariowController;
use App\Http\Controllers\MonerooController;
use App\Http\Controllers\PaddleController;
use App\Http\Controllers\FixedCostController;
use App\Http\Controllers\QuoteController;
use App\Http\Controllers\PreorderController;
use App\Http\Controllers\RecurringInvoiceController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\TwoFactorController;
use App\Http\Controllers\ProductArticleController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// ── Site public bilingue : FR par défaut (noms de route classiques),
// EN sous le préfixe /en (noms de route préfixés `en.`). Chaque groupe force
// la locale applicative via le middleware `setlocale` pour que Inertia
// partage la bonne langue (voir HandleInertiaRequests) indépendamment de
// tout état client. ──────────────────────────────────────────────────────
Route::middleware('setlocale:fr')->group(function () {
    Route::get('/', [WelcomeController::class, 'index'])->name('welcome');
    Route::get('/blog', [BlogController::class, 'index'])->name('blog.index');
    Route::get('/blog/{slug}', [BlogController::class, 'show'])->name('blog.show');
    Route::get('/fonctionnalites', [SitePageController::class, 'features'])->name('features.index');
    Route::get('/fonctionnalites/{slug}', [SitePageController::class, 'featureShow'])->name('features.show');
    Route::get('/tarifs', [SitePageController::class, 'pricing'])->name('pricing');
    // /clients retirée : la page reposait entièrement sur des témoignages fictifs.
    // À rouvrir avec de vrais avis clients, pas avant.
    Route::get('/ressources', [SitePageController::class, 'resources'])->name('resources');
    Route::get('/a-propos', [SitePageController::class, 'about'])->name('about');
    Route::get('/contact', [SitePageController::class, 'contactShow'])->name('contact.show');
    Route::get('/politiques/{type}', [SitePageController::class, 'policy'])->name('policies.show')->where('type', 'terms|privacy|refund');
    Route::get('/securite', [SitePageController::class, 'security'])->name('security');
    Route::get('/sous-traitants', [SitePageController::class, 'subprocessors'])->name('subprocessors');
    Route::get('/fiabilite', [SitePageController::class, 'reliability'])->name('reliability');
});

Route::prefix('en')->name('en.')->middleware('setlocale:en')->group(function () {
    Route::get('/', [WelcomeController::class, 'index'])->name('welcome');
    Route::get('/blog', [BlogController::class, 'index'])->name('blog.index');
    Route::get('/blog/{slug}', [BlogController::class, 'show'])->name('blog.show');
    Route::get('/features', [SitePageController::class, 'features'])->name('features.index');
    Route::get('/features/{slug}', [SitePageController::class, 'featureShow'])->name('features.show');
    Route::get('/pricing', [SitePageController::class, 'pricing'])->name('pricing');
    // /en/customers retirée — voir la note sur /clients plus haut.
    Route::get('/resources', [SitePageController::class, 'resources'])->name('resources');
    Route::get('/about', [SitePageController::class, 'about'])->name('about');
    Route::get('/contact', [SitePageController::class, 'contactShow'])->name('contact.show');
    Route::get('/policies/{type}', [SitePageController::class, 'policy'])->name('policies.show')->where('type', 'terms|privacy|refund');
    Route::get('/security', [SitePageController::class, 'security'])->name('security');
    Route::get('/subprocessors', [SitePageController::class, 'subprocessors'])->name('subprocessors');
    Route::get('/reliability', [SitePageController::class, 'reliability'])->name('reliability');
});

Route::post('/contact', [ContactController::class, 'send'])->name('contact.send');
Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');

// ── Pièces commerciales partagées par lien signé ─────────────────────────
// Hors authentification : le client d'une quincaillerie n'a pas de compte, et c'est
// précisément lui le destinataire. La signature scelle l'URL entière avec la clé de
// l'application, donc rien n'est devinable ni énumérable, et un lien ne donne accès qu'à
// la seule pièce partagée. Le throttle borne le balayage d'un attaquant qui tenterait des
// signatures au hasard.
// `signed:relative` et non `signed` : la signature ne couvre que le chemin et la
// requête. Voir DocumentLink — l'application ne voit pas le HTTPS derrière le proxy, donc
// une signature absolue ne pouvait jamais être vérifiée.
Route::middleware(['signed:relative', 'throttle:60,1'])->group(function () {
    Route::get('/d/ticket/{sale}', [PublicDocumentController::class, 'ticket'])->name('public.ticket');
    Route::get('/d/facture/{invoice}', [PublicDocumentController::class, 'invoice'])->name('public.invoice');
    Route::get('/d/devis/{quote}', [PublicDocumentController::class, 'quote'])->name('public.quote');
});

// Désinscription en un clic des relances de fin d'essai (lien dans TrialFollowupMail).
// Signée, même raison : sans signature, n'importe qui désinscrirait n'importe quel compte.
Route::get('/relances-essai/desinscription/{user}', \App\Http\Controllers\TrialFollowupUnsubscribeController::class)
    ->middleware(['signed:relative', 'throttle:20,1'])
    ->name('trial-followups.unsubscribe');

// Désinscription en un clic du résumé quotidien des alertes (lien dans DailyAlertsMail).
Route::get('/alertes/desinscription/{user}', \App\Http\Controllers\AlertsUnsubscribeController::class)
    ->middleware(['signed:relative', 'throttle:20,1'])
    ->name('alerts.unsubscribe');

// ── Écran client de la caisse ────────────────────────────────────────────
// Hors authentification : c'est une tablette tournée vers le client. Le code court lié à
// la session de caisse fait office de clé ; le throttle borne qui tenterait d'en deviner.
Route::get('/ecran', [\App\Http\Controllers\CustomerDisplayController::class, 'show'])->name('customer-display.index');
Route::get('/ecran/{code}', [\App\Http\Controllers\CustomerDisplayController::class, 'show'])
    ->where('code', '[A-Za-z0-9]{6}')->name('customer-display.show');
Route::get('/ecran/{code}/etat', [\App\Http\Controllers\CustomerDisplayController::class, 'state'])
    ->where('code', '[A-Za-z0-9]{6}')->middleware('throttle:90,1')->name('customer-display.state');

// Route publique pour voir les plans
Route::get('/plans', [SubscriptionPlanController::class, 'publicIndex'])->name('plans.index');

// Routes paiement manuel (auth + 2FA requis si activé)
Route::middleware(['auth', \App\Http\Middleware\CheckTwoFactorAuthentication::class])->group(function () {
    Route::get('/plans/{plan}/checkout', [PaymentController::class, 'checkout'])->name('payment.checkout');
    Route::post('/plans/{plan}/process', [PaymentController::class, 'process'])->name('payment.process');
    Route::get('/payment/confirmation/{planSlug}', [PaymentController::class, 'confirmation'])->name('payment.confirmation');
});

/*
|--------------------------------------------------------------------------
| Prestataires de paiement en attente d'accès
|--------------------------------------------------------------------------
|
| Paddle et Chariow sont actifs en production (voir plus bas). PawaPay, Jèko et
| LemonSqueezy sont intégrés et fonctionnels côté code, mais leurs routes
| restent commentées tant que nous n'avons pas les identifiants marchands.
| Leurs contrôleurs, services et modèles sont conservés intacts.
|
| Moneroo est à part : ses routes restent déclarées mais répondent 503 tant que
| MONEROO_ENABLED est à false, et plus aucun écran n'y mène. Il exige un compte
| chez un agrégateur que nous n'avons pas ; Chariow tient le Mobile Money d'ici là.
|
| Pour réactiver un prestataire :
|   1. renseigner ses clés dans .env (voir config/services.php) ;
|   2. décommenter son bloc de routes ci-dessous ;
|   3. décommenter son bloc dans Pages/Payment/Checkout.tsx (`{false && ...}`) ;
|   4. décommenter son test dans tests/Feature/Payment/WebhookRoutesTest.php.
|
| L'étape 4 n'est pas optionnelle : ce test garde une régression CSRF réelle,
| et un `assertNotEquals(419)` sur une route absente passe sans rien vérifier.
|
*/

// Routes PawaPay (webhook public, autres avec auth)
// Route::post('/pawapay/webhook', [PawaPayController::class, 'webhook'])
//     ->name('pawapay.webhook')
//     ->middleware('throttle:60,1')
//     ->withoutMiddleware(['web']); // stateless webhook
//
// Route::middleware(['auth', \App\Http\Middleware\CheckTwoFactorAuthentication::class])->group(function () {
//     Route::post('/pawapay/initiate/{plan}', [PawaPayController::class, 'initiate'])->name('pawapay.initiate');
//     Route::get('/pawapay/status/{depositId}', [PawaPayController::class, 'pollStatus'])->name('pawapay.status');
//     Route::post('/pawapay/simulate/{depositId}', [PawaPayController::class, 'simulate'])->name('pawapay.simulate');
// });

// Routes Jèko (webhook public, success/error public redirects, initiate with auth)
// Route::post('/jeko/webhook', [JekoController::class, 'webhook'])
//     ->name('jeko.webhook')
//     ->middleware('throttle:60,1')
//     ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]); // public webhook, no CSRF
//
// Route::get('/jeko/success', [JekoController::class, 'success'])->name('jeko.success');
// Route::get('/jeko/error', [JekoController::class, 'error'])->name('jeko.error');
//
// Route::middleware(['auth', \App\Http\Middleware\CheckTwoFactorAuthentication::class])->group(function () {
//     Route::post('/jeko/initiate/{plan}', [JekoController::class, 'initiate'])->name('jeko.initiate');
// });

// Routes LemonSqueezy (webhook public, checkout with auth)
// Route::post('/lemonsqueezy/webhook', [LemonSqueezyController::class, 'webhook'])
//     ->name('lemonsqueezy.webhook')
//     ->middleware('throttle:60,1')
//     ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]); // public webhook
//
// Route::middleware(['auth', \App\Http\Middleware\CheckTwoFactorAuthentication::class])->group(function () {
//     Route::post('/lemonsqueezy/checkout/{plan}', [LemonSqueezyController::class, 'checkout'])->name('lemonsqueezy.checkout');
// });

// Route admin pour synchroniser les produits LemonSqueezy
// Route::middleware(['auth', 'platform.admin', \App\Http\Middleware\CheckTwoFactorAuthentication::class])->prefix('platform-admin')->group(function () {
//     Route::post('/lemonsqueezy/sync-products', [LemonSqueezyController::class, 'syncProducts'])->name('platform.lemonsqueezy.sync');
// });

// Routes Chariow (webhook public — signature HMAC vérifiée dans le contrôleur)
Route::post('/chariow/webhook', [ChariowController::class, 'webhook'])
    ->name('chariow.webhook')
    ->middleware('throttle:120,1')
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]); // public webhook

Route::middleware(['auth', \App\Http\Middleware\CheckTwoFactorAuthentication::class])->group(function () {
    Route::post('/chariow/initiate/{plan}', [ChariowController::class, 'initiate'])
        ->name('chariow.initiate')
        ->middleware('throttle:10,1');
    Route::get('/chariow/return', [ChariowController::class, 'return'])->name('chariow.return');
});

// Routes Moneroo — en sommeil derrière MONEROO_ENABLED (voir l'en-tête ci-dessus)
Route::post('/moneroo/webhook', [MonerooController::class, 'webhook'])
    ->name('moneroo.webhook')
    ->middleware('throttle:120,1')
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]); // public webhook

Route::middleware(['auth', \App\Http\Middleware\CheckTwoFactorAuthentication::class])->group(function () {
    Route::post('/moneroo/initiate/{plan}', [MonerooController::class, 'initiate'])
        ->name('moneroo.initiate')
        ->middleware('throttle:10,1');
    Route::get('/moneroo/return', [MonerooController::class, 'handleReturn'])->name('moneroo.return');
});

// Routes Paddle (webhook public, checkout with auth)
Route::post('/paddle/webhook', [PaddleController::class, 'webhook'])
    ->name('paddle.webhook')
    ->middleware(['throttle:60,1', \Laravel\Paddle\Http\Middleware\VerifyWebhookSignature::class])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]); // public webhook

Route::middleware(['auth', \App\Http\Middleware\CheckTwoFactorAuthentication::class])->group(function () {
    Route::post('/paddle/checkout/{plan:slug}', [PaddleController::class, 'checkout'])->name('paddle.checkout');
    Route::get('/paddle/checkout', fn() => Inertia::render('Payment/PaddlePay'))->name('paddle.pay');
});

// 2FA Routes (auth only, no 2FA check needed)
Route::middleware(['auth'])->group(function () {
    Route::get('/two-factor', [TwoFactorController::class, 'index'])->name('two-factor.index');
    Route::get('/two-factor/verify', [TwoFactorController::class, 'showVerification'])->name('two-factor.verify.get');
    Route::post('/two-factor/generate-secret', [TwoFactorController::class, 'generateSecret'])->name('two-factor.generate');
    Route::post('/two-factor/verify', [TwoFactorController::class, 'verify'])->middleware('throttle:6,1')->name('two-factor.verify');
    Route::post('/two-factor/disable', [TwoFactorController::class, 'disable'])->middleware('throttle:6,1')->name('two-factor.disable');
    Route::post('/two-factor/check-code', [TwoFactorController::class, 'checkCode'])->middleware('throttle:6,1')->name('two-factor.check');
});

Route::get('/paddle/success', [PaddleController::class, 'success'])->name('paddle.success');
Route::get('/paddle/cancel', [PaddleController::class, 'cancel'])->name('paddle.cancel');

// Routes publiques pour les invitations (avant auth)
Route::get('/invitation/{token}', [InvitationController::class, 'show'])->name('invitation.show')->middleware('throttle:30,1');
Route::post('/invitation/{token}', [InvitationController::class, 'accept'])->name('invitation.accept')->middleware('throttle:10,1');

// Routes admin plateforme (accès réservé aux admin_platforme)
Route::middleware(['auth', 'platform.admin', \App\Http\Middleware\CheckTwoFactorAuthentication::class])->prefix('platform-admin')->group(function () {
    Route::get('/dashboard', [PlatformAdminController::class, 'index'])->name('platform.dashboard');
    Route::get('/accounts', [PlatformAdminController::class, 'accounts'])->name('platform.accounts');
    Route::get('/accounts/{user}', [PlatformAdminController::class, 'accountShow'])->name('platform.accounts.show');
    Route::post('/accounts/{user}/toggle', [PlatformAdminController::class, 'toggleAccountStatus'])->name('platform.accounts.toggle');
    Route::post('/accounts/{user}/toggle-demo', [PlatformAdminController::class, 'toggleDemo'])->name('platform.accounts.toggle-demo');
    Route::get('/shops', [PlatformAdminController::class, 'shops'])->name('platform.shops');
    Route::post('/shops/{shop}/toggle', [PlatformAdminController::class, 'toggleShopStatus'])->name('platform.shops.toggle');
    Route::get('/shops/{shop}/products', [PlatformAdminController::class, 'shopProducts'])->name('platform.shops.products');
    
    // Subscription Plans Management
    Route::resource('subscriptions', SubscriptionPlanController::class)->parameters([
        'subscriptions' => 'plan'
    ])->names([
        'index' => 'platform.subscriptions.index',
        'create' => 'platform.subscriptions.create',
        'store' => 'platform.subscriptions.store',
        'edit' => 'platform.subscriptions.edit',
        'update' => 'platform.subscriptions.update',
        'destroy' => 'platform.subscriptions.destroy',
    ]);
    Route::post('/subscriptions/{plan}/toggle', [SubscriptionPlanController::class, 'toggleStatus'])->name('platform.subscriptions.toggle');
    
    // Active Subscriptions Management
    Route::get('/active-subscriptions', [PlatformAdminController::class, 'subscriptions'])->name('platform.active-subscriptions');
    Route::post('/active-subscriptions/{subscription}/cancel', [PlatformAdminController::class, 'cancelSubscription'])->name('platform.active-subscriptions.cancel');
    Route::post('/active-subscriptions/{subscription}/renew', [PlatformAdminController::class, 'renewSubscription'])->name('platform.active-subscriptions.renew');
    Route::post('/active-subscriptions/{subscription}/amount', [PlatformAdminController::class, 'updateSubscriptionAmount'])->name('platform.active-subscriptions.amount');
    Route::post('/active-subscriptions/{subscription}/update-dates', [PlatformAdminController::class, 'updateSubscriptionDates'])->name('platform.active-subscriptions.update-dates');
    Route::post('/active-subscriptions/{subscription}/activate', [PlatformAdminController::class, 'activateSubscription'])->name('platform.active-subscriptions.activate');

    // Paramètres plateforme
    Route::get('/settings', [PlatformSettingsController::class, 'index'])->name('platform.settings');
    Route::patch('/settings', [PlatformSettingsController::class, 'update'])->name('platform.settings.update');

    // MRR Dashboard
    Route::get('/mrr', [PlatformAdminController::class, 'mrrDashboard'])->name('platform.mrr');

    // Blog Management
    Route::get('/blog', [BlogAdminController::class, 'index'])->name('platform.blog.index');
    Route::get('/blog/create', [BlogAdminController::class, 'create'])->name('platform.blog.create');
    Route::post('/blog', [BlogAdminController::class, 'store'])->name('platform.blog.store');
    Route::get('/blog/{post}/edit', [BlogAdminController::class, 'edit'])->name('platform.blog.edit');
    Route::put('/blog/{post}', [BlogAdminController::class, 'update'])->name('platform.blog.update');
    Route::delete('/blog/{post}', [BlogAdminController::class, 'destroy'])->name('platform.blog.destroy');
    Route::post('/blog/{post}/toggle', [BlogAdminController::class, 'togglePublished'])->name('platform.blog.toggle');

    // Reviews moderation
    Route::get('/reviews', [\App\Http\Controllers\PlatformReviewController::class, 'index'])->name('platform.reviews.index');
    Route::post('/reviews/{review}/approve', [\App\Http\Controllers\PlatformReviewController::class, 'approve'])->name('platform.reviews.approve');
    Route::post('/reviews/{review}/reject', [\App\Http\Controllers\PlatformReviewController::class, 'reject'])->name('platform.reviews.reject');
    Route::delete('/reviews/{review}', [\App\Http\Controllers\PlatformReviewController::class, 'destroy'])->name('platform.reviews.destroy');

    // Fixed Costs Management
    Route::get('/fixed-costs', [FixedCostController::class, 'index'])->name('platform.fixed-costs.index');
    Route::get('/fixed-costs/create', [FixedCostController::class, 'create'])->name('platform.fixed-costs.create');
    Route::post('/fixed-costs', [FixedCostController::class, 'store'])->name('platform.fixed-costs.store');
    Route::get('/fixed-costs/{cost}/edit', [FixedCostController::class, 'edit'])->name('platform.fixed-costs.edit');
    Route::put('/fixed-costs/{cost}', [FixedCostController::class, 'update'])->name('platform.fixed-costs.update');
    Route::delete('/fixed-costs/{cost}', [FixedCostController::class, 'destroy'])->name('platform.fixed-costs.destroy');
});

// Routes avec préfixe code_user (pour tout le compte)
Route::prefix('{code_user}')
    ->middleware(['auth', 'verified:verification.code.show', \App\Http\Middleware\ValidateAccountAccess::class, \App\Http\Middleware\CheckTwoFactorAuthentication::class, \App\Http\Middleware\EnforceSubscriptionReadOnly::class])
    ->group(function () {
        
    // « batixpro.com/CODE » tapé à la main. Contraint au format des codes : un mot quelconque
    // à la racine doit rester une page introuvable.
    Route::get('/', fn (string $code_user) => redirect()->route('dashboard', ['code_user' => $code_user]))
        ->where('code_user', '[A-Z0-9]{10}');

    // Dashboard
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Avis client (noter le SaaS) — soumis via le bouton flottant / modal
    Route::post('/avis', [\App\Http\Controllers\ReviewController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('reviews.store');

    // Routes pour les boutiques (avec vérification des limites d'abonnement)
    Route::post('boutiques', [ShopController::class, 'store'])
        ->name('shops.store')
        ->middleware(['subscription.limits:shop', 'permission:shops,create']);
    Route::get('boutiques', [ShopController::class, 'index'])->name('shops.index')->middleware('permission:shops,view');
    // Toutes les boutiques côte à côte, avec leurs chiffres (propriétaire du compte seulement).
    Route::get('mes-boutiques', [ShopsOverviewController::class, 'index'])->name('shops.overview');
    Route::get('mes-boutiques/export', [ShopsOverviewController::class, 'export'])->name('shops.overview.export');
    Route::get('mes-boutiques/{shop}', [ShopsOverviewController::class, 'show'])->whereNumber('shop')->name('shops.overview.show');
    Route::get('mes-boutiques/{shop}/pdf', [ShopsOverviewController::class, 'pdf'])->whereNumber('shop')->name('shops.overview.pdf');
    // Copie de produits d'une boutique à l'autre : le catalogue se saisit une fois, la
    // succursale démarre à stock zéro. Aucun stock n'est déplacé.
    Route::post('boutiques/{shop}/transferer', [ShopController::class, 'transferProducts'])
        ->name('shops.transfer')
        ->middleware('permission:stocks,edit');
    Route::get('boutiques/{shop}/transferts', [ShopController::class, 'transfers'])
        ->name('shops.transfers')
        ->middleware('permission:stocks,view');
    Route::get('boutiques/create', [ShopController::class, 'create'])->name('shops.create')->middleware('permission:shops,create');
    Route::get('boutiques/{shop}', [ShopController::class, 'show'])->name('shops.show')->middleware('permission:shops,view');
    Route::get('boutiques/{shop}/edit', [ShopController::class, 'edit'])->name('shops.edit')->middleware('permission:shops,edit');
    Route::put('boutiques/{shop}', [ShopController::class, 'update'])->name('shops.update')->middleware('permission:shops,edit');
    Route::patch('boutiques/{shop}', [ShopController::class, 'update'])->middleware('permission:shops,edit');
    Route::delete('boutiques/{shop}', [ShopController::class, 'destroy'])->name('shops.destroy')->middleware('permission:shops,delete');

    // Routes pour les produits
    Route::resource('produits', ProductController::class)->names('products')->parameters(['produits' => 'product'])
        ->middlewareFor(['index', 'show'], 'permission:products,view')
        ->middlewareFor(['create', 'store'], 'permission:products,create')
        ->middlewareFor(['edit', 'update'], 'permission:products,edit')
        ->middlewareFor('destroy', 'permission:products,delete');
    Route::get('produits-template', [ProductController::class, 'downloadTemplate'])->name('products.template')->middleware('permission:products,view');
    Route::get('produits-export', [ProductController::class, 'export'])->name('products.export')->middleware('permission:products,view');
    Route::post('produits-import', [ProductController::class, 'import'])->name('products.import')->middleware('permission:products,create');
    Route::patch('produits/{product}/retirer-boutique', [ProductController::class, 'removeFromShop'])->name('products.remove-from-shop')->middleware('permission:products,edit');
    Route::patch('produits/{product}/remettre-boutique', [ProductController::class, 'restoreToShop'])->name('products.restore-to-shop')->middleware('permission:products,edit');

    // Routes pour les variations de produits
    Route::get('produits/{product}/variations', [ProductVariationController::class, 'index'])->name('products.variations.index')->middleware('permission:products,view');

    // Routes pour les articles/lots
    Route::get('produits/{productId}/articles', [ProductArticleController::class, 'listByProduct'])->name('articles.list')->middleware('permission:products,view');
    Route::get('produits/{productId}/articles-disponibles', [ProductArticleController::class, 'getAvailableByProduct'])->name('articles.available')->middleware('permission:products,view');
    Route::post('articles', [ProductArticleController::class, 'store'])->name('articles.store')->middleware('permission:products,create');
    Route::patch('articles/{productArticle}/status', [ProductArticleController::class, 'updateStatus'])->name('articles.update-status')->middleware('permission:products,edit');
    Route::delete('articles/{productArticle}', [ProductArticleController::class, 'destroy'])->name('articles.destroy')->middleware('permission:products,delete');
    Route::post('produits/{product}/variations', [ProductVariationController::class, 'store'])->name('products.variations.store')->middleware('permission:products,create');
    Route::patch('produits/{product}/variations/{variation}', [ProductVariationController::class, 'update'])->name('products.variations.update')->middleware('permission:products,edit');
    Route::delete('produits/{product}/variations/{variation}', [ProductVariationController::class, 'destroy'])->name('products.variations.destroy')->middleware('permission:products,delete');

    // Routes pour les attributs de produits (variations)
    Route::get('attributs-produits', [ProductAttributeController::class, 'index'])->name('product-attributes.index')->middleware('permission:products,view');
    Route::post('attributs-produits', [ProductAttributeController::class, 'store'])->name('product-attributes.store')->middleware('permission:products,create');
    Route::patch('attributs-produits/{attribute}', [ProductAttributeController::class, 'update'])->name('product-attributes.update')->middleware('permission:products,edit');
    Route::delete('attributs-produits/{attribute}', [ProductAttributeController::class, 'destroy'])->name('product-attributes.destroy')->middleware('permission:products,delete');
    Route::post('attributs-produits/{attribute}/valeurs', [ProductAttributeController::class, 'addValue'])->name('product-attributes.add-value')->middleware('permission:products,create');
    Route::patch('attributs-produits-valeurs/{value}', [ProductAttributeController::class, 'updateValue'])->name('product-attributes.update-value')->middleware('permission:products,edit');
    Route::delete('attributs-produits-valeurs/{value}', [ProductAttributeController::class, 'destroyValue'])->name('product-attributes.destroy-value')->middleware('permission:products,delete');

    // Routes pour les catégories
    Route::resource('categories', CategoryController::class)->names('categories')->parameters(['categories' => 'category'])
        ->middlewareFor(['index', 'show'], 'permission:categories,view')
        ->middlewareFor(['create', 'store'], 'permission:categories,create')
        ->middlewareFor(['edit', 'update'], 'permission:categories,edit')
        ->middlewareFor('destroy', 'permission:categories,delete');

    // Routes pour les sous-catégories (rattachées au module "categories" — pas de découpage plus fin)
    Route::resource('sous-categories', SubcategoryController::class)->names('subcategories')->parameters(['sous-categories' => 'subcategory'])
        ->middlewareFor(['index', 'show'], 'permission:categories,view')
        ->middlewareFor(['create', 'store'], 'permission:categories,create')
        ->middlewareFor(['edit', 'update'], 'permission:categories,edit')
        ->middlewareFor('destroy', 'permission:categories,delete');

    // Routes pour les clients
    Route::resource('clients', CustomerController::class)->names('customers')->parameters(['clients' => 'customer'])
        ->middlewareFor(['index', 'show'], 'permission:customers,view')
        ->middlewareFor(['create', 'store'], 'permission:customers,create')
        ->middlewareFor(['edit', 'update'], 'permission:customers,edit')
        ->middlewareFor('destroy', 'permission:customers,delete');

    // Routes pour les devis
    Route::resource('devis', QuoteController::class)->names('quotes')->parameters(['devis' => 'quote'])
        ->middlewareFor(['index', 'show'], 'permission:quotes,view')
        ->middlewareFor(['create', 'store'], 'permission:quotes,create')
        ->middlewareFor(['edit', 'update'], 'permission:quotes,edit')
        ->middlewareFor('destroy', 'permission:quotes,delete');
    Route::post('devis/{quote}/envoyer', [QuoteController::class, 'send'])->name('quotes.send')->middleware('permission:quotes,edit');
    Route::post('devis/{quote}/accepter', [QuoteController::class, 'accept'])->name('quotes.accept')->middleware('permission:quotes,edit');
    Route::get('devis/{quote}/pdf', [QuoteController::class, 'pdf'])->name('quotes.pdf')->middleware('permission:quotes,view');
    Route::post('devis/{quote}/convertir-facture', [QuoteController::class, 'convertToInvoice'])->name('quotes.convert')->middleware('permission:quotes,edit');

    // Routes pour les précommandes
    Route::resource('precommandes', PreorderController::class)
        ->names('preorders')
        ->parameters(['precommandes' => 'preorder'])
        ->only(['index', 'create', 'store', 'show'])
        ->middlewareFor(['index', 'show'], 'permission:preorders,view')
        ->middlewareFor(['create', 'store'], 'permission:preorders,create');
    Route::patch('precommandes/{preorder}/statut', [PreorderController::class, 'updateStatus'])->name('preorders.update-status')->middleware('permission:preorders,edit');
    Route::post('precommandes/{preorder}/convertir-vente', [PreorderController::class, 'convertToSale'])->name('preorders.convert')->middleware('permission:preorders,edit');

    // Routes pour les factures récurrentes
    Route::resource('factures-recurrentes', RecurringInvoiceController::class)->names('recurring-invoices')->parameters(['factures-recurrentes' => 'recurring_invoice'])
        ->middlewareFor(['index', 'show'], 'permission:recurring_invoices,view')
        ->middlewareFor(['create', 'store'], 'permission:recurring_invoices,create')
        ->middlewareFor(['edit', 'update'], 'permission:recurring_invoices,edit')
        ->middlewareFor('destroy', 'permission:recurring_invoices,delete');
    Route::post('factures-recurrentes/{recurring_invoice}/generer', [RecurringInvoiceController::class, 'generateNow'])->name('recurring-invoices.generate')->middleware('permission:recurring_invoices,create');
    Route::post('factures-recurrentes/{recurring_invoice}/toggle', [RecurringInvoiceController::class, 'toggleActive'])->name('recurring-invoices.toggle')->middleware('permission:recurring_invoices,edit');

    // Routes pour les factures
    Route::resource('factures', InvoiceController::class)->names('invoices')->parameters(['factures' => 'invoice'])
        ->middlewareFor(['index', 'show'], 'permission:invoices,view')
        ->middlewareFor(['create', 'store'], 'permission:invoices,create')
        ->middlewareFor(['edit', 'update'], 'permission:invoices,edit')
        ->middlewareFor('destroy', 'permission:invoices,delete');
    Route::post('factures/{invoice}/creer-cycle-recurrent', [InvoiceController::class, 'createRecurring'])->name('invoices.create-recurring')->middleware('permission:invoices,create');
    Route::post('factures/{invoice}/envoyer', [InvoiceController::class, 'send'])->name('invoices.send')->middleware('permission:invoices,edit');
    // Seul chemin pour encaisser ou annuler une facture : l'écran d'édition se ferme dès
    // l'émission, et le sélecteur de statut qu'il portait était jusqu'ici la seule façon
    // de marquer une facture payée.
    Route::post('factures/{invoice}/statut', [InvoiceController::class, 'updateStatus'])->name('invoices.status')->middleware('permission:invoices,edit');
    Route::get('factures/export/excel', [InvoiceController::class, 'export'])->name('invoices.export')->middleware('permission:invoices,view');
    Route::get('factures/{invoice}/pdf', [InvoiceController::class, 'pdf'])->name('invoices.pdf')->middleware('permission:invoices,view');
    Route::post('factures/{invoice}/fne/relancer', [InvoiceController::class, 'retryFne'])->name('invoices.fne.retry')->middleware('permission:invoices,edit');

    // Avoirs. Pas de module de permission dédié : émettre un avoir fait partie de la
    // facturation, et ajouter un module imposerait de le déclarer pour chacun des rôles
    // de UserPermission. Volontairement sans edit/update/destroy — un avoir est une pièce
    // comptable, il ne se retouche pas (voir CreditNoteController).
    Route::get('avoirs', [CreditNoteController::class, 'index'])->name('credit-notes.index')->middleware('permission:invoices,view');
    Route::get('avoirs/{credit_note}', [CreditNoteController::class, 'show'])->name('credit-notes.show')->middleware('permission:invoices,view');
    Route::get('factures/{invoice}/avoir', [CreditNoteController::class, 'create'])->name('credit-notes.create')->middleware('permission:invoices,create');
    Route::post('factures/{invoice}/avoir', [CreditNoteController::class, 'store'])->name('credit-notes.store')->middleware('permission:invoices,create');
    Route::get('avoirs/{credit_note}/pdf', [CreditNoteController::class, 'pdf'])->name('credit-notes.pdf')->middleware('permission:invoices,view');
    Route::post('avoirs/{credit_note}/fne/relancer', [CreditNoteController::class, 'retryFne'])->name('credit-notes.fne.retry')->middleware('permission:invoices,create');

    // Routes pour les devis
    Route::post('devis/export/excel', [QuoteController::class, 'export'])->name('quotes.export')->middleware('permission:quotes,view');

    // Routes pour les rapports
    Route::get('rapports/analytique', [ReportController::class, 'analytics'])->name('reports.analytics')->middleware('permission:analytics,view');
    Route::post('rapports/analytique/export', [ReportController::class, 'exportAnalytics'])->name('reports.analytics.export')->middleware('permission:analytics,view');

    // Routes pour les ventes
    //
    // `except(['edit', 'update'])` : une vente est immuable. SaleController n'a jamais eu
    // de méthode edit() ni update() — corriger un ticket passe par un retour
    // (ReturnsController) ou une annulation (destroy(), qui bascule le statut sans rien
    // supprimer). La ressource complète enregistrait pourtant les deux routes, qui
    // pointaient vers des méthodes inexistantes : les appeler levait un
    // BadMethodCallException, donc un 500 au lieu d'un 404, et la permission
    // `sales,edit` qui leur était attachée laissait croire qu'une édition existait.
    // L'exclusion rend l'immuabilité explicite plutôt qu'accidentelle.
    // Avant la ressource : sinon `ventes/export` serait pris pour `ventes/{sale}`.
    Route::get('ventes/export', [SaleController::class, 'export'])->name('sales.export')->middleware('permission:sales,view');
    Route::resource('ventes', SaleController::class)->names('sales')->parameters(['ventes' => 'sale'])
        ->except(['edit', 'update'])
        ->middlewareFor(['index', 'show'], 'permission:sales,view')
        ->middlewareFor(['create', 'store'], 'permission:sales,create')
        ->middlewareFor('destroy', 'permission:sales_delete,delete');
    // Rejeu des ventes saisies hors ligne. Même permission que la création d'une vente :
    // synchroniser, c'est créer des ventes.
    Route::post('ventes/sync-offline', [OfflineSaleSyncController::class, 'store'])
        ->name('sales.sync-offline')
        ->middleware('permission:sales,create');
    Route::post('ventes/{sale}/pay-credit', [SaleController::class, 'payCredit'])->name('sales.pay-credit')->middleware('permission:credits,edit');
    Route::patch('ventes/{sale}/reactiver', [SaleController::class, 'restore'])->name('sales.restore')->middleware('permission:sales_restore,view');
    Route::get('ventes/{sale}/pdf', [SaleController::class, 'pdf'])->name('sales.pdf')->middleware('permission:sales,view');
    // Même droit que la caisse : le vendeur imprime le ticket qu'il vient d'encaisser.
    Route::get('ventes/{sale}/ticket-caisse', [SaleController::class, 'receipt'])->name('sales.receipt')->middleware('permission:sales,create');

    // Sessions de caisse : ouvrir, sortir de l'argent, clôturer ; tickets en attente.
    Route::get('caisse/rapport-z', [CashRegisterController::class, 'zReport'])->name('cash-registers.z-report')->middleware('permission:cash_register,view');
    Route::get('caisse/sessions', [CashRegisterController::class, 'index'])->name('cash-registers.sessions.index')->middleware('permission:cash_register,view');
    Route::post('caisse/sessions', [CashRegisterController::class, 'open'])->name('cash-registers.sessions.open')->middleware('permission:cash_register,create');
    Route::get('caisse/sessions/{session}', [CashRegisterController::class, 'show'])->name('cash-registers.sessions.show')->middleware('permission:cash_register,view');
    Route::post('caisse/sessions/{session}/sortie', [CashRegisterController::class, 'cashOut'])->name('cash-registers.sessions.cash-out')->middleware('permission:cash_register,create');
    Route::post('caisse/sessions/{session}/cloture', [CashRegisterController::class, 'close'])->name('cash-registers.sessions.close')->middleware('permission:cash_register,edit');
    Route::post('caisse/caisses', [CashRegisterController::class, 'storeRegister'])->name('cash-registers.store')->middleware('permission:cash_register,view');
    Route::patch('caisse/caisses/{register}', [CashRegisterController::class, 'updateRegister'])->name('cash-registers.update')->middleware('permission:cash_register,view');
    // Retour depuis la caisse : retrouver le ticket, rembourser en espèces ou en avoir.
    Route::get('caisse/retour', [\App\Http\Controllers\PosReturnController::class, 'lookup'])->name('pos-returns.lookup')->middleware('permission:returns,create');
    Route::post('caisse/retour/{sale}', [\App\Http\Controllers\PosReturnController::class, 'store'])->name('pos-returns.store')->middleware('permission:returns,create');
    Route::get('caisse/direct', \App\Http\Controllers\LiveRegistersController::class)->name('cash-registers.live')->middleware('permission:cash_register,view');
    Route::post('caisse/sessions/{session}/ecran', [\App\Http\Controllers\CustomerDisplayController::class, 'code'])->name('customer-display.code')->middleware('permission:cash_register,create');
    Route::post('caisse/sessions/{session}/ecran/etat', [\App\Http\Controllers\CustomerDisplayController::class, 'push'])->name('customer-display.push')->middleware(['permission:cash_register,create', 'throttle:240,1']);
    Route::post('caisse/validation', [\App\Http\Controllers\ApprovalController::class, 'store'])->name('approvals.store')->middleware('throttle:6,1');
    Route::post('caisse/attente', [CashRegisterController::class, 'hold'])->name('cash-registers.hold')->middleware('permission:sales,create');
    Route::delete('caisse/attente/{held}', [CashRegisterController::class, 'release'])->name('cash-registers.release')->middleware('permission:sales,create');

    // Routes pour les retours
    Route::post('ventes/{sale}/retours', [ReturnsController::class, 'store'])->name('returns.store')->middleware('permission:returns,create');
    // L'échange : retours et vente de remplacement en une fois (SaleExchangeService).
    Route::post('ventes/{sale}/echange', [SaleController::class, 'exchange'])->name('sales.exchange')->middleware('permission:sales,create');
    Route::delete('retours/{return}', [ReturnsController::class, 'destroy'])->name('returns.destroy')->middleware('permission:returns,delete');

    // Routes pour l'inventaire de retour
    Route::get('inventaire-retours', [ReturnedInventoryController::class, 'index'])->name('returned-inventory.index')->middleware('permission:returned_inventory,view');
    Route::post('inventaire-retours/{item}/approve', [ReturnedInventoryController::class, 'approve'])->name('returned-inventory.approve')->middleware('permission:returned_inventory,edit');
    Route::post('inventaire-retours/{item}/reject', [ReturnedInventoryController::class, 'reject'])->name('returned-inventory.reject')->middleware('permission:returned_inventory,edit');

    // Routes pour les créances
    Route::get('creances', [CreditController::class, 'index'])->name('sales.credits')->middleware('permission:credits,view');
    Route::get('creances/export', [CreditController::class, 'export'])->name('sales.credits.export')->middleware('permission:credits,view');
    Route::post('creances/{sale}/payer', [CreditController::class, 'pay'])->name('sales.credits.pay')->middleware('permission:credits,edit');
    Route::patch('creances/{sale}/echeance', [CreditController::class, 'updateDueDate'])->name('sales.credits.update-due-date')->middleware('permission:credits,edit');

    // Stocks (mouvements de stock)
    Route::resource('stocks', StockMovementController::class)->except(['edit', 'update'])->parameters(['stocks' => 'stockMovement'])
        ->middlewareFor(['index', 'show'], 'permission:stocks,view')
        ->middlewareFor(['create', 'store'], 'permission:stocks,create')
        ->middlewareFor('destroy', 'permission:stocks,delete');

    // Transferts de stock entre les boutiques d'un compte (envoi, puis réception).
    Route::get('transferts-stock', [StockTransferController::class, 'index'])->name('stock-transfers.index')->middleware('permission:stocks,view');
    Route::get('transferts-stock/reequilibrage', [StockTransferController::class, 'rebalance'])->name('stock-transfers.rebalance')->middleware('permission:stocks,create');
    Route::get('transferts-stock/nouveau', [StockTransferController::class, 'create'])->name('stock-transfers.create')->middleware('permission:stocks,create');
    Route::post('transferts-stock', [StockTransferController::class, 'store'])->name('stock-transfers.store')->middleware('permission:stocks,create');
    Route::post('transferts-stock/{stockTransfer}/receptionner', [StockTransferController::class, 'receive'])->name('stock-transfers.receive')->middleware('permission:stocks,edit');
    Route::post('transferts-stock/{stockTransfer}/annuler', [StockTransferController::class, 'cancel'])->name('stock-transfers.cancel')->middleware('permission:stocks,edit');

    // Inventaires
    Route::resource('inventory', InventoryController::class)
        ->middlewareFor(['index', 'show'], 'permission:inventory,view')
        ->middlewareFor(['create', 'store'], 'permission:inventory,create')
        ->middlewareFor(['edit', 'update'], 'permission:inventory,edit')
        ->middlewareFor('destroy', 'permission:inventory,delete');
    Route::post('inventory/{inventory}/complete', [InventoryController::class, 'complete'])->name('inventory.complete')->middleware('permission:inventory,edit');
    Route::get('inventory/{inventory}/pdf', [InventoryController::class, 'pdf'])->name('inventory.pdf')->middleware('permission:inventory,view');
    Route::get('inventory/{inventory}/export', [InventoryController::class, 'export'])->name('inventory.export')->middleware('permission:inventory,view');
    Route::get('inventory/{inventory}/completion-preview', [InventoryController::class, 'completionPreview'])->name('inventory.completion-preview')->middleware('permission:inventory,view');

    // Utilisateurs (avec vérification des limites d'abonnement)
    Route::post('users', [UserController::class, 'store'])
        ->name('users.store')
        ->middleware(['subscription.limits:user', 'permission:users,create']);
    Route::get('users', [UserController::class, 'index'])->name('users.index')->middleware('permission:users,view');
    Route::get('users/create', [UserController::class, 'create'])->name('users.create')->middleware('permission:users,create');
    Route::get('users/{user}', [UserController::class, 'show'])->name('users.show')->middleware('permission:users,view');
    Route::get('users/{user}/edit', [UserController::class, 'edit'])->name('users.edit')->middleware('permission:users,edit');
    Route::put('users/{user}', [UserController::class, 'update'])->name('users.update')->middleware('permission:users,edit');
    Route::patch('users/{user}', [UserController::class, 'update'])->middleware('permission:users,edit');
    Route::delete('users/{user}', [UserController::class, 'destroy'])->name('users.destroy')->middleware('permission:users,delete');
    // Le lien par lequel l'employé choisit son mot de passe : envoyé par email, ou rendu
    // au propriétaire pour qu'il le transmette (WhatsApp). Chaque appel annule le précédent.
    Route::post('users/{user}/invitation', [UserController::class, 'sendInvitation'])->name('users.invitation.send')->middleware(['permission:users,edit', 'throttle:10,1']);
    Route::post('users/{user}/invitation-link', [UserController::class, 'invitationLink'])->name('users.invitation.link')->middleware(['permission:users,edit', 'throttle:10,1']);

    // Gestion granulaire des permissions par utilisateur (accès restreint à super_admin/manager,
    // vérifié dans PermissionController — pas de middleware permission: dédié pour cet écran).
    Route::get('permissions', [PermissionController::class, 'index'])->name('permissions.index');
    Route::patch('permissions/{user}', [PermissionController::class, 'update'])->name('permissions.update');
    Route::post('permissions/{user}/reset', [PermissionController::class, 'resetToDefault'])->name('permissions.reset');

    // Fournisseurs
    Route::resource('suppliers', SupplierController::class)->parameters([
        'suppliers' => 'supplier'
    ])
        ->middlewareFor(['index', 'show'], 'permission:suppliers,view')
        ->middlewareFor(['create', 'store'], 'permission:suppliers,create')
        ->middlewareFor(['edit', 'update'], 'permission:suppliers,edit')
        ->middlewareFor('destroy', 'permission:suppliers,delete');

    // Module d'achats (Bons de commande fournisseurs)
    Route::resource('purchases', PurchaseController::class)->parameters([
        'purchases' => 'purchase'
    ])
        ->middlewareFor(['index', 'show'], 'permission:purchases,view')
        ->middlewareFor(['create', 'store'], 'permission:purchases,create')
        ->middlewareFor(['edit', 'update'], 'permission:purchases,edit')
        ->middlewareFor('destroy', 'permission:purchases,delete');
    Route::get('purchases/{purchase}/pdf', [PurchaseController::class, 'pdf'])->name('purchases.pdf')->middleware('permission:purchases,view');
    Route::post('purchases/{purchase}/confirm', [PurchaseController::class, 'confirm'])->name('purchases.confirm')->middleware('permission:purchases,edit');
    Route::post('purchases/{purchase}/receive', [PurchaseController::class, 'receive'])->name('purchases.receive')->middleware('permission:purchases,edit');
    Route::post('purchases/{purchase}/cancel', [PurchaseController::class, 'cancel'])->name('purchases.cancel')->middleware('permission:purchases,edit');

    // Module Dépôts
    Route::resource('depots', DepotController::class)->parameters(['depots' => 'depot'])
        ->middlewareFor(['index', 'show'], 'permission:depots,view')
        ->middlewareFor(['create', 'store'], 'permission:depots,create')
        ->middlewareFor(['edit', 'update'], 'permission:depots,edit')
        ->middlewareFor('destroy', 'permission:depots,delete');
    Route::post('depots/{depot}/stock/add', [DepotController::class, 'addStock'])->name('depots.stock.add')->middleware('permission:depots,create');
    Route::post('depots/{depot}/stock/import', [DepotController::class, 'importStock'])->name('depots.stock.import')->middleware('permission:depots,create');
    Route::get('depots/{depot}/stock/template', [DepotController::class, 'stockTemplate'])->name('depots.stock.template')->middleware('permission:depots,view');
    Route::match(['POST', 'PATCH'], 'depots/{depot}/stock/{depotProduct}', [DepotController::class, 'updateStock'])->whereNumber('depotProduct')->name('depots.stock.update')->middleware('permission:depots,edit');
    Route::delete('depots/{depot}/stock/{depotProduct}', [DepotController::class, 'removeStock'])->whereNumber('depotProduct')->name('depots.stock.remove')->middleware('permission:depots,delete');
    Route::post('depots/{depot}/transfer', [DepotController::class, 'transferStock'])->name('depots.transfer')->middleware('permission:depots,edit');
    Route::post('depots/{depot}/transfer-depot', [DepotController::class, 'transferToDepot'])->name('depots.transfer-depot')->middleware('permission:depots,edit');
    Route::post('depots/{depot}/receive-from-shop', [DepotController::class, 'receiveFromShop'])->name('depots.receive-from-shop')->middleware('permission:depots,edit');
    Route::get('depots/{depot}/transfers', [DepotController::class, 'transfers'])->name('depots.transfers')->middleware('permission:depots,view');

    Route::get('/abonnements', function () {
        return Inertia::render('Management/Placeholder', [
            'title' => 'Abonnements',
            'description' => 'Plans, limites de boutiques, facturation et upgrades.',
        ]);
    })->name('subscriptions.index');

    Route::get('/billing', [BillingController::class, 'index'])->name('billing.index');
    Route::get('/billing/invoices/{subscriptionInvoice}/download', [BillingController::class, 'downloadInvoice'])->name('billing.invoice.download');

    Route::get('/analytics', [AnalyticsController::class, 'index'])->name('analytics.index')->middleware('permission:analytics,view');
    Route::get('/analytics/export', [AnalyticsController::class, 'export'])->name('analytics.export')->middleware('permission:analytics,view');

    // AI Chat — throttle pour limiter le coût d'appels API en rafale (usage normal : quelques
    // messages par minute dans une conversation).
    Route::post('ai-chat', [AiChatController::class, 'chat'])->middleware('throttle:20,1')->name('ai.chat');
    // Historique de l'assistant : la liste, la relecture d'un fil et sa suppression.
    // Chaque route revérifie l'appartenance (utilisateur + boutique) côté contrôleur.
    Route::get('ai-chat/conversations', [AiChatController::class, 'conversations'])->name('ai.conversations');
    Route::get('ai-chat/conversations/{conversation}', [AiChatController::class, 'conversation'])->name('ai.conversation');
    Route::delete('ai-chat/conversations/{conversation}', [AiChatController::class, 'destroyConversation'])->name('ai.conversation.destroy');

    // Dépenses
    Route::get('depenses', [ExpenseController::class, 'index'])->name('expenses.index')->middleware('permission:expenses,view');
    Route::get('depenses/{expense}/justificatif', [ExpenseController::class, 'receipt'])->name('expenses.receipt')->middleware('permission:expenses,view');
    Route::post('depenses', [ExpenseController::class, 'store'])->name('expenses.store')->middleware('permission:expenses,create');
    Route::match(['POST', 'PATCH'], 'depenses/{expense}', [ExpenseController::class, 'update'])->name('expenses.update')->middleware('permission:expenses,edit');
    Route::delete('depenses/{expense}', [ExpenseController::class, 'destroy'])->name('expenses.destroy')->middleware('permission:expenses,delete');

    // Logs d'activité
    Route::get('/historique', [ActivityLogController::class, 'index'])->name('activity-logs.index')->middleware('permission:activity_logs,view');
    Route::get('/historique/{activityLog}', [ActivityLogController::class, 'show'])->name('activity-logs.show')->middleware('permission:activity_logs,view');

    // Paramètres de la boutique
    Route::get('/parametres', [SettingsController::class, 'index'])->name('settings.index')->middleware('permission:settings,view');
    Route::patch('/parametres', [SettingsController::class, 'update'])->name('settings.update')->middleware('permission:settings,edit');
    Route::patch('/parametres/fne', [SettingsController::class, 'updateFne'])->name('settings.fne.update')->middleware('permission:settings,edit');
    Route::post('/parametres/fne/tester', [SettingsController::class, 'testFne'])->name('settings.fne.test')->middleware('permission:settings,edit');

    // Tokens API pour intégrations (super_admin uniquement)
    Route::get('/integrations', [ApiTokenController::class, 'index'])->name('api-tokens.index');
    Route::post('/integrations', [ApiTokenController::class, 'store'])->name('api-tokens.store');
    Route::delete('/integrations/{tokenId}', [ApiTokenController::class, 'destroy'])->name('api-tokens.destroy');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::put('/profile/code-pin', [\App\Http\Controllers\ApprovalController::class, 'updatePin'])->name('profile.approval-pin');
    Route::post('/locale', [ProfileController::class, 'updateLocale'])->name('locale.update');

});

require __DIR__.'/auth.php';
