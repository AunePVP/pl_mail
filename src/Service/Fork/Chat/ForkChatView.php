<?php

declare(strict_types=1);

namespace App\Service\Fork\Chat;

use App\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * FORK (FORK.md 39): whether the user reads the Inbox as chats — one row per
 * person (ForkChat) instead of one per conversation. Off by default.
 *
 * Kept in the user's settings bag under a key of the fork's own, through the
 * bag's generic getSetting()/setSetting(), so User.php stays the original's
 * and no migration is needed: one boolean in a JSON column that is already
 * there, kept across sessions and devices like `conversationView`.
 *
 * Not a `User::SETTING_*` constant on purpose. The config backup carries only
 * the keys it lists (ConfigBackupUsers::USER_SETTINGS, checked against those
 * constants by ConfigBackupCompletenessTest), so this one does not travel in a
 * backup: a restored user starts in the mail view and switches back with one
 * click. JMAP exposes no user settings.
 */
final readonly class ForkChatView
{
    /** The key in User's settings bag. Prefixed so the original cannot pick the same name. */
    public const string SETTING = 'fork.chat_view';

    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    public function isOn(?User $user): bool
    {
        return null !== $user && true === $user->getSetting(self::SETTING, false);
    }

    /** Stored as true, or removed (null) when off — the default needs no entry. */
    public function set(User $user, bool $on): void
    {
        $user->setSetting(self::SETTING, true === $on ? true : null);

        $this->em->flush();
    }
}
