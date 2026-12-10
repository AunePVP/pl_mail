<?php

declare(strict_types=1);

namespace App\Repository\Fork;

use App\Domain\Enum\Calendar\EventStatus;
use App\Entity\Calendar\CalendarEvent;
use App\Entity\User\User;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * FORK (FORK.md 16): the events a search may be about and the mail that
 * belongs to each, for ForkTripFinder — which decides what matches, what is
 * shown and in which order; this only says it to the database.
 *
 * @extends ServiceEntityRepository<CalendarEvent>
 */
final class ForkTripRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CalendarEvent::class);
    }

    /**
     * The user's events that start in a span of time, by start, cancelled
     * ones left out. At most 500: the words of the search are matched in PHP
     * (ForkTripFinder::matches()), so this is what there is to match against.
     *
     * @return list<CalendarEvent>
     */
    public function startingBetween(User $user, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return $this->createQueryBuilder('e')
            ->where('e.usr = :user')
            ->andWhere('e.startsAt >= :from AND e.startsAt < :to')
            ->andWhere('e.status != :cancelled')
            ->setParameter('user', $user)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->setParameter('cancelled', EventStatus::Cancelled)
            ->orderBy('e.startsAt', 'ASC')
            ->setMaxResults(500)
            ->getQuery()
            ->getResult();
    }

    /**
     * The user's events that touch a span of time, by start, cancelled ones
     * left out.
     *
     * @return list<CalendarEvent>
     */
    public function overlapping(User $user, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return $this->createQueryBuilder('e')
            ->where('e.usr = :user')
            // Overlapping the days, so a trip that began yesterday is this week's too.
            ->andWhere('e.startsAt < :to AND (e.endsAt >= :from OR (e.endsAt IS NULL AND e.startsAt >= :from))')
            ->andWhere('e.status != :cancelled')
            ->setParameter('user', $user)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->setParameter('cancelled', EventStatus::Cancelled)
            ->orderBy('e.startsAt', 'ASC')
            ->setMaxResults(200)
            ->getQuery()
            ->getResult();
    }

    /**
     * The mail an extractor read this event from (EventSourceLink), newest
     * first, the user's own only.
     *
     * Raw DBAL for rows in the shape mailNaming() gives, which has to be raw:
     * ForkTripFinder reads the two as one list, and a line in a panel wants
     * five columns of a mail, not the message.
     *
     * @return list<array<string, mixed>> id, thread_id, subject, sender, received_at
     */
    public function mailReadInto(CalendarEvent $event, User $user): array
    {
        return $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT m.id, m.thread_id, m.subject, coalesce(nullif(m.from_name, \'\'), m.from_address) AS sender, m.received_at
               FROM event_source_link l
               JOIN message m ON m.id = l.message_id
               JOIN account a ON a.id = m.account_id
              WHERE l.event_id = :event AND a.usr_id = :user
              ORDER BY m.received_at DESC
              LIMIT 50',
            ['event' => $event->id, 'user' => $user->id],
        );
    }

    /**
     * The user's mail whose subject names this event's flight or train
     * number, newest first.
     *
     * A flight number comes back every week. The parking booking for April's
     * XY 1234 names the same number as December's, so a mail is only this
     * trip's when it is not already another event's, came within the span
     * given, and no other XY 1234 on the calendar lies between it and this
     * one.
     *
     * Raw DBAL because the subject and the other events' titles are matched
     * with Postgres's regular expression operator (~*) and its word
     * boundaries (\m, \M), which DQL has no word for.
     *
     * @param string            $pattern the numbers as a POSIX regular expression
     * @param DateTimeImmutable $since   the earliest such a mail can be about this trip
     * @param DateTimeImmutable $until   the latest
     * @param DateTimeImmutable $start   when the event starts
     *
     * @return list<array<string, mixed>> id, thread_id, subject, sender, received_at
     */
    public function mailNaming(CalendarEvent $event, User $user, string $pattern, DateTimeImmutable $since, DateTimeImmutable $until, DateTimeImmutable $start): array
    {
        return $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT m.id, m.thread_id, m.subject, coalesce(nullif(m.from_name, \'\'), m.from_address) AS sender, m.received_at
               FROM message m
               JOIN account a ON a.id = m.account_id
              WHERE a.usr_id = :user
                AND m.received_at >= :since
                AND m.received_at < :until
                AND m.subject ~* :pattern
                AND NOT EXISTS (
                    SELECT 1 FROM event_source_link o WHERE o.message_id = m.id AND o.event_id <> :event
                )
                AND NOT EXISTS (
                    SELECT 1 FROM calendar_event e
                     WHERE e.usr_id = :user AND e.id <> :event AND e.status <> :cancelled
                       AND e.starts_at > m.received_at AND e.starts_at < :start
                       AND e.title ~* :pattern
                )
              ORDER BY m.received_at DESC
              LIMIT 50',
            [
                'user'      => $user->id,
                'event'     => $event->id,
                'cancelled' => EventStatus::Cancelled->value,
                'since'     => $since->format('Y-m-d H:i:s'),
                'until'     => $until->format('Y-m-d H:i:s'),
                'start'     => $start->format('Y-m-d H:i:s'),
                'pattern'   => $pattern,
            ],
        );
    }
}
