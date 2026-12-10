<?php

declare(strict_types=1);

namespace App\Repository\Fork;

use App\Domain\Enum\Calendar\ExtractionKind;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;

/**
 * FORK (FORK.md 15): what reading travel bookings with the chat model asks
 * the database — which mail to read again (ForkLlmEventsCommand) and whether
 * a trip is on the calendar already (ForkLlmTravelExtractor).
 */
final readonly class ForkTravelRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * The mail received since a date whose subject matches, by id, Promotions
     * and Forums left out: an offer for a flight is not a flight.
     *
     * Raw DBAL because the subject is matched with Postgres's regular
     * expression operator (~*), which DQL has no word for, and because ids
     * are all that is wanted of a mailbox of fifty thousand messages.
     *
     * @param string $pattern a POSIX regular expression, matched without case
     *
     * @return list<int>
     */
    public function mailWithSubject(DateTimeImmutable $since, string $pattern): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            "SELECT m.id FROM message m
              WHERE m.received_at >= :since
                AND (m.category IS NULL OR m.category NOT IN ('promotions', 'forums'))
                AND m.subject ~* :subject
              ORDER BY m.id",
            ['since' => $since->format('Y-m-d H:i:s'), 'subject' => $pattern],
        ));
    }

    /**
     * Whether the user's calendar has an event of this kind at this instant
     * from a source that does not guess, and not cancelled.
     *
     * Raw DBAL because it is a yes or no about one row: nothing is hydrated,
     * and the extractor, which is asked in the middle of the extraction's own
     * unit of work, never touches the entity manager.
     */
    public function hasUnguessedEvent(int $userId, ?ExtractionKind $kind, DateTimeImmutable $startsAt): bool
    {
        return false !== $this->connection->fetchOne(
            "SELECT 1 FROM calendar_event
              WHERE usr_id = :user AND kind = :kind AND source <> 'llm'
                AND starts_at = :start AND status <> 'cancelled'
              LIMIT 1",
            [
                'user'  => $userId,
                'kind'  => $kind?->value,
                'start' => $startsAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ],
        );
    }
}
