<?php

namespace App\Providers;

use App\Support\TextSearch;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Reflector;
use Illuminate\Support\Str;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Auth\Middleware\RedirectIfAuthenticated;
use Inertia\Inertia;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Recherche « contient » insensible à la casse et aux accents, sur PostgreSQL comme
        // ailleurs (voir TextSearch). Disponible aussi sur les requêtes Eloquent.
        QueryBuilder::macro('whereContains', function (string $column, string $term) {
            /** @var QueryBuilder $this */
            return TextSearch::contains($this, $column, $term);
        });
        QueryBuilder::macro('orWhereContains', function (string $column, string $term) {
            /** @var QueryBuilder $this */
            return TextSearch::contains($this, $column, $term, 'or');
        });
        QueryBuilder::macro('whereMatchesWords', function (array $columns, string $term) {
            /** @var QueryBuilder $this */
            return TextSearch::matchesWords($this, $columns, $term);
        });

        // Une URL inconnue ne passe par aucun middleware : la page 404 sortait dans la langue du
        // serveur, pas celle du visiteur. Posé avant la page, ses textes étant lus avant le gabarit.
        View::composer('errors::*', function () {
            // Une fiche introuvable échoue, elle aussi, avant les middlewares de langue.
            try {
                $locale = request()->user()?->locale;
            } catch (\Throwable) {
                $locale = null;
            }
            $locale = request()->segment(1) === 'en' ? 'en' : ($locale ?? request()->cookie('locale'));
            app()->setLocale($locale === 'en' ? 'en' : 'fr');
        });

        // « /produits/abc » : Postgres refuse ce texte dans une colonne entière, et la page
        // répondait 500 au lieu de « introuvable ». Vérifié ici pour toutes les routes à la fois.
        Route::substituteImplicitBindingsUsing(function ($container, $route, $default) {
            foreach ($route->signatureParameters(['subClass' => UrlRoutable::class]) as $parameter) {
                $name = array_key_exists($parameter->getName(), $route->parameters()) ? $parameter->getName() : Str::snake($parameter->getName());
                $value = $route->parameters()[$name] ?? null;
                $model = Reflector::getParameterClassName($parameter);

                if (! is_string($value) || ! is_subclass_of($model, Model::class)) {
                    continue;
                }

                $instance = new $model;
                $byId = ($route->bindingFieldFor($name) ?? $instance->getRouteKeyName()) === $instance->getKeyName();
                if ($byId && $instance->getKeyType() === 'int' && filter_var($value, FILTER_VALIDATE_INT) === false) {
                    throw (new ModelNotFoundException)->setModel($model, [$value]);
                }
            }

            return $default();
        });

        // Forcer HTTPS en production
        if ($this->app->environment('production') || request()->server('HTTP_X_FORWARDED_PROTO') === 'https') {
            URL::forceScheme('https');
        }

        // `URL::forceScheme` n'agit que sur le générateur d'URL. Le paginateur, lui,
        // construit ses liens à partir de `$request->url()` (cf. PaginationState), donc
        // à partir du schéma réellement vu par PHP — et le nginx du conteneur n'en
        // transmet aucun : ni `fastcgi_param HTTPS`, ni `X-Forwarded-Proto` (cf. le même
        // constat dans DocumentLink). Les liens de pagination sortaient en `http://` sur
        // une page servie en `https://` : la CSP `connect-src 'self'` bloquait la visite
        // Inertia et la navigation restait sur place.
        //
        // Sans schéma forcé, `url()->current()` renvoie exactement ce que renvoyait
        // `$request->url()` : le remplacement est neutre en local.
        Paginator::currentPathResolver(fn () => url()->current());

        // N+1 : un chargement paresseux dans une boucle. En test il fait échouer le
        // test, pour qu'un N+1 ne puisse pas revenir sans qu'on le voie ; en local il
        // n'est que journalisé, pour ne pas casser la page ; en prod, rien.
        Model::preventLazyLoading(!$this->app->isProduction());

        if (!$this->app->runningUnitTests()) {
            Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation) {
                Log::warning('N+1 : chargement paresseux de ' . $model::class . "::{$relation}");
            });
        }

        Vite::prefetch(concurrency: 3);

        // Limite par défaut du groupe de middleware "api" (routes/api.php) : 60 req/min,
        // par token si authentifié via Sanctum, sinon par IP.
        RateLimiter::for('api', function ($request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Redirect pour les utilisateurs déjà connectés (middleware guest)
        // Évite l'erreur "Missing parameter: code_user" sur route('dashboard')
        RedirectIfAuthenticated::redirectUsing(function ($request) {
            $user = Auth::user();
            if (!$user) return '/';
            if (!$user->hasVerifiedEmail()) {
                return route('register'); // → Register étape 2 (OTP)
            }
            if ($user->code_user) {
                // Le code du compte : celui d'un employé n'ouvre aucune page (404).
                return route('dashboard', ['code_user' => $user->accountCode()]);
            }
            return route('register'); // → Register étape 3 (boutique inline)
        });

        // Partager les boutiques de l'utilisateur avec toutes les vues Inertia
        Inertia::share([
            'shops' => function () {
                if (Auth::check()) {
                    return Auth::user()->shops()->get()->map(function ($shop) {
                        return [
                            'id' => $shop->id,
                            'name' => $shop->name,
                            'slug' => $shop->slug,
                            'is_active' => $shop->is_active,
                        ];
                    });
                }
                return [];
            },
            'activeShop' => function () {
                return get_active_shop();
            },
        ]);
    }
}
