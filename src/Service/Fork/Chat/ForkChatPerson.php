<?php

declare(strict_types=1);

namespace App\Service\Fork\Chat;

/**
 * FORK (FORK.md 39): one row of the chat list — a person, by e-mail address.
 */
final readonly class ForkChatPerson
{
    /**
     * @param string             $address lower-cased e-mail address; the chat's key
     * @param string             $name    display name, the address when none is known
     * @param \DateTimeImmutable $lastAt  when the newest mail of the chat was sent or received
     * @param string             $preview one line from that newest mail (own words only)
     * @param bool               $lastOwn that newest mail was written by the signed-in user
     * @param int                $unread  unread mails from this person
     */
    public function __construct(
        public string $address,
        public string $name,
        public \DateTimeImmutable $lastAt,
        public string $preview = '',
        public bool $lastOwn = false,
        public int $unread = 0,
    ) {
    }
}
