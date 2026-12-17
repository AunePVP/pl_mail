<?php

declare(strict_types=1);

namespace App\Tests\Controller\Fork;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * FORK (FORK.md 39): the routes of the chat view. What a chat contains and how
 * a bubble reads is pinned in ForkChatTimelineTest and the text extractor's
 * test; this is the HTTP half — what each route answers, in which shape, and
 * whose mail it will not show.
 */
final class ForkChatTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    private const string PERSON = 'person@example.test';

    private KernelBrowser $client;
    private Connection $connection;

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

        $this->client->loginUser($this->user);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheListIsAPageOfPeople(): void
    {
        $this->mail($this->account, self::PERSON, 'Hallo vom Büro', 'Wie geht es?');

        $this->client->request('GET', '/mail/fork/chats');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-fork-chat-person="' . self::PERSON . '"]');
        self::assertSelectorTextContains('[data-fork-chat-person="' . self::PERSON . '"]', 'Wie geht es?');

        $this->client->request('GET', '/mail/fork/chats?q=nobody');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-fork-chat-person]');
        self::assertSelectorExists('[data-fork-chat-empty]');
    }

    public function testTheChatIsAFullPageAFragmentAndPagesOfItems(): void
    {
        for ($i = 1; $i <= 45; ++$i) {
            $this->mail($this->account, self::PERSON, 'Thema', sprintf('Text %02d', $i), sprintf('-%d minutes', 100 - $i));
        }

        $this->client->request('GET', '/mail/fork/chat?with=' . self::PERSON);

        self::assertResponseIsSuccessful();
        // The whole page carries the people list beside the chat.
        self::assertSelectorExists('[data-fork-chat-person="' . self::PERSON . '"][data-selected="true"]');
        self::assertCount(40, $this->client->getCrawler()->filter('[data-fork-chat-bubble]'));
        self::assertSelectorExists('[data-fork--chat-target="olderRow"]:not(.hidden)');

        $before = (string) $this->client->getCrawler()->filter('[data-fork--chat-target="older"]')->attr('data-before');
        self::assertNotSame('', $before);

        // The fragment the reading pane injects: no page around it.
        $this->client->request('GET', '/mail/fork/chat?with=' . self::PERSON, server: ['HTTP_X_REQUESTED_WITH' => 'fetch']);

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('<html', (string) $this->client->getResponse()->getContent());
        self::assertSelectorExists('[data-fork-chat="' . self::PERSON . '"]');
        self::assertSelectorNotExists('[data-fork-chat-person]');

        // The page above: five bubbles and the cursor, nothing older to ask for.
        $this->client->request('GET', '/mail/fork/chat?with=' . self::PERSON . '&before=' . $before);

        self::assertResponseIsSuccessful();
        self::assertCount(5, $this->client->getCrawler()->filter('[data-fork-chat-bubble]'));
        self::assertSame('', (string) $this->client->getCrawler()->filter('[data-fork-chat-cursor]')->attr('data-before'));
    }

    public function testTheWholeMailIsLoadedOnDemand(): void
    {
        $message = $this->mail($this->account, self::PERSON, 'Thema', 'Der ganze Text');

        $this->client->request('GET', '/mail/fork/chat/message/' . $message->id);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('turbo-frame#fork_chat_full_' . $message->id);
        self::assertSelectorExists('[data-fork-chat-full-body]');
    }

    public function testAnAddressThatIsNoPersonIsNotFound(): void
    {
        // Seeded before the first request: a request resets the entity manager.
        $this->mail($this->account, self::PERSON, 'Thema', 'Text');

        foreach (['unknown@example.test', 'not-an-address', '', ' '] as $with) {
            $this->client->request('GET', '/mail/fork/chat?with=' . rawurlencode($with));

            self::assertResponseStatusCodeSame(404, sprintf('with=%s', $with));
        }

        // A cursor that is no id.
        $this->client->request('GET', '/mail/fork/chat?with=' . self::PERSON . '&before=abc');

        self::assertResponseStatusCodeSame(404);
    }

    public function testSomebodyElsesMailIsNotReachable(): void
    {
        $stranger        = $this->seedUser();
        $strangerAccount = $this->strangerAccount($stranger);
        $theirs          = $this->mail($strangerAccount, 'secret@example.test', 'Geheim', 'Nur für den anderen');

        // Their correspondent is nobody to this user.
        $this->client->request('GET', '/mail/fork/chat?with=secret@example.test');
        self::assertResponseStatusCodeSame(404);

        // And not in this user's list.
        $this->client->request('GET', '/mail/fork/chats');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-fork-chat-person="secret@example.test"]');

        // Their mail by its id.
        $this->client->request('GET', '/mail/fork/chat/message/' . $theirs->id);
        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);
    }

    public function testASignedOutVisitorIsSentToTheLogin(): void
    {
        $this->client->restart();
        $this->client->request('GET', '/mail/fork/chats');

        self::assertTrue($this->client->getResponse()->isRedirect() || 401 === $this->client->getResponse()->getStatusCode());
    }

    private function mail(Account $account, string $from, string $subject, string $text, string $at = '-1 hour'): Message
    {
        $thread                    = new MessageThread();
        $thread->account           = $account;
        $thread->subject           = $subject;
        $thread->normalizedSubject = mb_strtolower($subject);
        $thread->threadingMethod   = ThreadingMethod::SubjectFallback;
        $thread->lastMessageAt     = new DateTimeImmutable($at);
        $thread->category          = MessageCategory::Primary;
        $thread->messageCount      = 1;
        $thread->unreadCount       = 0;
        $thread->addLabel($this->inbox);

        $this->em->persist($thread);

        $message                 = new Message();
        $message->account        = $account;
        $message->thread         = $thread;
        $message->category       = MessageCategory::Primary;
        $message->subject        = $subject;
        $message->fromAddress    = $from;
        $message->fromName       = 'Person';
        $message->toAddresses    = [['name' => '', 'address' => 'me@example.test']];
        $message->bodyText       = $text;
        $message->messageId      = uniqid('chat-test-', true) . '@example.test';
        $message->receivedAt     = new DateTimeImmutable($at);
        $message->sentAt         = $message->receivedAt;
        $message->seenAt         = $message->receivedAt;
        $message->flags          = [];
        $message->hasAttachments = false;
        $message->addLabel($this->inbox);

        $thread->addMessage($message);
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    /** An account of another user, with its own Inbox label to file mail under. */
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
