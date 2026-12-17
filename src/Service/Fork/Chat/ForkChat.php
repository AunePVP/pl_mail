<?php

declare(strict_types=1);

namespace App\Service\Fork\Chat;

use App\Domain\Helper\MessageIdHelper;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Repository\Fork\ForkChatRepository;
use App\Service\Imap\MessageThreader;
use App\Service\Mail\UserAccounts;
use App\Service\User\UserTimezoneResolver;

/**
 * FORK (FORK.md 39): the chat view — all mail exchanged with one person as a
 * single timeline of bubbles, whatever conversation each mail belongs to.
 *
 * Read-only by design: opening a chat marks nothing read and retires no
 * "new" badge (which is why the list is not drawn through ThreadListRenderer).
 * The chat is a second way to look at mail the conversation view owns.
 *
 * "Own" mail is mail filed under Sent or sent from one of the user's
 * addresses (ForkChatOwnAddresses), across every account the mail sidebar
 * shows (UserAccounts::inMail()) — a person is the same person whichever
 * account they wrote to.
 */
final readonly class ForkChat
{
    /** Bubbles per page. */
    public const int PAGE_SIZE = 40;

    /** Rows of the chat list. */
    public const int PEOPLE_LIMIT = 60;

    /** Characters of the chat list's preview line. */
    private const int PREVIEW_LENGTH = 120;

    /** Characters of a reference strip's line. */
    private const int REFERENCE_LENGTH = 140;

    public function __construct(
        private ForkChatRepository $chats,
        private ForkChatOwnAddresses $ownAddresses,
        private UserAccounts $accounts,
        private ForkChatTextExtractor $extractor,
        private MessageThreader $threader,
        private UserTimezoneResolver $timezones,
    ) {
    }

    /**
     * The chat list: people the user exchanged mail with, newest first.
     *
     * Drawn from a window of recent mail (ForkChatRepository::recentPeople()),
     * not the whole mailbox; the unread counts are over all of a person's mail.
     *
     * @return list<ForkChatPerson>
     */
    public function people(User $user, ?string $search = null): array
    {
        $accountIds = $this->accountIds($user);

        if ([] === $accountIds) {
            return [];
        }

        $search = null === $search ? null : trim($search);
        $labels = $this->chats->roleLabelIds((int) $user->id);
        $own    = $this->ownAddresses->of($user);
        $rows   = $this->chats->recentPeople($accountIds, $labels, $own, '' === $search ? null : $search, self::PEOPLE_LIMIT);

        if ([] === $rows) {
            return [];
        }

        $addresses = array_values(array_map(static fn (array $row): string => $row['address'], $rows));
        $unread    = $this->chats->unreadFrom($accountIds, $labels, $own, $addresses);
        $bodies    = $this->chats->bodies(array_values(array_map(static fn (array $row): int => $row['last_id'], $rows)));

        $people = [];

        foreach ($rows as $row) {
            $body = $bodies[$row['last_id']] ?? null;
            $text = null === $body ? '' : $this->extractor->fromBodies($body['body_html_safe'], $body['body_text'], $body['subject'])->text;

            $people[] = new ForkChatPerson(
                address: $row['address'],
                name: $row['name'] ?? $row['address'],
                lastAt: new \DateTimeImmutable($row['last_at']),
                preview: self::line($text, self::PREVIEW_LENGTH),
                lastOwn: $row['last_own'],
                unread: $unread[$row['address']] ?? 0,
            );
        }

        return $people;
    }

    /**
     * The chat with one person: the newest PAGE_SIZE mails, or the PAGE_SIZE
     * before message id $before.
     *
     * A page with no items is "no mail with this person" (or nothing older
     * than $before); the controller answers the first with a 404. The page's
     * person carries the time of the chat's newest mail, and the newest name
     * seen on this page.
     *
     * DAY items are placed by the calendar day in the user's own timezone;
     * their `at` is the exact time of the bubble below, for the template to
     * format. A page above another starts with its own DAY and SUBJECT items,
     * so where two pages meet on the same day the template may see the day
     * twice and can drop the second.
     */
    public function with(User $user, string $address, ?int $before = null): ForkChatPage
    {
        $address    = ForkChatAddress::normalise($address);
        $accountIds = $this->accountIds($user);
        $nobody     = new ForkChatPage(new ForkChatPerson($address, $address, new \DateTimeImmutable()), []);

        if ([] === $accountIds || false === ForkChatAddress::isAddress($address) || true === $this->ownAddresses->contains($user, $address)) {
            return $nobody;
        }

        $labels = $this->chats->roleLabelIds((int) $user->id);
        $rows   = $this->chats->chatPage($accountIds, $labels, $this->ownAddresses->of($user), $address, $before, self::PAGE_SIZE + 1);

        if ([] === $rows) {
            return $nobody;
        }

        $olderBefore = null;

        if (count($rows) > self::PAGE_SIZE) {
            $rows        = array_slice($rows, 0, self::PAGE_SIZE);
            $olderBefore = $rows[self::PAGE_SIZE - 1]['id'];
        }

        // Oldest first, as the chat reads.
        $rows     = array_reverse($rows);
        $messages = $this->chats->hydrate(array_values(array_map(static fn (array $row): int => $row['id'], $rows)));

        /** @var list<array{message: Message, own: bool}> $bubbles */
        $bubbles = [];

        foreach ($rows as $row) {
            if (isset($messages[$row['id']])) {
                $bubbles[] = ['message' => $messages[$row['id']], 'own' => $row['own']];
            }
        }

        $person = new ForkChatPerson(
            address: $address,
            name: self::nameOf($address, $bubbles),
            lastAt: new \DateTimeImmutable($rows[0]['last_at']),
        );

        $latestIncoming = null;

        foreach ($bubbles as $bubble) {
            if (false === $bubble['own']) {
                $latestIncoming = $bubble['message'];
            }
        }

        return new ForkChatPage($person, $this->items($user, $accountIds, $bubbles), $olderBefore, $latestIncoming);
    }

    /**
     * Separators and bubbles for a page, oldest first.
     *
     * @param non-empty-list<int>                          $accountIds
     * @param list<array{message: Message, own: bool}> $bubbles
     *
     * @return list<ForkChatItem>
     */
    private function items(User $user, array $accountIds, array $bubbles): array
    {
        $zone = $this->timezones->resolve($user);

        // Which Message-ID is which bubble, to find a parent on the page.
        $onPage = [];

        foreach ($bubbles as $bubble) {
            $key = self::messageIdOf($bubble['message']);

            if (null !== $key) {
                $onPage[$key] ??= $bubble['message'];
            }
        }

        // The parents that are not on the page, in one read.
        $wanted = [];

        foreach ($bubbles as $bubble) {
            $parent = self::parentIdOf($bubble['message']);

            if (null !== $parent && false === isset($onPage[$parent])) {
                $wanted[$parent] = $parent;
            }
        }

        $elsewhere = [] === $wanted ? [] : $this->chats->byMessageIds($accountIds, array_values($wanted));

        $ownIds = [];

        foreach ($bubbles as $bubble) {
            $ownIds[(int) $bubble['message']->id] = $bubble['own'];
        }

        /** @var array<int, ForkChatText> $texts */
        $texts = [];

        foreach ($bubbles as $bubble) {
            $texts[(int) $bubble['message']->id] = $this->extractor->of($bubble['message']);
        }

        $items       = [];
        $lastDay     = null;
        $lastSubject = null;
        $above       = null;

        foreach ($bubbles as $bubble) {
            $message = $bubble['message'];
            $at      = self::timeOf($message);
            $day     = $at->setTimezone($zone)->format('Y-m-d');

            if ($day !== $lastDay) {
                $items[] = new ForkChatItem(ForkChatItem::DAY, at: $at);
                $lastDay = $day;
            }

            $subject = $this->threader->normalizeSubject($message->subject);

            if ($subject !== $lastSubject) {
                $items[]     = new ForkChatItem(ForkChatItem::SUBJECT, subject: $this->shownSubject($message->subject, $subject));
                $lastSubject = $subject;
            }

            $text = $texts[(int) $message->id];

            $items[] = new ForkChatItem(
                ForkChatItem::BUBBLE,
                at: $at,
                message: $message,
                text: $text,
                own: $bubble['own'],
                reference: $this->referenceOf($user, $message, $text, $above, $onPage, $elsewhere, $texts, $ownIds),
            );

            $above = $message;
        }

        return $items;
    }

    /**
     * The strip naming what a bubble answers — the answered mail itself when
     * the mailbox holds it, else what the reply quoted; none when the answer
     * is to the bubble right above (obvious, as in a messenger) or when the
     * mail answers nothing.
     *
     * Only for a mail with In-Reply-To: without it, which mail a quote is of
     * cannot be told, and the bubble above is the likeliest — the case the
     * strip is left out for.
     *
     * @param array<string, Message>                                                                                                   $onPage
     * @param array<string, array{id: int, from_name: ?string, from_address: ?string, body_html_safe: ?string, body_text: ?string, subject: ?string}> $elsewhere
     * @param array<int, ForkChatText>                                                                                                 $texts
     * @param array<int, bool>                                                                                                         $ownIds bubble message id => own
     */
    private function referenceOf(User $user, Message $message, ForkChatText $text, ?Message $above, array $onPage, array $elsewhere, array $texts, array $ownIds): ?ForkChatReference
    {
        $parent = self::parentIdOf($message);

        if (null === $parent) {
            return null;
        }

        if (null !== $above && self::messageIdOf($above) === $parent) {
            return null;
        }

        if (isset($onPage[$parent])) {
            $answered = $onPage[$parent];

            return new ForkChatReference(
                author: self::authorOf($answered->fromName, $answered->fromAddress),
                text: self::line(($texts[(int) $answered->id] ?? $this->extractor->of($answered))->text, self::REFERENCE_LENGTH),
                messageId: (int) $answered->id,
                inChat: true,
                own: $ownIds[(int) $answered->id] ?? false,
            );
        }

        if (isset($elsewhere[$parent])) {
            $row = $elsewhere[$parent];

            return new ForkChatReference(
                author: self::authorOf($row['from_name'], $row['from_address']),
                text: self::line($this->extractor->fromBodies($row['body_html_safe'], $row['body_text'], $row['subject'])->text, self::REFERENCE_LENGTH),
                messageId: $row['id'],
                own: $this->ownAddresses->contains($user, $row['from_address']),
            );
        }

        if (null !== $text->quoteText && '' !== trim($text->quoteText)) {
            return new ForkChatReference(
                author: (string) $text->quoteAuthor,
                text: self::line($text->quoteText, self::REFERENCE_LENGTH),
            );
        }

        return null;
    }

    /**
     * The subject as written, without its reply prefixes. MessageThreader
     * strips them and lower-cases; the original's tail is taken when it is
     * the same text, and the subject as written otherwise.
     */
    private function shownSubject(?string $subject, string $normalised): string
    {
        $subject = trim((string) $subject);
        $tail    = mb_substr($subject, mb_strlen($subject) - mb_strlen($normalised));

        return mb_strtolower($tail) === $normalised ? $tail : $subject;
    }

    /** @return list<int> */
    private function accountIds(User $user): array
    {
        return array_values(array_map(static fn (Account $account): int => (int) $account->id, $this->accounts->inMail($user)));
    }

    /**
     * The newest name the person wrote under on this page, else the newest
     * name the user addressed them by, else the address.
     *
     * @param list<array{message: Message, own: bool}> $bubbles
     */
    private static function nameOf(string $address, array $bubbles): string
    {
        $addressed = null;

        foreach (array_reverse($bubbles) as $bubble) {
            $message = $bubble['message'];

            if (false === $bubble['own']) {
                $name = trim((string) $message->fromName);

                if ('' !== $name) {
                    return $name;
                }

                continue;
            }

            if (null !== $addressed) {
                continue;
            }

            foreach ([...($message->toAddresses ?? []), ...($message->ccAddresses ?? [])] as $recipient) {
                if (is_array($recipient) && ForkChatAddress::normalise(is_string($recipient['address'] ?? null) ? $recipient['address'] : null) === $address) {
                    $name = trim(is_string($recipient['name'] ?? null) ? $recipient['name'] : '');

                    if ('' !== $name) {
                        $addressed = $name;
                    }
                }
            }
        }

        return $addressed ?? $address;
    }

    /** When the mail happened, as the conversation view orders it. */
    private static function timeOf(Message $message): \DateTimeImmutable
    {
        return $message->receivedAt ?? $message->sentAt ?? $message->createdAt;
    }

    private static function messageIdOf(Message $message): ?string
    {
        $id = null === $message->messageId ? '' : MessageIdHelper::normalise($message->messageId);

        return '' === $id ? null : $id;
    }

    /** The mail this one answers, by its In-Reply-To (the first id there). */
    private static function parentIdOf(Message $message): ?string
    {
        $ids = MessageIdHelper::normaliseList($message->inReplyTo);

        return $ids[0] ?? null;
    }

    private static function authorOf(?string $name, ?string $address): string
    {
        $name = trim((string) $name);

        return '' !== $name ? $name : trim((string) $address);
    }

    /** One line of at most $length characters, an ellipsis where it was cut. */
    private static function line(string $text, int $length): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($line) > $length ? rtrim(mb_substr($line, 0, $length - 1)) . '…' : $line;
    }
}
