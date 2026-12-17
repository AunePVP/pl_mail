<?php

declare(strict_types=1);

namespace App\Twig\Fork;

use App\Entity\Label\Label;
use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Service\Fork\Chat\ForkChatAddress;
use App\Service\Fork\Chat\ForkChatOwnAddresses;
use App\Service\Fork\Chat\ForkChatView;
use Doctrine\ORM\PersistentCollection;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * FORK (FORK.md 39): `fork_chat_counterpart(message)` — whom a chat opened
 * from this mail is with: its sender, or for the user's own mail its first
 * To recipient that is a person. Null when there is nobody to chat with (a
 * machine, only the user's own addresses, no user signed in).
 *
 * Called once per message header of a conversation, so it asks the database
 * at most once per request (ForkChatOwnAddresses) and nothing on a page that
 * never calls it. A mail's Sent label is read only when its labels are
 * already loaded (the conversation view fetch-joins them); otherwise its From
 * address alone decides, which the own-address set covers for every address
 * the user really sends with.
 *
 * `fork_chat_view()` — the chat view is on for the signed-in user
 * (ForkChatView). Read off the user already loaded, no query; false when
 * nobody is signed in.
 */
final class ForkChatExtension extends AbstractExtension
{
    public function __construct(
        private readonly ForkChatOwnAddresses $ownAddresses,
        private readonly Security $security,
        private readonly ForkChatView $chatView,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('fork_chat_counterpart', $this->counterpart(...)),
            new TwigFunction('fork_chat_view', $this->isChatView(...)),
        ];
    }

    public function isChatView(): bool
    {
        $user = $this->security->getUser();

        return $user instanceof User && true === $this->chatView->isOn($user);
    }

    /** @return array{address: string, name: string}|null */
    public function counterpart(Message $message): ?array
    {
        $user = $this->security->getUser();

        if (false === $user instanceof User) {
            return null;
        }

        if (false === $this->isOwn($user, $message)) {
            return $this->person($user, $message->fromAddress, $message->fromName);
        }

        foreach ($message->toAddresses ?? [] as $recipient) {
            if (false === is_array($recipient)) {
                continue;
            }

            $person = $this->person(
                $user,
                is_string($recipient['address'] ?? null) ? $recipient['address'] : null,
                is_string($recipient['name'] ?? null) ? $recipient['name'] : null,
            );

            if (null !== $person) {
                return $person;
            }
        }

        return null;
    }

    private function isOwn(User $user, Message $message): bool
    {
        if (true === $this->ownAddresses->contains($user, $message->fromAddress)) {
            return true;
        }

        $labels = $message->labels;

        if ($labels instanceof PersistentCollection && false === $labels->isInitialized()) {
            return false;
        }

        foreach ($labels as $label) {
            if ($label instanceof Label && LabelRole::Sent === $label->role) {
                return true;
            }
        }

        return false;
    }

    /** @return array{address: string, name: string}|null */
    private function person(User $user, ?string $address, ?string $name): ?array
    {
        $address = ForkChatAddress::normalise($address);

        if (false === ForkChatAddress::isAddress($address)
            || true === ForkChatAddress::isMachine($address)
            || true === $this->ownAddresses->contains($user, $address)) {
            return null;
        }

        $name = trim((string) $name);

        return ['address' => $address, 'name' => '' !== $name ? $name : $address];
    }
}
