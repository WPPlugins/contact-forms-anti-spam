<?php

declare(strict_types=1);

namespace Maspik\Infrastructure\Matrix;

use Maspik\Domain\Report\InputGateForecast;

if (! defined('ABSPATH')) {
    exit;
}


/**
 * Monthly counts behind InputGateForecast: how many real submissions InputGate
 * checked, how many of those it called spam, and how many arrived unchecked
 * after the free quota ran out. One small option per month, kept apart from the
 * logs so it works with logging off and survives log retention.
 *
 * Counted in SpamGate, not in MatrixClient, so Playground runs never count.
 */
final class InputGateTally
{
    private const OPTION_PREFIX = 'maspik_inputgate_tally_';

    public static function record(?string $kind): void
    {
        if (! in_array($kind, [InputGateForecast::SPAM, InputGateForecast::CLEAN, InputGateForecast::UNCHECKED], true)) {
            return;
        }

        $tally = self::read();
        $today = current_time('Y-m-d');
        if (empty($tally['since'])) {
            $tally['since'] = $today;
        }

        if ($kind === InputGateForecast::UNCHECKED) {
            $tally['unchecked'] = (int) ($tally['unchecked'] ?? 0) + 1;
            $firstTime = empty($tally['exhausted_on']);
            if ($firstTime) {
                $tally['exhausted_on'] = $today;
            }
        } else {
            $tally['checked'] = (int) ($tally['checked'] ?? 0) + 1;
            if ($kind === InputGateForecast::SPAM) {
                $tally['spam'] = (int) ($tally['spam'] ?? 0) + 1;
            }
        }

        update_option(self::key(), $tally, false);
        if (! empty($firstTime)) {
            /** The month's free InputGate checks just ran out (QuotaAlert listens). */
            do_action('maspik/inputgate_quota_exhausted');
        }
    }

    /** The server reported the free quota spent: protection stops today. */
    public static function markExhausted(): void
    {
        $tally = self::read();
        if (! empty($tally['exhausted_on'])) {
            return;
        }
        $today = current_time('Y-m-d');
        $tally['exhausted_on'] = $today;
        if (empty($tally['since'])) {
            $tally['since'] = $today;
        }
        update_option(self::key(), $tally, false);
        do_action('maspik/inputgate_quota_exhausted');
    }

    /**
     * The site switched credentials (connected to Plus, or disconnected): the
     * quota it has now is a different one, so "ran out on …" no longer applies.
     */
    public static function forgetExhausted(): void
    {
        $tally = self::read();
        if (isset($tally['exhausted_on'])) {
            unset($tally['exhausted_on']);
            update_option(self::key(), $tally, false);
        }
    }

    /** @return array{checked?: int, spam?: int, unchecked?: int, since?: string, exhausted_on?: string} */
    public static function read(): array
    {
        $tally = get_option(self::key(), []);

        return is_array($tally) ? $tally : [];
    }

    private static function key(): string
    {
        return self::OPTION_PREFIX . current_time('Y-m');
    }
}
