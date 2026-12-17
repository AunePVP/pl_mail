<?php

declare(strict_types=1);

namespace App\EventSubscriber\Fork;

use App\Controller\Fork\ForkChatController;
use App\Entity\User\User;
use App\Service\Fork\Chat\ForkChatView;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ControllerResolverInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * FORK (FORK.md 39): with the chat view on, the Inbox is the chat list.
 *
 * A subscriber rather than a line in MailController::inbox(), so the
 * original's controller stays as it is. On kernel.controller: the route is
 * known by then and the firewall has run, so the user is too, and nothing
 * of the Inbox has been read yet.
 *
 * A main request is redirected (302, query string kept — ComposeController
 * sends `?compose=…` to the Inbox and the layout opens it on any page). All
 * three ways the layout asks for a list follow that: the browser for a page
 * load; Turbo for a frame navigation (its fetch follows the redirect with the
 * Turbo-Frame header, and the chat list has the same `inbox-list-frame`); the
 * poll's fetch() for X-List-Fragment (headers survive a same-origin redirect,
 * so the answer is the chat list's frame alone). A prefetch is a redirect
 * too: nothing is written.
 *
 * A sub-request cannot be redirected — WorkspaceRedrawController renders the
 * Inbox's frame through the kernel and drops any answer that is not 200 — so
 * there the chat list's action is run in the Inbox's place.
 *
 * Only GET/HEAD of `app_mail_inbox` (with or without a unified inbox id);
 * every other list is a filter with no per-person meaning and stays mail.
 */
final readonly class ForkChatViewSubscriber implements EventSubscriberInterface
{
    private const string INBOX_ROUTE = 'app_mail_inbox';

    public function __construct(
        private ForkChatView $chatView,
        private Security $security,
        private UrlGeneratorInterface $urls,
        #[Autowire(service: 'controller_resolver')]
        private ControllerResolverInterface $controllers,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::CONTROLLER => ['onController', 0]];
    }

    public function onController(ControllerEvent $event): void
    {
        $request = $event->getRequest();

        if (self::INBOX_ROUTE !== $request->attributes->get('_route')
            || false === in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return;
        }

        $user = $this->security->getUser();

        if (false === $user instanceof User || false === $this->chatView->isOn($user)) {
            return;
        }

        if (false === $event->isMainRequest()) {
            $chats = $this->controllers->getController(new Request(attributes: ['_controller' => ForkChatController::class . '::list']));

            if (false !== $chats) {
                $event->setController($chats);
            }

            return;
        }

        $target = $this->urls->generate('app_fork_chat_list');
        $query  = $request->getQueryString();

        if (null !== $query && '' !== $query) {
            $target .= '?' . $query;
        }

        $event->setController(static fn (): RedirectResponse => new RedirectResponse($target));
    }
}
