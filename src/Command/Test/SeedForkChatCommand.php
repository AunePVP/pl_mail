<?php

declare(strict_types=1);

namespace App\Command\Test;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Domain\Helper\AttachmentStorageHelper;
use App\Domain\Helper\SamplePdf;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Entity\Mail\MessageThread;
use App\Repository\Fork\ForkChatSeedRepository;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\Message\MessageRepository;
use App\Repository\Mail\MessageThread\MessageThreadRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Label\LabelResolver;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * FORK (FORK.md 39): the mail behind tests/e2e/fork-chat.spec.ts — a chat
 * view needs mail with the shapes real mailers produce, and every one of them
 * is here once, with invented people (@example.test) only.
 *
 * ADDITIVE, LIKE app:test:seed-conversation. It runs on the account that
 * app:test:seed-mail made, removes only what an earlier run of itself wrote
 * (every Message-ID starts with "fchat-"; the threads of those mails go, which
 * takes the mails with them) and touches nothing else, so running it twice
 * leaves one set. app:test:seed-mail wipes every thread of the account, this
 * set included, so a spec seeds in that order.
 *
 * WHO IS IN IT (the chat list must show A, C and B, in that order, and none of
 * the senders after them):
 *   A anna@   the main chat: two conversations, every shape of reply (see
 *             SHAPES below), the newest mail unread.
 *   B bernd@  45 short mails alternating own and incoming, five minutes
 *             apart on one day — two pages, and the seam between them falls
 *             inside one day and one subject.
 *   C clara@  one unread mail.
 *   D dora@   promotions: not a person.   E emil@  in Trash: not a person.
 *   F frieda@ a draft to her: not a person.  noreply@  a machine.
 *
 * The Sent mail of a second From address (buero@) exists to prove that "own"
 * is decided by the Sent label and not only by the account's address.
 */
#[AsCommand(
    name: 'app:test:seed-fork-chat',
    description: 'Seed the people and mail the chat view specs read, without touching anything else',
)]
final class SeedForkChatCommand extends Command
{
    use TargetsTestUser;

    /** The account app:test:seed-mail creates; also the user's own address. */
    private const string SEED_ACCOUNT_USERNAME = 'mailbox@e2e.test';

    /** Every Message-ID of this seed starts with this; it is how a rerun finds its own. */
    public const string ID_PREFIX = 'fchat-';

    public const string A = 'anna@example.test';
    public const string B = 'bernd@example.test';
    public const string C = 'clara@example.test';

    public const string SUBJECT_ONE = 'Baubesprechung Musterstadt';
    public const string SUBJECT_TWO = 'Angebot Dachsanierung';
    public const string SUBJECT_B   = 'Fahrradtour am Sonntag';

    /** A 1x1 PNG: the logo in a signature, which only has to be an <img>. */
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /** The signature of A's mails, long on purpose and with a logo. */
    private const string SIGNATURE = '<div>Anna Beispiel</div><div>Projektleitung</div><div><br></div>'
        . '<div><img src="data:image/png;base64,' . self::PNG . '" alt="Logo" width="120" height="40"></div>'
        . '<div>Beispiel Ingenieure GmbH</div><div>Musterstraße 1 · 00000 Musterstadt</div>'
        . '<div>Telefon +49 000 0000000 · Fax +49 000 0000001</div><div>anna@example.test · www.example.test</div>'
        . '<div>Sitz der Gesellschaft: Musterstadt · Amtsgericht Musterstadt HRB 0000</div>'
        . '<div>Geschäftsführer: Max Muster, Erika Muster</div>'
        . '<div>Diese E-Mail kann vertrauliche Informationen enthalten. Wenn Sie nicht der richtige Adressat sind, benachrichtigen Sie bitte den Absender.</div>';

    /** @var array<string, MessageThread> by the spec's thread key, for this run */
    private array $threads = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository         $userRepository,
        private readonly AccountRepository      $accountRepository,
        private readonly LabelResolver          $labelResolver,
        private readonly MessageRepository      $messageRepository,
        private readonly MessageThreadRepository $threadRepository,
        private readonly ForkChatSeedRepository $seedRepository,
        private readonly AttachmentStorageHelper $attachmentStorage,
        #[Autowire('%kernel.environment%')]
        private readonly string                 $environment,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->configureUserOption();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ('prod' === $this->environment) {
            $io->error('app:test:seed-fork-chat must not run in the prod environment.');

            return Command::FAILURE;
        }

        $user = $this->userRepository->findOneBy(['email' => $this->resolveUserEmail($input)]);

        if (null === $user) {
            $io->error('The E2E user is missing - run app:test:seed-user first.');

            return Command::FAILURE;
        }

        $account = $this->accountRepository->findOneBy(['usr' => $user, 'username' => self::SEED_ACCOUNT_USERNAME]);

        if (null === $account) {
            $io->error('The E2E account is missing - run app:test:seed-mail first.');

            return Command::FAILURE;
        }

        $this->threads = [];
        $this->removePreviousSeed($account);

        $inbox  = $this->labelResolver->systemLabel(LabelRole::Inbox, $account);
        $sent   = $this->labelResolver->systemLabel(LabelRole::Sent, $account);
        $drafts = $this->labelResolver->systemLabel(LabelRole::Drafts, $account);
        $trash  = $this->labelResolver->systemLabel(LabelRole::Trash, $account);

        $count = 0;

        foreach ($this->specs() as $spec) {
            $this->add($account, $spec, ['inbox' => $inbox, 'sent' => $sent, 'drafts' => $drafts, 'trash' => $trash]);
            ++$count;
        }

        $this->entityManager->flush();
        $this->attachPdf($account);
        $this->entityManager->flush();

        $io->success(sprintf('Seeded %d mails for the chat view.', $count));

        return Command::SUCCESS;
    }

    /**
     * What an earlier run wrote, found by Message-ID. The thread goes and
     * takes its mails (orphanRemoval), the same way SeedTestEmailCommand wipes.
     */
    private function removePreviousSeed(Account $account): void
    {
        $threadIds = $this->seedRepository->threadIdsByMessageIdPrefix((int) $account->id, self::ID_PREFIX);

        foreach ($threadIds as $threadId) {
            $thread = $this->threadRepository->find($threadId);

            if (null !== $thread) {
                $this->entityManager->remove($thread);
            }
        }

        $this->entityManager->flush();
    }

    /**
     * The one PDF of the seed, on the forward. Stored after the flush, because
     * the message id is part of the path.
     */
    private function attachPdf(Account $account): void
    {
        $message = $this->messageRepository->findOneBy([
            'account'   => $account,
            'messageId' => self::ID_PREFIX . 'a-forward@example.test',
        ]);

        if (null === $message) {
            return;
        }

        $pdf  = SamplePdf::awkward();
        $part = new MessagePart();

        $part->message     = $message;
        $part->contentType = 'application/pdf';
        $part->filename    = 'bauzeitenplan.pdf';
        $part->disposition = 'attachment';
        $part->size        = strlen($pdf);
        $part->storagePath = $this->attachmentStorage->store((int) $account->id, 0, (int) $message->id, 'bauzeitenplan.pdf', $pdf);
        $part->isInline    = false;

        $message->addMessagePart($part);
        $message->hasAttachments = true;
        $this->entityManager->persist($part);
    }

    /**
     * @param array{
     *     key: string, thread: string, subject: string, at: DateTimeImmutable, who: string, name: string,
     *     own?: bool, folder?: string, category?: MessageCategory, unread?: bool,
     *     html?: ?string, text?: ?string, replyTo?: ?string, from?: string, fromName?: string,
     * } $spec
     * @param array<string, Label> $labels
     */
    private function add(Account $account, array $spec, array $labels): void
    {
        $own      = $spec['own'] ?? false;
        $folder   = $spec['folder'] ?? ($own ? 'sent' : 'inbox');
        $category = $spec['category'] ?? MessageCategory::Primary;
        $unread   = $spec['unread'] ?? false;
        $at       = $spec['at'];

        // Own mail is from the account, to the person; theirs the other way round.
        $fromAddress = $own ? ($spec['from'] ?? self::SEED_ACCOUNT_USERNAME) : $spec['who'];
        $fromName    = $own ? ($spec['fromName'] ?? 'E2E Mailbox') : $spec['name'];
        $to          = $own ? [['name' => $spec['name'], 'address' => $spec['who']]] : [['name' => 'E2E Mailbox', 'address' => self::SEED_ACCOUNT_USERNAME]];

        $threadKey = $spec['thread'];

        if (false === isset($this->threads[$threadKey])) {
            $thread                    = new MessageThread();
            $thread->account           = $account;
            $thread->subject           = $spec['subject'];
            $thread->normalizedSubject = mb_strtolower($spec['subject']);
            $thread->threadingMethod   = ThreadingMethod::SubjectFallback;
            $thread->messageCount      = 0;
            $thread->unreadCount       = 0;
            $thread->category          = $category;
            $thread->attachmentCount   = 0;
            $thread->lastMessageAt     = $at;
            $thread->addLabel($labels[$folder]);

            $this->entityManager->persist($thread);
            $this->threads[$threadKey] = $thread;
        }

        $thread = $this->threads[$threadKey];
        ++$thread->messageCount;
        $thread->unreadCount += $unread ? 1 : 0;

        if ($at > $thread->lastMessageAt) {
            $thread->lastMessageAt = $at;
        }

        $messageId = self::ID_PREFIX . $spec['key'] . '@example.test';
        $html      = $spec['html'] ?? null;
        $text      = $spec['text'] ?? (null === $html ? null : self::plain($html));

        $message                 = new Message();
        $message->account        = $account;
        $message->thread         = $thread;
        $message->category       = $category;
        $message->subject        = $spec['subject'];
        $message->fromAddress    = $fromAddress;
        $message->fromName       = $fromName;
        $message->toAddresses    = $to;
        $message->bodyText       = $text;
        $message->bodyHtml       = $html;
        // Straight onto bodyHtmlSafe, as SeedRenderingCommand does: these are
        // the sanitiser's output shapes (no class attribute, no type).
        $message->bodyHtmlSafe   = $html;
        $message->messageId      = $messageId;
        $message->inReplyTo      = null === ($spec['replyTo'] ?? null) ? [] : [$spec['replyTo']];
        $message->references     = null === ($spec['replyTo'] ?? null) ? [] : [$spec['replyTo']];
        $message->headers        = [
            'Message-ID' => '<' . $messageId . '>',
            'From'       => sprintf('%s <%s>', $fromName, $fromAddress),
            'To'         => sprintf('%s <%s>', $to[0]['name'], $to[0]['address']),
            'Subject'    => $spec['subject'],
            'Date'       => $at->format(DATE_RFC2822),
        ];
        // Sent mail has no received_at in a real mailbox; the chat orders by
        // the time the conversation view uses.
        $message->receivedAt     = $own ? null : $at;
        $message->sentAt         = $at;
        $message->hasAttachments = false;
        $message->flags          = [];
        $message->syncedAt       = $at;
        $message->seenAt         = $unread ? null : $at;
        $message->addLabel($labels[$folder]);

        $this->entityManager->persist($message);
    }

    /** The plain-text alternative a mailer would have sent beside the HTML. */
    private static function plain(string $html): string
    {
        $text = preg_replace('~<(?:br|/p|/div|/tr)\s*/?>~i', "\n", $html) ?? $html;
        $text = preg_replace('~</t[dh]>~i', "\t", $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    }

    /**
     * Every mail of the seed, oldest first within a person.
     *
     * @return list<array<string, mixed>>
     */
    private function specs(): array
    {
        $now   = new DateTimeImmutable();
        $day   = static fn (int $ago, int $hour, int $minute): DateTimeImmutable => $now->modify(sprintf('-%d days', $ago))->setTime($hour, $minute);
        $a     = ['who' => self::A, 'name' => 'Anna Beispiel'];
        $one   = ['thread' => 'one', 'subject' => self::SUBJECT_ONE];
        $two   = ['thread' => 'two', 'subject' => self::SUBJECT_TWO];
        $id    = static fn (string $key): string => self::ID_PREFIX . $key . '@example.test';
        $specs = [];

        // ── Person A, conversation one ─────────────────────────────────────

        // 1. HTML with greeting, text, closing and a long signature with a logo.
        $specs[] = [...$a, ...$one,'key' => 'a1', 'at' => $day(6, 9, 12), 'html' =>
            '<div>Guten Tag,</div><div><br></div>'
            . '<div>anbei der Terminvorschlag für die Baubesprechung am Donnerstag um 10 Uhr auf der Baustelle. Bitte bestätigen Sie kurz, ob das passt.</div>'
            . '<div><br></div><div>Mit freundlichen Grüßen</div><div><br></div>' . self::SIGNATURE];

        // 2. Own reply, quoting the first the Gmail way.
        $specs[] = [...$a, ...$one,'key' => 'own2', 'own' => true, 'at' => $day(6, 11, 40), 'replyTo' => $id('a1'), 'html' =>
            '<div dir="ltr">Hallo Anna, Donnerstag 10 Uhr passt, ich bringe die Pläne mit.</div>'
            . '<br><div><div dir="ltr">Am 12.12.2026 um 09:12 schrieb Anna Beispiel &lt;<a href="mailto:anna@example.test">anna@example.test</a>&gt;:<br></div>'
            . '<blockquote style="margin:0px 0px 0px 0.8ex;border-left:1px solid rgb(204,204,204);padding-left:1ex">'
            . '<div>Guten Tag,</div><div>anbei der Terminvorschlag für die Baubesprechung am Donnerstag um 10 Uhr auf der Baustelle. Bitte bestätigen Sie kurz, ob das passt.</div>'
            . '<div>Mit freundlichen Grüßen</div>' . self::SIGNATURE . '</blockquote></div>'];

        // 3. A's reply, Open-Xchange style: the attribution is the first line
        // INSIDE the blockquote.
        $specs[] = [...$a, ...$one,'key' => 'a3', 'at' => $day(5, 8, 30), 'replyTo' => $id('own2'), 'html' =>
            '<div>Prima, dann bis Donnerstag. Der Schlüssel liegt beim Hausmeister.</div><div><br></div>'
            . '<div>Gruß Anna</div><div><br></div><div>--</div>' . self::SIGNATURE
            . '<blockquote style="margin-left:0;padding-left:1ex;border-left:1px solid #ccc">'
            . '<div>E2E Mailbox &lt;mailbox@e2e.test&gt; hat am 12.12.2026 11:40 CET geschrieben:</div><div>&nbsp;</div>'
            . '<div>Hallo Anna, Donnerstag 10 Uhr passt, ich bringe die Pläne mit.</div></blockquote>'];

        // 4. Own reply, Outlook style: a header block and no blockquote.
        $specs[] = [...$a, ...$one,'key' => 'own4', 'own' => true, 'at' => $day(5, 9, 5), 'replyTo' => $id('a3'), 'html' =>
            '<div>Danke, dann sehen wir uns vor Ort.</div><div><br></div>'
            . '<hr style="display:inline-block;width:98%">'
            . '<div><b>Von:</b> Anna Beispiel &lt;anna@example.test&gt;<br><b>Gesendet:</b> Samstag, 12. Dezember 2026 08:30<br>'
            . '<b>An:</b> E2E Mailbox &lt;mailbox@e2e.test&gt;<br><b>Betreff:</b> AW: Baubesprechung Musterstadt</div>'
            . '<div><br></div><div>Prima, dann bis Donnerstag. Der Schlüssel liegt beim Hausmeister.</div>'];

        // ── Person A, conversation two ─────────────────────────────────────

        // 5. Plain text only.
        $specs[] = [...$a, ...$two,'key' => 'a5', 'at' => $day(3, 14, 2), 'html' => null, 'text' =>
            "Hallo,\n\nkönnen Sie mir bitte ein Angebot für die Dachsanierung am Haus 4 schicken?\nDie Fläche sind etwa 180 Quadratmeter.\n\nViele Grüße\nAnna"];

        // 6. Own plain-text reply quoting with ">" lines.
        $specs[] = [...$a, ...$two,'key' => 'own6', 'own' => true, 'at' => $day(3, 15, 20), 'replyTo' => $id('a5'), 'html' => null, 'text' =>
            "Hallo Anna,\n\ndas Angebot bekommen Sie morgen.\n\nGrüße\n\nAm 14.12.2026 um 14:02 schrieb Anna Beispiel <anna@example.test>:\n"
            . "> Hallo,\n>\n> können Sie mir bitte ein Angebot für die Dachsanierung am Haus 4 schicken?\n> Die Fläche sind etwa 180 Quadratmeter.\n>\n> Viele Grüße\n> Anna"];

        // 7. A answers the FIRST mail of conversation one: not the mail above,
        // so the reference strip has to jump.
        $specs[] = [...$a, ...$two,'key' => 'a7', 'at' => $day(2, 8, 15), 'replyTo' => $id('a1'), 'html' =>
            '<div>Noch eine Frage zum Termin am Donnerstag: Kommt der Statiker auch mit?</div><div><br></div><div>Gruß Anna</div>'];

        // 8. Longer than twelve lines.
        $lines = [];

        for ($i = 1; $i <= 16; ++$i) {
            $lines[] = sprintf('Punkt %d der Liste: Material und Maße prüfen.', $i);
        }

        $specs[] = [...$a, ...$two,'key' => 'a8', 'at' => $day(2, 10, 40), 'html' => null, 'text' => "Hier die Punkte vom Aufmaß:\n\n" . implode("\n", $lines) . "\n\nBitte alles abhaken.\nAnna"];

        // 9. A small table in its own text.
        $specs[] = [...$a, ...$two,'key' => 'a9', 'at' => $day(1, 9, 30), 'html' =>
            '<div>Die Preise für die Positionen:</div>'
            . '<table border="1"><tbody><tr><td>Position</td><td>Preis</td></tr><tr><td>Dachlatten</td><td>480 EUR</td></tr><tr><td>Ziegel</td><td>2.150 EUR</td></tr></tbody></table>'
            . '<div><br></div><div>Gruß Anna</div>'];

        // 10. A forward without a word of comment, with a PDF (stored later).
        $specs[] = [...$a, ...$two,'key' => 'a-forward', 'at' => $day(1, 11, 5), 'subject' => 'WG: Bauzeitenplan', 'html' =>
            '<div>---------- Weitergeleitete Nachricht ----------<br>Von: Paul Planer &lt;paul@example.test&gt;<br>Datum: Mo., 14. Dez. 2026 um 16:00<br>'
            . 'Betreff: Bauzeitenplan<br>An: Anna Beispiel &lt;anna@example.test&gt;</div><div><br></div>'
            . '<div>Hallo Anna, im Anhang der aktuelle Bauzeitenplan.</div>'];

        // 11. Own mail from another address, carrying the Sent label: FIVE of
        // them, because an address counts as the user's own once it has sent
        // five of the user's newest 400 Sent mails (ForkChatRepository), which
        // is also what keeps buero@ out of the people list. Short, on
        // different days, each a little message of its own.
        $buero = ['own' => true, 'from' => 'buero@example.test', 'fromName' => 'Büro Beispiel'];
        $specs[] = [...$a, ...$two, ...$buero, 'key' => 'own-b1', 'at' => $day(4, 10, 0), 'html' => '<div>Wir haben Ihre Anfrage erhalten und melden uns.</div>'];
        $specs[] = [...$a, ...$two, ...$buero, 'key' => 'own-b2', 'at' => $day(3, 18, 0), 'html' => '<div>Der Statiker hat den Termin am Donnerstag bestätigt.</div>'];
        $specs[] = [...$a, ...$two, ...$buero, 'key' => 'own-b3', 'at' => $day(2, 13, 0), 'html' => '<div>Das Aufmaß liegt jetzt im Projektordner.</div>'];
        $specs[] = [...$a, ...$two, ...$buero, 'key' => 'own-b4', 'at' => $day(1, 14, 0), 'html' => '<div>Den Bauzeitenplan habe ich weitergeleitet.</div>'];
        $specs[] = [...$a, ...$two, ...$buero, 'key' => 'own-other', 'at' => $day(1, 17, 45), 'html' => '<div>Der Plan ist angekommen, danke.</div>'];

        // 11b. A answers a mail of ANOTHER person's chat (Clara's): the
        // answered mail exists but is not on this page, so the strip opens it.
        $specs[] = [...$a, ...$two, 'key' => 'a-open', 'at' => $day(1, 20, 0), 'replyTo' => $id('c1'), 'html' =>
            '<div>Kannst du Clara bitte auch Bescheid geben?</div>'];

        // 12. A's reply names a Message-ID the mailbox does not hold, and carries the quote.
        $specs[] = [...$a, ...$two,'key' => 'a12', 'at' => $now->modify('-3 hours'), 'replyTo' => 'fchat-missing@example.test', 'html' =>
            '<div>Der Termin für die Abnahme steht jetzt fest.</div><br>'
            . '<div>Am 15.12.2026 um 12:00 schrieb E2E Mailbox &lt;mailbox@e2e.test&gt;:<br></div>'
            . '<blockquote><div>Welcher Tag passt Ihnen für die Abnahme?</div></blockquote>'];

        // 13. The newest, unread, answering the own mail above (so no strip).
        $specs[] = [...$a, ...$two,'key' => 'a13', 'at' => $now->modify('-10 minutes'), 'replyTo' => $id('own-other'), 'unread' => true, 'html' =>
            '<div>Alles klar, ich melde mich morgen früh bei Ihnen.</div>'];

        // ── Person B: 45 mails, own first, so the newest is own ─────────────

        $start = $now->modify('-4 days')->setTime(10, 0);

        for ($i = 0; $i < 45; ++$i) {
            $own = 0 === $i % 2;
            $specs[] = [
                'thread' => 'b', 'subject' => $i > 0 ? 'Re: ' . self::SUBJECT_B : self::SUBJECT_B, 'key' => sprintf('b%02d', $i),
                'who' => self::B, 'name' => 'Bernd Probe', 'own' => $own,
                'at' => $start->modify(sprintf('+%d minutes', $i * 5)),
                'html' => null, 'text' => sprintf('Nachricht Nr. %d von %d', $i + 1, 45),
            ];
        }

        // ── Person C: one unread mail ───────────────────────────────────────

        $specs[] = ['thread' => 'c', 'subject' => 'Frage zur Rechnung', 'key' => 'c1', 'who' => self::C, 'name' => 'Clara Muster',
            'at' => $now->modify('-30 minutes'), 'unread' => true, 'html' => null, 'text' => 'Ist die Rechnung schon angekommen?'];

        // ── Not people ──────────────────────────────────────────────────────

        $specs[] = ['thread' => 'noreply', 'subject' => 'Ihr Konto', 'key' => 'noreply', 'who' => 'noreply@example.test', 'name' => 'Konto-Dienst',
            'at' => $now->modify('-20 minutes'), 'html' => null, 'text' => 'Diese Nachricht wurde automatisch erstellt.'];
        $specs[] = ['thread' => 'dora', 'subject' => 'Nur heute: Rabatt', 'key' => 'd1', 'who' => 'dora@example.test', 'name' => 'Dora Werbung',
            'category' => MessageCategory::Promotions, 'at' => $now->modify('-15 minutes'), 'html' => null, 'text' => 'Jetzt zugreifen.'];
        $specs[] = ['thread' => 'emil', 'subject' => 'Altes Thema', 'key' => 'e1', 'who' => 'emil@example.test', 'name' => 'Emil Papierkorb',
            'folder' => 'trash', 'at' => $now->modify('-12 minutes'), 'html' => null, 'text' => 'Das liegt im Papierkorb.'];
        $specs[] = ['thread' => 'frieda', 'subject' => 'Entwurf an Frieda', 'key' => 'f1', 'who' => 'frieda@example.test', 'name' => 'Frieda Entwurf',
            'own' => true, 'folder' => 'drafts', 'at' => $now->modify('-8 minutes'), 'html' => null, 'text' => 'Noch nicht abgeschickt.'];

        return $specs;
    }
}
