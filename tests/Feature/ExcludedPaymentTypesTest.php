<?php

declare(strict_types=1);

namespace ForgeStack\IdempotentPayments\Tests\Feature;

use ForgeStack\IdempotentPayments\Actions\CreatePaymentIntent;
use ForgeStack\IdempotentPayments\Drivers\Gateways\MercadoPagoGateway;
use ForgeStack\IdempotentPayments\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

/**
 * P-14: la app puede dejar fuera tipos de pago (efectivo, transferencia) de la preferencia.
 */
class ExcludedPaymentTypesTest extends TestCase
{
    use RefreshDatabase;

    private function createIntent(MercadoPagoGateway $gateway): void
    {
        Http::fake([
            'api.mercadopago.com/checkout/preferences' => Http::response(['id' => 'pref-1', 'init_point' => 'https://mp.test/pay'], 201),
        ]);

        (new CreatePaymentIntent($gateway))->execute(
            amount: 1500.0,
            currency: 'MXN',
            description: 'Pedido',
            customerEmail: 'cliente@example.mx',
            customerName: 'Cliente',
        );
    }

    public function test_the_preference_leaves_out_the_excluded_payment_types(): void
    {
        $this->createIntent(new MercadoPagoGateway(accessToken: 'TEST-token', webhookSecret: 'secret', excludedPaymentTypes: ['ticket', 'atm']));

        Http::assertSent(fn ($request) => $request['payment_methods'] === ['excluded_payment_types' => [['id' => 'ticket'], ['id' => 'atm']]]);
    }

    public function test_without_exclusions_the_preference_is_unchanged(): void
    {
        $this->createIntent(new MercadoPagoGateway(accessToken: 'TEST-token', webhookSecret: 'secret'));

        Http::assertSent(fn ($request) => ! isset($request['payment_methods']));
    }
}
