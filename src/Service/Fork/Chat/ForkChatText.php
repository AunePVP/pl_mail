<?php

declare(strict_types=1);

namespace App\Service\Fork\Chat;

/**
 * FORK (FORK.md 39): what one mail says in the chat view — the words its
 * sender wrote this time, without the mail it answers and without the
 * signature. Built by {@see ForkChatTextExtractor}.
 */
final readonly class ForkChatText
{
    /**
     * @param string  $text         the sender's own words: plain text, "\n" line breaks, never markup;
     *                              '' when the mail has nothing readable (the bubble then shows a card)
     * @param bool    $quoteCut     a reply history was taken out of $text
     * @param bool    $signatureCut a closing or signature was taken out of $text
     * @param ?string $quoteAuthor  who the removed quote is from, as its attribution line names them
     * @param ?string $quoteText    the first words of the removed quote (single line, at most ~280
     *                              characters, without its attribution line or header block)
     * @param bool    $whole        nothing was cut on purpose, because the sender answered between or
     *                              below the lines of the quote: $text is the whole mail's text, its
     *                              quoted lines marked with "> "
     * @param bool    $forward      the mail forwards another one: $text is the sender's comment ('' when
     *                              there is none) and $quoteText the start of the forwarded mail
     * @param bool    $richContent  the sender's own part holds pictures or a table the text cannot
     *                              show, so the bubble points at the whole mail
     */
    public function __construct(
        public string $text,
        public bool $quoteCut = false,
        public bool $signatureCut = false,
        public ?string $quoteAuthor = null,
        public ?string $quoteText = null,
        public bool $whole = false,
        public bool $forward = false,
        public bool $richContent = false,
    ) {
    }
}
