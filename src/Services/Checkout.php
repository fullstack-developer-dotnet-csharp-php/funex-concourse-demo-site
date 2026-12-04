<?php
declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Models\Product;
use App\Payments\CashfreeException;
use App\Payments\Gateway;
use App\Payments\PendingStore;
use App\Payments\StripeException;
use App\Support\Config;
use App\Support\Log;
use App\Support\NotFoundException;
use RuntimeException;
use Throwable;

final class Checkout
{
    private const RETRY_WINDOW_SECONDS = 900;
    private const RETRY_INTERVAL_SECONDS = 20;

    public function __construct(private Concourse $api, private Gateway $gateway, private PendingStore $pending)
    {
    }

    public function quote(string $attractionId, Product $product, array $quantities, string $eventKey, string $visitDate): array
    {
        $prices = [];
        $currency = null;
        if ($product->needsEvent()) {
            if ($eventKey === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $visitDate)) {
                throw new RuntimeException('Choose a date before paying.');
            }
            $rows = $this->api->availability($attractionId, $product->id, $visitDate, $visitDate, true)['calendar'] ?? [];
            $row = null;
            foreach ($rows as $candidate) {
                if (($candidate['eventKey'] ?? null) === $eventKey) {
                    $row = $candidate;
                }
            }
            if ($row === null) {
                throw new RuntimeException('That date or time is no longer available. Pick another date.');
            }
            foreach ($row['offers'] as $o) {
                $prices[$o['offerId']] = ['price' => $o['price']['amount'] ?? null, 'currency' => $o['price']['currency'] ?? null, 'capacity' => $o['capacity'] ?? null];
            }
        } else {
            $fixed = [];
            foreach ($product->offers as $offer) {
                $fixed[$offer->offerId] = ['price' => $offer->price, 'currency' => $offer->currency, 'capacity' => $offer->maxQty];
            }
            if (array_filter($fixed, static fn(array $p) => $p['price'] === null)) {
                foreach ($this->api->pricing($attractionId, $product->id, true)['offers'] ?? [] as $row) {
                    $fixed[$row['offerId']] = ['price' => $row['price']['amount'] ?? null, 'currency' => $row['price']['currency'] ?? null, 'capacity' => $fixed[$row['offerId']]['capacity'] ?? null];
                }
            }
            $prices = $fixed;
        }

        $total = 0.0;
        foreach ($quantities as $offerId => $qty) {
            if (!isset($prices[$offerId]) || $prices[$offerId]['price'] === null) {
                throw new RuntimeException('No live price is available for ticket ' . $offerId . '.');
            }
            if ($prices[$offerId]['capacity'] !== null && $qty > $prices[$offerId]['capacity']) {
                throw new RuntimeException('Only ' . $prices[$offerId]['capacity'] . ' tickets are left for ticket ' . $offerId . '.');
            }
            $cur = (string) $prices[$offerId]['currency'];
            if ($currency !== null && $cur !== $currency) {
                throw new RuntimeException('Tickets with different currencies cannot be paid in one order.');
            }
            $currency = $cur;
            $total += (float) $prices[$offerId]['price'] * $qty;
        }
        if ($currency === null || $currency === '') {
            throw new RuntimeException('The ticket currency is not known, so a payment cannot be created.');
        }
        return ['amount' => round($total, 2), 'currency' => $currency];
    }

    public function start(string $attractionId, Product $product, array $body, array $quantities, array $customer, string $eventKey, string $visitDate): string
    {
        $quote = $this->quote($attractionId, $product, $quantities, $eventKey, $visitDate);
        $provider = $this->gateway->provider();
        $chargeCurrency = $provider === 'stripe' ? Config::string('payments.stripe.currency') : Config::string('payments.cashfree.currency');
        $charge = $quote['amount'];
        if (strtolower($quote['currency']) !== strtolower($chargeCurrency)) {
            $rate = Config::string('payments.fx_rate');
            if ($rate === '' || !is_numeric($rate)) {
                throw new RuntimeException('Tickets are priced in ' . $quote['currency'] . ' but payment is taken in ' . $chargeCurrency . '. Set an exchange rate on the settings page.');
            }
            $charge = round($quote['amount'] * (float) $rate, 2);
        }
        if ($charge < 1) {
            throw new RuntimeException('The amount to pay is below the minimum of 1 ' . $chargeCurrency . '.');
        }

        $id = $this->pending->create([
            'attractionId' => $attractionId,
            'productId' => $product->id,
            'productName' => $product->name,
            'body' => $body,
            'amount' => $quote['amount'],
            'currency' => $quote['currency'],
            'chargeAmount' => $charge,
            'chargeCurrency' => $chargeCurrency,
            'customer' => $customer,
            'provider' => $provider,
        ]);

        try {
            $result = $provider === 'stripe'
                ? $this->startStripe($id, $charge, $chargeCurrency, $product, $customer)
                : $this->startCashfree($id, $charge, $chargeCurrency, $product, $customer);
        } catch (Throwable $e) {
            $this->pending->mutate($id, static function (array $r) use ($e): array {
                $r['status'] = 'gateway_error';
                $r['error'] = $e->getMessage();
                return $r;
            });
            throw $e;
        }
        $this->pending->mutate($id, static function (array $r) use ($result): array {
            $r['status'] = 'awaiting_payment';
            return $r + $result;
        });
        Log::info('Payment started', ['ref' => $id, 'provider' => $provider, 'amount' => $charge, 'currency' => $chargeCurrency]);
        return $id;
    }

    private function startCashfree(string $id, float $charge, string $chargeCurrency, Product $product, array $customer): array
    {
        $meta = ['return_url' => abs_url('/pay/return?order_id={order_id}')];
        if (str_starts_with(base_url(), 'https://')) {
            $meta['notify_url'] = abs_url('/pay/webhook');
        } else {
            Log::notice('Payment webhook URL not sent because the site is not on https', ['base' => base_url()]);
        }
        $order = $this->gateway->cashfree()->createOrder([
            'order_id' => $id,
            'order_amount' => $charge,
            'order_currency' => $chargeCurrency,
            'order_note' => mb_substr($product->name, 0, 100),
            'customer_details' => [
                'customer_id' => $id,
                'customer_name' => trim($customer['first'] . ' ' . $customer['last']),
                'customer_email' => $customer['email'],
                'customer_phone' => $customer['phone'],
            ],
            'order_meta' => $meta,
        ]);
        if (empty($order['payment_session_id'])) {
            throw new RuntimeException('Cashfree did not return a payment session.');
        }
        return ['paymentSessionId' => $order['payment_session_id']];
    }

    private function startStripe(string $id, float $charge, string $chargeCurrency, Product $product, array $customer): array
    {
        $session = $this->gateway->stripe()->createCheckoutSession([
            'mode' => 'payment',
            'client_reference_id' => $id,
            'customer_email' => $customer['email'],
            'success_url' => abs_url('/pay/return?order_id=' . rawurlencode($id)),
            'cancel_url' => abs_url('/pay/checkout/' . rawurlencode($id)),
            'metadata' => ['order_id' => $id],
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => $chargeCurrency,
                    'unit_amount' => (int) round($charge * 100),
                    'product_data' => ['name' => mb_substr($product->name, 0, 250)],
                ],
            ]],
        ]);
        if (empty($session['id']) || empty($session['url'])) {
            throw new RuntimeException('Stripe did not return a checkout session.');
        }
        return ['stripeSessionId' => $session['id'], 'stripeCheckoutUrl' => $session['url']];
    }

    public function finalize(string $id): array
    {
        $record = $this->pending->get($id);
        if ($record === null) {
            throw new NotFoundException('Unknown payment reference.');
        }
        if (in_array($record['status'], ['booked', 'booking_failed'], true)) {
            return $record;
        }
        if ($record['status'] === 'booking_retry') {
            return $this->book($id, false);
        }

        $provider = $record['provider'] ?? 'cashfree';
        if ($provider === 'stripe') {
            $paid = $this->confirmStripe($id, $record);
        } else {
            $paid = $this->confirmCashfree($id, $record);
        }
        if ($paid === null) {
            return $this->pending->get($id);
        }

        return $this->book($id, false);
    }

    public function retry(string $id): array
    {
        $record = $this->pending->get($id);
        if ($record === null) {
            throw new NotFoundException('Unknown payment reference.');
        }
        if (!in_array($record['status'], ['booking_retry', 'booking_failed'], true)) {
            return $record;
        }
        return $this->book($id, true);
    }

    private function book(string $id, bool $force): array
    {
        return $this->pending->mutate($id, function (array $r) use ($id, $force): array {
            if ($r['status'] === 'booked') {
                return $r;
            }
            if ($r['status'] === 'booking_failed' && !$force) {
                return $r;
            }
            if ($r['status'] === 'booking_retry' && !$force && gmdate('c') < (string) ($r['nextRetryAt'] ?? '')) {
                return $r;
            }
            $r['attempts'] = (int) ($r['attempts'] ?? 0) + 1;
            try {
                $order = $this->api->purchase($r['attractionId'], $r['productId'], $r['body'], $id);
                $r['status'] = 'booked';
                $r['orderNumber'] = $order->orderNumber;
                unset($r['error'], $r['nextRetryAt']);
                Log::info('Booking created after payment', ['ref' => $id, 'order' => $order->orderNumber, 'attempts' => $r['attempts']]);
                TicketMailer::send($r);
            } catch (Throwable $e) {
                $r['error'] = $e->getMessage();
                $transient = $e instanceof ApiException && ($e->status === 0 || $e->status === 429 || $e->status >= 500 || $e->errorCode === 'IDEMPOTENCY_IN_FLIGHT');
                $r['firstFailedAt'] ??= gmdate('c');
                $expired = time() - strtotime((string) $r['firstFailedAt']) > self::RETRY_WINDOW_SECONDS;
                if ($transient && !$expired && !$force) {
                    $r['status'] = 'booking_retry';
                    $r['nextRetryAt'] = gmdate('c', time() + self::RETRY_INTERVAL_SECONDS);
                    Log::warning('Booking attempt failed, will retry with the same idempotency key', ['ref' => $id, 'attempt' => $r['attempts'], 'error' => $e->getMessage()]);
                } else {
                    $r['status'] = 'booking_failed';
                    unset($r['nextRetryAt']);
                    Log::critical('Payment taken but the booking failed. Refund or rebook manually', ['ref' => $id, 'attempts' => $r['attempts'], 'error' => $e->getMessage()]);
                }
            }
            return $r;
        });
    }

    private function confirmCashfree(string $id, array $record): ?bool
    {
        try {
            $cf = $this->gateway->cashfree()->getOrder($id);
        } catch (CashfreeException $e) {
            Log::exception($e, 'Could not confirm payment with Cashfree');
            throw $e;
        }
        $status = (string) ($cf['order_status'] ?? '');
        if ($status !== 'PAID') {
            $this->pending->mutate($id, static function (array $r) use ($status): array {
                $r['gatewayStatus'] = $status;
                if (in_array($status, ['EXPIRED', 'TERMINATED', 'TERMINATION_REQUESTED'], true)) {
                    $r['status'] = 'payment_failed';
                }
                return $r;
            });
            return null;
        }
        if (abs((float) ($cf['order_amount'] ?? 0) - (float) $record['chargeAmount']) > 0.001 || ($cf['order_currency'] ?? '') !== $record['chargeCurrency']) {
            Log::critical('Paid amount does not match the checkout amount', ['ref' => $id, 'expected' => $record['chargeAmount'], 'got' => $cf['order_amount'] ?? null]);
            throw new RuntimeException('The paid amount does not match the order. Contact support with reference ' . $id . '.');
        }
        return true;
    }

    private function confirmStripe(string $id, array $record): ?bool
    {
        try {
            $session = $this->gateway->stripe()->getCheckoutSession($record['stripeSessionId'] ?? $id);
        } catch (StripeException $e) {
            Log::exception($e, 'Could not confirm payment with Stripe');
            throw $e;
        }
        $status = (string) ($session['payment_status'] ?? '');
        if ($status !== 'paid') {
            $this->pending->mutate($id, static function (array $r) use ($session): array {
                $r['gatewayStatus'] = (string) ($session['status'] ?? $session['payment_status'] ?? '');
                if (($session['status'] ?? '') === 'expired') {
                    $r['status'] = 'payment_failed';
                }
                return $r;
            });
            return null;
        }
        $paidAmount = ((int) ($session['amount_total'] ?? 0)) / 100;
        if (abs($paidAmount - (float) $record['chargeAmount']) > 0.001 || strtolower((string) ($session['currency'] ?? '')) !== strtolower((string) $record['chargeCurrency'])) {
            Log::critical('Paid amount does not match the checkout amount', ['ref' => $id, 'expected' => $record['chargeAmount'], 'got' => $paidAmount]);
            throw new RuntimeException('The paid amount does not match the order. Contact support with reference ' . $id . '.');
        }
        return true;
    }
}
