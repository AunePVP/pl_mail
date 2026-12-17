<?php

declare(strict_types=1);

namespace App\Controller\Fork;

use App\Controller\ChecksCsrf;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Security\Voter\OwnershipVoter;
use App\Service\Fork\Chat\ForkChat;
use App\Service\Fork\Chat\ForkChatAddress;
use App\Service\Fork\Chat\ForkChatMarkRead;
use App\Service\Fork\Chat\ForkChatView;
use App\Service\Mail\SenderPicture\SenderPictures;
use App\Service\Mail\ThreadSenderFacts;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * FORK (FORK.md 39): the chat view — people on the left, the mail exchanged
 * with one of them as bubbles on the right.
 *
 * Opening a chat writes nothing: it marks nothing read and retires no
 * "new" badge (reading is the explicit POST read() below), so the list is rendered directly and not through
 * ThreadListRenderer (whose job is exactly that retiring, and whose rows are
 * conversations). The list page extends the mailbox layout, which answers the
 * layout's own poll (X-List-Fragment) and frame navigations (Turbo-Frame)
 * with the list frame alone through the `listFragment` global — that needs
 * nothing from this controller.
 */
#[IsGranted('IS_AUTHENTICATED')]
final class ForkChatController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly ForkChat $chat,
        private readonly ThreadSenderFacts $senderFacts,
        private readonly SenderPictures $senderPictures,
        private readonly ForkChatView $chatView,
        private readonly ForkChatMarkRead $marker,
    ) {
    }

    /**
     * The "Mails | Chats" switch at the top of the list. `on` = 1 or 0 sets
     * it, no `on` flips it. Answers 303 to where the switch leads: the chat
     * list when it is now on, the Inbox when it is now off.
     */
    #[Route('/mail/fork/chat-view', name: 'app_fork_chat_view', methods: ['POST'])]
    public function view(#[CurrentUser] User $user, Request $request): Response
    {
        $this->assertCsrf($request, 'fork-chat-view');

        $form = $request->request;
        $on   = true === $form->has('on') ? '1' === $form->getString('on') : false === $this->chatView->isOn($user);

        $this->chatView->set($user, $on);

        return $this->redirectToRoute(true === $on ? 'app_fork_chat_list' : 'app_mail_inbox', status: Response::HTTP_SEE_OTHER);
    }

    /**
     * Mark every unread mail of the chat with `with` read (ForkChatMarkRead).
     * 204 for the page's own fetch, else 303 back to the chat; 404 for an
     * address that is none.
     */
    #[Route('/mail/fork/chat/read', name: 'app_fork_chat_read', methods: ['POST'])]
    public function read(#[CurrentUser] User $user, Request $request): Response
    {
        $this->assertCsrf($request, 'fork-chat-read');

        $with = ForkChatAddress::normalise($request->request->getString('with'));

        if ('' === $with || false === ForkChatAddress::isAddress($with)) {
            throw $this->createNotFoundException();
        }

        $this->marker->markRead($user, $with);

        if ('fetch' === $request->headers->get('X-Requested-With')) {
            return new Response(null, Response::HTTP_NO_CONTENT);
        }

        return $this->redirectToRoute('app_fork_chat_show', ['with' => $with], Response::HTTP_SEE_OTHER);
    }

    #[Route('/mail/fork/chats', name: 'app_fork_chat_list', methods: ['GET'])]
    public function list(#[CurrentUser] User $user, Request $request): Response
    {
        $q = trim($request->query->getString('q'));

        return $this->render('fork/chat/list.html.twig', [
            'people' => $this->chat->people($user, '' === $q ? null : $q),
            'q'      => $q,
        ]);
    }

    /**
     * The chat with `with`: the whole page, the fragment the reading pane
     * injects (X-Requested-With: fetch), or, with `before`, the bubbles above.
     *
     * 404 for an address that is none, and for a person the user has no mail
     * with — the same answer for both, and for somebody else's correspondent,
     * since the address is only ever a filter on the user's own accounts.
     */
    #[Route('/mail/fork/chat', name: 'app_fork_chat_show', methods: ['GET'])]
    public function show(#[CurrentUser] User $user, Request $request): Response
    {
        $with = ForkChatAddress::normalise($request->query->getString('with'));

        if ('' === $with || false === ForkChatAddress::isAddress($with)) {
            throw $this->createNotFoundException();
        }

        $before = $request->query->get('before');

        if (null !== $before && '' !== $before) {
            if (false === ctype_digit((string) $before)) {
                throw $this->createNotFoundException();
            }

            return $this->render('fork/chat/_items.html.twig', [
                'page' => $this->chat->with($user, $with, (int) $before),
            ]);
        }

        $page = $this->chat->with($user, $with);

        if ([] === $page->items) {
            throw $this->createNotFoundException();
        }

        if ('fetch' === $request->headers->get('X-Requested-With')) {
            return $this->render('fork/chat/_chat.html.twig', [
                'page' => $page,
            ]);
        }

        return $this->render('fork/chat/show.html.twig', [
            'page'   => $page,
            'people' => $this->chat->people($user),
            'q'      => '',
        ]);
    }

    /**
     * The whole mail behind a bubble, loaded when "whole mail" is pressed —
     * primed the way MailController::renderConversation() primes a message
     * body, so mail/_message_body.html.twig asks nothing per message.
     */
    #[Route('/mail/fork/chat/message/{id}', name: 'app_fork_chat_message', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function message(#[CurrentUser] User $user, Message $message): Response
    {
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $message->account);

        $this->senderFacts->prime($user, [$message]);
        $this->senderPictures->preload([$message->fromAddress]);

        return $this->render('fork/chat/_full.html.twig', [
            'message' => $message,
        ]);
    }
}
