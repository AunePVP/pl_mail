<?php

declare(strict_types=1);

namespace App\Tests\Service\Fork\Chat;

use App\Service\Fork\Chat\ForkChatTextExtractor;
use App\Service\Mail\QuoteCollapser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * FORK (FORK.md 39): a chat bubble says what the sender wrote this time.
 *
 * Two mistakes are guarded against, and they are not equal. Leaving a quote
 * or a signature in the bubble makes it long; cutting the sender's own words
 * out of it makes it lie. So every family of reply is checked for both: the
 * quote and the signature gone, and every word before them still there. The
 * fixtures are sanitised HTML, as the extractor sees it — no class, no id.
 */
final class ForkChatTextExtractorTest extends TestCase
{
    private ForkChatTextExtractor $extractor;

    protected function setUp(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $this->extractor = new ForkChatTextExtractor(new QuoteCollapser($translator));
    }

    public function testAGmailReplyKeepsTheNewTextAndNamesTheQuotedSender(): void
    {
        $text = $this->extractor->fromBodies(
            '<div dir="ltr">Thanks, that works for me.</div><br>'
            . '<div><div dir="ltr">On Mon, Aug 11, 2026 at 9:14 AM Jane Roe &lt;jane@example.com&gt; wrote:<br></div>'
            . '<blockquote style="margin:0 0 0 .8ex;border-left:1px #ccc solid;padding-left:1ex">'
            . '<div dir="ltr">Are we still on for Tuesday?</div></blockquote></div>',
            null,
            'Re: Tuesday',
        );

        self::assertSame('Thanks, that works for me.', $text->text);
        self::assertTrue($text->quoteCut);
        self::assertSame('Jane Roe', $text->quoteAuthor);
        self::assertSame('Are we still on for Tuesday?', $text->quoteText);
        self::assertFalse($text->whole);
        self::assertFalse($text->forward);
    }

    public function testAGermanAppleMailReplyNamesTheAuthorAfterSchrieb(): void
    {
        $text = $this->extractor->fromBodies(
            '<div>Hallo Daniel,</div><div><br></div><div>ja, das passt.</div><div><br></div>'
            . '<div>Am 12.12.2026 um 10:21 schrieb Max Mustermann &lt;max@example.org&gt;:</div><br>'
            . '<blockquote><div>Können wir den Termin verschieben?</div></blockquote>',
            null,
        );

        self::assertSame("Hallo Daniel,\n\nja, das passt.", $text->text);
        self::assertSame('Max Mustermann', $text->quoteAuthor);
        self::assertSame('Können wir den Termin verschieben?', $text->quoteText);
    }

    public function testAThunderbirdReplyWithoutANameFallsBackToTheAddress(): void
    {
        $text = $this->extractor->fromBodies(
            '<p>Erledigt.</p><div>Am 12.12.26 um 10:21 schrieb max@example.org:<br></div>'
            . '<blockquote><p>Bitte die Rechnung schicken.</p></blockquote>',
            null,
        );

        self::assertSame('Erledigt.', $text->text);
        self::assertSame('max@example.org', $text->quoteAuthor);
    }

    public function testAnOutlookHeaderBlockIsCutAndItsFromLineIsTheAuthor(): void
    {
        $text = $this->extractor->fromBodies(
            '<div><p>Hallo Herr Muster,</p><p>anbei die Unterlagen.</p><p>&nbsp;</p>'
            . '<p>Mit freundlichen Grüßen</p><p>Erika Musterfrau</p><p>&nbsp;</p>'
            . '<div><p><b>Von:</b> Max Mustermann &lt;max@example.org&gt; <br><b>Gesendet:</b> Freitag, 12. Dezember 2026 10:21<br>'
            . '<b>An:</b> Erika Musterfrau &lt;erika@example.org&gt;<br><b>Betreff:</b> Unterlagen</p></div>'
            . '<p>&nbsp;</p><p>Hallo Frau Musterfrau, schicken Sie mir bitte die Unterlagen?</p></div>',
            null,
            'AW: Unterlagen',
        );

        self::assertSame("Hallo Herr Muster,\nanbei die Unterlagen.", $text->text);
        self::assertTrue($text->quoteCut);
        self::assertTrue($text->signatureCut);
        self::assertSame('Max Mustermann', $text->quoteAuthor);
        self::assertSame('Hallo Frau Musterfrau, schicken Sie mir bitte die Unterlagen?', $text->quoteText);
        self::assertFalse($text->forward);
    }

    public function testAnOpenXchangeReplyIsCutAtTheBlockquoteThatCarriesItsAttribution(): void
    {
        $text = $this->extractor->fromBodies(
            '<div>Passt, machen wir so.</div><div>&nbsp;</div><div>Viele Grüße</div><div>Erika</div>'
            . '<blockquote style="border-left:2px solid #ddd">'
            . '<div>Max Mustermann &lt;max@example.org&gt; hat am 12.12.2026 10:21 CET geschrieben:</div>'
            . '<div>&nbsp;</div><div>&nbsp;</div><div>Hallo Erika,</div><div>wollen wir das am Montag besprechen?</div></blockquote>',
            null,
        );

        self::assertSame('Passt, machen wir so.', $text->text);
        self::assertTrue($text->quoteCut);
        self::assertSame('Max Mustermann', $text->quoteAuthor);
        self::assertSame('Hallo Erika, wollen wir das am Montag besprechen?', $text->quoteText);
    }

    public function testASignatureBelowTheQuoteIsNeitherAnAnswerNorPartOfTheReference(): void
    {
        $text = $this->extractor->fromBodies(
            '<div>Passt.</div><blockquote><div>Max &lt;max@example.org&gt; hat am 12.12.2026 10:21 CET geschrieben:</div>'
            . '<div>Frage?</div></blockquote>'
            . '<div>Erika Musterfrau</div><div>Beispiel GmbH | Tel. 0123 456789</div><div>www.example.org</div>',
            null,
        );

        self::assertFalse($text->whole);
        self::assertSame('Passt.', $text->text);
        self::assertSame('Frage?', $text->quoteText);
    }

    public function testAWrapperWithOwnWordsBeforeTheOxQuoteKeepsThem(): void
    {
        $text = $this->extractor->fromBodies(
            '<div>Passt.<blockquote><div>Max Mustermann &lt;max@example.org&gt; hat am 12.12.2026 10:21 CET geschrieben:</div>'
            . '<div>Kommst du am Montag?</div></blockquote></div>',
            null,
        );

        self::assertSame('Passt.', $text->text);
        self::assertSame('Kommst du am Montag?', $text->quoteText);
    }

    public function testAPlainTextReplyIsCutAtItsQuoteMarks(): void
    {
        $text = $this->extractor->fromBodies(
            null,
            "Klingt gut, bis morgen.\n\nAm 12.12.2026 um 10:21 schrieb Max Mustermann <max@example.org>:\n> Treffen wir uns um 9?\n> \n> Max",
        );

        self::assertSame('Klingt gut, bis morgen.', $text->text);
        self::assertTrue($text->quoteCut);
        self::assertSame('Max Mustermann', $text->quoteAuthor);
        self::assertSame('Treffen wir uns um 9? Max', $text->quoteText);
    }

    public function testTheSignatureDelimiterCutsWhatFollows(): void
    {
        $text = $this->extractor->fromBodies(null, "Bin gleich da.\n-- \nMax Mustermann\nBeispiel GmbH\nTel. 0123 456789");

        self::assertSame('Bin gleich da.', $text->text);
        self::assertTrue($text->signatureCut);
    }

    public function testAClosingAndALongSignatureWithALogoGoAndAreNotRichContent(): void
    {
        $text = $this->extractor->fromBodies(
            '<p>Hallo Daniel,</p><p>die Pläne sind freigegeben.</p><p>Mit freundlichen Grüßen</p>'
            . '<p>i. A. Erika Musterfrau</p><p><img src="cid:logo123" width="180" height="60" alt="Beispiel GmbH"></p>'
            . '<table><tr><td>Beispiel GmbH</td><td>Musterstraße 1</td></tr><tr><td>Tel. 0123 456789</td><td>www.example.org</td></tr></table>'
            . '<p>Geschäftsführer: Max Mustermann · Amtsgericht Musterstadt HRB 12345</p>',
            null,
        );

        self::assertSame("Hallo Daniel,\ndie Pläne sind freigegeben.", $text->text);
        self::assertTrue($text->signatureCut);
        self::assertFalse($text->richContent, 'the logo and the table are in the signature');
    }

    public function testAPictureInTheOwnPartIsRichContent(): void
    {
        $text = $this->extractor->fromBodies(
            '<p>So sieht es vor Ort aus:</p><p><img src="cid:photo1" width="800" height="600"></p>'
            . '<p>Viele Grüße</p><p>Erika</p><img src="https://t.example.org/open.gif" width="1" height="1">',
            null,
        );

        self::assertSame('So sieht es vor Ort aus:', $text->text);
        self::assertTrue($text->richContent);
    }

    public function testATableInTheOwnPartIsRichContent(): void
    {
        $text = $this->extractor->fromBodies(
            '<p>Die Zahlen:</p><table><tr><th>Monat</th><th>Stunden</th></tr><tr><td>Mai</td><td>12</td></tr></table><p>Gruß Max</p>',
            null,
        );

        self::assertSame("Die Zahlen:\nMonat Stunden\nMai 12", $text->text);
        self::assertTrue($text->richContent);
    }

    public function testATrackingPixelAloneIsNotRichContent(): void
    {
        $text = $this->extractor->fromBodies('<p>Kurze Frage: kommst du?</p><img src="https://t.example.org/p.gif" width="1" height="1">', null);

        self::assertSame('Kurze Frage: kommst du?', $text->text);
        self::assertFalse($text->richContent);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function mobileFooters(): iterable
    {
        yield 'iPhone, German' => ['Von meinem iPhone gesendet'];
        yield 'iPhone, English' => ['Sent from my iPhone'];
        yield 'Outlook for iOS' => ['Gesendet von Outlook für iOS'];
        yield 'Get Outlook' => ['Get Outlook for Android'];
    }

    #[DataProvider('mobileFooters')]
    public function testAMobileFooterIsCut(string $footer): void
    {
        $text = $this->extractor->fromBodies('<div>Bin in 10 Minuten da.</div><div><br></div><div>' . $footer . '</div>', null);

        self::assertSame('Bin in 10 Minuten da.', $text->text);
        self::assertTrue($text->signatureCut);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function closings(): iterable
    {
        yield 'Mit freundlichen Grüßen' => ['Mit freundlichen Grüßen', 'Max Mustermann'];
        yield 'Viele Grüße, Name' => ['Viele Grüße, Max', 'Beispiel GmbH'];
        yield 'LG Name' => ['LG Anna', ''];
        yield 'Beste Grüße aus Ort' => ['Beste Grüße aus München', 'Max'];
        yield 'Best regards' => ['Best regards,', 'Jane Roe'];
        yield 'Kind regards' => ['Kind regards', 'Jane'];
        yield 'Cordialement' => ['Cordialement,', 'Jean Dupont'];
        yield 'Thanks, Name' => ['Thanks,', 'Jane'];
        yield 'Danke und Gruß' => ['Danke und viele Grüße', 'Max'];
    }

    #[DataProvider('closings')]
    public function testAClosingLineAndWhatFollowsGo(string $closing, string $after): void
    {
        $text = $this->extractor->fromBodies(null, "Hallo,\nder Plan steht.\n\n" . $closing . "\n" . $after);

        self::assertSame("Hallo,\nder Plan steht.", $text->text);
        self::assertTrue($text->signatureCut);
    }

    public function testThanksAboveMoreMessageIsNotAClosing(): void
    {
        $text = $this->extractor->fromBodies(null, "Hallo Max,\nDanke!\nKannst du mir noch die Pläne schicken?\nGruß Erika");

        self::assertSame("Hallo Max,\nDanke!\nKannst du mir noch die Pläne schicken?", $text->text);
    }

    public function testGreetingsPassedOnAreNotAClosing(): void
    {
        $text = $this->extractor->fromBodies(null, "Alles klar.\nGrüße an Anna!\nBis Montag");

        self::assertSame("Alles klar.\nGrüße an Anna!\nBis Montag", $text->text);
        self::assertFalse($text->signatureCut);
    }

    public function testAMailThatIsOnlyAStrongClosingHasNoTextRatherThanItsSignature(): void
    {
        $text = $this->extractor->fromBodies('<div>Viele Grüße</div><div>Max</div>', null);

        self::assertSame('', $text->text);
        self::assertTrue($text->signatureCut);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function weakMessages(): iterable
    {
        yield 'Danke alone' => ['Danke'];
        yield 'Danke and a name' => ["Danke!\nMax"];
        yield 'Thanks, Name' => ['Thanks, Jane'];
    }

    #[DataProvider('weakMessages')]
    public function testAWeakClosingAsTheWholeMailIsTheMessage(string $body): void
    {
        $text = $this->extractor->fromBodies(null, $body);

        self::assertSame($body, $text->text);
        self::assertFalse($text->signatureCut);
    }

    public function testAClosingAndALongSignatureAloneHaveNoText(): void
    {
        $text = $this->extractor->fromBodies(
            '<p>Mit freundlichen Grüßen</p><p>i. A. Erika Musterfrau</p><p>Beispiel GmbH</p><p>Musterstraße 1</p>'
            . '<p>12345 Musterstadt</p><p>Tel. 0123 456789</p><p>www.example.org</p><p>Amtsgericht Musterstadt HRB 12345</p>',
            null,
            'Pläne',
        );

        self::assertSame('', $text->text);
        self::assertTrue($text->signatureCut);
    }

    public function testAGreetingAboveTheSignatureIsNoMessageEither(): void
    {
        $text = $this->extractor->fromBodies(
            '<p>Hallo Daniel,</p><p>&nbsp;</p><p>Mit freundlichen Grüßen</p><p>Erika Musterfrau</p><p>Beispiel GmbH</p>',
            null,
        );

        self::assertSame('', $text->text);
        self::assertTrue($text->signatureCut);
    }

    public function testAGreetingWithAnythingElseIsAMessage(): void
    {
        $text = $this->extractor->fromBodies(null, "Hallo Daniel,\nanbei.\nMit freundlichen Grüßen\nErika");

        self::assertSame("Hallo Daniel,\nanbei.", $text->text);
    }

    public function testAForwardWithOnlyASignatureIsAForwardCard(): void
    {
        $text = $this->extractor->fromBodies(
            '<p>Mit freundlichen Grüßen</p><p>Erika Musterfrau</p><p>Beispiel GmbH | Tel. 0123 456789</p>'
            . '<div><p><b>Von:</b> Jane Roe &lt;jane@example.com&gt;<br><b>Gesendet:</b> Montag, 11. August 2026 09:14<br>'
            . '<b>An:</b> Erika<br><b>Betreff:</b> Angebot</p></div><p>Anbei unser Angebot.</p>',
            null,
            'WG: Angebot',
        );

        self::assertTrue($text->forward);
        self::assertSame('', $text->text);
        self::assertSame('Jane Roe', $text->quoteAuthor);
        self::assertSame('Anbei unser Angebot.', $text->quoteText);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function doubleClosings(): iterable
    {
        yield 'slash' => ['Mit freundlichen Grüßen / Best regards'];
        yield 'bar' => ['Mit freundlichen Grüßen | Kind regards'];
        yield 'dash' => ['Mit freundlichen Grüßen - Kind regards'];
        yield 'en dash and name' => ['Viele Grüße – Best regards, Erika'];
        yield 'comma' => ['Beste Grüße, Best regards'];
    }

    #[DataProvider('doubleClosings')]
    public function testTwoClosingsOnOneLineAreAClosing(string $closing): void
    {
        $text = $this->extractor->fromBodies(null, "Der Plan steht.\n" . $closing . "\nErika Musterfrau\nBeispiel GmbH");

        self::assertSame('Der Plan steht.', $text->text);
        self::assertTrue($text->signatureCut);
    }

    public function testAForwardWithACommentKeepsTheCommentAndReferencesTheForwardedMail(): void
    {
        $text = $this->extractor->fromBodies(
            '<div dir="ltr">Kannst du dir das mal ansehen?</div><br>'
            . '<div>---------- Forwarded message ---------<br>From: <b>Jane Roe</b> &lt;jane@example.com&gt;<br>'
            . 'Date: Mon, Aug 11, 2026 at 9:14 AM<br>Subject: Angebot<br>To: &lt;max@example.org&gt;<br></div><br><br>'
            . '<div>Hello, please find our offer attached.</div>',
            null,
            'Fwd: Angebot',
        );

        self::assertSame('Kannst du dir das mal ansehen?', $text->text);
        self::assertTrue($text->forward);
        self::assertTrue($text->quoteCut);
        self::assertSame('Jane Roe', $text->quoteAuthor);
        self::assertSame('Hello, please find our offer attached.', $text->quoteText);
    }

    public function testAForwardWithoutACommentHasNoTextButAReference(): void
    {
        $text = $this->extractor->fromBodies(
            '<div>-------- Weitergeleitete Nachricht --------</div>'
            . '<div>Betreff: Angebot</div><div>Datum: 12.12.2026 10:21</div><div>Von: Jane Roe &lt;jane@example.com&gt;</div>'
            . '<div>An: max@example.org</div><br><div>Hallo, anbei unser Angebot.</div>',
            null,
            'WG: Angebot',
        );

        self::assertSame('', $text->text);
        self::assertTrue($text->forward);
        self::assertSame('Jane Roe', $text->quoteAuthor);
        self::assertSame('Hallo, anbei unser Angebot.', $text->quoteText);
    }

    public function testAnOutlookForwardWithoutDividerIsSplitAtItsHeaderBlock(): void
    {
        $text = $this->extractor->fromBodies(
            '<p>Zur Info.</p><p><b>Von:</b> Jane Roe &lt;jane@example.com&gt;<br><b>Gesendet:</b> Montag, 11. August 2026 09:14<br>'
            . '<b>An:</b> Max<br><b>Betreff:</b> Angebot</p><p>Anbei das Angebot.</p>',
            null,
            'WG: Angebot',
        );

        self::assertSame('Zur Info.', $text->text);
        self::assertTrue($text->forward);
        self::assertSame('Anbei das Angebot.', $text->quoteText);
    }

    public function testAnswersBetweenTheLinesKeepTheWholeMail(): void
    {
        $text = $this->extractor->fromBodies(
            '<div>Hallo Max, Antworten unten.</div>'
            . '<div>Am 12.12.2026 um 10:21 schrieb Max Mustermann &lt;max@example.org&gt;:</div>'
            . '<blockquote><div>Passt Montag?</div></blockquote>'
            . '<div>Ja, Montag passt.</div>'
            . '<blockquote><div>Und wer bringt die Pläne mit?</div></blockquote>'
            . '<div>Ich bringe sie mit.</div>',
            null,
        );

        self::assertTrue($text->whole);
        self::assertFalse($text->quoteCut);
        self::assertStringContainsString('Ja, Montag passt.', $text->text);
        self::assertStringContainsString('Ich bringe sie mit.', $text->text);
        self::assertStringContainsString('> Passt Montag?', $text->text);
    }

    public function testPlainTextAnswersBetweenTheLinesKeepTheWholeMail(): void
    {
        $text = $this->extractor->fromBodies(
            null,
            "Siehe unten.\n\nMax schrieb am 12.12.:\n> Frage eins?\nAntwort eins.\n> Frage zwei?\nAntwort zwei.",
        );

        self::assertTrue($text->whole);
        self::assertStringContainsString('Antwort zwei.', $text->text);
    }

    public function testAServerDisclaimerBelowTheQuoteIsNotAnAnswer(): void
    {
        $text = $this->extractor->fromBodies(
            '<div>Danke, erledigt.</div>'
            . '<div><div>On Mon, Aug 11, 2026 at 9:14 AM Jane Roe &lt;jane@example.com&gt; wrote:</div>'
            . '<blockquote><div>Bitte erledigen.</div></blockquote></div>'
            . '<p>Diese E-Mail ist vertraulich. Wenn Sie nicht der richtige Adressat sind, informieren Sie bitte den Absender.</p>',
            null,
        );

        self::assertFalse($text->whole);
        self::assertSame('Danke, erledigt.', $text->text);
    }

    public function testAReplyWithoutAnyQuoteIsTakenWhole(): void
    {
        $text = $this->extractor->fromBodies('<p>Hallo Erika,</p><p>morgen um 9 im Büro?</p>', null, 'Termin');

        self::assertSame("Hallo Erika,\nmorgen um 9 im Büro?", $text->text);
        self::assertFalse($text->quoteCut);
        self::assertNull($text->quoteAuthor);
        self::assertNull($text->quoteText);
    }

    public function testAnEmptyMailHasNoText(): void
    {
        self::assertSame('', $this->extractor->fromBodies(null, null)->text);
        self::assertSame('', $this->extractor->fromBodies('   ', '')->text);
    }

    public function testAnHtmlBodyWithNothingReadableFallsBackToTheTextPart(): void
    {
        self::assertSame('Hallo', $this->extractor->fromBodies('<div> </div>', 'Hallo')->text);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function garbage(): iterable
    {
        yield 'unclosed tags' => ['<div><p>Hallo <b>Welt<blockquote><div'];
        yield 'stray brackets' => ['<<<>>> &&& &amp;lt; Hallo >>>'];
        yield 'invalid utf-8' => ["Hallo \xC3\x28 Welt"];
        yield 'deep nesting' => [str_repeat('<div>', 2000) . 'Hallo' . str_repeat('</div>', 2000)];
    }

    #[DataProvider('garbage')]
    public function testMarkupGarbageNeverThrowsAndKeepsItsWords(string $html): void
    {
        $text = $this->extractor->fromBodies($html, null);

        self::assertStringContainsString('Hallo', $text->text);
        self::assertStringNotContainsString('<div', $text->text);
    }

    public function testMarkupBecomesLinesWithoutEntitiesOrTags(): void
    {
        $text = $this->extractor->fromBodies(
            '<div>Tom &amp; Jerry&nbsp;&nbsp; sagen   hallo</div><ul><li>eins</li><li>zwei</li></ul>'
            . '<p>Link: <a href="https://example.org/a">hier</a> und <a href="https://example.org/b"></a></p>'
            . '<div><br></div><div><br></div><div><br></div><div>Ende</div>',
            null,
        );

        self::assertSame(
            "Tom & Jerry sagen hallo\n• eins\n• zwei\nLink: hier und https://example.org/b\n\nEnde",
            $text->text,
        );
    }
}
