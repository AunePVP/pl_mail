<?php

declare(strict_types=1);

namespace App\Service\Fork\Chat;

use App\Entity\Mail\Message;
use App\Service\Mail\QuoteCollapser;

/**
 * FORK (FORK.md 39): turns a mail body into the text of a chat bubble — what
 * the sender wrote this time, without the mail it answers and without the
 * signature.
 *
 * THE QUOTE
 * ---------
 * Cut where QuoteCollapser puts the "···" in the reading view, so the list
 * preview, the reading view and the chat agree on where the quote starts.
 * collapse() rather than withoutQuote(): both find the same seam (one private
 * method), but collapse() keeps the removed part — wrapped in a marked div —
 * instead of discarding it, and the chat needs it for the reference strip
 * ("Max: Wann passt es dir …"). It also leaves alone what withoutQuote() keeps
 * below the seam's parent (a footer), which is then judged as what it is:
 * text below the quote.
 *
 * Plain-text mail never reaches QuoteCollapser; it is cut by the rules of
 * MessageSnippet::withoutTextQuote(), repeated here because that method is
 * private to a class of the original.
 *
 * ANSWERS BETWEEN THE LINES
 * -------------------------
 * When the sender's words go on between quoted blocks, or below the last one
 * inside a quote-and-reply structure, cutting at the seam would hide them —
 * the serious kind of mistake QuoteCollapser's note warns about. Then nothing
 * is cut and the whole mail's text is returned, quoted lines marked with "> ",
 * which is how such a mail reads anyway. Text below a quote that is only a
 * closing, contact details or a legal footer does not count: servers append
 * disclaimers there, mailing lists their footers.
 *
 * THE SIGNATURE
 * -------------
 * Cut at the first of: the RFC 3676 "-- " line, a line that is a closing
 * phrase, a phone's "Sent from my iPhone". The closing goes too — a bubble
 * does not end in "Mit freundlichen Grüßen". When nothing but a greeting
 * stands above a strong marker the text is '' — the mail is only a signature
 * (see signatureStart()). Never without one of those markers: a signature
 * without a marker looks like any other short lines.
 *
 * Never throws. Markup that cannot be read is stripped to its text.
 *
 * @phpstan-import-type Line from ForkChatTextMarkup
 */
final readonly class ForkChatTextExtractor
{
    /** Enough for the reference strip; the template shortens it further. */
    private const int QUOTE_LENGTH = 280;

    public function __construct(private QuoteCollapser $quotes)
    {
    }

    public function of(Message $message): ForkChatText
    {
        return $this->fromBodies($message->bodyHtmlSafe, $message->bodyText, $message->subject);
    }

    /**
     * The same from the columns alone: no entity, no query, no side effect.
     */
    public function fromBodies(?string $bodyHtmlSafe, ?string $bodyText, ?string $subject = null): ForkChatText
    {
        try {
            $lines = $this->lines((string) $bodyHtmlSafe, (string) $bodyText);

            return null === $lines ? new ForkChatText('') : self::compose($lines, ForkChatTextRules::isForwardSubject($subject));
        } catch (\Throwable) {
            // Display sugar: a body that trips any of the above still shows
            // its words, just without the cuts.
            return new ForkChatText(self::strip('' !== trim((string) $bodyHtmlSafe) ? (string) $bodyHtmlSafe : (string) $bodyText));
        }
    }

    /** @return list<Line>|null null when the mail has no body at all */
    private function lines(string $html, string $text): ?array
    {
        if ('' !== trim($html)) {
            $lines = ForkChatTextMarkup::lines($this->quotes->collapse($html))
                ?? ForkChatTextMarkup::plainLines(self::strip($html));

            // An HTML part that sanitised down to nothing (no words, no
            // picture) leaves the text part as the better source, as in
            // MessageSnippet.
            if (true === self::hasContent($lines) || '' === trim($text)) {
                return $lines;
            }
        }

        if ('' === trim($text)) {
            return null;
        }

        $text = mb_scrub($text, 'UTF-8');

        return ForkChatTextMarkup::plainLines($text, self::textQuoteStart($text));
    }

    /**
     * @param list<Line> $lines
     */
    private static function compose(array $lines, bool $forwardSubject): ForkChatText
    {
        $quoted = [] !== array_filter($lines, static fn (array $line): bool => ForkChatTextMarkup::OWN !== $line['zone']);

        // Nothing cut, but the mail says it forwards one: the collapser leaves
        // a forward without comment whole (nothing before the seam), and it
        // knows no German or French divider. Split at the divider here.
        if (false === $quoted) {
            $at = self::forwardStart($lines, $forwardSubject);

            if (null !== $at) {
                foreach ($lines as $index => $line) {
                    $lines[$index]['zone'] = $index >= $at ? ForkChatTextMarkup::QUOTE : ForkChatTextMarkup::OWN;
                }

                $quoted = true;
            }
        }

        $own   = array_values(array_filter($lines, static fn (array $line): bool => ForkChatTextMarkup::OWN === $line['zone']));
        $quote = array_values(array_filter($lines, static fn (array $line): bool => ForkChatTextMarkup::OWN !== $line['zone']));

        [$author, $body, $forwardDivider, $headerBlock] = self::head($quote);

        $forward = true === $quoted && ($forwardSubject || $forwardDivider);

        if (true === $quoted && false === $forward && false === $headerBlock && true === self::answersBetween($quote)) {
            return new ForkChatText(
                self::render($lines),
                whole: true,
                richContent: self::rich(array_filter($lines, static fn (array $line): bool => 0 === $line['depth'])),
            );
        }

        $cut  = self::signatureStart(array_column($own, 'text'));
        $kept = null === $cut ? $own : array_slice($own, 0, $cut);

        return new ForkChatText(
            // A greeting above the signature is no message either.
            null !== $cut && false === self::hasWords($kept) ? '' : self::render($kept),
            quoteCut: $quoted,
            signatureCut: null !== $cut,
            quoteAuthor: true === $quoted ? $author : null,
            quoteText: true === $quoted ? self::quoteText(array_slice($quote, $body)) : null,
            forward: $forward,
            richContent: self::rich($kept),
        );
    }

    /**
     * The first line of the forwarded mail in an uncut body: a forward
     * divider in any case, and when the subject says forward also Outlook's
     * header block or "-----Original Message-----", which is how Outlook
     * forwards.
     *
     * @param list<Line> $lines
     */
    private static function forwardStart(array $lines, bool $forwardSubject): ?int
    {
        $texts = array_column($lines, 'text');

        foreach ($texts as $index => $text) {
            if (true === ForkChatTextRules::isForwardDivider($text)) {
                return $index;
            }

            if (false === $forwardSubject) {
                continue;
            }

            if (true === ForkChatTextRules::isReplyDivider($text) && '' !== trim(implode('', array_slice($texts, $index + 1)))) {
                return $index;
            }

            if (true === self::startsHeaderBlock($texts, $index)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * The top of the removed part: who it is from, where its own text starts,
     * and what kind of top it is.
     *
     * @param list<Line> $quote
     *
     * @return array{0: ?string, 1: int, 2: bool, 3: bool} author, index of the
     *                                                     first line of the quoted mail itself, forward divider seen, header block seen
     */
    private static function head(array $quote): array
    {
        $author  = null;
        $forward = false;
        $header  = false;
        $count   = count($quote);

        for ($index = 0; $index < $count; ++$index) {
            $text = $quote[$index]['text'];

            if ('' === $text) {
                continue;
            }

            if (true === ForkChatTextRules::isForwardDivider($text)) {
                $forward = true;
                $header  = true;

                continue;
            }

            if (true === ForkChatTextRules::isReplyDivider($text)) {
                $header = true;

                continue;
            }

            if (true === ForkChatTextRules::isHeader($text)) {
                $header = true;
                $author ??= ForkChatTextRules::author($text);

                continue;
            }

            // Only the attribution in front of everything else; an "On …
            // wrote:" further down belongs to the quoted mail.
            if (false === $header && null === $author && true === ForkChatTextRules::isAttribution($text)) {
                $author = ForkChatTextRules::author($text) ?? '';

                continue;
            }

            break;
        }

        return ['' === $author ? null : $author, $index, $forward, $header];
    }

    /**
     * The sender's words continue between quoted blocks, or below the last
     * one, so cutting at the seam would hide some of them.
     *
     * @param list<Line> $quote the removed part and what follows it, in order
     */
    private static function answersBetween(array $quote): bool
    {
        $seen    = false;
        $segment = [];

        foreach ($quote as $line) {
            if ($line['depth'] > 0) {
                if (true === $seen && true === self::isAnswer($segment)) {
                    return true;
                }

                $seen    = true;
                $segment = [];

                continue;
            }

            if (true === $seen) {
                $segment[] = $line['text'];
            }
        }

        return true === $seen && true === self::isAnswer($segment);
    }

    /**
     * Words to someone, as opposed to a closing, an attribution, contact
     * details or a footer.
     *
     * @param list<string> $texts
     */
    private static function isAnswer(array $texts): bool
    {
        $texts = array_values(array_filter($texts, static fn (string $text): bool => '' !== $text));
        $words = [];

        foreach ($texts as $index => $text) {
            // A closing ends the words here even as the first line: below a
            // quote, "Viele Grüße, Max" and what follows are a signature.
            if ('--' === $text || true === ForkChatTextRules::isMobileFooter($text)
                || true === ForkChatTextRules::isClosing($texts, $index)) {
                break;
            }

            if (true === ForkChatTextRules::isAttribution($text) || true === ForkChatTextRules::isHeader($text)
                || true === ForkChatTextRules::isForwardDivider($text) || true === ForkChatTextRules::isReplyDivider($text)) {
                continue;
            }

            $words[] = $text;
        }

        $words = array_values(array_filter($words, static fn (string $text): bool => 1 === preg_match('/\p{L}/u', $text)));

        if ([] === $words) {
            return false;
        }

        $contact = count(array_filter($words, ForkChatTextRules::isContact(...)));

        return $contact * 2 < count($words);
    }

    /**
     * The first line of the signature.
     *
     * A strong closing, the "-- " line and a phone's footer mark it even with
     * no words above them: a mail that is only a signature — an attachment or
     * a forward sent with nothing written — has no message, and the bubble
     * shows its card instead of the sender's address block (one person-to-
     * person mail in nine on the office account looked like that). A weak
     * closing needs words above it: "Danke" on its own IS the message.
     *
     * @param list<string> $texts
     */
    private static function signatureStart(array $texts): ?int
    {
        $words = false;

        foreach ($texts as $index => $text) {
            if ('' === $text) {
                continue;
            }

            if ('--' === $text || true === ForkChatTextRules::isMobileFooter($text) || true === ForkChatTextRules::isStrongClosing($text)
                || (true === $words && true === ForkChatTextRules::isClosing($texts, $index))) {
                return $index;
            }

            $words = $words || true === self::isWords($text);
        }

        return null;
    }

    /**
     * Something said: a line with letters or digits that is not a greeting.
     * "Hallo Daniel," above a signature is no message.
     *
     * @param list<Line> $lines
     */
    private static function hasWords(array $lines): bool
    {
        foreach ($lines as $line) {
            if (true === self::isWords($line['text'])) {
                return true;
            }
        }

        return false;
    }

    private static function isWords(string $text): bool
    {
        return 1 === preg_match('/[\p{L}\p{N}]/u', $text) && false === ForkChatTextRules::isGreeting($text);
    }

    /**
     * The first words of the quoted mail, on one line.
     *
     * @param list<Line> $lines
     */
    private static function quoteText(array $lines): ?string
    {
        $words  = [];
        $size   = 0;
        $quoted = false;

        foreach ($lines as $line) {
            $text = $line['text'];

            // Out of the blockquote again: what stands below it is the
            // sender's signature or a footer, not the quoted mail.
            if (true === $quoted && 0 === $line['depth'] && '' !== $text) {
                break;
            }

            $quoted = $quoted || $line['depth'] > 0;

            if ('' === $text || true === ForkChatTextRules::isAttribution($text) || true === ForkChatTextRules::isReplyDivider($text)
                || true === ForkChatTextRules::isForwardDivider($text)) {
                continue;
            }

            $words[] = $text;
            $size += mb_strlen($text) + 1;

            if ($size > self::QUOTE_LENGTH) {
                break;
            }
        }

        $text = implode(' ', $words);

        if ('' === $text) {
            return null;
        }

        if (mb_strlen($text) <= self::QUOTE_LENGTH) {
            return $text;
        }

        $short = mb_substr($text, 0, self::QUOTE_LENGTH - 1);
        $space = mb_strrpos($short, ' ');

        return rtrim(false !== $space && $space > self::QUOTE_LENGTH / 2 ? mb_substr($short, 0, $space) : $short, ' ,;:-') . '…';
    }

    /**
     * Lines as text: quoted ones marked "> " per level, at most one blank
     * line in a row, none at either end.
     *
     * @param iterable<Line> $lines
     */
    private static function render(iterable $lines): string
    {
        $out   = [];
        $blank = true;

        foreach ($lines as $line) {
            $text = $line['text'];

            if ('' === $text) {
                if (false === $blank) {
                    $out[] = '';
                }

                $blank = true;

                continue;
            }

            $out[] = ($line['depth'] > 0 ? str_repeat('> ', $line['depth']) : '') . $text;
            $blank = false;
        }

        while ([] !== $out && '' === end($out)) {
            array_pop($out);
        }

        return implode("\n", $out);
    }

    /** @param iterable<Line> $lines */
    private static function rich(iterable $lines): bool
    {
        foreach ($lines as $line) {
            if (true === $line['picture'] || true === $line['table']) {
                return true;
            }
        }

        return false;
    }

    /** @param list<Line> $lines */
    private static function hasContent(array $lines): bool
    {
        foreach ($lines as $line) {
            if ('' !== $line['text'] || true === $line['picture'] || true === $line['table']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where the reply history of a plain-text body starts — the rules of
     * MessageSnippet::withoutTextQuote(), kept in step with it by hand: the
     * first `>` line, or the line before it that introduces it with a colon;
     * "-----Original Message-----"; Outlook's header block. Null when nothing
     * would be left above it.
     */
    private static function textQuoteStart(string $text): ?int
    {
        $lines = preg_split('/\R/u', $text) ?: [];
        $cut   = null;

        foreach ($lines as $index => $line) {
            $trimmed = trim($line);

            if (str_starts_with($trimmed, '>')) {
                $cut    = $index;
                $before = $index - 1;

                while ($before >= 0 && '' === trim($lines[$before])) {
                    --$before;
                }

                if ($before >= 0 && str_ends_with(rtrim($lines[$before]), ':')) {
                    $cut = $before;
                }

                break;
            }

            if (1 === preg_match('/^-{2,}\s*(original message|ursprüngliche nachricht|forwarded message)\b/iu', $trimmed)
                || self::startsHeaderBlock($lines, $index)) {
                $cut = $index;

                break;
            }
        }

        if (null === $cut || '' === trim(implode('', array_slice($lines, 0, $cut)))) {
            return null;
        }

        return $cut;
    }

    /**
     * "From:" / "Von:" followed within a few lines by a date: the top of an
     * Outlook header block. Two labels, because "Von:" alone can start a
     * German sentence.
     *
     * @param list<string> $lines
     */
    private static function startsHeaderBlock(array $lines, int $index): bool
    {
        if (1 !== preg_match('/^\s*\**(from|von)\**\s*:/iu', $lines[$index])) {
            return false;
        }

        foreach (array_slice($lines, $index + 1, 4) as $line) {
            if (1 === preg_match('/^\s*\**(sent|date|gesendet|datum)\**\s*:/iu', $line)) {
                return true;
            }
        }

        return false;
    }

    /** Markup to text the crude way, for a body nothing else could read. */
    private static function strip(string $html): string
    {
        $html = mb_scrub($html, 'UTF-8');
        $text = (string) preg_replace('/<(br|\/p|\/div|\/li|\/tr|\/h[1-6])\b[^>]*>/i', "\n", $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[^\S\n]+/u', ' ', $text);
        $text = (string) preg_replace('/ ?\n ?/', "\n", $text);
        $text = (string) preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }
}
