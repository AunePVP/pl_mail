<?php

declare(strict_types=1);

namespace App\Repository\Fork;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * FORK (FORK.md 30): which mail that is about to be erased is filed under a
 * project, for the listener that watches the flush
 * (ForkProjektakteErasureListener).
 *
 * Raw DBAL on the connection, apart from ForkMessageProjectRepository: the
 * listener asks inside the flush, where it cannot depend on the entity
 * manager it is listening to, and it wants two ids per mail, not entities.
 */
final readonly class ForkMessageProjectErasureRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * The filed mails among these messages and in these accounts, read while
     * the assignments are still in the table (they go by ON DELETE CASCADE).
     *
     * @param list<int> $messageIds
     * @param list<int> $accountIds
     *
     * @return list<array{int, int}> account id and message id
     */
    public function filedAmong(array $messageIds, array $accountIds): array
    {
        $filed = $this->connection->fetchAllNumeric(
            <<<'SQL'
                SELECT m.account_id, m.id
                  FROM fork_message_project p
                  JOIN message m ON m.id = p.message_id
                 WHERE p.status = 'assigned'
                   AND (m.id IN (:messages) OR m.account_id IN (:accounts))
                SQL,
            // IN () is not SQL; 0 is no id.
            ['messages' => [] === $messageIds ? [0] : $messageIds, 'accounts' => [] === $accountIds ? [0] : $accountIds],
            ['messages' => ArrayParameterType::INTEGER, 'accounts' => ArrayParameterType::INTEGER],
        );

        return array_map(static fn (array $row): array => [(int) $row[0], (int) $row[1]], $filed);
    }
}
