<?php

declare(strict_types=1);

namespace ForgeStack\IdempotentPayments\Drivers\Gateways;

use ForgeStack\IdempotentPayments\Contracts\PaymentGatewayInterface;
use ForgeStack\IdempotentPayments\DTOs\GatewayResponse;
use ForgeStack\IdempotentPayments\DTOs\PaymentIntentData;
use ForgeStack\IdempotentPayments\Enums\PaymentStatus;
use ForgeStack\IdempotentPayments\Exceptions\PaymentFailedException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * MercadoPago gateway (Checkout Preferences / hosted redirect flow).
 *
 * Flow:
 *  1. createIntent()  → POST /checkout/preferences → returns preference_id + init_point.
 *  2. MP calls your webhook when the payment changes state.
 *  3. handleWebhook() → GET /v1/payments/{id} → normalizes status (never trusts the raw body).
 *  4. validateWebhook() → verifies the HMAC X-Signature header.
 *
 * `$successUrl`/`$failureUrl`/`$pendingUrl`/`$notificationUrl` are plain
 * strings your app resolves (e.g. via `route()`) and passes in — this
 * package has no concept of Laravel routes.
 *
 * In-page Checkout Bricks (card tokenization widget) is a separate concern
 * from this gateway — it belongs in your own app's infrastructure layer,
 * not in a generic payments package.
 *
 * @see https://www.mercadopago.com.mx/developers/es/docs/checkout-api/landing
 */
final class MercadoPagoGateway implements PaymentGatewayInterface
{
    private const API_BASE = 'https://api.mercadopago.com';

    public function __construct(
        private readonly string $accessToken,
        private readonly string $webhookSecret,
        private readonly string $successUrl = '',
        private readonly string $failureUrl = '',
        private readonly string $pendingUrl = '',
        private readonly string $notificationUrl = '',
        /** P-02: sin secreto, el webhook se rechaza. Solo para desarrollo, aceptarlo sin firma exige este opt-in. */
        private readonly bool $allowUnsignedWebhooks = false,
        /** P-07: antigüedad máxima de la firma en segundos. 0 = sin límite (comportamiento anterior). */
        private readonly int $signatureToleranceSeconds = 0,
        /** P-14: tipos de pago que no se ofrecen (p. ej. ticket, atm, bank_transfer). Vacío = todos. */
        private readonly array $excludedPaymentTypes = [],
    ) {}

    public function createIntent(PaymentIntentData $data): GatewayResponse
    {
        try {
            $response = Http::withToken($this->accessToken)
                ->post(self::API_BASE . '/checkout/preferences', array_merge([
                    'external_reference' => $data->publicId,
                    'items' => [
                        [
                            'id'          => $data->publicId,
                            'title'       => $data->description,
                            'quantity'    => 1,
                            'unit_price'  => $data->amount,
                            'currency_id' => strtoupper($data->currency),
                        ],
                    ],
                    'payer' => [
                        'email' => $data->customerEmail,
                        'name'  => $data->customerName,
                    ],
                    'back_urls' => [
                        'success' => $this->successUrl,
                        'failure' => $this->failureUrl,
                        'pending' => $this->pendingUrl,
                    ],
                    'auto_return'          => 'approved',
                    'notification_url'     => $this->notificationUrl,
                ], $this->excludedPaymentTypes === [] ? [] : [
                    'payment_methods' => [
                        'excluded_payment_types' => array_map(fn (string $id) => ['id' => $id], array_values($this->excludedPaymentTypes)),
                    ],
                ], $data->expiresAt === null ? [] : [
                    // P-13: sin esto, la preferencia se puede pagar después de que la app la dio por vencida.
                    'expires'            => true,
                    'expiration_date_to' => $data->expiresAt->format('Y-m-d\TH:i:s.vP'),
                ]));

            if (! $response->successful()) {
                Log::error('[MercadoPago] createIntent failed', [
                    'status'   => $response->status(),
                    'body'     => $response->body(),
                    'publicId' => $data->publicId,
                ]);

                throw PaymentFailedException::becauseGatewayRejected(
                    'mercadopago: ' . $response->json('message', 'Unknown error'),
                );
            }

            $body = $response->json();

            return new GatewayResponse(
                status:      PaymentStatus::Pending,
                reference:   $body['id'],
                checkoutUrl: $body['init_point'],
                rawPayload:  $body,
            );

        } catch (PaymentFailedException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('[MercadoPago] createIntent exception', [
                'message'  => $e->getMessage(),
                'publicId' => $data->publicId,
            ]);
            throw PaymentFailedException::becauseGatewayRejected('mercadopago: ' . $e->getMessage());
        }
    }

    public function handleWebhook(array $payload): GatewayResponse
    {
        // MP's notification only carries an ID — we always re-fetch the
        // payment from the API rather than trusting the webhook body.
        $paymentId = $payload['data']['id'] ?? $payload['id'] ?? null;

        // P-04: el id se concatena en la URL de la API con el token adjunto; solo se aceptan dígitos.
        if (! is_int($paymentId) && ! is_string($paymentId) || ! preg_match('/^\d+$/', (string) $paymentId)) {
            $paymentId = null;
        }

        if (! $paymentId) {
            Log::warning('[MercadoPago] Webhook received without a valid payment ID');
            return new GatewayResponse(
                status:     PaymentStatus::Pending,
                reference:  '',
                rawPayload: $payload,
            );
        }

        try {
            $response = Http::withToken($this->accessToken)
                ->get(self::API_BASE . '/v1/payments/' . rawurlencode((string) $paymentId));

            if (! $response->successful()) {
                Log::error('[MercadoPago] handleWebhook: payment lookup failed', [
                    'payment_id' => $paymentId,
                    'status'     => $response->status(),
                ]);
                return new GatewayResponse(
                    status:     PaymentStatus::Pending,
                    reference:  (string) $paymentId,
                    rawPayload: $payload,
                );
            }

            $payment = $response->json();

            return new GatewayResponse(
                status:         $this->mapStatus($payment['status'] ?? ''),
                reference:      (string) $paymentId,
                rawPayload:     $payment,
                // P-11: la preferencia se creó con external_reference = public_id del intent.
                intentPublicId: isset($payment['external_reference']) && $payment['external_reference'] !== ''
                    ? (string) $payment['external_reference']
                    : null,
                paidAmount:     isset($payment['transaction_amount']) ? (string) $payment['transaction_amount'] : null,
                paidCurrency:   isset($payment['currency_id']) ? (string) $payment['currency_id'] : null,
            );

        } catch (Throwable $e) {
            Log::error('[MercadoPago] handleWebhook exception', [
                'payment_id' => $paymentId,
                'message'    => $e->getMessage(),
            ]);
            return new GatewayResponse(
                status:     PaymentStatus::Pending,
                reference:  (string) $paymentId,
                rawPayload: $payload,
            );
        }
    }

    /**
     * MP sends: x-signature: ts=<timestamp>,v1=<hmac>
     * Signed manifest: "id:<data.id>;request-id:<x-request-id>;ts:<ts>;"
     *
     * @see https://www.mercadopago.com.mx/developers/es/docs/your-integrations/notifications/webhooks
     */
    public function validateWebhook(Request $request): bool
    {
        // P-02: falla cerrado. Un secreto vacío (variable de entorno mal escrita) nunca deja pasar peticiones.
        if (empty($this->webhookSecret)) {
            return $this->allowUnsignedWebhooks;
        }

        $xSignature = $request->header('x-signature', '');
        $xRequestId = $request->header('x-request-id', '');
        $dataId     = $this->signedDataId($request);

        $parts = [];
        foreach (explode(',', $xSignature) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $parts[trim($key)] = trim($value);
        }

        $ts = $parts['ts'] ?? '';
        $v1 = $parts['v1'] ?? '';

        if (! $ts || ! $v1) {
            return false;
        }

        if (! $this->isFresh($ts)) {
            return false;
        }

        $manifest = "id:{$dataId};request-id:{$xRequestId};ts:{$ts};";
        $expected = hash_hmac('sha256', $manifest, $this->webhookSecret);

        return hash_equals($expected, $v1);
    }

    /**
     * P-12: Mercado Pago firma el `data.id` del query string, en minúsculas. PHP convierte el
     * parámetro `data.id` de la URL en `data_id`, así que se lee del query string crudo; el
     * cuerpo queda solo como respaldo (los avisos de orden comercial no lo traen).
     */
    private function signedDataId(Request $request): string
    {
        $query = (string) $request->server('QUERY_STRING', '');

        if (preg_match('/(?:^|&)data\.id=([^&]*)/', $query, $match) === 1) {
            return mb_strtolower(rawurldecode($match[1]));
        }

        return mb_strtolower((string) $request->input('data.id', ''));
    }

    /** P-07: `ts` puede venir en segundos o en milisegundos; con tolerancia 0 no se comprueba. */
    private function isFresh(string $ts): bool
    {
        if ($this->signatureToleranceSeconds <= 0) {
            return true;
        }

        if (! ctype_digit($ts)) {
            return false;
        }

        $seconds = strlen($ts) > 11 ? intdiv((int) $ts, 1000) : (int) $ts;

        return abs(time() - $seconds) <= $this->signatureToleranceSeconds;
    }

    private function mapStatus(string $mpStatus): PaymentStatus
    {
        return match ($mpStatus) {
            'approved'      => PaymentStatus::Captured,
            'pending',
            'in_process',
            'authorized'    => PaymentStatus::Pending,
            'rejected',
            'cancelled'     => PaymentStatus::Failed,
            // S-08: un reembolso o contracargo no es un rechazo: el cobro existió y se devolvió.
            'refunded',
            'charged_back'  => PaymentStatus::Refunded,
            default         => PaymentStatus::Pending,
        };
    }
}
