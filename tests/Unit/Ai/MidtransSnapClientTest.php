<?php

namespace Tests\Unit\Ai;

use App\Services\Ai\Subscription\MidtransSnapClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MidtransSnapClientTest extends TestCase
{
    public function test_verify_signature_accepts_valid_sha512_and_rejects_tampered_values(): void
    {
        config()->set('services.midtrans.server_key', 'SB-Mid-server-test-secret');
        config()->set('services.midtrans.client_key', 'SB-Mid-client-test-key');
        config()->set('services.midtrans.signature_secret_key', null);

        $client = app(MidtransSnapClient::class);
        $validSignature = hash('sha512', 'PLAI-1-TEST'.'200'.'29000.00'.'SB-Mid-server-test-secret');

        $this->assertTrue($client->isConfigured());
        $this->assertTrue($client->verifySignature('PLAI-1-TEST', '200', '29000.00', $validSignature));
        $this->assertFalse($client->verifySignature('PLAI-1-TEST', '200', '1000.00', $validSignature));
        $this->assertFalse($client->verifySignature('PLAI-1-TEST', '200', '29000.00', 'invalid'));

        config()->set('services.midtrans.server_key', '');
        $this->assertFalse($client->verifySignature('PLAI-1-TEST', '200', '29000.00', $validSignature));
    }

    public function test_webhook_signature_uses_the_separate_secret_when_configured(): void
    {
        config()->set([
            'services.midtrans.server_key' => 'fixture-api-key',
            'services.midtrans.signature_secret_key' => 'fixture-webhook-key',
        ]);
        $client = app(MidtransSnapClient::class);
        $payload = 'PLAI-1-TEST'.'200'.'29000.00';

        $this->assertTrue($client->verifySignature('PLAI-1-TEST', '200', '29000.00', hash('sha512', $payload.'fixture-webhook-key')));
        $this->assertFalse($client->verifySignature('PLAI-1-TEST', '200', '29000.00', hash('sha512', $payload.'fixture-api-key')));
    }

    public function test_create_transaction_uses_sandbox_or_production_endpoint(): void
    {
        config()->set('services.midtrans.is_production', false);
        config()->set('services.midtrans.server_key', 'SB-Mid-server-test-secret');
        config()->set('services.midtrans.client_key', 'SB-Mid-client-test-key');
        config()->set('services.midtrans.signature_secret_key', 'fixture-webhook-key');

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-token-123',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token-123',
            ], 201),
        ]);

        $result = app(MidtransSnapClient::class)->createTransaction([
            'transaction_details' => ['order_id' => 'PLAI-1', 'gross_amount' => 29000],
        ]);

        $this->assertSame('snap-token-123', $result['token']);
        $this->assertStringContainsString('snap-token-123', $result['redirect_url']);
        Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Basic '.base64_encode('SB-Mid-server-test-secret:')));
    }
}
