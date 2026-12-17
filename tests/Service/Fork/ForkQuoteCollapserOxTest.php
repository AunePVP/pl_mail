<?php

declare(strict_types=1);

namespace App\Tests\Service\Fork;

use App\Service\Mail\QuoteCollapser;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * FORK (FORK.md 39): Open-Xchange App Suite's reply, which QuoteCollapser did
 * not see as one.
 *
 * OX writes the attribution as the first line INSIDE the blockquote rather
 * than above it, so the "Am … schrieb" rule (which wants a quote body after
 * the attribution) never matched, and on the office account one reply in
 * seven showed its whole history in the list preview. The fixtures are the
 * sanitiser's output — no class, no type attribute.
 *
 * The other half is the one that matters more: the rule must not take the
 * sender's own words for quote, so a wrapper whose text runs on into the
 * attribution must never be the seam.
 */
final class ForkQuoteCollapserOxTest extends TestCase
{
    private QuoteCollapser $collapser;

    protected function setUp(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $this->collapser = new QuoteCollapser($translator);
    }

    public function testTheGermanOxAttributionInsideTheBlockquoteCutsTheQuote(): void
    {
        $html = '<div>Passt, machen wir so.</div>'
            . '<blockquote style="margin-left:0;padding-left:1ex;border-left:1px solid #ccc">'
            . '<div>Max Mustermann &lt;max@example.org&gt; hat am 12.12.2026 10:21 CET geschrieben:</div>'
            . '<div>&nbsp;</div><div>&nbsp;</div>'
            . '<div>Hallo Daniel, wollen wir das am Montag besprechen?</div></blockquote>';

        $kept = $this->collapser->withoutQuote($html);

        self::assertStringContainsString('Passt, machen wir so.', $kept);
        self::assertStringNotContainsString('wollen wir das', $kept);
        self::assertStringContainsString('data-plmail-quote', $this->collapser->collapse($html));
    }

    public function testTheLongDateFormAndAMissingAddressAreCaughtToo(): void
    {
        $html = '<p>Ok.</p><blockquote><p>Erika Musterfrau hat am 3. Dezember 2026 um 09:05 geschrieben:</p>'
            . '<p>Kommst du?</p></blockquote>';

        self::assertStringNotContainsString('Kommst du?', $this->collapser->withoutQuote($html));
    }

    public function testTheEnglishOxFormWasAlreadyCaught(): void
    {
        $html = '<div>Fine by me.</div>'
            . '<blockquote><div>On December 12, 2026 at 10:21 AM Max Mustermann &lt;max@example.org&gt; wrote:</div>'
            . '<div>&nbsp;</div><div>Shall we meet on Monday?</div></blockquote>';

        $kept = $this->collapser->withoutQuote($html);

        self::assertStringContainsString('Fine by me.', $kept);
        self::assertStringNotContainsString('Shall we meet', $kept);
    }

    public function testAWrapperWithOwnWordsBeforeTheAttributionIsNotTheSeam(): void
    {
        // The wrapper's leading text is "Passt. Max … hat am … geschrieben:" —
        // if it qualified, "Passt." would go with the quote.
        $html = '<div>Passt.<br>Max Mustermann &lt;max@example.org&gt; hat am 12.12.2026 10:21 CET geschrieben:'
            . '<div>Kommst du am Montag?</div></div><div>Gruß</div>';

        self::assertSame($html, $this->collapser->withoutQuote($html));
    }

    public function testAWrapperAroundTheOxBlockquoteKeepsTheWordsBeforeIt(): void
    {
        $html = '<div>Passt.<blockquote><div>Max Mustermann &lt;max@example.org&gt; hat am 12.12.2026 10:21 CET geschrieben:</div>'
            . '<div>Kommst du am Montag?</div></blockquote></div>';

        $kept = $this->collapser->withoutQuote($html);

        self::assertStringContainsString('Passt.', $kept);
        self::assertStringNotContainsString('Kommst du', $kept);
    }

    public function testABlockquoteThatOnlyMentionsWritingIsLeftAlone(): void
    {
        // A sentence with "geschrieben:" but no "hat am": a quotation, not a reply.
        $html = '<div>Schau mal:</div><blockquote>Er hat mir gestern Folgendes geschrieben: alles gut.</blockquote>';

        self::assertSame($html, $this->collapser->withoutQuote($html));
    }

    public function testABodyThatIsOnlyTheOxQuoteIsNotCut(): void
    {
        $html = '<blockquote><div>Max &lt;max@example.org&gt; hat am 12.12.2026 10:21 CET geschrieben:</div>'
            . '<div>Hallo</div></blockquote>';

        self::assertSame($html, $this->collapser->withoutQuote($html));
    }
}
