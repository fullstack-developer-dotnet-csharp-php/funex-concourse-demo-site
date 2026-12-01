<?php
declare(strict_types=1);

namespace App\Payments;

use App\Support\Log;
use RuntimeException;

final class Stripe
{
    private const BASE_URL = 'https://api.stripe.com/v1';

    public function __construct(
        private string $secret,
        private string $publishableKey,
        private string $webhookSecret
    ) {
        if ($secret === '' || $publishableKey === '') {
            throw new RuntimeException('Stripe Publishable key and Secret key are not set. Add them on the settings page.');
        }
    }

    public function publishableKey(): string
    {
        return $this->publishableKey;
    }

    public function createCheckoutSession(array $params): array
    {
        return $this->call('POST', '/checkout/sessions', $params);
    }

    public function getCheckoutSession(string $id): array
    {
        return $this->call('GET', '/checkout/sessions/' . rawurlencode($id), null);
    }

    public function verifyWebhook(string $rawBody, string $signatureHeader): bool
    {
        if ($this->webhookSecret === '' || $signatureHeader === '') {
            return false;
        }
        $parts = [];
        foreach (explode(',', $signatureHeader) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $parts[$key][] = $value;
        }
        $timestamp = $parts['t'][0] ?? '';
        if ($timestamp === '' || abs(time() - (int) $timestamp) > 300) {
            return false;
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $this->webhookSecret);
        foreach ($parts['v1'] ?? [] as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }
        return false;
    }

    private function call(string $method, string $path, ?array $body): array
    {
        $url = self::BASE_URL . $path;
        $form = $body === null ? null : http_build_query($body, '', '&', PHP_QUERY_RFC3986);
        $headers = [
            'Authorization: Bearer ' . $this->secret,
            'Accept: application/json',
        ];
        if ($form !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($form !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $form);
        }
        $t = microtime(true);
        $payload = curl_exec($ch);
        $millis = (microtime(true) - $t) * 1000;
        if ($payload === false) {
            $error = curl_error($ch);
            Log::apiCall($method, $url, 0, $millis, 0, null, $form, null, 'Stripe: ' . $error);
            throw new StripeException(0, 'NETWORK_ERROR', $error);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        Log::apiCall($method, $url, $status, $millis, strlen((string) $payload), (string) $payload, $form, null);
        $data = json_decode((string) $payload, true);
        if (!is_array($data)) {
            throw new StripeException($status, 'INVALID_RESPONSE', 'Stripe returned a body that is not JSON: ' . substr((string) $payload, 0, 200));
        }
        if ($status >= 400) {
            $err = $data['error'] ?? [];
            throw new StripeException($status, (string) ($err['code'] ?? $err['type'] ?? 'HTTP_' . $status), (string) ($err['message'] ?? 'Stripe request failed'));
        }
        return $data;
    }
}
