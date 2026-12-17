<?php

declare(strict_types=1);

namespace App\Service\Fork\Chat;

use App\Repository\Fork\ForkChatRepository;

/**
 * FORK (FORK.md 39): what the chat view takes for one person — an e-mail
 * address, compared lower-cased and trimmed — and which addresses are not
 * people. The SQL side of the same rules is in ForkChatRepository; the
 * machine pattern is shared, so the list and fork_chat_counterpart() cannot
 * disagree about who is a machine.
 */
final class ForkChatAddress
{
    public static function normalise(?string $address): string
    {
        return mb_strtolower(trim((string) $address));
    }

    /**
     * Something with one @ and text on both sides, no blanks, at most the 320
     * characters an address can have. Loose on purpose: the address is only
     * ever a filter value, and a stricter test (FILTER_VALIDATE_EMAIL) refuses
     * real international addresses that the mailbox holds.
     */
    public static function isAddress(string $address): bool
    {
        return mb_strlen($address) <= 320 && 1 === preg_match('/^[^@\s]+@[^@\s]+$/u', $address);
    }

    /** noreply@, mailer-daemon@, notifications@, bounce-123@… — not a person. */
    public static function isMachine(string $address): bool
    {
        $at = strrpos($address, '@');

        $local = false === $at ? $address : substr($address, 0, $at);

        return 1 === preg_match('/' . ForkChatRepository::MACHINE_LOCAL_PART . '/', $local);
    }
}
