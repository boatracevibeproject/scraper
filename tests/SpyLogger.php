<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Keeps every record it is given so that a test can read them back.
 *
 * @author shimomo
 */
final class SpyLogger extends AbstractLogger
{
    /**
     * @var list<array{level: mixed, message: string, context: array<array-key, mixed>}>
     */
    public array $records = [];

    /**
     * @param mixed $level
     * @param string|\Stringable $message
     * @param array<array-key, mixed> $context
     * @return void
     */
    #[\Override]
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }
}
