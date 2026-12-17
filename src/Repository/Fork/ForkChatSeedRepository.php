<?php

declare(strict_types=1);

namespace App\Repository\Fork;

use Doctrine\DBAL\Connection;

/**
 * FORK (FORK.md 39): exists only for app:test:seed-fork-chat, which has to
 * find what an earlier run of itself wrote. Not part of the feature, and not
 * in ForkChatRepository so that file stays about the chat.
 */
final readonly class ForkChatSeedRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * The threads holding a mail of the account whose Message-ID starts with
     * $prefix.
     *
     * @return list<int>
     */
    public function threadIdsByMessageIdPrefix(int $accountId, string $prefix): array
    {
        $ids = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT thread_id FROM message WHERE account_id = :account AND message_id LIKE :prefix AND thread_id IS NOT NULL',
            ['account' => $accountId, 'prefix' => $prefix . '%'],
        );

        return array_values(array_map(intval(...), $ids));
    }
}
