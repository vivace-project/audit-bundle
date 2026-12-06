<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Tests\Support;

use Psr\Log\AbstractLogger;

/**
 * Counts the SQL statements DBAL's logging middleware reports, so tests and the benchmark can tell how many queries a
 * change costs; an in-memory database hides that cost in the time it takes.
 */
final class QueryCounter extends AbstractLogger
{
    public int $count = 0;

    /** @var list<string> the SQL of every statement, in order */
    public array $statements = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        if (str_starts_with((string) $message, 'Executing ')) {
            ++$this->count;
            $this->statements[] = \is_string($context['sql'] ?? null) ? $context['sql'] : (string) $message;
        }
    }

    /**
     * @return list<string> the statements since the given count that read
     */
    public function selectsSince(int $count): array
    {
        return array_values(array_filter(\array_slice($this->statements, $count), static fn (string $sql): bool => str_starts_with(ltrim($sql), 'SELECT')));
    }
}
