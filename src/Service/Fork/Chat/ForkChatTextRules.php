<?php

declare(strict_types=1);

namespace App\Service\Fork\Chat;

/**
 * FORK (FORK.md 39): what a single line of a mail is — a closing, a mobile
 * footer, a quote attribution, a header label — for {@see ForkChatTextExtractor}.
 *
 * These are lists of words, which MessageSnippet rightly refuses for its
 * preview. The chat cannot: cutting the signature is half of what makes a mail
 * read like a message (the median reply on the office account is 179
 * characters of words above 520 of signature), and the only marker a signature
 * carries in most mail is the closing phrase in front of it. So the lists are
 * kept to whole lines that ARE such a phrase, in German, English and French,
 * and everything else stays.
 */
final class ForkChatTextRules
{
    /**
     * A strong closing: nobody goes on writing the message after
     * "Mit freundlichen Grüßen". It may carry a short tail on the same line —
     * a name, "i. A. Name", "aus München" — but not "an …", which is a
     * greeting passed on ("Grüße an Anna!") and so part of the message.
     */
    private const string CLOSING = '/^(?:(?:(?:vielen\s+)?dank(?:e)?(?:\s+schön)?|thanks|thank\s+you|merci)\s*(?:und|and|et|,|&)\s*)?'
        . self::PHRASE
        // Bilingual offices write both: "Mit freundlichen Grüßen / Best regards".
        . '(?:\s*[,\/|·\-–—]\s*' . self::PHRASE . ')?'
        . '(?:\s*[,.!;:]*\s*(?:i\.\s?[av]\.\s*)?(?!(?:an|to|à|from|von)\b)\p{L}[\p{L}.\'’\- ]{0,40})?'
        . '\s*[,.!;:]*$/iu';

    /** One strong closing phrase, as a whole word. */
    private const string PHRASE = '(?:'
        . '(?:(?:mit|und)\s+)?(?:(?:den|dem|viele[nm]?|beste[nm]?|liebe[nm]?|herzliche[nm]?|freundliche[nm]?|schöne[nm]?|sonnige[nm]?|kollegiale[nm]?|nette[nm]?|gute[nm]?|frohe[nm]?|\p{L}+liche[nmr]?)\s+){0,3}gr(?:ü|ue|u)(?:ß|ss)(?:e|en)?'
        . '|mfg|vg|lg|glg|vlg|bg|hg'
        . '|(?:(?:with\s+)?(?:best|kind|kindest|warm|warmest|many|warm\s+and\s+kind)\s+)?regards'
        . '|best\s+wishes|all\s+the\s+best|yours\s+(?:sincerely|faithfully|truly)|sincerely(?:\s+yours)?|cheers'
        . '|(?:bien\s+|très\s+)?cordialement|bien\s+à\s+vous|(?:(?:meilleures|sincères|cordiales|bien\s+cordiales|mes\s+meilleures)\s+)?salutations(?:\s+distinguées)?|amicalement|bises|bisous'
        . ')(?=$|[\s,.!;:\/|·\-–—])';

    /**
     * A greeting line on its own: "Hallo Daniel,", "Sehr geehrte Frau Muster,".
     * A mail that is a greeting and a signature says nothing of its own.
     */
    private const string GREETING = '/^(?:hallo|hi|hey|moin|servus|liebe[rs]?|sehr\s+geehrte[rs]?|guten\s+(?:tag|morgen|abend)|grüß\s+gott'
        . '|dear|hello|good\s+(?:morning|afternoon|evening)|bonjour|bonsoir|salut|cher|chère|madame|monsieur)\b(?:\s+[^\s.?!,:]+){0,4}\s*[,!:]?$/iu';

    /**
     * A weak closing: "Danke!", "Best," — also an ordinary thing to say in
     * the middle of a mail, so it counts only when what follows is a name or
     * nothing (see {@see self::isClosing()}). Its tail is a name after a comma.
     */
    private const string WEAK_CLOSING = '/^(?:best|thanks(?:\s+again)?|thank\s+you|many\s+thanks|thx|danke(?:\s+schön|\s+sehr)?|vielen\s+dank'
        . '|merci(?:\s+beaucoup)?|ciao|tschüss?|servus|bis\s+bald|bis\s+dann|à\s+bientôt|bonne\s+(?:journée|soirée))'
        . '\s*[,.!]*(?:\s*,\s*\p{L}[\p{L}.\'’\- ]{0,30})?\s*[.!]*$/iu';

    /** "Von meinem iPhone gesendet" and its kin, added by the sender's phone, not written. */
    private const string MOBILE = '/^(?:von\s+meinem\s+.{1,40}\s+gesendet|gesendet\s+(?:von|mit|über|via|vom)\s+.{1,60}'
        . '|sent\s+(?:from|with|via|using)\s+.{1,60}|get\s+outlook\s+for\s+.{1,30}|outlook\s+für\s+(?:ios|android)\s+(?:herunterladen|beziehen)'
        . '|envoyé\s+(?:de|depuis)\s+.{1,60}|enviado\s+desde\s+.{1,60}|inviato\s+da\s+.{1,60})[.!]?$/iu';

    /** The label of a quoted header block, at the start of a line (bold `*` of plain text allowed). */
    private const string HEADER = '/^\**(?:from|von|de|sent|gesendet|date|datum|envoyé|to|an|à|cc|bcc|subject|betreff|objet'
        . '|reply-to|antwort\s+an|importance|wichtigkeit|priorität|priority|organization|organisation)\**\s*:/iu';

    /** The divider a forward starts with, in the clients and languages the office sees. */
    private const string FORWARD_DIVIDER = '/^(?:-{2,}\s*(?:forwarded\s+message|weitergeleitete\s+nachricht|message\s+transféré|mensaje\s+reenviado|messaggio\s+inoltrato)\b'
        . '|(?:begin\s+forwarded\s+message|anfang\s+der\s+weitergeleiteten\s+nachricht|début\s+du\s+message\s+réexpédié)\s*:)/iu';

    /** A divider above a reply history: "-----Original Message-----", Outlook web's rule line. */
    private const string REPLY_DIVIDER = '/^(?:-{2,}\s*(?:original\s+message|ursprüngliche\s+nachricht|message\s+d\'origine|mensaje\s+original)\b|_{5,}$)/iu';

    /** Lines that are a sender's contact details or a legal footer rather than words to someone. */
    private const string CONTACT = '/(@|www\.|https?:|\b(?:tel|telefon|fon|phone|fax|mobil|mobile|handy|e-?mail)\b|\+?\d[\d \/().\-]{5,}\d'
        . '|\b(?:gmbh|mbh|ag|kg|ohg|gbr|inc|ltd|llc)\b|amtsgericht|registergericht|\bhrb\b|ust-?id|steuer-?nr|geschäftsführ'
        . '|vertraulich|confidential|disclaimer|unsubscribe|abmelden|newsletter|mailing\s?list|mailingliste|stra(?:ß|ss)e\b|str\.)/iu';

    /**
     * A subject that says the mail is a forward. Only the FIRST prefix counts:
     * "AW: WG: …" answers a forward, it does not forward anything.
     */
    public static function isForwardSubject(?string $subject): bool
    {
        return null !== $subject
            && 1 === preg_match('/^\s*(?:\[[^\]]{0,40}\]\s*)?(?:fwd?|wg|tr|wtr|enc|rv|doorst)\s*(?:\[\d+\])?\s*:/iu', $subject);
    }

    public static function isForwardDivider(string $line): bool
    {
        return 1 === preg_match(self::FORWARD_DIVIDER, $line);
    }

    public static function isReplyDivider(string $line): bool
    {
        return 1 === preg_match(self::REPLY_DIVIDER, $line);
    }

    public static function isHeader(string $line): bool
    {
        return 1 === preg_match(self::HEADER, $line);
    }

    /**
     * A line that introduces a quote: "On … wrote:", "Am … schrieb …:",
     * Open-Xchange's "… hat am … geschrieben:", "Le … a écrit :".
     */
    public static function isAttribution(string $line): bool
    {
        return mb_strlen($line) <= 400
            && 1 === preg_match('/(?:\bwrote|\bschrieb\b.{0,160}|\bgeschrieben|\ba\s+écrit|\bescribió)\s*:\s*$/iu', $line);
    }

    public static function isMobileFooter(string $line): bool
    {
        return mb_strlen($line) <= 100 && 1 === preg_match(self::MOBILE, $line);
    }

    public static function isContact(string $line): bool
    {
        return 1 === preg_match(self::CONTACT, $line);
    }

    /** "Mit freundlichen Grüßen" and its kin: nobody writes on after one. */
    public static function isStrongClosing(string $line): bool
    {
        return mb_strlen($line) <= 90 && 1 === preg_match(self::CLOSING, $line);
    }

    public static function isGreeting(string $line): bool
    {
        return 1 === preg_match(self::GREETING, $line);
    }

    /**
     * Whether $lines[$at] is a closing the signature starts with.
     *
     * @param list<string> $lines
     */
    public static function isClosing(array $lines, int $at): bool
    {
        $line = $lines[$at];

        if (mb_strlen($line) > 90) {
            return false;
        }

        if (1 === preg_match(self::CLOSING, $line)) {
            return true;
        }

        if (1 !== preg_match(self::WEAK_CLOSING, $line)) {
            return false;
        }

        // "Danke!" closes a mail only when a name, a signature delimiter, a
        // phone's footer or nothing at all follows; "Danke!" above a question
        // is part of the message.
        for ($next = $at + 1, $count = count($lines); $next < $count; ++$next) {
            $following = $lines[$next];

            if ('' === $following) {
                continue;
            }

            return '--' === $following
                || true === self::isMobileFooter($following)
                || 1 === preg_match('/^(?:i\.\s?[av]\.\s*)?\p{Lu}[\p{L}.\'’\-]*(?:\s+[\p{L}.\'’\-]+){0,3}$/u', $following);
        }

        return true;
    }

    /**
     * Who a quote is from, read off its attribution line or the "From:" of
     * its header block: the name when there is one, else the address.
     */
    public static function author(string $line): ?string
    {
        if (1 === preg_match('/^\**(?:from|von|de)\**\s*:\s*(.+)$/iu', $line, $match)) {
            // A header block flattened onto one line runs on into the next label.
            $person = (string) preg_replace('/\s+\**(?:sent|gesendet|date|datum|envoyé|to|an|à|subject|betreff|objet)\**\s*:.*$/iu', '', $match[1]);

            return self::person($person, false);
        }

        if (1 === preg_match('/^(.+?)\s+hat\s+am\s+.+?\bgeschrieben\s*:\s*$/iu', $line, $match)) {
            return self::person($match[1], false);
        }

        if (1 === preg_match('/^am\b.+?\bschrieb\s+(.+?)\s*:\s*$/iu', $line, $match)) {
            return self::person($match[1], false);
        }

        if (1 === preg_match('/^(?:on|le|el)\b(.+?)\s*(?:\bwrote|\ba\s+écrit|\bescribió)\s*:\s*$/iu', $line, $match)) {
            return self::person($match[1], true);
        }

        return null;
    }

    /**
     * "Name <address>", "Name [mailto:address]", "address" — the name, or
     * the address when no name stands with it.
     *
     * @param bool $dated the text before the name is a date ("Mon, Aug 11,
     *                    2026 at 9:14 AM Jane Roe"), which is taken off up to
     *                    its last time or year
     */
    private static function person(string $text, bool $dated): ?string
    {
        $address = null;

        if (1 === preg_match('/[<\[](?:mailto:)?([^<>\[\]\s]+@[^<>\[\]\s]+)[>\]]/iu', $text, $match, PREG_OFFSET_CAPTURE)) {
            $address = $match[1][0];
            $text    = substr($text, 0, $match[0][1]);
        } elseif (1 === preg_match('/(\S+@\S+)\s*$/u', $text, $match, PREG_OFFSET_CAPTURE)) {
            $address = trim($match[1][0], '<>()[],;"\'');
            $text    = substr($text, 0, $match[0][1]);
        }

        if (true === $dated) {
            $text = (string) preg_replace(
                '/^.*(?:\d{1,2}[:.]\d{2}(?:[:.]\d{2})?(?:\s*(?:[ap]\.?\s?m\.?|uhr)\b)?(?:\s*(?-i:\(?[A-Z]{2,5}\)?)(?=\s|,|$)|\s*[+-]\d{2}:?\d{2})?|\b\d{4}\b)\s*,?\s*/iu',
                '',
                $text,
            );
        }

        $name = trim($text, " \t,;:\"'“”„«»");

        if ('' === $name || str_contains($name, '@') || mb_strlen($name) > 80) {
            return $address;
        }

        return $name;
    }
}
