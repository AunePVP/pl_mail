<?php

declare(strict_types=1);

namespace App\Service\Fork\Chat;

use App\Entity\Mail\Message;

/**
 * FORK (FORK.md 39): one thing in a chat's timeline, top to bottom.
 *
 * `kind` says which fields are set:
 *  - DAY:     `at` — a new calendar day starts here
 *  - SUBJECT: `subject` — the mails below have another subject than the ones above
 *  - BUBBLE:  `message`, `text`, `own`, `at`, and `reference` when the mail answers
 *             something that is not the bubble right above it
 */
final readonly class ForkChatItem
{
    public const string DAY = 'day';

    public const string SUBJECT = 'subject';

    public const string BUBBLE = 'bubble';

    public function __construct(
        public string $kind,
        public ?\DateTimeImmutable $at = null,
        public ?string $subject = null,
        public ?Message $message = null,
        public ?ForkChatText $text = null,
        public bool $own = false,
        public ?ForkChatReference $reference = null,
    ) {
    }
}
