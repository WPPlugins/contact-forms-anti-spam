<?php

declare(strict_types=1);

namespace Maspik\Domain\Check\Support;

if (! defined('ABSPATH')) {
    exit;
}


/**
 * THE one place that decides whether a blacklist entry is a regular
 * expression, compiles it and matches it. Every list that accepts regex rules
 * (text, email) and the admin Test box go through here, so the engine and the
 * UI can no longer disagree about what a rule means.
 *
 * Rules:
 *  - A regex rule is written /body/flags and must compile. Flags are limited
 *    to i m s x u. An entry that merely starts with a slash ("/wp-admin") is
 *    NOT a regex - it has no closing delimiter.
 *  - Never lowercase a regex. strtolower turns \S into \s, \D into \d and \W
 *    into \w, silently inverting the rule. Case-insensitivity comes from the
 *    i flag instead, which is always added. So is u, so Hebrew, Arabic and
 *    emoji match as characters rather than bytes.
 *  - A pattern that matches the empty string (/a* /, /x?/) matches every
 *    submission. It is rejected as invalid rather than blocking every form.
 *  - Matching runs with a reduced backtracking budget on a capped subject. A
 *    catastrophic pattern fails closed (no match) instead of stalling a form.
 */
final class RegexRule
{
    /** Longest rule accepted, in bytes. */
    public const MAX_RULE_LENGTH = 500;

    /** Longest stretch of a submitted value a regex is matched against. */
    private const MAX_SUBJECT_LENGTH = 20000;

    /** pcre.backtrack_limit while a rule runs (PHP's default is 1,000,000). */
    private const BACKTRACK_LIMIT = 100000;

    /** Is this entry written as a regex (/body/flags)? Says nothing about validity. */
    public static function looksLikeRegex(string $rule): bool
    {
        return preg_match('~^/.+/[imsxu]*$~s', trim($rule)) === 1;
    }

    /**
     * The PCRE pattern to run for this rule - delimiters kept, i and u flags
     * added - or null when the entry is not a usable regex.
     */
    public static function compile(string $rule): ?string
    {
        return self::error($rule) === null ? self::normalize(trim($rule)) : null;
    }

    /**
     * Why this regex rule cannot be used, in plain words, or null when it is
     * fine. Entries that are not written as a regex at all return null too:
     * they are words or wildcards, not broken regexes.
     */
    public static function error(string $rule): ?string
    {
        $rule = trim($rule);
        if (! self::looksLikeRegex($rule)) {
            return null;
        }
        if (strlen($rule) > self::MAX_RULE_LENGTH) {
            return sprintf('Too long - keep regular expressions under %d characters.', self::MAX_RULE_LENGTH);
        }

        $pattern = self::normalize($rule);
        $warning = null;
        set_error_handler(static function (int $no, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });
        $result = preg_match($pattern, '');
        restore_error_handler();

        if ($result === false) {
            return self::describeCompileError($warning);
        }
        if ($result === 1) {
            return 'Matches empty text, so it would block every submission.';
        }

        // A rule that matches most ordinary messages is a mistake, not a spam
        // rule. This matters most on upgrade: before v3 the text list ignored
        // /regex/ entries, so an old entry like /r/ or /\w/ sat there doing
        // nothing - and would otherwise start blocking every visitor the day
        // regex support arrived.
        $hits = 0;
        foreach (self::ORDINARY_TEXT as $sample) {
            if (@preg_match($pattern, $sample) === 1) {
                $hits++;
            }
        }
        if ($hits >= self::TOO_BROAD) {
            return 'Too broad - it matches most ordinary messages, so it would block real visitors.';
        }

        return null;
    }

    /**
     * Everyday form text in several languages, plus two plain addresses. A
     * rule matching TOO_BROAD of these is rejected (see error()).
     */
    private const ORDINARY_TEXT = [
        'Hello, I would like a quote for a new sign.',
        'Can you call me back tomorrow morning?',
        'Thanks for the quick reply!',
        'We need 3 signs for our office.',
        'What are your opening hours?',
        'שלום, אשמח לקבל הצעת מחיר',
        "Bonjour, je voudrais plus d'informations.",
        'John Smith',
        'Sarah',
        'david.cohen@example.com',
        'info@company.co.uk',
        'Please send the invoice to our accounts team.',
    ];

    private const TOO_BROAD = 6;

    /**
     * The text this rule matched inside $value, or null for no match. A rule
     * that is not a valid regex never matches. Never throws, never warns.
     */
    public static function firstMatch(string $rule, string $value): ?string
    {
        $pattern = self::compile($rule);
        if ($pattern === null || $value === '') {
            return null;
        }

        if (strlen($value) > self::MAX_SUBJECT_LENGTH) {
            $value = self::cut($value);
        }

        // ini_set can be disabled by the host (disable_functions). Matching
        // then runs with the server's own limit - still bounded, just higher.
        $canTune = function_exists('ini_set') && function_exists('ini_get');
        $previous = $canTune ? ini_get('pcre.backtrack_limit') : false;
        if ($canTune) {
            @ini_set('pcre.backtrack_limit', (string) self::BACKTRACK_LIMIT);
        }
        set_error_handler(static function (): bool {
            return true;
        });
        $result = preg_match($pattern, $value, $m);
        restore_error_handler();
        if ($canTune && $previous !== false) {
            @ini_set('pcre.backtrack_limit', $previous);
        }

        // false = PCRE gave up (backtrack limit, bad UTF-8 in the subject...).
        // Fail closed: a rule that cannot finish must not block anyone.
        if ($result !== 1) {
            return null;
        }

        return (string) $m[0];
    }

    /**
     * The first MAX_SUBJECT_LENGTH bytes without splitting a UTF-8 character.
     * mb_strcut when mbstring is there; otherwise back off any trailing partial
     * character by hand (WordPress polyfills mb_substr, not mb_strcut).
     */
    private static function cut(string $value): string
    {
        if (function_exists('mb_strcut')) {
            return mb_strcut($value, 0, self::MAX_SUBJECT_LENGTH, 'UTF-8');
        }
        $cut = substr($value, 0, self::MAX_SUBJECT_LENGTH);
        $end = strlen($cut);
        // Step back over continuation bytes (10xxxxxx) to a character start,
        // then drop that start byte if its character was cut short.
        $i = $end - 1;
        while ($i > 0 && (ord($cut[$i]) & 0xC0) === 0x80) {
            $i--;
        }
        $lead = ord($cut[$i]);
        $need = $lead >= 0xF0 ? 4 : ($lead >= 0xE0 ? 3 : ($lead >= 0xC0 ? 2 : 1));

        return $end - $i < $need ? substr($cut, 0, $i) : $cut;
    }

    /** Add the i and u flags the rule does not already carry. */
    private static function normalize(string $rule): string
    {
        $end = strrpos($rule, '/');
        $body = substr($rule, 0, (int) $end + 1);
        $flags = substr($rule, (int) $end + 1);
        foreach (['i', 'u'] as $flag) {
            if (strpos($flags, $flag) === false) {
                $flags .= $flag;
            }
        }

        return $body . $flags;
    }

    private static function describeCompileError(?string $warning): string
    {
        // "preg_match(): Compilation failed: missing closing parenthesis at offset 4"
        if ($warning !== null && preg_match('/Compilation failed: (.+)$/', $warning, $m) === 1) {
            return 'Not a valid regular expression: ' . $m[1] . '.';
        }

        return 'Not a valid regular expression.';
    }
}
