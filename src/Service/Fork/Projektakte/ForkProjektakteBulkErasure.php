<?php

declare(strict_types=1);

namespace App\Service\Fork\Projektakte;

use App\Domain\Enum\Fork\ForkPushAction;
use App\Repository\Fork\ForkMessageProjectErasureRepository;

/**
 * FORK (FORK.md 37): filed mail removed in bulk, past the ORM, is taken out of
 * Projektakte too.
 *
 * Deleting an account (DeleteAccountHandler) and "Purge local mail"
 * (LocalMailPurger) remove the messages with plain SQL, batch by batch, before
 * the account row goes through the ORM. ForkProjektakteErasureListener sees
 * none of those deletions, and by the time it sees the account, the
 * assignment rows went with the messages (ON DELETE CASCADE): it found nothing
 * to withdraw, and the mails stayed in Projektakte for good.
 *
 * So each batch asks first which of its messages were filed, and queues a
 * Remove for those once its DELETE has committed — the listener's order, one
 * batch at a time. Not before: the courier decides by what is in the database
 * when it delivers, and a Remove it took while the message was still here
 * would send the mail again instead (ForkProjektakteCourier::send()). A batch
 * that fails queues nothing, and the retry asks again.
 */
final readonly class ForkProjektakteBulkErasure
{
    public function __construct(
        private ForkProjektakteClient               $projektakte,
        private ForkProjektaktePush                 $push,
        private ForkMessageProjectErasureRepository $filed,
    ) {
    }

    /**
     * @param list<int>       $messageIds the messages $delete removes
     * @param callable(): mixed $delete
     */
    public function erase(array $messageIds, callable $delete): void
    {
        if ([] === $messageIds || false === $this->projektakte->isAvailable()) {
            $delete();

            return;
        }

        $filed = $this->filed->filedAmong($messageIds, []);

        $delete();

        $this->push->queueIds($filed, ForkPushAction::Remove);
    }
}
