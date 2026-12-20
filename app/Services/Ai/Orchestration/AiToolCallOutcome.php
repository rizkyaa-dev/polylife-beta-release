<?php

namespace App\Services\Ai\Orchestration;

final readonly class AiToolCallOutcome
{
    public const KIND_TOOL_RESULT = 'tool_result';

    public const KIND_COMPLETED_REPLY = 'completed_reply';

    public const KIND_AWAITING_SCIENCE = 'awaiting_science';

    /** @param  array<string, mixed>|null  $toolResult */
    private function __construct(
        public string $kind,
        public ?array $toolResult = null,
        public ?string $finalReply = null,
        public ?string $finalReasoningContent = null,
    ) {}

    /** @param  array<string, mixed>  $result */
    public static function toolResult(array $result): self
    {
        return new self(self::KIND_TOOL_RESULT, toolResult: $result);
    }

    public static function completedReply(string $reply, ?string $reasoningContent = null): self
    {
        return new self(self::KIND_COMPLETED_REPLY, finalReply: $reply, finalReasoningContent: $reasoningContent);
    }

    public static function awaitingScience(): self
    {
        return new self(self::KIND_AWAITING_SCIENCE);
    }
}
