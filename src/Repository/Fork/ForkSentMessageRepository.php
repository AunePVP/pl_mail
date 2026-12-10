<?php

declare(strict_types=1);

namespace App\Repository\Fork;

use App\Domain\Enum\Mail\LabelRole;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * FORK (FORK.md 29): which messages carry Sent, for the rows of the Sent list
 * (ForkSentView). The list's order is ForkSentOrder.
 */
final readonly class ForkSentMessageRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Which of these messages carry Sent — one statement for a page of rows.
     *
     * By role rather than by `Message::isFiledAsSent()`, which counts Drafts
     * too: an unsent reply is not what this conversation was sent as.
     *
     * Raw DBAL because message_label is a join table without an entity, and
     * the answer is ids: through the ORM this would load every message of the
     * page with its labels to read one role off them.
     *
     * @param non-empty-list<int> $messageIds
     *
     * @return list<int>
     */
    public function sentAmong(array $messageIds): array
    {
        $found = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT ml.message_id FROM message_label ml
                JOIN label l ON l.id = ml.label_id
                WHERE ml.message_id IN (:ids) AND l.role = :sent',
            ['ids' => $messageIds, 'sent' => LabelRole::Sent->value],
            ['ids' => ArrayParameterType::INTEGER],
        );

        return array_map(intval(...), $found);
    }
}
