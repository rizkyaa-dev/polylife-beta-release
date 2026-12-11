<?php

namespace App\Services\Ai\Subscription;

use Illuminate\Support\Facades\Http;
use RuntimeException;

final class MidtransSnapClient
{
    public function isConfigured(): bool
    {
        return filled($this->serverKey()) && filled($this->clientKey());
    }

    public function isProduction(): bool
    {
        return (bool) config('services.midtrans.is_production', false);
    }

    public function clientKey(): string
    {
        return trim((string) config('services.midtrans.client_key', ''));
    }

    public function snapJsUrl(): string
    {
        return $this->isProduction()
            ? 'https://app.midtrans.com/snap/snap.js'
            : 'https://app.sandbox.midtrans.com/snap/snap.js';
    }

    /**
     * @return list<string>
     */
    public function cspOrigins(): array
    {
        return $this->isProduction()
            ? ['https://app.midtrans.com', 'https://api.midtrans.com']
            : ['https://app.sandbox.midtrans.com', 'https://api.sandbox.midtrans.com'];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{token: string, redirect_url: string}
     */
    public function createTransaction(array $payload): array
    {
        $serverKey = $this->serverKey();
        if ($serverKey === '') {
            throw new RuntimeException('Midtrans server key belum dikonfigurasi.');
        }

        $url = $this->isProduction()
            ? 'https://app.midtrans.com/snap/v1/transactions'
            : 'https://app.sandbox.midtrans.com/snap/v1/transactions';

        $response = Http::withBasicAuth($serverKey, '')
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('services.midtrans.timeout_seconds', 15))
            ->post($url, $payload);

        if (! $response->successful()) {
            $messages = $response->json('error_messages');
            $detail = is_array($messages) ? implode('; ', array_map('strval', $messages)) : $response->reason();
            throw new RuntimeException('Gagal membuat transaksi Midtrans: '.($detail !== '' ? $detail : 'HTTP '.$response->status()));
        }

        $data = $response->json();
        $token = trim((string) ($data['token'] ?? ''));
        $redirectUrl = trim((string) ($data['redirect_url'] ?? ''));

        if ($token === '' || $redirectUrl === '') {
            throw new RuntimeException('Respons Midtrans Snap tidak menyertakan token pembayaran.');
        }

        return [
            'token' => $token,
            'redirect_url' => $redirectUrl,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getTransactionStatus(string $orderId): array
    {
        $serverKey = $this->serverKey();
        if ($serverKey === '') {
            throw new RuntimeException('Midtrans server key belum dikonfigurasi.');
        }

        $url = ($this->isProduction()
            ? 'https://api.midtrans.com/v2/'
            : 'https://api.sandbox.midtrans.com/v2/')
            .rawurlencode($orderId).'/status';

        $response = Http::withBasicAuth($serverKey, '')
            ->acceptJson()
            ->timeout((int) config('services.midtrans.timeout_seconds', 15))
            ->get($url);

        if (! $response->successful()) {
            throw new RuntimeException('Gagal memeriksa status transaksi ke Midtrans (HTTP '.$response->status().').');
        }

        $data = $response->json();
        if (! is_array($data) || empty($data['order_id'])) {
            throw new RuntimeException('Respons status transaksi Midtrans tidak valid.');
        }

        return $data;
    }

    public function verifySignature(string $orderId, string $statusCode, string $grossAmount, string $signatureKey): bool
    {
        $secret = trim((string) config('services.midtrans.signature_secret_key'));
        if ($secret === '') {
            $secret = $this->serverKey();
        }
        if ($secret === '' || $signatureKey === '') {
            return false;
        }

        $expected = hash('sha512', $orderId.$statusCode.$grossAmount.$secret);

        return hash_equals($expected, $signatureKey);
    }

    private function serverKey(): string
    {
        return trim((string) config('services.midtrans.server_key', ''));
    }
}
