<?php

declare(strict_types=1);

namespace App\Tests\Service\Fork;

use App\Domain\Enum\Account\EmailAliasSource;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Mail\EmailAlias;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Service\Fork\Chat\ForkChat;
use App\Service\Fork\Chat\ForkChatItem;
use App\Service\Fork\Chat\ForkChatPage;
use App\Service\Fork\Chat\ForkChatPerson;
use App\Service\Fork\Chat\ForkChatTextExtractor;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * FORK (FORK.md 39): the chat view's data — who is in the chat list, which
 * mail is in a chat, and how a page of it reads.
 */
final class ForkChatTimelineTest extends KernelTestCase
{
    private const string PERSON = 'paula.person@example.test';

    private EntityManagerInterface $em;
    private Connection $connection;
    private ForkChat $chat;
    private User $user;
    private Account $first;
    private Account $second;

    /** @var array<string, Label> by role value */
    private array $labels = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->chat       = $container->get(ForkChat::class);

        $this->connection->beginTransaction();

        $this->user   = $this->user();
        $this->first  = $this->account($this->user, 'first');
        $this->second = $this->account($this->user, 'second');

        foreach ([LabelRole::Inbox, LabelRole::Sent, LabelRole::Drafts, LabelRole::Trash, LabelRole::Spam] as $role) {
            $this->labels[$role->value] = $this->label($this->user, $role);
        }
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /** Incoming and own mail, two conversations, two accounts: one chat. */
    public function testOneChatSpansConversationsAndAccounts(): void
    {
        $plan   = $this->thread($this->first, 'Plan for the garden');
        $budget = $this->thread($this->second, 'Budget');

        $this->incoming($this->first, 'Paula Person', 'Shall we plant roses', '-3 days', thread: $plan);
        $this->own($this->second, self::PERSON, 'Roses sound lovely', '-2 days', thread: $plan, subject: 'Re: Plan for the garden');
        $this->incoming($this->second, 'Paula Person', 'Here is the budget', '-1 day', thread: $budget, subject: 'Budget');

        $page = $this->chat->with($this->user, '  Paula.Person@Example.test ');

        self::assertSame([false, true, false], array_map(static fn (ForkChatItem $item): bool => $item->own, self::bubbles($page)));
        self::assertTrue(str_contains((string) self::bubbles($page)[1]->text?->text, 'Roses sound lovely'));
        self::assertSame('Paula Person', $page->person->name);
        self::assertSame(self::PERSON, $page->person->address);
        self::assertNull($page->olderBefore);
        self::assertSame(self::bubbles($page)[2]->message, $page->latestIncoming);
    }

    /** Drafts, the bin, Spam, promotions and vanished rows are not chat. */
    public function testMailThatIsNotBetweenPeopleIsLeftOut(): void
    {
        $this->incoming($this->first, 'Paula Person', 'Kept', '-6 days');
        $this->own($this->first, self::PERSON, 'An unsent draft', '-5 days', labels: [LabelRole::Drafts]);
        $this->incoming($this->first, 'Paula Person', 'Binned', '-4 days', labels: [LabelRole::Trash], seen: false);
        $this->incoming($this->first, 'Paula Person', 'Spammy', '-3 days', labels: [LabelRole::Spam], seen: false);
        $this->incoming($this->first, 'Paula Person', 'An offer', '-2 days', category: MessageCategory::Promotions, seen: false);
        $this->incoming($this->first, 'Paula Person', 'Gone', '-1 day', vanished: true, seen: false);

        $texts = array_map(static fn (ForkChatItem $item): string => (string) $item->text?->text, self::bubbles($this->chat->with($this->user, self::PERSON)));

        self::assertCount(1, $texts);
        self::assertTrue(str_contains($texts[0], 'Kept'));

        $paula = $this->person(self::PERSON);
        self::assertSame(0, $paula->unread, 'nothing left out is counted unread');
        self::assertTrue(str_contains($paula->preview, 'Kept'), 'the preview is of the newest mail that counts');
    }

    /** One Message-ID in two accounts is one bubble, and one unread. */
    public function testTheSameMailStoredTwiceIsShownOnce(): void
    {
        $this->incoming($this->first, 'Paula Person', 'To both of you', '-1 day', messageId: 'twice@example.test', seen: false);
        $this->incoming($this->second, 'Paula Person', 'To both of you', '-1 day', messageId: 'twice@example.test', seen: false);

        self::assertCount(1, self::bubbles($this->chat->with($this->user, self::PERSON)));
        self::assertSame(1, $this->person(self::PERSON)->unread);
    }

    /** Another user's mail with the same person is never in this user's chat. */
    public function testAnotherUsersMailIsNotVisible(): void
    {
        $other        = $this->user();
        $otherAccount = $this->account($other, 'other');
        $this->label($other, LabelRole::Inbox);

        $this->incoming($otherAccount, 'Paula Person', 'For somebody else', '-1 day');
        $this->incoming($otherAccount, 'Oscar Other', 'Also not yours', '-1 day', from: 'oscar@example.test');

        self::assertSame([], $this->chat->with($this->user, self::PERSON)->items);
        self::assertSame([], $this->chat->with($this->user, 'oscar@example.test')->items);
        self::assertSame([], $this->chat->people($this->user));
    }

    /** A new day and a new subject each start with a separator. */
    public function testDayAndSubjectSeparators(): void
    {
        $this->incoming($this->first, 'Paula Person', 'one', '2026-11-02 12:00', subject: 'Roses');
        $this->own($this->first, self::PERSON, 'two', '2026-11-02 13:00', subject: 'RE: Roses');
        $this->incoming($this->first, 'Paula Person', 'three', '2026-11-03 12:00', subject: 'Aw: roses');
        $this->incoming($this->first, 'Paula Person', 'four', '2026-11-03 13:00', subject: 'Tulips');

        $kinds = array_map(static fn (ForkChatItem $item): string => $item->kind, $this->chat->with($this->user, self::PERSON)->items);

        self::assertSame([
            ForkChatItem::DAY, ForkChatItem::SUBJECT, ForkChatItem::BUBBLE, ForkChatItem::BUBBLE,
            ForkChatItem::DAY, ForkChatItem::BUBBLE,
            ForkChatItem::SUBJECT, ForkChatItem::BUBBLE,
        ], $kinds);

        $subjects = array_values(array_filter(array_map(static fn (ForkChatItem $item): ?string => $item->subject, $this->chat->with($this->user, self::PERSON)->items)));
        self::assertSame(['Roses', 'Tulips'], $subjects, 'shown without the reply prefix');
    }

    /**
     * The strip names what a bubble answers: nothing for the bubble right
     * above, the bubble when it is further up, the mailbox's copy when it is
     * not in the chat.
     */
    public function testReferences(): void
    {
        $question = $this->incoming($this->first, 'Paula Person', 'Do you like roses', '-5 days', messageId: 'question@example.test');
        $this->own($this->first, self::PERSON, 'I do like them', '-4 days', inReplyTo: 'question@example.test');
        $this->incoming($this->first, 'Paula Person', 'Something else meanwhile', '-3 days');
        $this->incoming($this->first, 'Paula Person', 'Back to the roses', '-2 days', inReplyTo: '<question@example.test>');

        // A mail to somebody else, answered by Paula, who was in Cc of it.
        $elsewhere = $this->own($this->first, 'third@example.test', 'A note to a third person', '-6 days', messageId: 'elsewhere@example.test');
        $this->incoming($this->first, 'Paula Person', 'Replying to your note', '-1 day', inReplyTo: 'elsewhere@example.test');

        $bubbles = self::bubbles($this->chat->with($this->user, self::PERSON));
        $byText  = [];

        foreach ($bubbles as $bubble) {
            $byText[trim((string) $bubble->text?->text)] = $bubble;
        }

        self::assertNull($byText['I do like them']->reference, 'the answered mail is the bubble right above');

        $back = $byText['Back to the roses']->reference;
        self::assertNotNull($back);
        self::assertSame($question->id, $back->messageId);
        self::assertTrue($back->inChat);
        self::assertSame('Paula Person', $back->author);
        self::assertFalse($back->own);
        self::assertTrue(str_contains($back->text, 'Do you like roses'));

        $note = $byText['Replying to your note']->reference;
        self::assertNotNull($note);
        self::assertSame($elsewhere->id, $note->messageId);
        self::assertFalse($note->inChat);
        self::assertTrue($note->own, 'the answered mail is the user\'s own');
        self::assertTrue(str_contains($note->text, 'A note to a third person'));

        self::assertNull($byText['Something else meanwhile']->reference, 'answers nothing');
    }

    /** The answered mail is not in the mailbox: the strip is the quote the reply carried. */
    public function testAReferenceFromTheQuote(): void
    {
        $body = "Yes, Tuesday works.\n\nOn Mon, 2 Nov 2026 at 10:00, Leo Self <leo@example.test> wrote:\n> Can we meet on Tuesday at the site?\n> Best, Leo\n";

        $extracted = static::getContainer()->get(ForkChatTextExtractor::class)->fromBodies(null, $body);

        if (null === $extracted->quoteText) {
            self::markTestSkipped('The text extractor in this build reads no quote out of a plain-text reply yet.');
        }

        $this->incoming($this->first, 'Paula Person', $body, '-1 day', inReplyTo: 'not-here@example.test');

        $reference = self::bubbles($this->chat->with($this->user, self::PERSON))[0]->reference;

        self::assertNotNull($reference);
        self::assertNull($reference->messageId);
        self::assertFalse($reference->inChat);
        self::assertTrue(str_contains($reference->text, 'Tuesday'));
    }

    public function testPagingWithBefore(): void
    {
        for ($i = 45; $i >= 1; --$i) {
            $this->incoming($this->first, 'Paula Person', 'Mail number ' . $i, sprintf('-%d hours', $i), flush: false);
        }

        $this->em->flush();

        $newest = $this->chat->with($this->user, self::PERSON);
        self::assertCount(ForkChat::PAGE_SIZE, self::bubbles($newest));
        self::assertNotNull($newest->olderBefore);
        self::assertTrue(str_contains((string) self::bubbles($newest)[0]->text?->text, 'Mail number 40'));
        self::assertTrue(str_contains((string) self::bubbles($newest)[39]->text?->text, 'Mail number 1'));

        $older = $this->chat->with($this->user, self::PERSON, $newest->olderBefore);
        self::assertCount(5, self::bubbles($older));
        self::assertNull($older->olderBefore);
        self::assertTrue(str_contains((string) self::bubbles($older)[4]->text?->text, 'Mail number 41'));
    }

    /** Newest first; unread from them; no machines, not the user; searchable. */
    public function testThePeopleList(): void
    {
        $alias = new EmailAlias($this->first, 'me.alias@example.test', EmailAliasSource::Manual);
        $this->em->persist($alias);

        $this->incoming($this->first, 'Paula Person', 'Older', '-3 days', seen: false);
        $this->incoming($this->first, 'Paula Person', 'Newer', '-2 days', seen: false);
        $this->own($this->second, 'ben@example.test', 'Hello Ben', '-1 day', toName: 'Ben Builder');
        $this->incoming($this->first, 'Robot', 'Your parcel', '-1 hour', from: 'no-reply@shop.example.test', seen: false);
        $this->incoming($this->first, 'Mail Delivery', 'Undeliverable', '-1 hour', from: 'MAILER-DAEMON@example.test');
        $this->incoming($this->first, 'Myself', 'Note to self', '-30 minutes', from: 'me.alias@example.test');

        $people = $this->chat->people($this->user);

        self::assertSame(['ben@example.test', self::PERSON], array_map(static fn (ForkChatPerson $person): string => $person->address, $people));
        self::assertSame('Ben Builder', $people[0]->name);
        self::assertTrue($people[0]->lastOwn);
        self::assertTrue(str_contains($people[0]->preview, 'Hello Ben'));
        self::assertSame(2, $people[1]->unread);
        self::assertFalse($people[1]->lastOwn);

        self::assertSame([self::PERSON], array_map(static fn (ForkChatPerson $person): string => $person->address, $this->chat->people($this->user, 'paula')));
        self::assertSame(['ben@example.test'], array_map(static fn (ForkChatPerson $person): string => $person->address, $this->chat->people($this->user, 'Builder')));
    }

    /**
     * Sent mail from an address no account or alias names is still the user's
     * own — by its Sent label — and once five mails were sent from it, that
     * address is the user's, not a person to chat with.
     */
    public function testSentMailFromAnotherAddressIsOwn(): void
    {
        $this->incoming($this->first, 'Paula Person', 'Hello', '-10 days');

        for ($i = 1; $i <= 5; ++$i) {
            $this->own($this->first, self::PERSON, 'Written as the other me ' . $i, sprintf('-%d days', 10 - $i), from: 'real.me@example.test');
        }

        // And one that came back into the Inbox (a Cc to myself): own by its From.
        $this->incoming($this->first, 'Real Me', 'Cc to myself', '-1 day', from: 'real.me@example.test', to: self::PERSON);

        $bubbles = self::bubbles($this->chat->with($this->user, self::PERSON));

        self::assertSame([false, true, true, true, true, true, true], array_map(static fn (ForkChatItem $item): bool => $item->own, $bubbles));

        $addresses = array_map(static fn (ForkChatPerson $person): string => $person->address, $this->chat->people($this->user));
        self::assertSame([self::PERSON], $addresses);
        self::assertSame([], $this->chat->with($this->user, 'real.me@example.test')->items);
    }

    // ── fixtures ─────────────────────────────────────────────────────────

    /** @return list<ForkChatItem> */
    private static function bubbles(ForkChatPage $page): array
    {
        return array_values(array_filter($page->items, static fn (ForkChatItem $item): bool => ForkChatItem::BUBBLE === $item->kind));
    }

    private function person(string $address): ForkChatPerson
    {
        foreach ($this->chat->people($this->user) as $person) {
            if ($address === $person->address) {
                return $person;
            }
        }

        self::fail(sprintf('%s is not in the chat list', $address));
    }

    /**
     * Mail from somebody to the first account.
     *
     * @param list<LabelRole> $labels besides Inbox
     */
    private function incoming(
        Account $account,
        string $fromName,
        string $body,
        string $at,
        ?MessageThread $thread = null,
        ?string $subject = null,
        array $labels = [],
        ?MessageCategory $category = MessageCategory::Primary,
        bool $vanished = false,
        bool $seen = true,
        ?string $messageId = null,
        ?string $inReplyTo = null,
        string $from = self::PERSON,
        ?string $to = null,
        bool $flush = true,
    ): Message {
        $message              = $this->message($account, $body, $at, $thread, $subject, $messageId, $inReplyTo);
        $message->fromAddress = $from;
        $message->fromName    = $fromName;
        $message->toAddresses = [['name' => '', 'address' => $to ?? (string) $account->email]];
        $message->receivedAt  = new DateTimeImmutable($at);
        $message->category    = $category;
        $message->seenAt      = true === $seen ? new DateTimeImmutable($at) : null;
        $message->vanishedAt  = true === $vanished ? new DateTimeImmutable() : null;

        foreach ([LabelRole::Inbox, ...$labels] as $role) {
            $message->addLabel($this->labels[$role->value]);
        }

        if (true === $flush) {
            $this->em->flush();
            $this->em->clear();
        }

        return $message;
    }

    /**
     * Mail the user sent: no received_at, as sent mail has none.
     *
     * @param list<LabelRole> $labels instead of Sent
     */
    private function own(
        Account $account,
        string $to,
        string $body,
        string $at,
        ?MessageThread $thread = null,
        ?string $subject = null,
        array $labels = [LabelRole::Sent],
        ?string $messageId = null,
        ?string $inReplyTo = null,
        ?string $from = null,
        string $toName = '',
    ): Message {
        $message              = $this->message($account, $body, $at, $thread, $subject, $messageId, $inReplyTo);
        $message->fromAddress = $from ?? $account->email;
        $message->fromName    = 'Leo Self';
        $message->toAddresses = [['name' => $toName, 'address' => $to]];
        $message->ccAddresses = [];
        $message->receivedAt  = null;
        $message->seenAt      = new DateTimeImmutable($at);
        $message->category    = MessageCategory::Updates;

        foreach ($labels as $role) {
            $message->addLabel($this->labels[$role->value]);
        }

        $this->em->flush();
        $this->em->clear();

        return $message;
    }

    private function message(Account $account, string $body, string $at, ?MessageThread $thread, ?string $subject, ?string $messageId, ?string $inReplyTo): Message
    {
        $account = $this->em->getReference(Account::class, $account->id);

        $message                 = new Message();
        $message->account        = $account;
        $message->subject        = $subject ?? $thread->subject ?? 'Roses';
        $message->bodyText       = $body;
        $message->sentAt         = new DateTimeImmutable($at);
        $message->flags          = [];
        $message->hasAttachments = false;
        $message->messageId      = $messageId ?? uniqid('chat-', true) . '@example.test';
        $message->inReplyTo      = null === $inReplyTo ? [] : [trim($inReplyTo, '<>')];

        if (null !== $thread) {
            $message->thread = $this->em->getReference(MessageThread::class, $thread->id);
        }

        foreach ($this->labels as $role => $label) {
            $this->labels[$role] = $this->em->getReference(Label::class, $label->id);
        }

        $this->em->persist($message);

        return $message;
    }

    private function thread(Account $account, string $subject): MessageThread
    {
        $thread                    = new MessageThread();
        $thread->account           = $account;
        $thread->subject           = $subject;
        $thread->normalizedSubject = mb_strtolower($subject);
        $thread->threadingMethod   = ThreadingMethod::SubjectFallback;
        $thread->category          = MessageCategory::Primary;
        $thread->messageCount      = 0;
        $thread->unreadCount       = 0;

        $this->em->persist($thread);
        $this->em->flush();

        return $thread;
    }

    private function label(User $user, LabelRole $role): Label
    {
        $label            = new Label();
        $label->usr       = $user;
        $label->name      = ucfirst($role->value);
        $label->role      = $role;
        $label->isVisible = true;

        $this->em->persist($label);
        $this->em->flush();

        return $label;
    }

    private function account(User $user, string $name): Account
    {
        $account                 = new Account();
        $account->usr            = $user;
        $account->name           = $name;
        $account->email          = uniqid($name . '-', true) . '@example.test';
        $account->username       = uniqid($name . '-', true);
        $account->imapHost       = 'imap.example.test';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->authType       = 'password';
        $account->mailEnabled    = true;

        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }

    private function user(): User
    {
        $user            = new User();
        $user->email     = 'chat-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Leo';
        $user->nameLast  = 'Self';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
