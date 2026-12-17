<?php

declare(strict_types=1);

namespace App\Service\Fork\Chat;

use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\Fork\ForkChatRepository;
use App\Repository\Mail\Message\MessageRepository;
use App\Service\Mail\ThreadStatusUpdater;
use App\Service\Mail\UserAccounts;

/**
 * FORK (FORK.md 39): "mark this chat read" — every unread mail the person sent
 * the user, under the chat's rules (ForkChatRepository::unreadIdsFrom()).
 *
 * Through ThreadStatusUpdater::markRead(), the one path a person reading mail
 * takes (the thread view, the row button, the toolbar, JMAP $seen): it moves
 * the conversations' unread counters, records the JMAP changes, tells the
 * server (one IMAP flag job per call, whatever the number of mails, via
 * LabelChangePropagator) and queues read receipts. Never an UPDATE of seen_at.
 *
 * Inline, in one call, at most LIMIT mails — the newest. Not the bulk job of
 * the lists (RunBulkStatusMessage): that resolves a list VIEW by its scope
 * (ListViewResolver), and a chat is no view it knows; teaching it one would
 * mean editing the original's resolver. A chat with more unread mail than
 * LIMIT is read in steps, one press each — a person with hundreds of unread
 * mails in a person-to-person chat is rare, and 500 mails with their
 * conversations load and flush well inside a request.
 */
final readonly class ForkChatMarkRead
{
    public const int LIMIT = 500;

    public function __construct(
        private ForkChatRepository $chats,
        private ForkChatOwnAddresses $ownAddresses,
        private UserAccounts $accounts,
        private MessageRepository $messages,
        private ThreadStatusUpdater $status,
    ) {
    }

    /** @return int how many mails were unread and are read now */
    public function markRead(User $user, string $address): int
    {
        $address    = ForkChatAddress::normalise($address);
        $accountIds = array_values(array_map(static fn (Account $account): int => (int) $account->id, $this->accounts->inMail($user)));

        if ([] === $accountIds || false === ForkChatAddress::isAddress($address) || true === $this->ownAddresses->contains($user, $address)) {
            return 0;
        }

        $ids = $this->chats->unreadIdsFrom($accountIds, $this->chats->roleLabelIds((int) $user->id), $this->ownAddresses->of($user), $address, self::LIMIT);

        if ([] === $ids) {
            return 0;
        }

        $messages = array_values($this->messages->findBy(['id' => $ids]));

        $this->status->markRead($messages, true);

        return count($messages);
    }
}
