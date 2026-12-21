<?php

namespace App\Services\Ai\Providers;

use App\Services\Ai\DTOs\LlmRequestOptions;
use App\Services\Ai\DTOs\LlmTokenUsage;
use App\Services\Ai\Exceptions\AiProviderException;
use App\Services\Ai\Exceptions\AiRunCancelledException;
use Generator;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class ChatCompletionStream
{
    public const MAX_RAW_SSE_BYTES = 67_108_864;

    public const MAX_OUTPUT_BYTES = 2_097_152;

    public static function read(
        StreamInterface $body,
        LlmRequestOptions $options,
        int $estimatedPromptTokens = 0,
        float $guardIntervalSeconds = 0.5
    ): array {
        $message = ['content' => null, 'reasoning_content' => null];
        $calls = [];
        $finish = null;
        $usage = null;
        $stats = [
            'raw_bytes' => 0,
            'output_bytes' => 0,
            'started_at' => microtime(true),
            'finish_reason' => null,
            'reason' => null,
        ];
        $options->replyObserver?->__invoke(null);

        try {
            foreach (self::events($body, $options, $stats, $guardIntervalSeconds) as $event) {
                if ($event === '[DONE]') {
                    if ($finish === null) {
                        $stats['reason'] = 'missing_finish_reason';
                        throw AiProviderException::truncated();
                    }
                    if ($finish === 'tool_calls' && $calls === []) {
                        throw AiProviderException::invalidResponse();
                    }

                    ksort($calls);
                    $message['tool_calls'] = array_values($calls);

                    return ['choices' => [['message' => $message, 'finish_reason' => $finish]], 'usage' => $usage];
                }

                $chunk = LlmResponseValidator::object(json_decode($event, true));
                $usage = $chunk['usage'] ?? $usage;
                if (isset($chunk['error'])) {
                    throw AiProviderException::invalidResponse();
                }

                $choices = LlmResponseValidator::list($chunk['choices'] ?? null);
                if ($choices === []) {
                    continue;
                }

                $choice = LlmResponseValidator::object($choices[0]);
                $finish = LlmResponseValidator::optionalText($choice['finish_reason'] ?? null) ?? $finish;
                $stats['finish_reason'] = $finish;
                $delta = $choice['delta'] ?? [];
                if (! is_array($delta)) {
                    throw AiProviderException::invalidResponse();
                }

                if (filled($delta['refusal'] ?? null) || $finish === 'content_filter') {
                    throw AiProviderException::blockedResponse();
                }
                if (in_array($finish, ['insufficient_system_resource', 'aborted'], true)) {
                    $stats['reason'] = 'finish_reason_'.$finish;
                    throw AiProviderException::truncated();
                }

                $text = LlmResponseValidator::optionalText($delta['content'] ?? null);
                $reasoning = LlmResponseValidator::optionalText($delta['reasoning_content'] ?? null);
                if ($text !== null) {
                    $message['content'] .= $text;
                    $stats['output_bytes'] += strlen($text);
                }
                if ($reasoning !== null) {
                    $message['reasoning_content'] .= $reasoning;
                    $stats['output_bytes'] += strlen($reasoning);
                }
                foreach (LlmResponseValidator::list($delta['tool_calls'] ?? []) as $fragment) {
                    $stats['output_bytes'] += self::mergeToolCall($calls, LlmResponseValidator::object($fragment));
                }
                if ($stats['output_bytes'] > self::MAX_OUTPUT_BYTES) {
                    $stats['reason'] = 'output_limit';
                    throw AiProviderException::truncated();
                }

                if ($calls !== [] || $finish === 'tool_calls') {
                    $options->replyObserver?->__invoke(null);
                } elseif ($text !== null && $text !== '') {
                    $options->replyObserver?->__invoke($message['content']);
                }
            }

            $stats['reason'] = 'eof_without_done';
            throw AiProviderException::truncated();
        } catch (AiRunCancelledException $exception) {
            $options->replyObserver?->__invoke(null);
            self::recordPartialUsage($options, $usage, $message, $calls, $estimatedPromptTokens);

            throw $exception;
        } catch (AiProviderException $exception) {
            $options->replyObserver?->__invoke(null);
            if ($exception->errorCode === 'provider_response_truncated') {
                Log::warning('ai.stream.truncated', [
                    'reason' => $stats['reason'] ?? 'unknown',
                    'finish_reason' => $stats['finish_reason'],
                    'raw_bytes' => $stats['raw_bytes'],
                    'output_bytes' => $stats['output_bytes'],
                    'duration_ms' => (int) round((microtime(true) - $stats['started_at']) * 1000),
                ]);
                self::recordPartialUsage($options, $usage, $message, $calls, $estimatedPromptTokens);
            }

            throw $exception;
        } finally {
            $body->close();
        }
    }

    private static function recordPartialUsage(
        LlmRequestOptions $options,
        mixed $usage,
        array $message,
        array $calls,
        int $estimatedPromptTokens
    ): void {
        $partialUsage = LlmTokenUsageParser::openAi($usage);
        if ($partialUsage === null) {
            $outputChars = mb_strlen((string) ($message['content'] ?? ''))
                + mb_strlen((string) ($message['reasoning_content'] ?? ''))
                + ($calls !== [] ? mb_strlen((string) json_encode($calls, JSON_UNESCAPED_UNICODE)) : 0);
            $completionTokens = $outputChars > 0 ? max(1, (int) ceil($outputChars / 4)) : 0;
            $promptTokens = max(0, $estimatedPromptTokens);
            if ($promptTokens > 0 || $completionTokens > 0) {
                $partialUsage = new LlmTokenUsage(
                    promptTokens: $promptTokens,
                    completionTokens: $completionTokens,
                    totalTokens: $promptTokens + $completionTokens,
                    isComplete: false
                );
            }
        }
        $options->usageObserver?->__invoke($partialUsage);
    }

    private static function mergeToolCall(array &$calls, array $fragment): int
    {
        $index = $fragment['index'] ?? null;
        if (! is_int($index) || $index < 0 || $index >= 64) {
            throw AiProviderException::invalidResponse();
        }

        $call = $calls[$index] ?? ['id' => '', 'function' => ['name' => '', 'arguments' => '']];
        $addedBytes = 0;
        $id = LlmResponseValidator::optionalText($fragment['id'] ?? null);
        if ($id !== null && $id !== '') {
            if ($call['id'] !== '' && $call['id'] !== $id) {
                throw AiProviderException::invalidResponse();
            }
            $call['id'] = $id;
            $addedBytes += strlen($id);
        }
        $function = $fragment['function'] ?? [];
        if (! is_array($function)) {
            throw AiProviderException::invalidResponse();
        }
        foreach (['name', 'arguments'] as $field) {
            $piece = LlmResponseValidator::optionalText($function[$field] ?? null) ?? '';
            $call['function'][$field] .= $piece;
            $addedBytes += strlen($piece);
        }
        $calls[$index] = $call;

        return $addedBytes;
    }

    /** @return Generator<int, string> */
    private static function events(
        StreamInterface $body,
        LlmRequestOptions $options,
        array &$stats,
        float $guardIntervalSeconds = 0.5
    ): Generator {
        $buffer = '';
        $data = '';
        $bytes = 0;
        $guardAt = 0.0;
        $deadline = min($options->deadlineAt ?? INF, hrtime(true) / 1_000_000_000 + ($options->timeoutSeconds ?? 30));

        while (! $body->eof()) {
            $now = hrtime(true) / 1_000_000_000;
            if ($now >= $deadline) {
                throw AiProviderException::timeout();
            }
            if ($now >= $guardAt) {
                $options->ensureActive?->__invoke();
                $guardAt = $now + max(0.0, $guardIntervalSeconds);
            }
            try {
                $chunk = $body->read(8192);
            } catch (RuntimeException $exception) {
                if (hrtime(true) / 1_000_000_000 >= $deadline) {
                    throw AiProviderException::timeout();
                }

                throw AiProviderException::transportFailure($exception);
            }

            $bytes += strlen($chunk);
            $stats['raw_bytes'] = $bytes;
            if ($bytes > self::MAX_RAW_SSE_BYTES) {
                $stats['reason'] = 'raw_sse_byte_limit';
                throw AiProviderException::truncated();
            }
            $buffer .= $chunk;
            while (($newline = strpos($buffer, "\n")) !== false) {
                $line = rtrim(substr($buffer, 0, $newline), "\r");
                $buffer = substr($buffer, $newline + 1);
                if ($line === '' && $data !== '') {
                    yield rtrim($data, "\n");
                    $data = '';
                } elseif (str_starts_with($line, 'data:')) {
                    $data .= ltrim(substr($line, 5), ' ')."\n";
                }
            }
        }
    }
}
