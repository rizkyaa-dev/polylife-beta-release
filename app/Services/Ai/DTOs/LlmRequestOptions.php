<?php

namespace App\Services\Ai\DTOs;

use App\Services\Ai\Enums\ThinkingEffort;
use Closure;

final class LlmRequestOptions
{
    public function __construct(
        public readonly ThinkingEffort $thinkingEffort = ThinkingEffort::High,
        public readonly ?int $timeoutSeconds = null,
        public readonly ?int $maxOutputTokens = null,
        public readonly ?float $deadlineAt = null,
        public readonly ?Closure $ensureActive = null,
        public readonly ?Closure $usageObserver = null,
        public readonly ?Closure $replyObserver = null
    ) {}

    public function forAttempt(int $timeoutSeconds, float $deadlineAt): self
    {
        return new self($this->thinkingEffort, $timeoutSeconds, $this->maxOutputTokens, $deadlineAt, $this->ensureActive, $this->usageObserver, $this->replyObserver);
    }

    public function withThinkingEffort(ThinkingEffort $thinkingEffort): self
    {
        return new self($thinkingEffort, $this->timeoutSeconds, $this->maxOutputTokens, $this->deadlineAt, $this->ensureActive, $this->usageObserver, $this->replyObserver);
    }

    public function withGuard(Closure $ensureActive): self
    {
        return new self($this->thinkingEffort, $this->timeoutSeconds, $this->maxOutputTokens, $this->deadlineAt, $ensureActive, $this->usageObserver, $this->replyObserver);
    }

    public function withUsageObserver(Closure $observer): self
    {
        return new self($this->thinkingEffort, $this->timeoutSeconds, $this->maxOutputTokens, $this->deadlineAt, $this->ensureActive, $observer, $this->replyObserver);
    }

    public function withReplyObserver(Closure $observer): self
    {
        return new self($this->thinkingEffort, $this->timeoutSeconds, $this->maxOutputTokens, $this->deadlineAt, $this->ensureActive, $this->usageObserver, $observer);
    }
}
