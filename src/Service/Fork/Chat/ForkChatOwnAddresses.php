<?php

declare(strict_types=1);

namespace App\Service\Fork\Chat;

use App\Entity\User\User;
use App\Repository\Fork\ForkChatRepository;
use Symfony\Contracts\Service\ResetInterface;

/**
 * FORK (FORK.md 39): the addresses the user writes as, read once per request
 * (ForkChatRepository::ownAddresses()).
 *
 * The chat list, the chat and fork_chat_counterpart() — called once per
 * message header of a conversation — all ask it; one statement answers all of
 * them. Per request and not in the app cache: the grouped read is ~19,000
 * Sent rows on the biggest real account, and an address that has just become
 * "own" (the fifth mail sent from it) should count on the next page. Reset
 * between requests because FrankenPHP keeps this object alive, and one
 * user's addresses held across requests are somebody else's answer.
 */
final class ForkChatOwnAddresses implements ResetInterface
{
    /** @var array<int, array<string, true>> user id => address set */
    private array $byUser = [];

    public function __construct(
        private readonly ForkChatRepository $chats,
    ) {
    }

    public function reset(): void
    {
        $this->byUser = [];
    }

    /** @return list<string> */
    public function of(User $user): array
    {
        return array_map(strval(...), array_keys($this->set($user)));
    }

    public function contains(User $user, ?string $address): bool
    {
        return isset($this->set($user)[ForkChatAddress::normalise($address)]);
    }

    /** @return array<string, true> */
    private function set(User $user): array
    {
        $id = (int) $user->id;

        if (false === isset($this->byUser[$id])) {
            $this->byUser[$id] = array_fill_keys($this->chats->ownAddresses($id), true);
        }

        return $this->byUser[$id];
    }
}
