<?php

declare(strict_types=1);

namespace Maspik\Domain\Report;

use Maspik\Domain\Model\TraceEntry;

if (! defined('ABSPATH')) {
    exit;
}


/**
 * What InputGate did for this site this month, and what the rest of the month
 * looks like on the free plan.
 *
 * The free plan's 100 monthly checks are a sample of the site's own traffic.
 * InputGate runs last, only on submissions every local layer let through, so a
 * spam verdict there is spam that would otherwise have reached the inbox. The
 * share of spam in that sample, applied to the submissions that arrived
 * unchecked once the quota ran out, is an estimate of what got through.
 *
 * Pure: no WordPress, no storage. InputGateTally holds the counts.
 */
final class InputGateForecast
{
    public const SPAM = 'spam';
    public const CLEAN = 'clean';
    public const UNCHECKED = 'unchecked';

    /** Below this many checks the share of spam is too noisy to project. */
    public const MIN_CHECKED = 30;

    /** Below this many spam verdicts an estimate would mostly be noise. */
    public const MIN_SPAM = 5;

    /**
     * What one real submission means for the tally, or null when it says
     * nothing about it: InputGate is off, a local layer blocked first, or the
     * cloud call failed (a timeout is not a sample of anything).
     *
     * @param TraceEntry[] $trace
     * @param array<string, array{status: string, reason: string}> $layerStatuses
     */
    public static function classify(array $trace, array $layerStatuses): ?string
    {
        $entry = null;
        foreach ($trace as $candidate) {
            if ($candidate instanceof TraceEntry && $candidate->checkId === 'ai_spam_check') {
                $entry = $candidate;
                break;
            }
        }
        if ($entry === null) {
            return null;
        }

        $status = $layerStatuses['ai_spam_check']['status'] ?? '';
        if ($status === 'skipped') {
            // Only the spent free quota is a sample of "would have been checked";
            // other skips (no free account yet) are not about the quota.
            $reason = (string) ($layerStatuses['ai_spam_check']['reason'] ?? '');

            return stripos($reason, 'limit') !== false ? self::UNCHECKED : null;
        }
        if ($status !== '') {
            return null;
        }

        if ($entry->outcome === TraceEntry::HIT) {
            return self::SPAM;
        }

        return $entry->outcome === TraceEntry::PASSED ? self::CLEAN : null;
    }

    /**
     * @param array{checked?: int, spam?: int, unchecked?: int, since?: string, exhausted_on?: string} $tally
     * @param string $today Y-m-d, in the site's timezone
     * @return array{
     *   checked: int, blocked: int, unchecked: int, spam_rate: float|null,
     *   confident: bool, exhausted_on: string|null, days_left_unprotected: int,
     *   estimated_missed: int|null, projected_month_missed: int|null,
     *   minutes_per_spam: float, projected_minutes: int|null
     * }
     */
    public static function forecast(array $tally, string $today, float $minutesPerSpam = 1.0): array
    {
        $spam = max(0, (int) ($tally['spam'] ?? 0));
        $checked = max($spam, (int) ($tally['checked'] ?? 0));
        $unchecked = max(0, (int) ($tally['unchecked'] ?? 0));
        $exhaustedOn = self::validDate($tally['exhausted_on'] ?? null);
        $since = self::validDate($tally['since'] ?? null) ?? substr($today, 0, 8) . '01';

        $rate = $checked > 0 ? $spam / $checked : null;
        $confident = $checked >= self::MIN_CHECKED && $spam >= self::MIN_SPAM;

        $todayDay = (int) substr($today, 8, 2);
        $daysInMonth = (int) date('t', (int) strtotime($today));
        $remainingDays = max(0, $daysInMonth - $todayDay);

        $estimatedMissed = null;
        $projected = null;
        if ($confident && $exhaustedOn !== null) {
            $estimatedMissed = (int) round($unchecked * $rate);

            // Pace of submissions that reach InputGate, over the days we have
            // actually been counting (the tally may start mid-month after an
            // update, so the 1st is not assumed).
            $daysCounted = max(1, $todayDay - (int) substr($since, 8, 2) + 1);
            $pace = ($checked + $unchecked) / $daysCounted;
            $projected = (int) round(($unchecked + $pace * $remainingDays) * $rate);
        }

        $daysLeftUnprotected = 0;
        if ($exhaustedOn !== null) {
            $daysLeftUnprotected = max(0, $daysInMonth - (int) substr($exhaustedOn, 8, 2) + 1);
        }

        return [
            'checked' => $checked,
            'blocked' => $spam,
            'unchecked' => $unchecked,
            'spam_rate' => $rate === null ? null : round($rate, 3),
            'confident' => $confident,
            'exhausted_on' => $exhaustedOn,
            'days_left_unprotected' => $daysLeftUnprotected,
            'estimated_missed' => $estimatedMissed,
            'projected_month_missed' => $projected,
            'minutes_per_spam' => $minutesPerSpam,
            'projected_minutes' => $projected === null ? null : (int) round($projected * $minutesPerSpam),
        ];
    }

    private static function validDate($value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }
}
