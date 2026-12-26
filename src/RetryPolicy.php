<?php

declare(strict_types=1);

namespace ModernERP\MTConnect;

final readonly class RetryPolicy
{
    /** @param \Closure(int):void|null $sleep Receives milliseconds, for an event loop or tests. */
    public function __construct(
        public int $maxAttempts = 3,
        public int $initialDelayMs = 100,
        public int $maxDelayMs = 2000,
        private ?\Closure $sleep = null,
    ) {
        if ($maxAttempts < 1 || $maxAttempts > 10 || $initialDelayMs < 1 || $maxDelayMs < $initialDelayMs || $maxDelayMs > 60000) {
            throw new \InvalidArgumentException('Use 1 to 10 attempts and delays between 1 and 60000 ms in ascending order.');
        }
    }

    /** @internal */
    public function wait(int $attempt): void
    {
        $delay = min($this->maxDelayMs, $this->initialDelayMs << ($attempt - 1));
        if (null !== $this->sleep) {
            ($this->sleep)($delay);

            return;
        }
        usleep($delay * 1000);
    }
}
