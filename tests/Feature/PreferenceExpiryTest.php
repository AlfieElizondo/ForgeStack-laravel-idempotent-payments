<?php

declare(strict_types=1);

namespace ForgeStack\IdempotentPayments\Tests\Feature;

use ForgeStack\IdempotentPayments\Actions\CreatePaymentIntent;
use ForgeStack\IdempotentPayments\Drivers\Gateways\MercadoPagoGateway;
use ForgeStack\IdempotentPayments\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

/**
 * P-13: una preferencia con vencimiento no debe poder pagarse después de esa hora.
 */
class PreferenceExpiryTest extends TestCase
{
    use RefreshDatabase;

    private function createIntent(?\DateTimeInterface $expiresAt): void
    {
        Http::fake([
            'api.mercadopago.com/checkout/preferences' => Http::response(['id' => 'pref-1', 'init_point' => 'https://mp.test/pay'], 201),
        ]);

        (new CreatePaymentIntent(new MercadoPagoGateway(accessToken: 'TEST-token', webhookSecret: 'secret')))->execute(
            amount: 1500.0,
            currency: 'MXN',
            description: 'Pedido',
            customerEmail: 'cliente@example.mx',
            customerName: 'Cliente',
            expiresAt: $expiresAt,
        );
    }

    public function test_the_preference_carries_the_expiration_date(): void
    {
        $this->createIntent(new \DateTimeImmutable('2026-12-07 10:30:00', new \DateTimeZone('America/Mexico_City')));

        Http::assertSent(fn ($request) => $request['expires'] === true
            && $request['expiration_date_to'] === '2026-12-07T10:30:00.000-06:00');
    }

    public function test_without_expiration_the_preference_is_unchanged(): void
    {
        $this->createIntent(null);

        Http::assertSent(fn ($request) => ! isset($request['expires']) && ! isset($request['expiration_date_to']));
    }
}
