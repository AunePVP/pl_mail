<?php

declare(strict_types=1);

namespace App\Tests\Controller\Fork;

use App\Domain\Enum\Calendar\ExtractionKind;
use App\Domain\Enum\Calendar\ParticipationStatus;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Ai\AiSettings;
use App\Entity\Calendar\CalendarEvent;
use App\Entity\Calendar\EventSourceLink;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Service\Calendar\CalendarProvisioner;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * FORK (FORK.md): the two panels above the search results.
 */
final class ForkSearchInsightTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    private KernelBrowser $client;
    private Connection $connection;
    private string $answer = '{"answer":"","important":[],"groups":[]}';
    private int $asked = 0;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container = self::getContainer();
        $container->set('http_client', new MockHttpClient(function (): MockResponse {
            ++$this->asked;

            return new MockResponse(self::ollamaStream($this->answer));
        }));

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

    /** FORK (FORK.md 35): a plain search asks no model; "Kurz gesagt" is not on the page. */
    public function testTheFirstPageOfASearchCarriesTheTripsFrameAndNoAnswer(): void
    {
        $this->seedThread('Ihre Flugbuchung nach Lissabon ist bestätigt');

        $this->client->request('GET', '/mail/search?q=Flug');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('turbo-frame#fork-search-trips[loading="lazy"]');
        self::assertSelectorNotExists('turbo-frame#fork-search-answer');
        self::assertSame(0, $this->asked);
    }

    public function testALaterPageHasNeither(): void
    {
        $this->seedThread('Ihre Flugbuchung nach Lissabon ist bestätigt');

        $this->client->request('GET', '/mail/search?q=Flug&page=2');

        self::assertSelectorNotExists('turbo-frame#fork-search-trips');
    }

    /** "Flug" names the kind; the parking mail names the flight number. */
    public function testTheComingFlightIsShownWithTheMailAboutIt(): void
    {
        $this->seedEvent('XY1234 FRA → LIS', ExtractionKind::Flight, '+10 days');
        $this->seedThread('Ihre Parkplatzbuchung für den Flug XY 1234');
        $this->seedThread('Ihr Paket ist unterwegs');

        $this->client->request('GET', '/mail/search/fork/trips?q=Flug');

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '[data-fork-trip]');
        self::assertSelectorTextContains('[data-fork-trip]', 'XY1234 FRA → LIS');
        self::assertSelectorTextContains('[data-fork-trip]', 'Parkplatzbuchung');
        self::assertSelectorTextNotContains('[data-fork-trip]', 'Paket');
    }

    /** April's parking booking names December's flight number, and is April's. */
    public function testAnOldBookingOfTheSameNumberIsNotThisTrip(): void
    {
        $trip = $this->seedEvent('XY1234 FRA → LIS', ExtractionKind::Flight, '+60 days');
        $this->link($trip, $this->seedThread('Ihre Flugbuchung nach Lissabon ist bestätigt', '-20 days'));
        $this->seedThread('Ihre Parkplatzbuchung für den Flug XY 1234 (alt)', '-200 days');
        $this->seedThread('Ihre Parkplatzbuchung für den Flug XY 1234', '-3 days');

        $this->client->request('GET', '/mail/search/fork/trips?q=Flug');

        self::assertSelectorTextContains('[data-fork-trip]', 'Flugbuchung nach Lissabon');
        self::assertSelectorTextContains('[data-fork-trip]', 'Parkplatzbuchung für den Flug XY 1234');
        self::assertSelectorTextNotContains('[data-fork-trip]', '(alt)');
    }

    /** The same flight a week apart: the parking mail is the first one's. */
    public function testOfTwoFlightsWithOneNumberTheMailGoesToTheNearer(): void
    {
        $first  = $this->seedEvent('XY1234 FRA → LIS', ExtractionKind::Flight, '+10 days');
        $second = $this->seedEvent('XY1234 FRA → LIS', ExtractionKind::Flight, '+17 days');
        $this->seedThread('Ihre Parkplatzbuchung für den Flug XY 1234');

        $this->client->request('GET', '/mail/search/fork/trips?q=Flug');

        self::assertSelectorTextContains(sprintf('[data-fork-trip="%d"]', $first->id), 'Parkplatzbuchung');
        self::assertSelectorTextNotContains(sprintf('[data-fork-trip="%d"]', $second->id), 'Parkplatzbuchung');
    }

    /** A mail another event was read from is that event's, whatever its subject says. */
    public function testAMailOfAnotherEventIsNotThisTrips(): void
    {
        $this->seedEvent('XY1234 FRA → LIS', ExtractionKind::Flight, '+10 days');
        $other = $this->seedEvent('Parken Terminal 1', ExtractionKind::Flight, '+10 days');
        $this->link($other, $this->seedThread('Ihre Parkplatzbuchung für den Flug XY 1234'));

        $crawler = $this->client->request('GET', '/mail/search/fork/trips?q=XY1234');

        self::assertSame(0, $crawler->filter('[data-fork-trip]')->reduce(
            static fn ($trip): bool => str_contains($trip->text(), 'XY1234 FRA') && str_contains($trip->text(), 'Parkplatz'),
        )->count());
    }

    /** Opened like a row of the list, not by navigating the frame it sits in. */
    public function testTheMailLinksOpenInThePane(): void
    {
        $this->seedEvent('XY1234 FRA → LIS', ExtractionKind::Flight, '+10 days');
        $this->seedThread('Ihre Parkplatzbuchung für den Flug XY 1234');

        $this->client->request('GET', '/mail/search/fork/trips?q=Flug');

        self::assertSelectorExists('[data-fork-trip] a[data-action="click->mail--mail-pane#open"]');

        $this->client->request('GET', '/mail/search?q=Flug');

        self::assertSelectorExists('turbo-frame#fork-search-trips[target="_top"]');
    }

    public function testAPastFlightAndADeclinedOneAreNot(): void
    {
        $this->seedEvent('LH400 FRA → JFK', ExtractionKind::Flight, '-5 days');
        $declined = $this->seedEvent('LH401 JFK → FRA', ExtractionKind::Flight, '+5 days');
        $declined->myParticipation = ParticipationStatus::Declined;
        $this->em->flush();

        $this->client->request('GET', '/mail/search/fork/trips?q=Flug');

        self::assertSelectorNotExists('[data-fork-trip]');
    }

    public function testAnOfferIsMarkedAsOne(): void
    {
        $offer = $this->seedEvent('XY4321 LIS → FRA', ExtractionKind::Flight, '+30 days');
        $offer->myParticipation = ParticipationStatus::NeedsAction;
        $this->em->flush();

        $this->client->request('GET', '/mail/search/fork/trips?q=flights');

        self::assertSelectorExists('[data-fork-trip] .bg-accent-soft');
    }

    public function testTheAnswerLinksOnlyResultsItWasGiven(): void
    {
        $this->switchOn();
        $thread = $this->seedThread('Ihre Flugbuchung nach Lissabon ist bestätigt');

        $this->answer = json_encode([
            'answer'    => 'Dein Flug nach Lissabon ist bestätigt.',
            'important' => [$thread->id, 99999999],
            'groups'    => [['title' => 'Eine Gruppe aus einem', 'ids' => [$thread->id]]],
        ]);

        $this->stream('Flug');
        $this->client->request('GET', '/mail/search/fork/answer?q=Flug&after=1');

        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->asked);
        self::assertSelectorTextContains('[data-fork-answer-text]', 'Dein Flug nach Lissabon ist bestätigt.');
        self::assertSelectorCount(1, '[data-fork-answer-important] li');
        // A group of one is not a group.
        self::assertSelectorNotExists('[data-fork-answer-groups]');
    }

    /** The frame asks nothing; the stream writes the prose as it comes, decoded, and keeps the answer. */
    public function testTheAnswerIsStreamedAndThenKept(): void
    {
        $this->switchOn();
        $this->seedThread('Ihre Flugbuchung nach Lissabon ist bestätigt');
        $this->answer = json_encode(['answer' => "Dein Flug \"XY 1234\" ist bestätigt.", 'important' => [], 'groups' => []]);

        $this->client->request('GET', '/mail/search/fork/answer?q=Flug');

        self::assertSelectorExists('[data-fork-answer-state="streaming"][data-controller="fork--search-answer"]');
        self::assertSame(0, $this->asked);

        $frames = $this->stream('Flug');
        $tokens = array_filter($frames, static fn (array $f): bool => 'token' === $f['type']);

        self::assertGreaterThan(1, count($tokens), 'more than one piece, or nothing was streamed');
        self::assertSame('Dein Flug "XY 1234" ist bestätigt.', implode('', array_column($tokens, 'text')));
        self::assertSame(['type' => 'done'], end($frames));

        // Kept: the frame draws it whole, and asking again asks nobody.
        $this->client->request('GET', '/mail/search/fork/answer?q=Flug');
        self::assertSelectorTextContains('[data-fork-answer-text]', 'Dein Flug "XY 1234" ist bestätigt.');
        self::assertSame([['type' => 'done']], $this->stream('Flug'));
        self::assertSame(1, $this->asked);
    }

    /** `after` is the reload once a stream is done; it never starts another. */
    public function testTheReloadAfterAStreamNeverStartsOne(): void
    {
        $this->switchOn();
        $this->seedThread('Ihre Flugbuchung nach Lissabon ist bestätigt');

        $this->client->request('GET', '/mail/search/fork/answer?q=Flug&after=1');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-fork-answer-state]');
        self::assertSame(0, $this->asked);
    }

    public function testNoAnswerWithoutTheSummarySwitch(): void
    {
        $this->seedThread('Ihre Flugbuchung nach Lissabon ist bestätigt');

        $this->client->request('GET', '/mail/search/fork/answer?q=Flug');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-fork-answer-state]');
        self::assertSame([['type' => 'done']], $this->stream('Flug'));
        self::assertSame(0, $this->asked);
    }

    /** "ich" is in "Zurich Airport", and a question about an order is not about flights. */
    public function testTheWordsOfAQuestionDoNotFindAFlight(): void
    {
        $flight           = $this->seedEvent('XY1234 ZRH → LIS', ExtractionKind::Flight, '+10 days');
        $flight->location = 'Zurich Airport';
        $this->em->flush();

        $this->client->request('GET', '/mail/search/fork/trips?q=' . rawurlencode('was habe ich als letztes bestellt'));
        self::assertSelectorNotExists('[data-fork-trip]');

        $this->client->request('GET', '/mail/search/fork/trips?q=zurich');
        self::assertSelectorExists('[data-fork-trip]');
    }

    // ── Fixtures ──────────────────────────────────────────────────────────

    /**
     * What Ollama's /api/chat streams for $content: a few characters a line,
     * so an escape or an umlaut can be cut between two of them.
     */
    public static function ollamaStream(string $content): string
    {
        $lines = '';

        foreach (mb_str_split($content, 4) as $piece) {
            $lines .= json_encode(['message' => ['content' => $piece], 'done' => false]) . "\n";
        }

        return $lines . json_encode(['done' => true, 'eval_count' => 1]) . "\n";
    }

    /**
     * The NDJSON frames of /answer/stream. Read from our own buffer or the
     * BrowserKit response, whichever holds them — see ThreadSummaryTest::post().
     *
     * @return list<array<string, mixed>>
     */
    private function stream(string $q): array
    {
        ob_start();

        try {
            $this->client->request('GET', '/mail/search/fork/answer/stream?q=' . rawurlencode($q));
        } finally {
            $escaped = (string) ob_get_clean();
        }

        $body = '' !== $escaped ? $escaped : (string) $this->client->getInternalResponse()->getContent();

        return array_values(array_map(
            static fn (string $line): array => json_decode($line, true),
            array_filter(explode("\n", $body)),
        ));
    }

    private function switchOn(): void
    {
        $this->connection->executeStatement('DELETE FROM ai_settings');

        $settings                 = new AiSettings();
        $settings->isEnabled      = true;
        $settings->baseUrl        = 'http://model-host.invalid:11434';
        $settings->chatModel      = 'qwen3:30b';
        $settings->summaryEnabled = true;
        $this->em->persist($settings);
        $this->em->flush();
    }

    private function seedEvent(string $title, ExtractionKind $kind, string $when): CalendarEvent
    {
        $calendar = self::getContainer()->get(CalendarProvisioner::class)->defaultFor($this->user);

        $event           = new CalendarEvent();
        $event->calendar = $calendar;
        $event->usr      = $this->user;
        $event->uid      = uniqid('fork-', true) . '@plmail';
        $event->title    = $title;
        $event->kind     = $kind;
        $event->startsAt = new DateTimeImmutable($when);
        $event->endsAt   = $event->startsAt->modify('+2 hours');

        $this->em->persist($event);
        $this->em->flush();

        return $event;
    }

    private function link(CalendarEvent $event, MessageThread $thread): void
    {
        $link            = new EventSourceLink();
        $link->event     = $event;
        $link->message   = $thread->messages->first() ?: null;
        $link->extractor = 'structuredData';
        $link->dedupKey  = uniqid('fork-', true);
        $this->em->persist($link);
        $this->em->flush();
    }

    private function seedThread(string $subject, string $when = '-2 hours'): MessageThread
    {
        $thread                    = new MessageThread();
        $thread->account           = $this->account;
        $thread->subject           = $subject;
        $thread->normalizedSubject = mb_strtolower($subject);
        $thread->threadingMethod   = ThreadingMethod::SubjectFallback;
        $thread->lastMessageAt     = new DateTimeImmutable($when);
        $thread->category          = MessageCategory::Updates;
        $thread->messageCount      = 1;
        $thread->unreadCount       = 0;
        $thread->addLabel($this->inbox);
        $this->em->persist($thread);

        $message                 = new Message();
        $message->account        = $this->account;
        $message->thread         = $thread;
        $message->subject        = $subject;
        $message->fromAddress    = 'noreply@example.test';
        $message->fromName       = 'Example Travel';
        $message->receivedAt     = new DateTimeImmutable($when);
        $message->sentAt         = $message->receivedAt;
        $message->seenAt         = $message->receivedAt;
        $message->flags          = [];
        $message->hasAttachments = false;
        $message->bodyText       = 'Vielen Dank für Ihre Buchung. ' . $subject;

        $thread->addMessage($message);
        $this->em->persist($message);
        $this->em->flush();

        return $thread;
    }
}
