<?php

declare(strict_types=1);

namespace App\Tests\Controller\Fork;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Service\Fork\Chat\ForkChatView;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * FORK (FORK.md 39): the chat view as a setting — the switch, the Inbox that
 * becomes the chat list while it is on, and "mark this chat read".
 */
final class ForkChatViewTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    private const string PERSON = 'person@example.test';

    private KernelBrowser $client;
    private Connection $connection;
    private Label $trash;
    private Label $sent;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);
        $this->trash   = $this->seedLabel('Trash', LabelRole::Trash);
        $this->sent    = $this->seedLabel('Sent', LabelRole::Sent);

        $this->client->loginUser($this->user);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    // ── the switch ───────────────────────────────────────────────────────

    public function testTheSwitchWantsItsToken(): void
    {
        $this->client->request('POST', '/mail/fork/chat-view', ['on' => '1']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/mail/fork/chat-view', ['on' => '1', '_token' => 'wrong']);
        self::assertResponseStatusCodeSame(403);

        self::assertFalse($this->isOn());
    }

    public function testTheSwitchSetsFlipsAndIsKept(): void
    {
        $this->switch(['on' => '1']);
        self::assertResponseRedirects('/mail/fork/chats', 303);
        self::assertTrue($this->isOn(), 'kept in the database, so in a new session and on another device');

        $this->switch(['on' => '1']);
        self::assertTrue($this->isOn(), 'on=1 sets, it does not flip');

        $this->switch(['on' => '0']);
        self::assertResponseRedirects('/mail/inbox', 303);
        self::assertFalse($this->isOn());

        $this->switch([]);
        self::assertResponseRedirects('/mail/fork/chats', 303);
        self::assertTrue($this->isOn(), 'no `on` flips');

        $this->switch([]);
        self::assertFalse($this->isOn());
    }

    // ── the Inbox while it is on ─────────────────────────────────────────

    public function testTheInboxIsTheChatListWhileOn(): void
    {
        $this->turnOn($this->user);

        $this->client->request('GET', '/mail/inbox');
        self::assertResponseRedirects('/mail/fork/chats');

        // The compose dock is opened on the Inbox by its query, which goes along.
        $this->client->request('GET', '/mail/inbox?compose=%2Fcompose%2Fnew');
        self::assertResponseRedirects('/mail/fork/chats?compose=%2Fcompose%2Fnew');

        $this->client->request('GET', '/mail/inbox/' . $this->account->id);
        self::assertResponseRedirects('/mail/fork/chats');

        $this->client->request('GET', '/mail/inbox');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#inbox-list-frame');
    }

    /**
     * The frame navigation and the poll follow the redirect with their own
     * header, as fetch() does on the same origin, and get the list frame.
     */
    public function testTheFrameAndThePollFollowTheRedirect(): void
    {
        $this->turnOn($this->user);

        foreach (['HTTP_TURBO_FRAME' => 'inbox-list-frame', 'HTTP_X_LIST_FRAGMENT' => 'inbox-list-frame'] as $header => $value) {
            $this->client->request('GET', '/mail/inbox', [], [], [$header => $value]);
            self::assertResponseRedirects('/mail/fork/chats', null, $header);

            $crawler = $this->client->request('GET', '/mail/fork/chats', [], [], [$header => $value]);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter('#inbox-list-frame'), $header);
        }

        // A prefetch is answered the same, and writes nothing.
        $this->client->request('GET', '/mail/inbox', [], [], ['HTTP_X_SEC_PURPOSE' => 'prefetch']);
        self::assertResponseRedirects('/mail/fork/chats');
    }

    /**
     * A workspace redraw draws the Inbox's frame through a sub-request, which
     * cannot follow a redirect: there the chat list is drawn in its place.
     */
    public function testAWorkspaceRedrawDrawsTheChatList(): void
    {
        $this->mail($this->account, self::PERSON, '-1 hour');

        $this->user->setSetting(User::SETTING_WORKSPACES, ['workspaces' => [
            ['id' => 'mail', 'name' => 'Mail', 'layout' => ['t' => 'pane', 'kind' => 'list']],
        ], 'active' => 0]);
        $this->turnOn($this->user);

        $this->client->request('GET', '/layout/workspace/mail/redraw', ['f' => ['inbox-list-frame /mail/inbox']]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('target="inbox-list-frame"', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('data-fork-chat-person="' . self::PERSON . '"', (string) $this->client->getResponse()->getContent());
    }

    public function testTheInboxIsMailWhileOff(): void
    {
        // Somebody else's switch is theirs.
        $other = $this->seedUser();
        $this->turnOn($other);

        $this->client->request('GET', '/mail/inbox');
        self::assertResponseIsSuccessful();
    }

    public function testEveryOtherListStaysMail(): void
    {
        $this->turnOn($this->user);

        foreach (['/mail/starred', '/mail/sent', '/mail/label/' . $this->sent->id, '/mail/all', '/mail/trash'] as $list) {
            $this->client->request('GET', $list);
            self::assertResponseIsSuccessful($list);
        }
    }

    // ── mark a chat read ─────────────────────────────────────────────────

    public function testMarkReadReadsOnlyThatPersonsUnreadMail(): void
    {
        $first  = $this->mail($this->account, self::PERSON, '-3 hours');
        $second = $this->mail($this->account, self::PERSON, '-2 hours', thread: $first->thread);
        $binned = $this->mail($this->account, self::PERSON, '-1 hour', labels: [$this->trash]);
        $other  = $this->mail($this->account, 'someone.else@example.test', '-1 hour');
        $own    = $this->mail($this->account, (string) $this->account->email, '-1 hour', labels: [$this->sent], to: self::PERSON);

        $stranger        = $this->seedUser();
        $strangerAccount = $this->strangerAccount($stranger);
        $theirs          = $this->mail($strangerAccount, self::PERSON, '-1 hour', labels: [], inbox: false);

        self::assertSame(2, $this->threadUnread($first));

        $this->client->request('POST', '/mail/fork/chat/read', ['with' => 'Person@Example.test', '_token' => $this->token('fork-chat-read')], [], ['HTTP_X_REQUESTED_WITH' => 'fetch']);
        self::assertResponseStatusCodeSame(204);

        self::assertTrue($this->isRead($first));
        self::assertTrue($this->isRead($second));
        self::assertSame(0, $this->threadUnread($first), 'the conversation\'s counter follows');

        self::assertFalse($this->isRead($binned), 'in the bin, not in the chat');
        self::assertFalse($this->isRead($other), 'somebody else');
        self::assertFalse($this->isRead($own), 'own mail is not touched');
        self::assertFalse($this->isRead($theirs), 'another user\'s mail from the same address');
    }

    public function testMarkReadAnswersAPlainFormWithTheChat(): void
    {
        $this->mail($this->account, self::PERSON, '-1 hour');

        $this->client->request('POST', '/mail/fork/chat/read', ['with' => self::PERSON, '_token' => $this->token('fork-chat-read')]);
        self::assertResponseRedirects('/mail/fork/chat?with=' . self::PERSON, 303);

        $this->client->request('POST', '/mail/fork/chat/read', ['with' => 'not an address', '_token' => $this->token('fork-chat-read')]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testMarkReadWantsItsToken(): void
    {
        $unread = $this->mail($this->account, self::PERSON, '-1 hour');

        $this->client->request('POST', '/mail/fork/chat/read', ['with' => self::PERSON, '_token' => 'wrong']);
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->isRead($unread));

        $this->client->request('POST', '/mail/fork/chat/read', ['with' => self::PERSON, '_token' => $this->token('fork-chat-view')]);
        self::assertResponseStatusCodeSame(403, 'another action\'s token');
        self::assertFalse($this->isRead($unread));
    }

    // ── fixtures ─────────────────────────────────────────────────────────

    /** @param array<string, string> $fields */
    private function switch(array $fields): void
    {
        $this->client->request('POST', '/mail/fork/chat-view', $fields + ['_token' => $this->token('fork-chat-view')]);
    }

    private function turnOn(User $user): void
    {
        $user->setSetting(ForkChatView::SETTING, true);
        $this->em->flush();
    }

    private function isOn(): bool
    {
        $value = $this->connection->fetchOne('SELECT settings ->> :key FROM "user" WHERE id = :id', ['key' => ForkChatView::SETTING, 'id' => $this->user->id]);

        return 'true' === $value;
    }

    private function isRead(Message $message): bool
    {
        return null !== $this->connection->fetchOne('SELECT seen_at FROM message WHERE id = :id', ['id' => $message->id]);
    }

    private function threadUnread(Message $message): int
    {
        return (int) $this->connection->fetchOne('SELECT unread_count FROM message_thread WHERE id = :id', ['id' => $message->thread?->id]);
    }

    /** A session-bound token, minted in the session the client carries (InsightPaneTest::token()). */
    private function token(string $id): string
    {
        $this->client->request('GET', '/mail/starred');

        $stack   = static::getContainer()->get('request_stack');
        $carrier = new Request();
        $carrier->setSession($this->client->getRequest()->getSession());
        $stack->push($carrier);

        try {
            return (string) static::getContainer()->get('security.csrf.token_manager')->getToken($id)->getValue();
        } finally {
            $stack->pop();
        }
    }

    /**
     * An unread mail, in a conversation of its own unless one is given.
     *
     * @param list<Label> $labels besides Inbox
     */
    private function mail(Account $account, string $from, string $at, ?MessageThread $thread = null, array $labels = [], ?string $to = null, bool $inbox = true): Message
    {
        if (null === $thread) {
            $thread                    = new MessageThread();
            $thread->account           = $account;
            $thread->subject           = 'Roses';
            $thread->normalizedSubject = 'roses';
            $thread->threadingMethod   = ThreadingMethod::SubjectFallback;
            $thread->lastMessageAt     = new DateTimeImmutable($at);
            $thread->category          = MessageCategory::Primary;
            $thread->messageCount      = 0;
            $thread->unreadCount       = 0;

            $this->em->persist($thread);
        }

        $message                 = new Message();
        $message->account        = $account;
        $message->thread         = $thread;
        $message->category       = MessageCategory::Primary;
        $message->subject        = 'Roses';
        $message->fromAddress    = $from;
        $message->fromName       = 'Person';
        $message->toAddresses    = [['name' => '', 'address' => $to ?? (string) $account->email]];
        $message->bodyText       = 'About the roses';
        $message->messageId      = uniqid('chat-view-', true) . '@example.test';
        $message->receivedAt     = new DateTimeImmutable($at);
        $message->sentAt         = $message->receivedAt;
        $message->seenAt         = null;
        $message->flags          = [];
        $message->hasAttachments = false;

        if (true === $inbox) {
            $message->addLabel($this->inbox);
        }

        foreach ($labels as $label) {
            $message->addLabel($label);
        }

        $thread->addMessage($message);
        $thread->messageCount++;
        $thread->unreadCount++;

        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    private function strangerAccount(User $stranger): Account
    {
        $account                 = new Account();
        $account->usr            = $stranger;
        $account->name           = 'Stranger';
        $account->email          = uniqid('stranger-', true) . '@example.test';
        $account->username       = uniqid('stranger-', true);
        $account->imapHost       = 'imap.example.test';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->authType       = 'password';
        $account->mailEnabled    = true;

        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }
}
