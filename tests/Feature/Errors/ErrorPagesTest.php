<?php

namespace Tests\Feature\Errors;

use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Les pages d'erreur disent ce qui s'est passé et comment en sortir — avant, un vendeur
 * sans droit voyait « 403 | VOUS N'AVEZ PAS LA PERMISSION… » sur fond blanc, sans lien.
 */
class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shop = Shop::factory()->create();
        $this->owner = User::factory()->create(['role' => 'super_admin', 'shop_id' => $this->shop->id, 'locale' => 'fr']);
        $this->shop->update(['user_id' => $this->owner->id]);
        $this->subscribeOwnerOf($this->shop);
    }

    private function cashier(string $locale): User
    {
        return User::factory()->create(['role' => 'cashier', 'shop_id' => $this->shop->id, 'locale' => $locale]);
    }

    public function test_a_missing_permission_names_the_right_and_who_can_grant_it(): void
    {
        $response = $this->actingAs($this->cashier('fr'))->get("/{$this->owner->code_user}/parametres");

        $response->assertForbidden()
            ->assertSee('Accès refusé')
            ->assertSee("Vous n'avez pas le droit de consulter : Paramètres.")
            ->assertSee("demandez à l'administrateur du compte")
            ->assertSee(route('dashboard', ['code_user' => $this->owner->code_user]), false)
            ->assertSee('Tableau de bord');
    }

    public function test_the_refusal_follows_the_users_language(): void
    {
        $this->actingAs($this->cashier('en'))->get("/{$this->owner->code_user}/parametres")
            ->assertForbidden()
            ->assertSee('Access denied')
            ->assertSee('You do not have the right to view: Settings.');
    }

    public function test_a_missing_page_offers_a_way_back(): void
    {
        app()->setLocale('fr');

        $this->get('/cette-page-n-existe-pas/vraiment')
            ->assertNotFound()
            ->assertSee('Page introuvable')
            ->assertSee("Retour à l'accueil");
    }

    public function test_an_unknown_address_speaks_the_visitors_language_and_french_by_default(): void
    {
        // Aucun middleware ne tourne sur une URL inconnue : la page suivait APP_LOCALE.
        app()->setLocale('en');
        $this->get('/inconnue/vraiment')->assertNotFound()->assertSee('Page introuvable');

        app()->setLocale('fr');
        $this->withUnencryptedCookie('locale', 'en')->get('/inconnue/vraiment')
            ->assertNotFound()->assertDontSee('Page introuvable')->assertSee('lang="en"', false);
    }

    public function test_the_bare_account_address_opens_the_dashboard(): void
    {
        $code = $this->owner->code_user;

        $this->actingAs($this->owner)->get("/{$code}")->assertRedirect(route('dashboard', ['code_user' => $code]));
        // Un mot quelconque à la racine reste introuvable.
        $this->get('/nimporte-quoi')->assertNotFound();
    }

    public function test_an_invalid_or_missing_record_is_not_found_in_the_users_language(): void
    {
        app()->setLocale('en');
        $this->actingAs($this->owner);

        foreach (['produits/abc', 'ventes/1e99', 'factures/99999999999999999999', 'devis/1.5', 'clients/999999'] as $path) {
            $this->get("/{$this->owner->code_user}/{$path}")->assertNotFound()->assertSee('Page introuvable');
        }
    }
}
