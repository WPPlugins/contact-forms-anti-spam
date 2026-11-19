<?php

declare(strict_types=1);

namespace Maspik\Premium;

if (! defined('ABSPATH')) {
    exit;
}


/**
 * This month's Pro offer for plugin users, from wpmaspik.com (theme inc/plugin-offer.php):
 * {month, target: lifetime|yearly, percent, code, ends, url}. Shown as one line in the Pro
 * card of "Your plan". The store decides the offers, so they change without a plugin
 * release. Cached for six hours; any failure just means no offer line.
 */
final class MonthlyOffer
{
    private const CACHE = 'maspik_monthly_offer';

    /** @return array{month: string, target: string, percent: int, code: string, ends: string, url: string}|null */
    public function current(): ?array
    {
        $cached = get_transient(self::CACHE);
        if (is_array($cached)) {
            return self::stillValid($cached['offer'] ?? null);
        }

        $offer = $this->fetch();
        // Cache "no offer" too, so a store that is down is not asked on every screen.
        set_transient(self::CACHE, ['offer' => $offer], 6 * HOUR_IN_SECONDS);

        return self::stillValid($offer);
    }

    /** @return array{month: string, target: string, percent: int, code: string, ends: string, url: string}|null */
    private function fetch(): ?array
    {
        $response = wp_remote_get(FreeAccount::storeUrl() . '/wp-json/maspik-account/v1/offer', ['timeout' => 5]);
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }
        $json = json_decode((string) wp_remote_retrieve_body($response), true);

        return self::sanitize(is_array($json) ? ($json['offer'] ?? null) : null);
    }

    /**
     * Only well-formed offers whose link points back to the store are ever shown.
     *
     * @param mixed $raw
     * @return array{month: string, target: string, percent: int, code: string, ends: string, url: string}|null
     */
    public static function sanitize($raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        $target = (string) ($raw['target'] ?? '');
        $percent = (int) ($raw['percent'] ?? 0);
        $code = strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', (string) ($raw['code'] ?? '')) ?? '');
        $month = (string) ($raw['month'] ?? '');
        $ends = (string) ($raw['ends'] ?? '');
        $url = (string) ($raw['url'] ?? '');
        $storeHost = (string) parse_url(FreeAccount::storeUrl(), PHP_URL_HOST);

        if (! in_array($target, ['lifetime', 'yearly'], true) || $percent < 1 || $percent > 50 || $code === ''
            || ! preg_match('/^\d{4}-\d{2}$/', $month) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $ends)
            || (string) parse_url($url, PHP_URL_HOST) !== $storeHost) {
            return null;
        }

        return ['month' => $month, 'target' => $target, 'percent' => $percent, 'code' => $code, 'ends' => $ends, 'url' => $url];
    }

    /**
     * @param mixed $offer
     * @return array{month: string, target: string, percent: int, code: string, ends: string, url: string}|null
     */
    private static function stillValid($offer): ?array
    {
        if (! is_array($offer) || ($offer['ends'] ?? '') < gmdate('Y-m-d')) {
            return null; // A cached November offer must not show on December 1.
        }

        return $offer;
    }
}
