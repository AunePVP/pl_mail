<?php

declare(strict_types=1);

namespace App\Service\Fork\Chat;

use App\Entity\Mail\Message;

/**
 * FORK (FORK.md 39): one screenful of the chat with a person, oldest item first.
 */
final readonly class ForkChatPage
{
    /**
     * @param ForkChatPerson     $person         whom the chat is with
     * @param list<ForkChatItem> $items          separators and bubbles, oldest first
     * @param ?int               $olderBefore    pass as `before` to get the page above this one;
     *                                           null when this page starts at the first mail
     * @param ?Message           $latestIncoming the person's newest mail on this page — what
     *                                           "reply" answers; null when they have not written
     */
    public function __construct(
        public ForkChatPerson $person,
        public array $items,
        public ?int $olderBefore = null,
        public ?Message $latestIncoming = null,
    ) {
    }
}
