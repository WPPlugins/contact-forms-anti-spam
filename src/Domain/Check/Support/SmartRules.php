<?php

declare(strict_types=1);

namespace Maspik\Domain\Check\Support;

if (! defined('ABSPATH')) {
    exit;
}


/**
 * Ready-made spam-shape detectors behind the "Smart rules" toggles.
 *
 * Three rules, each one switch. They were tuned against 30 days of real
 * InputGate traffic (Nov 2026): every detector kept here caught spam there
 * without blocking any of the sampled legitimate submissions. Two earlier
 * candidates were dropped on that evidence - "mostly capitals" blocked a real
 * freight request for little gain, and "repeated characters" caught nothing.
 *
 * Detectors return [what was found, the text that triggered it] so the log and
 * the Test box can show *why*, or null. The unit tests pin the real words and
 * real form payloads each detector must let through.
 */
final class SmartRules
{
    public const GIBBERISH = 'smart_gibberish';
    public const MOSTLY_LINKS = 'smart_mostly_links';
    public const INJECTION = 'smart_injection';

    /** Consonant sounds in a row that make a word keyboard-smash. */
    public const GIBBERISH_RUN = 6;

    /** Lower→upper switches that make a token look machine-random. */
    public const CASE_FLIPS = 3;

    /** Messages longer than this are not scanned for random-case tokens. */
    public const CASE_MAX_MESSAGE = 200;

    /** Characters with no space between them. */
    public const UNBROKEN_LENGTH = 40;

    /** A message with links and at most this many other words is "only links". */
    public const LINKS_MAX_WORDS = 2;

    /** Every rule id, in pipeline order. */
    public static function all(): array
    {
        return [self::GIBBERISH, self::MOSTLY_LINKS, self::INJECTION];
    }

    /**
     * The "gibberish & random text" rule for one field.
     *
     * Text and message fields: keyboard smash, random mixed-case tokens and
     * long junk with no spaces. Email fields: a Gmail address chopped into
     * many tiny dotted pieces.
     *
     * @return array{0: string, 1: string}|null [label, matched text]
     */
    public static function gibberish(string $value, bool $isEmail = false, bool $isLongMessage = false): ?array
    {
        if ($isEmail) {
            $hit = self::dottedGmail($value);

            return $hit !== null ? ['Gmail address split up with random dots', $hit] : null;
        }

        $hit = self::keyboardMash($value);
        if ($hit !== null) {
            return ['Looks like random typing', $hit];
        }
        if (! $isLongMessage) {
            $hit = self::randomCaseToken($value);
            if ($hit !== null) {
                return ['Random-looking text', $hit];
            }
        }
        $hit = self::longUnbroken($value);
        if ($hit !== null) {
            return ['Very long text with no spaces', $hit];
        }

        return null;
    }

    /**
     * A word with a long run of consonants - asdfghjkl, qwrtpz, alkjdsf.
     *
     * Only plain Latin letters are judged; any other script is left alone.
     * Common digraphs (sch, ch, th, ng ...) count as one sound, so German,
     * Dutch and English compounds like "Deutschsprachig", "Knightsbridge" or
     * "strengths" stay well under the threshold. Y counts as a vowel
     * ("rhythms"). Words containing a digit are product codes or serials, and
     * links and email addresses are skipped.
     *
     * A trailing "str" is the German street abbreviation (Quantzstraße →
     * "Quantzsstr.", Marktstraße → "Marktstr."). It blocked a real
     * prescription request in InputGate data, so it is dropped before counting.
     */
    public static function keyboardMash(string $value): ?string
    {
        foreach (self::words(self::withoutLinks($value)) as $word) {
            if (preg_match('/\d/', $word) === 1) {
                continue;
            }
            foreach (preg_split('/[^a-z]+/', strtolower($word), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $latin) {
                $latin = (string) preg_replace('/str$/', '', $latin);
                $sounds = preg_replace('/sch|ch|ck|gh|ng|ph|sh|th/', 'C', $latin);
                if (preg_match('/[bcdfghjklmnpqrstvwxzC]{' . self::GIBBERISH_RUN . ',}/', (string) $sounds) === 1) {
                    return $word;
                }
            }
        }

        return null;
    }

    /**
     * A bot-generated token - eCduODCLSBvVZglTGcOq, ESQwxsznZHmruYrczN: 8 to 32
     * Latin letters switching from lower to upper case 3+ times. Real names and
     * brands switch at most once or twice (McDonald, DeShawn, iPhone).
     *
     * The single largest family in InputGate's blocked traffic. Tokens that
     * open like base64 (eyJ, Wy, AAAA) are form plugins' encoded hidden fields
     * and are skipped.
     */
    public static function randomCaseToken(string $value): ?string
    {
        // Whole words only, split on spaces and punctuation - never letter runs
        // carved out of a longer base64 or hash string.
        foreach (preg_split('/[\s,;:!?.|()\[\]{}<>\'"]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            $length = strlen($token);
            if ($length < 8 || $length > 32 || preg_match('/^[A-Za-z]+$/', $token) !== 1
                || preg_match('/^(eyJ|Wy|AAAA)/', $token) === 1) {
                continue;
            }
            if (preg_match_all('/[a-z][A-Z]/', $token) >= self::CASE_FLIPS && ! self::isCamelCaseWords($token)) {
                return $token;
            }
        }

        return null;
    }

    /**
     * Real words run together - SmartHomeTechSolutions, JohnDoeSmithJr,
     * HubSpotSalesForce: a company name or username typed without spaces. Each
     * capital starts a word-like piece of 2+ lowercase-led letters, and any
     * piece of 4+ letters has a vowel. Bot tokens break this at once
     * (eCduODCLSBvVZ has one-letter pieces; Qwxszn has no vowel).
     */
    private static function isCamelCaseWords(string $token): bool
    {
        $pieces = preg_split('/(?=[A-Z])/', $token, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($pieces as $i => $piece) {
            if (preg_match($i === 0 ? '/^[A-Za-z][a-z]+$/' : '/^[A-Z][a-z]+$/', $piece) !== 1) {
                return false;
            }
            if (strlen($piece) >= 4 && preg_match('/[aeiouy]/i', $piece) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * A long stretch with no spaces - symbol junk, keyword blobs.
     *
     * Links and email addresses are removed first, and scripts written without
     * spaces (Chinese, Japanese, Thai ...) are never judged.
     *
     * Machine tokens are skipped: base64, hashes and nonces (letters, digits
     * and + / = _ - with a digit or mixed case) and query strings (a=1&b=2).
     * Form plugins put these in hidden fields - Gravity Forms' state field is
     * base64 JSON starting "WyJ" - and InputGate data showed real patient
     * intake forms carrying them. A bot's random token looks exactly the same,
     * so this detector cannot tell them apart and does not try.
     */
    public static function longUnbroken(string $value): ?string
    {
        foreach (self::words(self::withoutLinks($value)) as $word) {
            if (mb_strlen($word, 'UTF-8') < self::UNBROKEN_LENGTH) {
                continue;
            }
            if (self::isMachineToken($word)
                || preg_match('~^[^\s&=]+=[^\s&]*(&[^\s&=]+=[^\s&]*)+$~', $word) === 1) {
                continue;
            }
            if (preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}\p{Tibetan}]/u', $word) === 1) {
                continue;
            }

            return $word;
        }

        return null;
    }

    /**
     * A Gmail address cut into many tiny pieces - qu.ee.n.cree.kho.t.tubz@.
     * Gmail ignores dots, so bots use them to mint endless "new" addresses.
     * Needs 5+ pieces with a median length of 3 or less: a count of dots alone
     * would catch real addresses like nataly.j.valdez.09@ or
     * ht.marble.granite.supplier@.
     */
    public static function dottedGmail(string $value): ?string
    {
        if (preg_match('/^([^@\s]+)@(?:gmail|googlemail)\.com$/i', trim($value), $m) !== 1) {
            return null;
        }
        $pieces = explode('.', $m[1]);
        if (count($pieces) < 5) {
            return null;
        }
        $lengths = array_map('strlen', $pieces);
        sort($lengths);
        $n = count($lengths);
        $median = $n % 2 === 1 ? $lengths[intdiv($n, 2)] : ($lengths[$n / 2 - 1] + $lengths[$n / 2]) / 2;

        return $median <= 3 ? trim($value) : null;
    }

    /** One or more links and next to no other words. */
    public static function mostlyLinks(string $value): ?string
    {
        if (preg_match_all(self::LINK_PATTERN, $value, $links) < 1) {
            return null;
        }

        $words = array_filter(
            self::words(self::withoutLinks($value)),
            static function (string $w): bool {
                return preg_match('/\p{L}/u', $w) === 1;
            }
        );

        return count($words) <= self::LINKS_MAX_WORDS ? $links[0][0] : null;
    }

    /**
     * SQL-injection and XSS probes that vulnerability scanners post into every
     * form they find - "') OR 50=(SELECT 50 FROM PG_SLEEP(15))--", "'\">)".
     * In InputGate data most of these passed as clean, because they contain no
     * spam words at all.
     */
    public static function injection(string $value): ?string
    {
        $patterns = [
            '/pg_sleep\s*\(/i',
            '/\bsleep\s*\(\s*\d+\s*\)/i',
            '/\bwaitfor\s+delay\b/i',
            '/\bunion\s+(?:all\s+)?select\b/i',
            '/\bor\s+(\d+)\s*=\s*\(?\s*select\b/i',
            '/[\'")]\s*or\s+(\d+)\s*=\s*\1\b/i',
            '/\'"\s*>\s*\)/',
            '/<\s*script\b/i',
            '/\bon(?:error|load)\s*=\s*["\']?\s*(?:alert|prompt|confirm)\s*\(/i',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $value, $m) === 1) {
                return $m[0];
            }
        }

        return null;
    }

    /** base64 / hash / nonce shape (see longUnbroken). */
    private static function isMachineToken(string $word): bool
    {
        if (preg_match('~^[A-Za-z0-9+/=_-]+$~', $word) !== 1) {
            return false;
        }

        return preg_match('/\d/', $word) === 1
            || (preg_match('/[a-z]/', $word) === 1 && preg_match('/[A-Z]/', $word) === 1);
    }

    /** http(s) links, bare www. links and email addresses. */
    private const LINK_PATTERN = '~(?:https?://|www\.)\S+|[^\s@]+@[^\s@]+\.[^\s@]+~iu';

    private static function withoutLinks(string $value): string
    {
        return (string) preg_replace(self::LINK_PATTERN, ' ', $value);
    }

    /** @return string[] */
    private static function words(string $value): array
    {
        return preg_split('/\s+/u', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
