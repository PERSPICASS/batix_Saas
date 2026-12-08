<?php

namespace Tests\Feature\Quote;

use App\Mail\QuoteMail;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Services\QuoteWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Envoyer un devis à un client sans adresse email faisait planter Mail::to(null) en 500.
 */
class QuoteSendTest extends TestCase
{
    use RefreshDatabase;

    private function send(?string $email): array
    {
        $shop = Shop::factory()->create();
        $user = User::factory()->create(['role' => 'super_admin', 'shop_id' => $shop->id]);
        $shop->update(['user_id' => $user->id]);
        $this->subscribeOwnerOf($shop);

        $customer = Customer::factory()->create(['shop_id' => $shop->id, 'email' => $email]);
        $product = Product::factory()->create(['shop_id' => $shop->id]);
        $quote = QuoteWriter::create([
            'customer_id' => $customer->id,
            'quote_date' => now()->toDateString(),
            'expiry_date' => now()->addDays(30)->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 100]],
        ], $shop);

        $response = $this->actingAs($user)->post("/{$user->code_user}/devis/{$quote->id}/envoyer");

        return [$response, $quote->fresh()];
    }

    public function test_a_customer_without_email_does_not_crash_the_send(): void
    {
        Mail::fake();

        [$response, $quote] = $this->send(null);

        $response->assertRedirect()->assertSessionHas('warning');
        $this->assertSame('sent', $quote->status);
        Mail::assertNothingSent();
    }

    public function test_a_customer_with_email_receives_the_quote(): void
    {
        Mail::fake();

        [$response, $quote] = $this->send('client@example.test');

        $response->assertRedirect()->assertSessionHas('success');
        Mail::assertSent(QuoteMail::class);
    }
}
