<?php

declare(strict_types=1);

namespace App\Repository\Fork;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * FORK (FORK.md 18): who a search result is from, as the panels above the
 * list name it (ForkSearchCandidates).
 */
final readonly class ForkSearchSenderRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * The sender of each thread's newest message: the name, or the address
     * where there is none.
     *
     * Raw DBAL because "the newest row of each thread" is DISTINCT ON, which
     * is Postgres's own and DQL has no word for; the other way is loading
     * every message of fifty conversations to read one name off each.
     *
     * @param list<int> $threadIds
     *
     * @return array<int, string> by thread id
     */
    public function newestByThread(array $threadIds): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT ON (thread_id) thread_id, coalesce(nullif(from_name, \'\'), from_address) AS sender
               FROM message
              WHERE thread_id IN (:ids)
              ORDER BY thread_id, received_at DESC NULLS LAST',
            ['ids' => $threadIds],
            ['ids' => ArrayParameterType::INTEGER],
        );

        $senders = [];

        foreach ($rows as $row) {
            $senders[(int) $row['thread_id']] = trim((string) $row['sender']);
        }

        return $senders;
    }
}
