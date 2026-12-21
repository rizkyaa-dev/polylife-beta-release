<?php

namespace Tests\Feature\Ai;

use App\Services\Ai\Contracts\LlmClientInterface;
use App\Services\Ai\DTOs\LlmMessage;
use App\Services\Ai\DTOs\LlmRequestOptions;
use App\Services\Ai\Exceptions\AiProviderException;
use App\Services\Ai\Providers\OpenAiLlmClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class OpenAiLlmClientTest extends TestCase
{
    #[DataProvider('localProviders')]
    public function test_local_provider_uses_its_api_base_and_only_its_own_token(
        string $provider,
        ?string $configuredBaseUrl,
        string $expectedEndpoint,
        ?string $apiKey
    ): void {
        config([
            'services.ai_provider' => $provider,
            'services.local_ai.base_url' => $configuredBaseUrl,
            'services.local_ai.model' => 'local/model',
            'services.local_ai.api_key' => $apiKey,
            'services.local_ai.streaming' => false,
            'services.openai.api_key' => 'unused-hosted-test-key',
        ]);
        $this->app->instance('env', 'local');
        Http::preventStrayRequests();
        Http::fake([$expectedEndpoint => Http::response([
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => 'Halo dari model lokal.'],
                'finish_reason' => 'stop',
            ]],
        ])]);

        $response = $this->app->make(LlmClientInterface::class)->chat(
            [new LlmMessage(role: 'user', content: 'Halo')],
            options: new LlmRequestOptions(replyObserver: static function (?string $text): void {})
        );

        $this->assertSame('Halo dari model lokal.', $response->content);
        Http::assertSent(function (Request $request) use ($expectedEndpoint, $apiKey): bool {
            return $request->url() === $expectedEndpoint
                && $request['model'] === 'local/model'
                && ! isset($request['stream'])
                && ($apiKey === null
                    ? ! $request->hasHeader('Authorization')
                    : $request->hasHeader('Authorization', 'Bearer '.$apiKey));
        });
    }

    public static function localProviders(): array
    {
        return [
            'LM Studio' => ['lmstudio', null, 'http://127.0.0.1:1234/v1/chat/completions', null],
            'vLLM' => ['vllm', '', 'http://127.0.0.1:8000/v1/chat/completions', null],
            'Ollama' => ['ollama', null, 'http://127.0.0.1:11434/v1/chat/completions', null],
            'custom' => ['openai-compatible', 'http://inference:8080/api/v1/', 'http://inference:8080/api/v1/chat/completions', 'local-test-token'],
        ];
    }

    public function test_lm_studio_auto_follows_loaded_chat_instance(): void
    {
        config([
            'services.ai_provider' => 'lmstudio',
            'services.local_ai.base_url' => 'http://inference:1234/proxy/v1/',
            'services.local_ai.model' => 'auto',
            'services.local_ai.api_key' => 'inventory-test-token',
        ]);
        $this->app->instance('env', 'local');
        Http::preventStrayRequests();
        Http::fake([
            'http://inference:1234/proxy/api/v1/models' => Http::response(['models' => [
                ['type' => 'llm', 'key' => 'previous-model', 'loaded_instances' => []],
                ['type' => 'embedding', 'loaded_instances' => [['id' => 'embedding-instance']]],
                ['type' => 'llm', 'key' => 'downloaded-key', 'loaded_instances' => [['id' => 'loaded-alias']]],
            ]]),
            'http://inference:1234/proxy/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Loaded model reply.'], 'finish_reason' => 'stop']],
            ]),
        ]);

        $response = $this->app->make(LlmClientInterface::class)->chat([new LlmMessage(role: 'user', content: 'Halo')]);

        $this->assertSame('Loaded model reply.', $response->content);
        Http::assertSentInOrder([
            fn (Request $request): bool => $request->method() === 'GET'
                && $request->url() === 'http://inference:1234/proxy/api/v1/models'
                && $request->hasHeader('Authorization', 'Bearer inventory-test-token'),
            fn (Request $request): bool => $request->method() === 'POST'
                && $request->url() === 'http://inference:1234/proxy/v1/chat/completions'
                && $request['model'] === 'loaded-alias',
        ]);
    }

    #[DataProvider('ambiguousLmStudioInventories')]
    public function test_lm_studio_auto_refuses_generation_without_one_loaded_chat_instance(array $instances, string $errorCode): void
    {
        config([
            'services.ai_provider' => 'lmstudio',
            'services.local_ai.base_url' => null,
            'services.local_ai.model' => 'auto',
            'services.local_ai.api_key' => null,
        ]);
        $this->app->instance('env', 'local');
        Http::preventStrayRequests();
        Http::fake(['http://127.0.0.1:1234/api/v1/models' => Http::response(['models' => [
            ['type' => 'llm', 'key' => 'downloaded-model', 'loaded_instances' => $instances],
        ]])]);

        try {
            $this->app->make(LlmClientInterface::class)->chat([new LlmMessage(role: 'user', content: 'Halo')]);
            $this->fail('Auto mode should stop before sending a generation request.');
        } catch (AiProviderException $exception) {
            $this->assertSame($errorCode, $exception->errorCode);
        }

        Http::assertSentCount(1);
    }

    public static function ambiguousLmStudioInventories(): array
    {
        return [
            'no loaded chat' => [[], 'lmstudio_no_loaded_model'],
            'multiple loaded chats' => [[['id' => 'first-model'], ['id' => 'second-model']], 'lmstudio_multiple_loaded_models'],
        ];
    }

    public function test_openai_client_sends_formatted_payload_and_parses_text_response(): void
    {
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'id' => 'chatcmpl-123',
                'object' => 'chat.completion',
                'created' => time(),
                'model' => 'gpt-4o-mini',
                'choices' => [
                    [
                        'index' => 0,
                        'message' => [
                            'role' => 'assistant',
                            'content' => 'Halo! Ini respons dari OpenAI.',
                        ],
                        'finish_reason' => 'stop',
                    ],
                ],
            ], 200),
        ]);

        $client = new OpenAiLlmClient(
            apiKey: 'sk-test-key-openai',
            model: 'gpt-4o-mini',
            baseUrl: 'https://api.openai.com/v1'
        );

        $messages = [
            new LlmMessage(role: 'user', content: 'Halo apa kabar?'),
        ];

        $response = $client->chat($messages, [], 'Kamu adalah asisten pintar.');

        $this->assertEquals('Halo! Ini respons dari OpenAI.', $response->content);
        $this->assertEmpty($response->toolCalls);
        $this->assertEquals('stop', $response->finishReason);

        Http::assertSent(function ($request) {
            $data = $request->data();

            return $request->hasHeader('Authorization', 'Bearer sk-test-key-openai')
                && $data['model'] === 'gpt-4o-mini'
                && $data['messages'][0]['role'] === 'system'
                && $data['messages'][0]['content'] === 'Kamu adalah asisten pintar.'
                && $data['messages'][1]['role'] === 'user'
                && $data['messages'][1]['content'] === 'Halo apa kabar?';
        });
    }

    public function test_openai_client_parses_tool_calls_accurately(): void
    {
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'id' => 'chatcmpl-456',
                'object' => 'chat.completion',
                'created' => time(),
                'model' => 'gpt-4o-mini',
                'choices' => [
                    [
                        'index' => 0,
                        'message' => [
                            'role' => 'assistant',
                            'content' => null,
                            'tool_calls' => [
                                [
                                    'id' => 'call_abc999',
                                    'type' => 'function',
                                    'function' => [
                                        'name' => 'create_keuangan',
                                        'arguments' => json_encode([
                                            'jenis' => 'pengeluaran',
                                            'kategori' => 'Makan',
                                            'nominal' => 35000,
                                            'deskripsi' => 'Ayam Bakar',
                                        ]),
                                    ],
                                ],
                            ],
                        ],
                        'finish_reason' => 'tool_calls',
                    ],
                ],
            ], 200),
        ]);

        $client = new OpenAiLlmClient(
            apiKey: 'sk-test-key-openai',
            model: 'gpt-4o-mini'
        );

        $tools = [
            [
                'name' => 'create_keuangan',
                'description' => 'Mencatat keuangan',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'nominal' => ['type' => 'number'],
                    ],
                ],
            ],
        ];

        $messages = [
            new LlmMessage(role: 'user', content: 'Catat pengeluaran makan 35rb'),
        ];

        $response = $client->chat($messages, $tools);

        $this->assertCount(1, $response->toolCalls);
        $toolCall = $response->toolCalls[0];
        $this->assertEquals('call_abc999', $toolCall->id);
        $this->assertEquals('create_keuangan', $toolCall->name);
        $this->assertEquals(35000, $toolCall->arguments['nominal']);
        $this->assertEquals('Ayam Bakar', $toolCall->arguments['deskripsi']);
        $this->assertEquals('tool_calls', $response->finishReason);
    }

    public function test_openai_client_throws_exception_on_api_error(): void
    {
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'error' => [
                    'message' => 'Incorrect API key provided.',
                    'type' => 'invalid_request_error',
                ],
            ], 401),
        ]);

        $client = new OpenAiLlmClient(apiKey: 'invalid-key');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Konfigurasi autentikasi penyedia AI ditolak.');

        $client->chat([new LlmMessage(role: 'user', content: 'Halo')]);
    }

    public function test_openai_client_normalizes_scalar_tool_arguments_without_type_error(): void
    {
        Http::fake(['https://api.openai.com/v1/chat/completions' => Http::response([
            'choices' => [[
                'message' => ['tool_calls' => [[
                    'id' => 'call_bad_args',
                    'function' => ['name' => 'get_pending_tasks', 'arguments' => '5'],
                ]]],
                'finish_reason' => 'tool_calls',
            ]],
        ])]);

        $response = (new OpenAiLlmClient(apiKey: 'test'))->chat([
            new LlmMessage(role: 'user', content: 'Lihat tugas'),
        ]);

        $this->assertSame([], $response->toolCalls[0]->arguments);
        $this->assertSame(
            'Argumen tool dari penyedia AI bukan objek JSON yang valid.',
            $response->toolCalls[0]->argumentError
        );
    }

    public function test_streaming_cancellation_reports_conservative_token_usage_to_usage_observer(): void
    {
        $chunks = [
            "data: ".json_encode(['choices' => [['delta' => ['content' => str_repeat('Halo dunia AI! ', 40)], 'finish_reason' => null]]])."\n\n",
            "data: ".json_encode(['choices' => [['delta' => ['content' => 'lanjutan'], 'finish_reason' => null]]])."\n\n",
            "data: [DONE]\n\n",
        ];

        $stream = new class($chunks) implements \Psr\Http\Message\StreamInterface
        {
            private int $index = 0;

            public function __construct(private array $chunks) {}

            public function __toString(): string { return implode('', $this->chunks); }
            public function close(): void {}
            public function detach() { return null; }
            public function getSize(): ?int { return null; }
            public function tell(): int { return $this->index; }
            public function eof(): bool { return $this->index >= count($this->chunks); }
            public function isSeekable(): bool { return false; }
            public function seek(int $offset, int $whence = SEEK_SET): void {}
            public function rewind(): void { $this->index = 0; }
            public function isWritable(): bool { return false; }
            public function write(string $string): int { return 0; }
            public function isReadable(): bool { return true; }
            public function read(int $length): string { return $this->chunks[$this->index++] ?? ''; }
            public function getContents(): string { return ''; }
            public function getMetadata(?string $key = null) { return null; }
        };

        $checks = 0;
        $observedUsage = null;
        $options = (new \App\Services\Ai\DTOs\LlmRequestOptions)
            ->withGuard(function () use (&$checks): void {
                $checks++;
                if ($checks >= 2) {
                    throw new \App\Services\Ai\Exceptions\AiRunCancelledException;
                }
            })
            ->withUsageObserver(function (?\App\Services\Ai\DTOs\LlmTokenUsage $usage) use (&$observedUsage): void {
                $observedUsage = $usage;
            });

        try {
            \App\Services\Ai\Providers\ChatCompletionStream::read($stream, $options, 120, 0.0);
            $this->fail('Expected AiRunCancelledException.');
        } catch (\App\Services\Ai\Exceptions\AiRunCancelledException) {
            $this->assertNotNull($observedUsage);
            $this->assertSame(120, $observedUsage->promptTokens);
            $this->assertGreaterThan(0, $observedUsage->completionTokens);
            $this->assertSame($observedUsage->promptTokens + $observedUsage->completionTokens, $observedUsage->totalTokens);
            $this->assertFalse($observedUsage->isComplete);
        }
    }

    public function test_streaming_truncation_logs_reason_and_reports_conservative_usage(): void
    {
        \Illuminate\Support\Facades\Log::spy();

        $chunks = [
            "data: ".json_encode(['choices' => [['delta' => ['reasoning_content' => str_repeat('a', 400)], 'finish_reason' => null]]])."\n\n",
            "data: ".json_encode(['choices' => [['delta' => ['content' => str_repeat('b', 400)], 'finish_reason' => null]]])."\n\n",
        ];

        $stream = $this->makeArrayStream($chunks);
        $observedUsage = null;
        $options = (new \App\Services\Ai\DTOs\LlmRequestOptions)
            ->withUsageObserver(function (?\App\Services\Ai\DTOs\LlmTokenUsage $usage) use (&$observedUsage): void {
                $observedUsage = $usage;
            });

        try {
            \App\Services\Ai\Providers\ChatCompletionStream::read($stream, $options, 250, 0.0);
            $this->fail('Expected truncated AiProviderException.');
        } catch (AiProviderException $exception) {
            $this->assertSame('provider_response_truncated', $exception->errorCode);
            $this->assertNotNull($observedUsage);
            $this->assertSame(250, $observedUsage->promptTokens);
            $this->assertSame(200, $observedUsage->completionTokens);
            $this->assertSame(450, $observedUsage->totalTokens);
            $this->assertFalse($observedUsage->isComplete);
        }

        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context): bool => $message === 'ai.stream.truncated'
                && ($context['reason'] ?? null) === 'eof_without_done'
                && ($context['output_bytes'] ?? 0) === 800);
    }

    public function test_streaming_allows_raw_sse_above_8mb_and_enforces_decoded_output_cap(): void
    {
        \Illuminate\Support\Facades\Log::spy();

        // > 9 MB of raw SSE keep-alive comments must NOT trigger truncation.
        $keepAlive = str_repeat(": keep-alive\n", 1024); // ~13 KB each
        $largeChunks = array_fill(0, 720, $keepAlive);
        $largeChunks[] = "data: ".json_encode(['choices' => [['delta' => ['content' => 'ok'], 'finish_reason' => 'stop']]])."\n\n";
        $largeChunks[] = "data: [DONE]\n\n";

        $data = \App\Services\Ai\Providers\ChatCompletionStream::read(
            $this->makeArrayStream($largeChunks),
            new \App\Services\Ai\DTOs\LlmRequestOptions,
            10,
            0.0
        );
        $this->assertSame('ok', $data['choices'][0]['message']['content']);

        // Decoded output > MAX_OUTPUT_BYTES must truncate with output_limit reason.
        $oversizeChunk = "data: ".json_encode(['choices' => [['delta' => ['content' => str_repeat('x', 1_100_000)], 'finish_reason' => null]]])."\n\n";
        try {
            \App\Services\Ai\Providers\ChatCompletionStream::read(
                $this->makeArrayStream([$oversizeChunk, $oversizeChunk]),
                new \App\Services\Ai\DTOs\LlmRequestOptions,
                10,
                0.0
            );
            $this->fail('Expected output_limit truncation.');
        } catch (AiProviderException $exception) {
            $this->assertSame('provider_response_truncated', $exception->errorCode);
        }

        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context): bool => $message === 'ai.stream.truncated'
                && ($context['reason'] ?? null) === 'output_limit');
    }

    /** @param list<string> $chunks */
    private function makeArrayStream(array $chunks): \Psr\Http\Message\StreamInterface
    {
        return new class($chunks) implements \Psr\Http\Message\StreamInterface
        {
            private int $index = 0;

            public function __construct(private array $chunks) {}

            public function __toString(): string { return implode('', $this->chunks); }
            public function close(): void {}
            public function detach() { return null; }
            public function getSize(): ?int { return null; }
            public function tell(): int { return $this->index; }
            public function eof(): bool { return $this->index >= count($this->chunks); }
            public function isSeekable(): bool { return false; }
            public function seek(int $offset, int $whence = SEEK_SET): void {}
            public function rewind(): void { $this->index = 0; }
            public function isWritable(): bool { return false; }
            public function write(string $string): int { return 0; }
            public function isReadable(): bool { return true; }
            public function read(int $length): string { return $this->chunks[$this->index++] ?? ''; }
            public function getContents(): string { return ''; }
            public function getMetadata(?string $key = null) { return null; }
        };
    }
}
