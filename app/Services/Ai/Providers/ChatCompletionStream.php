<?php

namespace App\Services\Ai\Providers;

use App\Services\Ai\DTOs\LlmRequestOptions;
use App\Services\Ai\DTOs\LlmTokenUsage;
use App\Services\Ai\Exceptions\AiProviderException;
use App\Services\Ai\Exceptions\AiRunCancelledException;
use Generator;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class ChatCompletionStream
{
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
        $options->replyObserver?->__invoke(null);

        try {
            foreach (self::events($body, $options, $guardIntervalSeconds) as $event) {
                if ($event === '[DONE]') {
                    if ($finish === null) {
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
                $delta = $choice['delta'] ?? [];
                if (! is_array($delta)) {
                    throw AiProviderException::invalidResponse();
                }

                if (filled($delta['refusal'] ?? null) || $finish === 'content_filter') {
                    throw AiProviderException::blockedResponse();
                }
                if (in_array($finish, ['insufficient_system_resource', 'aborted'], true)) {
                    throw AiProviderException::truncated();
                }

                $text = LlmResponseValidator::optionalText($delta['content'] ?? null);
                $reasoning = LlmResponseValidator::optionalText($delta['reasoning_content'] ?? null);
                if ($text !== null) {
                    $message['content'] .= $text;
                }
                if ($reasoning !== null) {
                    $message['reasoning_content'] .= $reasoning;
                }
                foreach (LlmResponseValidator::list($delta['tool_calls'] ?? []) as $fragment) {
                    self::mergeToolCall($calls, LlmResponseValidator::object($fragment));
                }

                if ($calls !== [] || $finish === 'tool_calls') {
                    $options->replyObserver?->__invoke(null);
                } elseif ($text !== null && $text !== '') {
                    $options->replyObserver?->__invoke($message['content']);
                }
            }

            throw AiProviderException::truncated();
        } catch (AiRunCancelledException $exception) {
            $options->replyObserver?->__invoke(null);
            $cancelledUsage = LlmTokenUsageParser::openAi($usage);
            if ($cancelledUsage === null) {
                $outputChars = mb_strlen((string) ($message['content'] ?? ''))
                    + mb_strlen((string) ($message['reasoning_content'] ?? ''))
                    + ($calls !== [] ? mb_strlen((string) json_encode($calls, JSON_UNESCAPED_UNICODE)) : 0);
                $completionTokens = $outputChars > 0 ? max(1, (int) ceil($outputChars / 4)) : 0;
                $promptTokens = max(0, $estimatedPromptTokens);
                if ($promptTokens > 0 || $completionTokens > 0) {
                    $cancelledUsage = new LlmTokenUsage(
                        promptTokens: $promptTokens,
                        completionTokens: $completionTokens,
                        totalTokens: $promptTokens + $completionTokens,
                        isComplete: false
                    );
                }
            }
            $options->usageObserver?->__invoke($cancelledUsage);

            throw $exception;
        } catch (AiProviderException $exception) {
            $options->replyObserver?->__invoke(null);

            throw $exception;
        } finally {
            $body->close();
        }
    }

    private static function mergeToolCall(array &$calls, array $fragment): void
    {
        $index = $fragment['index'] ?? null;
        if (! is_int($index) || $index < 0 || $index >= 64) {
            throw AiProviderException::invalidResponse();
        }

        $call = $calls[$index] ?? ['id' => '', 'function' => ['name' => '', 'arguments' => '']];
        $id = LlmResponseValidator::optionalText($fragment['id'] ?? null);
        if ($id !== null && $id !== '') {
            if ($call['id'] !== '' && $call['id'] !== $id) {
                throw AiProviderException::invalidResponse();
            }
            $call['id'] = $id;
        }
        $function = $fragment['function'] ?? [];
        if (! is_array($function)) {
            throw AiProviderException::invalidResponse();
        }
        foreach (['name', 'arguments'] as $field) {
            $call['function'][$field] .= LlmResponseValidator::optionalText($function[$field] ?? null) ?? '';
        }
        $calls[$index] = $call;
    }

    /** @return Generator<int, string> */
    private static function events(StreamInterface $body, LlmRequestOptions $options, float $guardIntervalSeconds = 0.5): Generator
    {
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
            if ($bytes > 8_388_608) {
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
