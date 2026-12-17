<?php

declare(strict_types=1);

namespace App\Repository\Fork;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageCategory;
use App\Entity\Mail\Message;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * FORK (FORK.md 39): the reads behind the chat view (ForkChat) — who the user
 * writes with, and the mail exchanged with one of them.
 *
 * Raw DBAL for all but the hydration: a person is not a row anywhere. It is an
 * address read out of a From column or out of the JSON recipient lists, and
 * the reads below group, de-duplicate (DISTINCT ON) and unpack JSON arrays,
 * none of which DQL can say.
 *
 * Every statement is scoped by the caller's account ids, bound as parameters;
 * the address asked for is only ever a filter value.
 *
 * Mail that is not between people is left out the same way everywhere
 * (see eligible()): drafts, the bin and Spam by the ids of their labels (as
 * FORK.md 36 asks a role, so the planner knows which label rows it means and
 * nothing is joined that would need DISTINCT), vanished rows, and incoming
 * mail the categoriser filed as promotions, updates or social.
 */
final readonly class ForkChatRepository
{
    /**
     * A From address counts as the user's own once it has sent this many
     * mails filed under Sent: one Sent mail from a stranger's address (a
     * forward kept in Sent by some client, a shared mailbox) must not hide
     * that stranger from the chat list, and the address someone really writes
     * with has hundreds.
     */
    public const int OWN_SENDER_MIN_SENT = 5;

    /** How many of the newest Sent mails ownAddresses() counts From addresses in. */
    public const int OWN_SENDER_RECENT_SENT = 400;

    /**
     * The local parts of machine senders, in Postgres ARE syntax — also valid
     * PCRE, so ForkChatAddress tests addresses with the very same pattern.
     * Anchored on both sides: "noreply", "no-reply+abc", "bounces-123" are
     * machines, "notifications.team" too; "noreplyjoe" is not.
     */
    public const string MACHINE_LOCAL_PART = '^(no[-_.]?reply|do[-_.]?not[-_.]?reply|mailer[-_.]?daemon|postmaster|notifications?|notify|bounces?)([-+_.].*)?$';

    /**
     * How far back the chat list looks: per account, its newest this many
     * received mails…
     */
    public const int RECEIVED_WINDOW = 3000;

    /** …plus the user's newest this many Sent mails across all accounts. */
    public const int SENT_WINDOW = 300;

    public function __construct(
        private Connection $connection,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * The ids of the user's labels with the roles the chat cares about, in one
     * read — Sent for "own", the others to leave out.
     *
     * @return array{sent: list<int>, excluded: list<int>}
     */
    public function roleLabelIds(int $userId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, role FROM label WHERE usr_id = :user AND role IN (:roles)',
            [
                'user'  => $userId,
                'roles' => [LabelRole::Sent->value, LabelRole::Drafts->value, LabelRole::Trash->value, LabelRole::Spam->value],
            ],
            ['roles' => ArrayParameterType::STRING],
        );

        $ids = ['sent' => [], 'excluded' => []];

        foreach ($rows as $row) {
            $ids[LabelRole::Sent->value === $row['role'] ? 'sent' : 'excluded'][] = (int) $row['id'];
        }

        return $ids;
    }

    /**
     * Every address the user writes as: the accounts' own, their aliases, and
     * every From address on at least OWN_SENDER_MIN_SENT of their Sent mails.
     *
     * The last part is not optional. Measured on a real account: of 18,777
     * Sent mails 540 were from the account's address and 18,227 from another
     * address its owner really writes with, which no account or alias row
     * names. One statement, by user id alone, so a page that only asks "is
     * this mine?" (fork_chat_counterpart()) pays one query for it; the Sent
     * labels are a sub-select here for the same reason.
     *
     * Only the newest OWN_SENDER_RECENT_SENT Sent mails are grouped (newest
     * by row id, straight off the message_label index), not all of them:
     * grouping all ~19,000 read each from the heap and cost 73 ms on every
     * opened conversation; the newest 400 cost 2.5 ms and name the addresses
     * that matter. An address not written from lately is not "own" here —
     * its old mail is still own by its Sent label.
     *
     * @return list<string> lower-cased and trimmed
     */
    public function ownAddresses(int $userId): array
    {
        $found = $this->connection->fetchFirstColumn(
            'SELECT lower(trim(a.email)) FROM account a WHERE a.usr_id = :user AND a.email IS NOT NULL
             UNION
             SELECT lower(trim(a.username)) FROM account a WHERE a.usr_id = :user AND a.username LIKE \'%@%\'
             UNION
             SELECT lower(trim(e.address)) FROM email_alias e JOIN account a ON a.id = e.account_id WHERE a.usr_id = :user
             UNION
             SELECT frequent.address FROM (
                 SELECT lower(trim(m.from_address)) AS address
                   FROM (SELECT ml.message_id FROM message_label ml
                          WHERE ml.label_id IN (SELECT l.id FROM label l WHERE l.usr_id = :user AND l.role = :sent)
                          ORDER BY ml.message_id DESC
                          LIMIT :recentSent) recent
                   JOIN message m ON m.id = recent.message_id
                  WHERE m.account_id IN (SELECT a.id FROM account a WHERE a.usr_id = :user)
                    AND m.from_address IS NOT NULL
                  GROUP BY 1
                 HAVING COUNT(*) >= :minimum
             ) frequent',
            ['user' => $userId, 'sent' => LabelRole::Sent->value, 'recentSent' => self::OWN_SENDER_RECENT_SENT, 'minimum' => self::OWN_SENDER_MIN_SENT],
            ['recentSent' => ParameterType::INTEGER, 'minimum' => ParameterType::INTEGER],
        );

        return array_values(array_filter(array_map(strval(...), $found), static fn (string $address): bool => '' !== $address));
    }

    /**
     * The people of the most recent mail, newest first, each with the newest
     * mail of the chat.
     *
     * Not over the whole mailbox: the window is each account's newest
     * RECEIVED_WINDOW received mails (one index range per account on
     * idx_message_account_received_at, through the LATERAL) plus the newest
     * SENT_WINDOW Sent mails, newest by row id straight off message_label.
     * On IMAP the Sent folder's copies carry received_at (all but 15 of
     * 18,777 on the real account), so the received window holds them
     * already; the Sent part is the safety net for backends whose sent
     * copies have none. Not "all Sent mail sorted by time": that read every
     * Sent mail from the heap (~100 ms) to keep a thousand. Somebody last
     * written with before that window is not listed; the chat itself,
     * opened from a mail, still is whole.
     *
     * A person is the sender of a mail that is not the user's own, or a To/Cc
     * recipient of one that is. Their name is the newest one any of those
     * rows carried; the search matches any name or the address.
     *
     * @param non-empty-list<int> $accountIds
     * @param array{sent: list<int>, excluded: list<int>} $labels
     * @param list<string> $own
     *
     * @return list<array{address: string, name: ?string, last_at: string, last_id: int, last_own: bool}>
     */
    public function recentPeople(array $accountIds, array $labels, array $own, ?string $search, int $limit): array
    {
        $searchSql = null === $search ? '' : 'HAVING bool_or(position(:search IN address) > 0 OR position(:search IN lower(coalesce(name, \'\'))) > 0)';

        $sql = sprintf(
            'WITH recv AS (
                SELECT w.id FROM unnest(CAST(:accountArray AS int[])) AS acc(id)
                CROSS JOIN LATERAL (
                    SELECT m.id FROM message m
                     WHERE m.account_id = acc.id AND m.received_at IS NOT NULL
                     ORDER BY m.received_at DESC NULLS LAST, m.id DESC
                     LIMIT :receivedWindow
                ) w
            ), sent AS (
                SELECT ml.message_id AS id FROM message_label ml
                 WHERE ml.label_id IN (:sent)
                 ORDER BY ml.message_id DESC
                 LIMIT :sentWindow
            ), win AS (
                SELECT id FROM recv UNION SELECT id FROM sent
            ), mail AS (
                SELECT m.id, COALESCE(m.received_at, m.sent_at, m.created_at) AS at,
                       m.from_address, m.from_name, m.to_addresses, m.cc_addresses, m.category,
                       %1$s AS own
                  FROM win JOIN message m ON m.id = win.id
                 WHERE m.account_id IN (:accounts) AND %2$s
            ), person AS (
                SELECT id, at, own, lower(trim(from_address)) AS address, NULLIF(trim(from_name), \'\') AS name
                  FROM mail
                 WHERE NOT own AND %3$s
                UNION ALL
                SELECT mail.id, mail.at, true, lower(trim(r.value ->> \'address\')), NULLIF(trim(r.value ->> \'name\'), \'\')
                  FROM mail
                 CROSS JOIN LATERAL (%4$s) r
                 WHERE mail.own
            ), ok AS (
                SELECT * FROM person
                 WHERE address LIKE \'%%_@_%%\'
                   AND address NOT IN (:own)
                   AND split_part(address, \'@\', 1) !~ :machine
            )
            SELECT address,
                   (array_agg(name ORDER BY at DESC, id DESC) FILTER (WHERE name IS NOT NULL))[1] AS name,
                   MAX(at) AS last_at,
                   (array_agg(id ORDER BY at DESC, id DESC))[1] AS last_id,
                   (array_agg(own ORDER BY at DESC, id DESC))[1] AS last_own
              FROM ok
             GROUP BY address
             %5$s
             ORDER BY last_at DESC, address
             LIMIT :limit',
            self::ownSql('m'),
            self::eligibleSql('m'),
            self::personalSql('category'),
            self::recipientsSql('mail'),
            $searchSql,
        );

        $parameters = [
            'accountArray'   => '{' . implode(',', $accountIds) . '}',
            'accounts'       => $accountIds,
            'receivedWindow' => self::RECEIVED_WINDOW,
            'sentWindow'     => self::SENT_WINDOW,
            'sent'           => self::ids($labels['sent']),
            'excluded'       => self::ids($labels['excluded']),
            'own'            => self::strings($own),
            'personal'       => self::personalCategories(),
            'machine'        => self::MACHINE_LOCAL_PART,
            'limit'          => $limit,
        ];
        $types = [
            'accounts' => ArrayParameterType::INTEGER,
            'sent'     => ArrayParameterType::INTEGER,
            'excluded' => ArrayParameterType::INTEGER,
            'own'      => ArrayParameterType::STRING,
            'personal' => ArrayParameterType::STRING,
            'limit'    => ParameterType::INTEGER,
        ];

        if (null !== $search) {
            $parameters['search'] = mb_strtolower($search);
        }

        $rows = $this->connection->fetchAllAssociative($sql, $parameters, $types);

        return array_map(static fn (array $row): array => [
            'address'  => (string) $row['address'],
            'name'     => null === $row['name'] ? null : (string) $row['name'],
            'last_at'  => (string) $row['last_at'],
            'last_id'  => (int) $row['last_id'],
            'last_own' => true === $row['last_own'] || 't' === $row['last_own'] || 1 === $row['last_own'],
        ], $rows);
    }

    /**
     * Unread mails from each of these people, under the chat's rules — the
     * same mail stored twice (two folders, two accounts) counted once.
     *
     * Over all their mail, not the list's window: an unread mail is unread
     * however old it is. `seen_at IS NULL` lets Postgres start from the small
     * set of unread rows (idx_message_unseen_mailbox is partial on it).
     *
     * @param non-empty-list<int> $accountIds
     * @param array{sent: list<int>, excluded: list<int>} $labels
     * @param list<string> $own
     * @param non-empty-list<string> $addresses
     *
     * @return array<string, int> by address
     */
    public function unreadFrom(array $accountIds, array $labels, array $own, array $addresses): array
    {
        $rows = $this->connection->fetchAllKeyValue(
            sprintf(
                'SELECT lower(trim(m.from_address)) AS address, COUNT(DISTINCT COALESCE(NULLIF(m.message_id, \'\'), \'#\' || m.id)) AS unread
                   FROM message m
                  WHERE m.account_id IN (:accounts)
                    AND m.seen_at IS NULL
                    AND lower(trim(m.from_address)) IN (:addresses)
                    AND %1$s
                    AND %2$s
                    AND NOT (%3$s)
                  GROUP BY 1',
                self::eligibleSql('m'),
                self::personalSql('m.category'),
                self::ownSql('m'),
            ),
            [
                'accounts'  => $accountIds,
                'addresses' => $addresses,
                'sent'      => self::ids($labels['sent']),
                'excluded'  => self::ids($labels['excluded']),
                'own'       => self::strings($own),
                'personal'  => self::personalCategories(),
            ],
            [
                'accounts'  => ArrayParameterType::INTEGER,
                'addresses' => ArrayParameterType::STRING,
                'sent'      => ArrayParameterType::INTEGER,
                'excluded'  => ArrayParameterType::INTEGER,
                'own'       => ArrayParameterType::STRING,
                'personal'  => ArrayParameterType::STRING,
            ],
        );

        $unread = [];

        foreach ($rows as $address => $count) {
            $unread[(string) $address] = (int) $count;
        }

        return $unread;
    }

    /**
     * The body columns of a few mails, for a one-line preview each — columns,
     * not entities, so sixty previews do not hydrate sixty Message objects.
     *
     * @param non-empty-list<int> $ids
     *
     * @return array<int, array{body_html_safe: ?string, body_text: ?string, subject: ?string}>
     */
    public function bodies(array $ids): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, body_html_safe, body_text, subject FROM message WHERE id IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER],
        );

        $bodies = [];

        foreach ($rows as $row) {
            $bodies[(int) $row['id']] = [
                'body_html_safe' => null === $row['body_html_safe'] ? null : (string) $row['body_html_safe'],
                'body_text'      => null === $row['body_text'] ? null : (string) $row['body_text'],
                'subject'        => null === $row['subject'] ? null : (string) $row['subject'],
            ];
        }

        return $bodies;
    }

    /**
     * One page of the chat with $address: newest first, $limit rows, older
     * than message $before when given.
     *
     * A mail is in the chat when $address sent it (and it is not the user's
     * own), or when it is the user's own and $address is among To or Cc. Two
     * branches, so the recipients' text is never computed for mail that is
     * not the user's own:
     *
     *  - theirs: by From, through the trigram index on from_address (ILIKE
     *    with the address escaped, then the exact comparison that keeps the
     *    meaning). 27 ms for a person with 2,922 mails.
     *  - own: the mail FROM one of the user's addresses, in one pass, then the
     *    cheap textual test on the recipients (position(), no LIKE whose
     *    wildcards an address may contain) and the exact one on the unpacked
     *    JSON. Found by address and not by the Sent label, on purpose: each
     *    reads the same ~19,000 rows (~100 ms) on the real account, but by
     *    address also finds the 937 own mails filed into folders, which no
     *    longer wear Sent, while by label would add only about ten mails sent
     *    from a From address used too rarely to count as own
     *    (ownAddresses()). Those few are not in the chat.
     *
     * The own branch is the floor of this statement — about 200 ms for the
     * busiest chat on 92,000 mails — because recipients are JSON columns with
     * no index. Going below needs an index on recipients (an expression index
     * or a table of them), which is a schema decision this view was built
     * without.
     *
     * Whether a found row is "own" is still the one rule (ownSql(): Sent label
     * or own address). The same mail stored twice — one Message-ID in two
     * folders, or the sent copy and the copy that came back — is one row: the
     * own copy when there is one, else the oldest. De-duplicated over the
     * whole chat before the page is cut, so two copies cannot land on two
     * pages.
     *
     * `last_at` on every row is the newest mail of the whole chat.
     *
     * @param non-empty-list<int> $accountIds
     * @param array{sent: list<int>, excluded: list<int>} $labels
     * @param list<string> $own
     *
     * @return list<array{id: int, own: bool, last_at: string}>
     */
    public function chatPage(array $accountIds, array $labels, array $own, string $address, ?int $before, int $limit): array
    {
        // No own address, no own branch: `ILIKE ANY` over an empty list is
        // not something to hand the driver.
        $ownBranch = [] === $own ? '' : sprintf(
            'UNION ALL
                SELECT m.id, NULLIF(m.message_id, \'\') AS message_id, COALESCE(m.received_at, m.sent_at, m.created_at) AS at, true AS own
                  FROM message m
                 WHERE m.account_id IN (:accounts)
                   AND m.from_address ILIKE ANY (ARRAY[:ownPatterns])
                   AND lower(trim(m.from_address)) IN (:own)
                   AND position(:address IN lower(COALESCE(m.to_addresses::text, \'\') || \' \' || COALESCE(m.cc_addresses::text, \'\'))) > 0
                   AND EXISTS (SELECT 1 FROM (%1$s) r WHERE lower(trim(r.value ->> \'address\')) = :address)
                   AND %2$s',
            self::recipientsSql('m'),
            self::eligibleSql('m'),
        );

        $sql = sprintf(
            'WITH chat AS (
                SELECT m.id, NULLIF(m.message_id, \'\') AS message_id, COALESCE(m.received_at, m.sent_at, m.created_at) AS at, false AS own
                  FROM message m
                 WHERE m.account_id IN (:accounts)
                   AND m.from_address ILIKE :addressPattern
                   AND lower(trim(m.from_address)) = :address
                   AND %1$s
                   AND %2$s
                   AND NOT (%3$s)
                %4$s
            ), uniq AS (
                SELECT DISTINCT ON (COALESCE(message_id, \'#\' || id)) id, at, own FROM chat
                 ORDER BY COALESCE(message_id, \'#\' || id), own DESC, id
            )
            SELECT id, own, (SELECT MAX(at) FROM uniq) AS last_at
              FROM uniq
             %5$s
             ORDER BY at DESC, id DESC
             LIMIT :limit',
            self::personalSql('m.category'),
            self::eligibleSql('m'),
            self::ownSql('m'),
            $ownBranch,
            null === $before ? '' : 'WHERE (at, id) < (SELECT c.at, c.id FROM chat c WHERE c.id = :before LIMIT 1)',
        );

        $parameters = [
            'accounts'       => $accountIds,
            'address'        => $address,
            'addressPattern' => self::likePattern($address),
            'sent'           => self::ids($labels['sent']),
            'excluded'       => self::ids($labels['excluded']),
            'own'            => self::strings($own),
            'personal'       => self::personalCategories(),
            'limit'          => $limit,
        ];
        $types = [
            'accounts' => ArrayParameterType::INTEGER,
            'sent'     => ArrayParameterType::INTEGER,
            'excluded' => ArrayParameterType::INTEGER,
            'own'      => ArrayParameterType::STRING,
            'personal' => ArrayParameterType::STRING,
            'limit'    => ParameterType::INTEGER,
        ];

        if ([] !== $own) {
            $parameters['ownPatterns'] = array_map(self::likePattern(...), $own);
            $types['ownPatterns']      = ArrayParameterType::STRING;
        }

        if (null !== $before) {
            $parameters['before'] = $before;
            $types['before']      = ParameterType::INTEGER;
        }

        $rows = $this->connection->fetchAllAssociative($sql, $parameters, $types);

        return array_map(static fn (array $row): array => [
            'id'      => (int) $row['id'],
            'own'     => true === $row['own'] || 't' === $row['own'] || 1 === $row['own'],
            'last_at' => (string) $row['last_at'],
        ], $rows);
    }

    /**
     * The unread mails $address sent the user — every copy, across the whole
     * chat and not one page — for "mark this chat read". The chat's incoming
     * branch (chatPage()) with `seen_at IS NULL`: the same eligibility, the
     * same trigram-index path. Own mail is never in it, so marking read cannot
     * touch it. Newest first, at most $limit.
     *
     * Not de-duplicated: a mail stored in two folders is two rows with two
     * flags on the server, and both are to be read.
     *
     * @param non-empty-list<int> $accountIds
     * @param array{sent: list<int>, excluded: list<int>} $labels
     * @param list<string> $own
     *
     * @return list<int>
     */
    public function unreadIdsFrom(array $accountIds, array $labels, array $own, string $address, int $limit): array
    {
        $ids = $this->connection->fetchFirstColumn(
            sprintf(
                'SELECT m.id
                   FROM message m
                  WHERE m.account_id IN (:accounts)
                    AND m.seen_at IS NULL
                    AND m.from_address ILIKE :addressPattern
                    AND lower(trim(m.from_address)) = :address
                    AND %1$s
                    AND %2$s
                    AND NOT (%3$s)
                  ORDER BY COALESCE(m.received_at, m.sent_at, m.created_at) DESC, m.id DESC
                  LIMIT :limit',
                self::personalSql('m.category'),
                self::eligibleSql('m'),
                self::ownSql('m'),
            ),
            [
                'accounts'       => $accountIds,
                'address'        => $address,
                'addressPattern' => self::likePattern($address),
                'sent'           => self::ids($labels['sent']),
                'excluded'       => self::ids($labels['excluded']),
                'own'            => self::strings($own),
                'personal'       => self::personalCategories(),
                'limit'          => $limit,
            ],
            [
                'accounts' => ArrayParameterType::INTEGER,
                'sent'     => ArrayParameterType::INTEGER,
                'excluded' => ArrayParameterType::INTEGER,
                'own'      => ArrayParameterType::STRING,
                'personal' => ArrayParameterType::STRING,
                'limit'    => ParameterType::INTEGER,
            ],
        );

        return array_values(array_map(intval(...), $ids));
    }

    /**
     * The mails of a chat page as entities, with what a bubble reads off them
     * — the thread and the labels fetch-joined, the parts in a second
     * statement — the way MessageRepository::forThreadView() loads a
     * conversation, and for the same reason: a part-less message asked lazily
     * is one query per bubble.
     *
     * @param non-empty-list<int> $ids
     *
     * @return array<int, Message> by id, in no particular order
     */
    public function hydrate(array $ids): array
    {
        /** @var list<Message> $messages */
        $messages = $this->em->createQueryBuilder()
            ->select('m', 't', 'l')
            ->from(Message::class, 'm')
            ->leftJoin('m.thread', 't')
            ->leftJoin('m.labels', 'l')
            ->where('m.id IN (:ids)')
            ->setParameter('ids', $ids, ArrayParameterType::INTEGER)
            ->getQuery()
            ->getResult();

        // Already managed, so this only initialises messageParts on them —
        // an empty collection too, for a message without any.
        $this->em->createQueryBuilder()
            ->select('m', 'p')
            ->from(Message::class, 'm')
            ->leftJoin('m.messageParts', 'p')
            ->where('m.id IN (:ids)')
            ->setParameter('ids', $ids, ArrayParameterType::INTEGER)
            ->getQuery()
            ->getResult();

        $byId = [];

        foreach ($messages as $message) {
            $byId[(int) $message->id] = $message;
        }

        return $byId;
    }

    /**
     * The mails these Message-IDs name, in the user's accounts — what the
     * bubbles of a page answer. One statement for the page (idx_message_message_id).
     * A copy that is still there wins over a vanished one, then the oldest.
     *
     * @param non-empty-list<int> $accountIds
     * @param non-empty-list<string> $messageIds normalised, as stored
     *
     * @return array<string, array{id: int, from_name: ?string, from_address: ?string, body_html_safe: ?string, body_text: ?string, subject: ?string}> by Message-ID
     */
    public function byMessageIds(array $accountIds, array $messageIds): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT ON (m.message_id) m.message_id, m.id, m.from_name, m.from_address, m.body_html_safe, m.body_text, m.subject
               FROM message m
              WHERE m.account_id IN (:accounts) AND m.message_id IN (:messageIds)
              ORDER BY m.message_id, (m.vanished_at IS NULL) DESC, m.id',
            ['accounts' => $accountIds, 'messageIds' => $messageIds],
            ['accounts' => ArrayParameterType::INTEGER, 'messageIds' => ArrayParameterType::STRING],
        );

        $found = [];

        foreach ($rows as $row) {
            $found[(string) $row['message_id']] = [
                'id'             => (int) $row['id'],
                'from_name'      => null === $row['from_name'] ? null : (string) $row['from_name'],
                'from_address'   => null === $row['from_address'] ? null : (string) $row['from_address'],
                'body_html_safe' => null === $row['body_html_safe'] ? null : (string) $row['body_html_safe'],
                'body_text'      => null === $row['body_text'] ? null : (string) $row['body_text'],
                'subject'        => null === $row['subject'] ? null : (string) $row['subject'],
            ];
        }

        return $found;
    }

    // ── the shared conditions ───────────────────────────────────────────

    /**
     * "This is the user's own mail": filed under one of their Sent labels, or
     * from one of their addresses (ownAddresses()) — the second is what makes
     * a mail they sent that came back into the Inbox (a Cc to themselves, a
     * second account) count as theirs.
     */
    private static function ownSql(string $alias): string
    {
        return sprintf(
            '(EXISTS (SELECT 1 FROM message_label own_label WHERE own_label.message_id = %1$s.id AND own_label.label_id IN (:sent))
              OR lower(trim(%1$s.from_address)) IN (:own))',
            $alias,
        );
    }

    /** Not vanished, and not a draft, in the bin or in Spam — by label ids. */
    private static function eligibleSql(string $alias): string
    {
        return sprintf(
            '%1$s.vanished_at IS NULL
             AND NOT EXISTS (SELECT 1 FROM message_label out_label WHERE out_label.message_id = %1$s.id AND out_label.label_id IN (:excluded))',
            $alias,
        );
    }

    /**
     * Mail between people, by the categoriser's verdict on the mail itself:
     * Primary, Forums or none. Asked of incoming mail only — the verdict is
     * about the sender, and on the user's own mail it says nothing.
     */
    private static function personalSql(string $column): string
    {
        return sprintf('(%1$s IS NULL OR %1$s IN (:personal))', $column);
    }

    /**
     * The To and Cc entries of a row as one set of JSON values. A column that
     * is null or not an array (389 real rows hold `[]`, older ones may hold
     * anything) gives none rather than an error.
     */
    private static function recipientsSql(string $alias): string
    {
        return sprintf(
            'SELECT to_entry.value FROM json_array_elements(CASE WHEN json_typeof(%1$s.to_addresses) = \'array\' THEN %1$s.to_addresses ELSE \'[]\'::json END) to_entry
             UNION ALL
             SELECT cc_entry.value FROM json_array_elements(CASE WHEN json_typeof(%1$s.cc_addresses) = \'array\' THEN %1$s.cc_addresses ELSE \'[]\'::json END) cc_entry',
            $alias,
        );
    }

    /**
     * The address as an ILIKE pattern matching itself alone: its own `\`, `%`
     * and `_` escaped (Postgres's default escape character is the backslash).
     */
    private static function likePattern(string $address): string
    {
        return addcslashes($address, '\\%_');
    }

    /** @return list<string> */
    private static function personalCategories(): array
    {
        return [MessageCategory::Primary->value, MessageCategory::Forums->value];
    }

    /**
     * Never an empty list: DBAL expands one to `IN (NULL)`, and `NOT … IN
     * (NULL)` is NULL — it would drop every row instead of none. 0 is no id.
     *
     * @param list<int> $ids
     *
     * @return non-empty-list<int>
     */
    private static function ids(array $ids): array
    {
        return [] === $ids ? [0] : $ids;
    }

    /**
     * The same for addresses: '' is no address.
     *
     * @param list<string> $strings
     *
     * @return non-empty-list<string>
     */
    private static function strings(array $strings): array
    {
        return [] === $strings ? [''] : $strings;
    }
}
