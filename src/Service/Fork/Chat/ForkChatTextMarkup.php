<?php

declare(strict_types=1);

namespace App\Service\Fork\Chat;

/**
 * FORK (FORK.md 39): sanitised mail HTML as plain-text lines, for the chat
 * bubble — see {@see ForkChatTextExtractor}.
 *
 * Lines, not one string, because the extractor asks questions of each line
 * that the flat text cannot answer: is it inside a `<blockquote>` (answers
 * written between the lines of a quote are told apart from the quote by
 * that), is it in the part QuoteCollapser marked as reply history, and did a
 * picture or a data table stand on it (the bubble then points at the whole
 * mail). Those facts are written into the walk as control characters and
 * read back off each line, so one pass over the tree serves all of them.
 *
 * Block elements, `<br>`, list items and table rows end a line; a run of
 * blocks ends it once, not once per closing tag, so `</div><div>` is not a
 * blank line and Outlook's `<p>&nbsp;</p>` is. Whitespace that only indents
 * the source never counts as text.
 *
 * @phpstan-type Line array{zone: int, depth: int, text: string, picture: bool, table: bool}
 */
final class ForkChatTextMarkup
{
    /** Before QuoteCollapser's seam: what the sender wrote this time. */
    public const int OWN = 0;

    /** Inside the region QuoteCollapser marked as reply history. */
    public const int QUOTE = 1;

    /**
     * After that region's end. withoutQuote() keeps this — it only removes
     * the seam's parent's tail — but it sits below the quote: a footer, a
     * server-added disclaimer, or (rarely) an answer.
     */
    public const int AFTER = 2;

    private const string BREAK      = "\n";
    private const string QUOTE_IN   = "\x02";
    private const string QUOTE_OUT  = "\x03";
    private const string REGION_IN  = "\x10";
    private const string REGION_OUT = "\x11";
    private const string PICTURE    = "\x1E";
    private const string TABLE      = "\x1D";

    /** Elements that end the line before and after them. */
    private const array BLOCKS = [
        'address' => true, 'article' => true, 'aside' => true, 'center' => true, 'dd' => true,
        'div' => true, 'dl' => true, 'dt' => true, 'fieldset' => true, 'figure' => true,
        'footer' => true, 'form' => true, 'h1' => true, 'h2' => true, 'h3' => true, 'h4' => true,
        'h5' => true, 'h6' => true, 'header' => true, 'hr' => true, 'main' => true, 'nav' => true,
        'ol' => true, 'p' => true, 'section' => true, 'table' => true, 'tbody' => true,
        'tfoot' => true, 'thead' => true, 'tr' => true, 'ul' => true, 'caption' => true,
    ];

    /** Elements whose text is never the mail's: styling, scripts, the collapser's own button. */
    private const array SKIPPED = [
        'head' => true, 'noscript' => true, 'object' => true, 'script' => true, 'style' => true,
        'svg' => true, 'template' => true, 'title' => true, 'iframe' => true,
    ];

    /** Deeper than any real mail nests; past it a subtree is read as flat text. */
    private const int MAX_DEPTH = 300;

    private string $buffer = '';

    private bool $lineStart = true;

    private int $pre = 0;

    /**
     * @param string $html the output of QuoteCollapser::collapse(): the
     *                     region it marked is a `div[data-plmail-quote]`
     *
     * @return list<Line>|null null when the markup cannot be parsed at all
     */
    public static function lines(string $html): ?array
    {
        try {
            $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        } catch (\Throwable) {
            return null;
        }

        $body = $document->body;

        if (null === $body) {
            return null;
        }

        $walker = new self();
        $walker->walk($body, 0);

        return self::split($walker->buffer);
    }

    /**
     * Plain text as lines of the same shape: `>` marks become the depth, so
     * a plain-text reply is judged by the same rules as an HTML one.
     *
     * @param int $cut the first line of the reply history, or null for none
     *
     * @return list<Line>
     */
    public static function plainLines(string $text, ?int $cut = null): array
    {
        $lines = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $index => $line) {
            $depth = 0;

            if (1 === preg_match('/^\s*((?:>\s?)+)/u', $line, $marks)) {
                $depth = substr_count($marks[1], '>');
                $line  = substr($line, strlen($marks[0]));
            }

            $lines[] = [
                'zone'    => null !== $cut && $index >= $cut ? self::QUOTE : self::OWN,
                'depth'   => $depth,
                'text'    => self::clean($line),
                'picture' => false,
                'table'   => false,
            ];
        }

        return $lines;
    }

    private function walk(\Dom\Node $node, int $level): void
    {
        for ($child = $node->firstChild; null !== $child; $child = $child->nextSibling) {
            if ($child instanceof \Dom\CharacterData && \XML_COMMENT_NODE !== $child->nodeType) {
                $this->text((string) $child->textContent);

                continue;
            }

            if ($child instanceof \Dom\Element) {
                $this->element($child, $level + 1);
            }
        }
    }

    private function element(\Dom\Element $element, int $level): void
    {
        $name = strtolower($element->localName);

        if (isset(self::SKIPPED[$name]) || $element->hasAttribute('data-plmail-quote-toggle')) {
            return;
        }

        if ($level > self::MAX_DEPTH) {
            $this->text((string) $element->textContent);

            return;
        }

        if ('div' === $name && $element->hasAttribute('data-plmail-quote')) {
            $this->control(self::REGION_IN);
            $this->walk($element, $level);
            $this->control(self::REGION_OUT);

            return;
        }

        switch ($name) {
            case 'br':
                $this->buffer .= self::BREAK;
                $this->lineStart = true;

                return;

            case 'img':
                if (false === self::isPixel($element)) {
                    $this->mark(self::PICTURE);
                }

                return;

            case 'blockquote':
                $this->control(self::QUOTE_IN);
                $this->walk($element, $level);
                $this->control(self::QUOTE_OUT);

                return;

            case 'li':
                $this->lineEnd();
                $this->text('• ');
                $this->walk($element, $level);
                $this->lineEnd();

                return;

            case 'td':
            case 'th':
                $this->text(' ');
                $this->walk($element, $level);
                $this->text(' ');

                return;

            case 'pre':
                $this->lineEnd();
                ++$this->pre;
                $this->walk($element, $level);
                --$this->pre;
                $this->lineEnd();

                return;

            case 'a':
                $this->link($element, $level);

                return;
        }

        if (isset(self::BLOCKS[$name])) {
            $this->lineEnd();
            $this->walk($element, $level);

            // Marked where the table ENDS: a table that wraps the whole body
            // for layout ends below the closing, in the signature, and so
            // never counts as part of what the sender wrote.
            if ('table' === $name && true === self::isDataTable($element)) {
                $this->mark(self::TABLE);
            }

            $this->lineEnd();

            return;
        }

        $this->walk($element, $level);
    }

    /** The link's text; its address only when it has none and shows no picture either. */
    private function link(\Dom\Element $element, int $level): void
    {
        if ('' !== trim((string) $element->textContent, " \t\n\r\0\x0B\u{00A0}")
            || null !== $element->querySelector('img')) {
            $this->walk($element, $level);

            return;
        }

        $href = trim((string) $element->getAttribute('href'));

        if (1 === preg_match('#^(https?://|mailto:)#i', $href)) {
            $this->text(' ' . (string) preg_replace('/^mailto:/i', '', $href) . ' ');
        }
    }

    private function text(string $text): void
    {
        if ($this->pre > 0) {
            foreach (preg_split('/\R/u', $text) ?: [] as $index => $piece) {
                if ($index > 0) {
                    $this->buffer .= self::BREAK;
                    $this->lineStart = true;
                }

                $this->inline($piece);
            }

            return;
        }

        $this->inline($text);
    }

    /** One run of inline text: source whitespace is a soft space, never a line on its own. */
    private function inline(string $text): void
    {
        $text = (string) preg_replace('/[ \t\r\n\f]+/', ' ', $text);

        if (true === $this->lineStart) {
            $text = ltrim($text, ' ');
        }

        if ('' === $text) {
            return;
        }

        $this->buffer   .= $text;
        $this->lineStart = false;
    }

    /** End the line unless it has just ended: a run of block edges is one break. */
    private function lineEnd(): void
    {
        if (false === $this->lineStart) {
            $this->buffer   .= self::BREAK;
            $this->lineStart = true;
        }
    }

    /**
     * A picture or table mark belongs to the line it stands on, and ends up
     * on a line of its own when nothing else does — never on the next one,
     * which may be the closing the signature is cut at.
     */
    private function mark(string $mark): void
    {
        $this->buffer   .= $mark;
        $this->lineStart = false;
    }

    private function control(string $mark): void
    {
        $this->lineEnd();
        $this->buffer   .= $mark;
        $this->lineStart = true;
    }

    /**
     * A tracking pixel or a hidden image, which nobody sees and which says
     * nothing about the mail having pictures.
     */
    private static function isPixel(\Dom\Element $image): bool
    {
        foreach (['width', 'height'] as $attribute) {
            $value = trim((string) $image->getAttribute($attribute));

            if ('' !== $value && 1 === preg_match('/^[0-2](px)?$/i', $value)) {
                return true;
            }
        }

        $style = strtolower((string) $image->getAttribute('style'));

        return 1 === preg_match('/(^|;)\s*(width|height|max-width|max-height)\s*:\s*[0-2](px)?\s*(!important\s*)?(;|$)/', $style)
            || 1 === preg_match('/(^|;)\s*(display\s*:\s*none|visibility\s*:\s*hidden)/', $style);
    }

    /**
     * Rows and columns both: at least two rows, one of them with two cells.
     * A one-cell wrapper or a one-row strip is layout, not something the
     * reader has to see as a table.
     */
    private static function isDataTable(\Dom\Element $table): bool
    {
        $rows  = 0;
        $wide  = false;
        $stack = [$table];

        while ([] !== $stack) {
            $node = array_pop($stack);

            for ($child = $node->firstElementChild; null !== $child; $child = $child->nextElementSibling) {
                $name = strtolower($child->localName);

                if ('tr' === $name) {
                    ++$rows;
                    $cells = 0;

                    for ($cell = $child->firstElementChild; null !== $cell; $cell = $cell->nextElementSibling) {
                        $cells += \in_array(strtolower($cell->localName), ['td', 'th'], true) ? 1 : 0;
                    }

                    if ($cells >= 2) {
                        $wide = true;
                    }
                } elseif (\in_array($name, ['thead', 'tbody', 'tfoot'], true)) {
                    $stack[] = $child;
                }
            }
        }

        return $rows >= 2 && $wide;
    }

    /**
     * The walk's buffer cut into lines, each with the zone and quote depth it
     * stood in and the marks it carried.
     *
     * @return list<Line>
     */
    private static function split(string $buffer): array
    {
        $tokens = preg_split('/([\n\x02\x03\x10\x11])/', $buffer, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $lines  = [];
        $zone   = self::OWN;
        $depth  = 0;
        $line   = '';

        foreach ($tokens as $token) {
            switch ($token) {
                case self::BREAK:
                    $lines[] = self::line($zone, $depth, $line);
                    $line    = '';

                    break;

                case self::QUOTE_IN:
                case self::QUOTE_OUT:
                case self::REGION_IN:
                case self::REGION_OUT:
                    if ('' !== $line) {
                        $lines[] = self::line($zone, $depth, $line);
                        $line    = '';
                    }

                    match ($token) {
                        self::QUOTE_IN   => ++$depth,
                        self::QUOTE_OUT  => $depth = max(0, $depth - 1),
                        self::REGION_IN  => $zone = self::QUOTE,
                        default          => $zone = self::AFTER,
                    };

                    break;

                default:
                    $line .= $token;
            }
        }

        if ('' !== $line) {
            $lines[] = self::line($zone, $depth, $line);
        }

        return $lines;
    }

    /** @return Line */
    private static function line(int $zone, int $depth, string $raw): array
    {
        return [
            'zone'    => $zone,
            'depth'   => $depth,
            'text'    => self::clean(str_replace([self::PICTURE, self::TABLE], ' ', $raw)),
            'picture' => str_contains($raw, self::PICTURE),
            'table'   => str_contains($raw, self::TABLE),
        ];
    }

    /**
     * One line of readable text: non-breaking spaces as spaces (mail is full
     * of them), invisible joiners and soft hyphens gone, runs of space one.
     */
    public static function clean(string $text): string
    {
        $text = (string) preg_replace('/[\x{200B}\x{200C}\x{200D}\x{2060}\x{FEFF}\x{00AD}]/u', '', $text);
        $text = (string) preg_replace('/[\s\x{00A0}\x{2007}\x{202F}]+/u', ' ', $text);

        return trim($text);
    }
}
