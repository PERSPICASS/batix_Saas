<?php

namespace Tests;

use App\Models\RegisterSession;
use App\Models\Shop;
use App\Models\User;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Donne au propriétaire actuel de la boutique un abonnement actif et sans limite.
     *
     * En production, un compte a toujours un plan : créer sa première boutique octroie
     * l'essai gratuit (ShopController::store). Une boutique dont le propriétaire n'a
     * aucun abonnement est donc un état qui n'existe pas — et depuis
     * EnforceSubscriptionReadOnly, un tel compte est (à raison) en lecture seule, ce qui
     * ferait échouer toute écriture du test pour une raison sans rapport avec lui.
     *
     * À appeler après avoir réaffecté `user_id`, puisque c'est le propriétaire final qui
     * porte l'abonnement. Les tests qui portent justement sur les quotas ou l'expiration
     * créent leur propre abonnement et n'utilisent pas ce raccourci.
     */
    /**
     * Met ce vendeur à la caisse de cette boutique : encaisser exige une session ouverte,
     * et une personne n'en tient qu'une à la fois (sa session ailleurs est clôturée).
     */
    protected function atRegister(User $user, Shop|int $shop): RegisterSession
    {
        $shopId = $shop instanceof Shop ? $shop->id : $shop;

        $open = RegisterSession::openFor($user);
        if ($open && $open->shop_id === $shopId) {
            return $open;
        }
        $open?->update(['closed_at' => now(), 'expected_cash' => 0, 'counted_cash' => 0]);

        $register = \App\Models\CashRegister::firstOrCreate(['shop_id' => $shopId, 'name' => 'Caisse 1']);
        $register->openSession()->first()?->update(['closed_at' => now(), 'expected_cash' => 0, 'counted_cash' => 0]);

        return $register->sessions()->create([
            'shop_id' => $shopId,
            'opened_by' => $user->id,
            'opened_by_name' => $user->name,
            'opened_at' => now()->subMinute(),
            'opening_float' => 0,
        ]);
    }

    protected function subscribeOwnerOf(Shop $shop): void
    {
        $this->subscribeAccount($shop->fresh()->user_id);
    }

    /** Même chose pour un compte sans boutique (isolation entre locataires, permissions…). */
    protected function subscribeAccount(int $ownerId): void
    {
        Subscription::firstOrCreate(
            ['user_id' => $ownerId],
            [
                'subscription_plan_id' => SubscriptionPlan::factory()->create([
                    'max_shops'    => -1,
                    'max_users'    => -1,
                    'max_products' => -1,
                    'max_depots'   => -1,
                ])->id,
                'status'     => 'active',
                'started_at' => now(),
                'expires_at' => now()->addYear(),
                'amount'     => 0,
            ]
        );
    }
}
