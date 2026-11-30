<?php

namespace Tests\Unit\Ai;

use App\Services\Ai\DTOs\LlmMessage;
use App\Services\Ai\DTOs\LlmRequestOptions;
use App\Services\Ai\Exceptions\AiProviderException;
use App\Services\Ai\Providers\DeepSeekLlmClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiProviderTransportTest extends TestCase
{
    public function test_only_known_transport_timeout_is_classified_as_timeout(): void
    {
        foreach ([28 => 'provider_timeout', 6 => 'provider_connection_failed', 35 => 'provider_connection_failed', 56 => 'provider_connection_failed'] as $errno => $code) {
            $cause = new ConnectException('private transport details', new Request('POST', 'http://diagnostic.invalid'), null, ['errno' => $errno]);
            $error = AiProviderException::transportFailure(new ConnectionException('private transport details', 0, $cause));
            $this->assertSame($code, $error->errorCode);
            $this->assertStringNotContainsString('private transport', $error->getMessage());
        }
        $this->assertSame('provider_connection_failed', AiProviderException::transportFailure(new ConnectionException('unknown'))->errorCode);
    }

    public function test_deepseek_stream_delivers_only_visible_content_and_preserves_usage(): void
    {
        $events = ": keep-alive\r\n\r\n".implode("\r\n\r\n", [
            'data: {"choices":[{"delta":{"reasoning_content":"internal"}}]}',
            'data: {"choices":[{"delta":{"content":"Halo"}}]}',
            'data: {"choices":[{"delta":{"content":" dunia"},"finish_reason":"stop"}]}',
            'data: {"choices":[],"usage":{"prompt_tokens":5,"completion_tokens":3,"total_tokens":8}}',
            'data: [DONE]',
        ])."\r\n\r\n";
        Http::fake(['https://provider.invalid/*' => Http::response($events, 200, ['Content-Type' => 'text/event-stream'])]);
        $previews = [];
        $options = (new LlmRequestOptions)->withReplyObserver(function (?string $preview) use (&$previews): void {
            $previews[] = $preview;
        });

        $reply = (new DeepSeekLlmClient('test', baseUrl: 'https://provider.invalid'))->chat([new LlmMessage('user', 'Hai')], options: $options);

        $this->assertSame([null, 'Halo', 'Halo dunia'], $previews);
        $this->assertSame('Halo dunia', $reply->content);
        $this->assertSame('internal', $reply->reasoningContent);
        $this->assertSame(8, $reply->usage?->totalTokens);
        Http::assertSent(fn ($request) => $request['stream'] === true && $request['stream_options']['include_usage'] === true);
    }

    public function test_stream_reassembles_tool_arguments_and_clears_any_preview(): void
    {
        $events = implode("\n\n", [
            'data: {"choices":[{"delta":{"content":"Sebentar"}}]}',
            'data: {"choices":[{"delta":{"tool_calls":[{"index":0,"id":"call_1","function":{"name":"get_schedule","arguments":"{\"day\":"}}]}}]}',
            'data: {"choices":[{"delta":{"tool_calls":[{"index":0,"function":{"arguments":"2}"}}]},"finish_reason":"tool_calls"}]}',
            'data: [DONE]',
        ])."\n\n";
        Http::fake(['https://provider.invalid/*' => Http::response($events)]);
        $previews = [];
        $options = (new LlmRequestOptions)->withReplyObserver(function (?string $preview) use (&$previews): void {
            $previews[] = $preview;
        });

        $reply = (new DeepSeekLlmClient('test', baseUrl: 'https://provider.invalid'))->chat([new LlmMessage('user', 'Jadwal')], options: $options);

        $this->assertSame([null, 'Sebentar', null, null], $previews);
        $this->assertSame('call_1', $reply->toolCalls[0]->id);
        $this->assertSame('get_schedule', $reply->toolCalls[0]->name);
        $this->assertSame(['day' => 2], $reply->toolCalls[0]->arguments);
        $this->assertNull($reply->reasoningContent);
    }

    public function test_stream_disconnect_clears_the_preview_and_does_not_publish_a_final_answer(): void
    {
        $events = "data: {\"choices\":[{\"delta\":{\"content\":\"Belum selesai\"}}]}\n\n";
        Http::fake(['https://provider.invalid/*' => Http::response($events)]);
        $previews = [];
        $options = (new LlmRequestOptions)->withReplyObserver(function (?string $preview) use (&$previews): void {
            $previews[] = $preview;
        });

        try {
            (new DeepSeekLlmClient('test', baseUrl: 'https://provider.invalid'))->chat([new LlmMessage('user', 'Hai')], options: $options);
            $this->fail('Expected an incomplete provider response to fail.');
        } catch (AiProviderException $exception) {
            $this->assertSame('provider_response_truncated', $exception->errorCode);
            $this->assertSame([null, 'Belum selesai', null], $previews);
        }
    }
}
