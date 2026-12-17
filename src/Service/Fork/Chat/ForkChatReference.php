<?php

declare(strict_types=1);

namespace App\Service\Fork\Chat;

/**
 * FORK (FORK.md 39): the strip at the top of a bubble naming the mail it
 * answers, as a messenger shows a quoted message.
 */
final readonly class ForkChatReference
{
    /**
     * @param string $author    who wrote the answered mail (a name, or the address)
     * @param string $text      its first words, one line
     * @param ?int   $messageId the answered mail, when the mailbox holds it; null when the strip
     *                          was read out of the quote the reply carried
     * @param bool   $inChat    that mail is one of the bubbles on this page, so a click can jump to it
     * @param bool   $own       the answered mail is the user's own, which a messenger names "You" and not by the
     *                          account's display name; false for a strip read out of a quote
     */
    public function __construct(
        public string $author,
        public string $text,
        public ?int $messageId = null,
        public bool $inChat = false,
        public bool $own = false,
    ) {
    }
}
