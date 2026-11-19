<?php

declare(strict_types=1);

namespace Maspik\Infrastructure\Matrix;

use Maspik\Domain\Model\Submission;
use Maspik\Infrastructure\Logging\LayerStatus;
use Maspik\Infrastructure\Settings\Settings;
use Maspik\Infrastructure\Signals\ObservedSignals;
use Maspik\Infrastructure\Signals\SignalDebugLog;
use Maspik\Premium\FreeAccount;
use Maspik\Premium\License;
use Maspik\Premium\ProGate;

if (! defined('ABSPATH')) {
    exit;
}


/**
 * Maspik Matrix (InputGate) cloud client — talks to ipapi.wpmaspik.com/check,
 * the same endpoint and request shape the production plugin uses.
 *
 * Auth: a licensed site sends its DLM key + per-site token (HMAC-signs the body
 * with the token); everyone else uses the free-beta credentials (100 checks a
 * month, metered server-side).
 *
 * Privacy-first: mode "2" sends only the IP (no form content leaves the site);
 * modes "3"/"4" include the submitted fields.
 *
 * Fail-open by contract: any error, non-200, or malformed reply returns null,
 * so a submission is never blocked because the cloud was unreachable.
 */
final class MatrixClient
{
    private const ENDPOINT = 'https://ipapi.wpmaspik.com/check';
    private const USAGE_ENDPOINT = 'https://ipapi.wpmaspik.com/usage';
    private const FREE_CREDENTIAL = 'try_free_as_beta';
    private const FREE_MONTHLY_LIMIT = 100;

    /** @var Settings */
    private $settings;

    /** @var License */
    private $license;

    /** @var ProGate */
    private $pro;

    /** @var FreeAccount */
    private $free;

    public function __construct(Settings $settings, License $license, ProGate $pro, ?FreeAccount $free = null)
    {
        $this->settings = $settings;
        $this->license = $license;
        $this->pro = $pro;
        $this->free = $free ?? new FreeAccount();
    }

    /**
     * Which credentials this site sends: its Pro license, else its free MASPIK
     * account, else the shared anonymous free key.
     *
     * @return array{0: string, 1: string} [license key (Bearer), token]
     */
    private function credentials(): array
    {
        if ($this->license->token() !== '') {
            return [$this->license->key(), $this->license->token()];
        }
        if ($this->free->isActive()) {
            return [$this->free->key(), $this->free->token()];
        }

        return [self::FREE_CREDENTIAL, self::FREE_CREDENTIAL];
    }

    private function isAnonymous(): bool
    {
        return $this->credentials()[1] === self::FREE_CREDENTIAL;
    }

    /**
     * Pull the current monthly usage straight from the server — no spam-check
     * side effect, so this can (and should) run right after the license state
     * changes, instead of leaving the meter at a stale/zeroed count until the
     * next real submission happens to trigger check(). Fail-open: any error
     * just leaves the last cached numbers as they were.
     */
    public function refreshUsage(): void
    {
        [$license, $token] = $this->credentials();

        $url = self::USAGE_ENDPOINT . '?site=' . rawurlencode(home_url());
        $response = wp_remote_get($url, [
            'timeout' => 7,
            'sslverify' => true,
            'headers' => [
                'Authorization' => 'Bearer ' . $license,
                'X-Maspik-Token' => $token,
            ],
        ]);
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return;
        }

        $json = json_decode((string) wp_remote_retrieve_body($response), true);
        if (! is_array($json)) {
            return;
        }

        $this->storeUsage($json);
    }

    /**
     * The site's credentials changed (MASPIK Plus connected or disconnected).
     * This month's cached usage belonged to the old ones: drop it and ask the
     * server again, so the meter and the "limit reached" state are right at once.
     */
    public function credentialsChanged(): void
    {
        delete_option('maspik_matrix_used_' . current_time('Y-m'));
        delete_option('maspik_matrix_remaining_' . current_time('Y-m'));
        InputGateTally::forgetExhausted();
        $this->refreshUsage();
    }

    /**
     * @return callable(Submission): ?array{is_spam: bool, reason: string}
     */
    public function resolver(string $mode): callable
    {
        return function (Submission $submission) use ($mode): ?array {
            return $this->check($submission, $mode);
        };
    }

    /**
     * @return array{is_spam: bool, reason: string}|null
     */
    private function check(Submission $submission, string $mode): ?array
    {
        // Free tier: don't spend a call once the month is used up (server also
        // enforces this; this just avoids a pointless round-trip). Pro is
        // effectively unlimited.
        if (! $this->pro->supports('pro') && $this->monthlyRemaining() <= 0) {
            SignalDebugLog::noteSkipped('monthly free quota exhausted');
            // Recorded like a timeout or an error below, so the stored trace says
            // InputGate did not check this submission. Without it the trace read
            // "passed", and a submission the cloud never saw looked exactly like
            // one it had cleared.
            LayerStatus::record('ai_spam_check', LayerStatus::SKIPPED, 'Monthly InputGate limit reached');

            return null;
        }

        // The anonymous key was retired for this site (signup_required): don't
        // call again until the day is over or a free account is connected.
        if ($this->isAnonymous() && get_transient(FreeAccount::SIGNUP_REQUIRED_TRANSIENT)) {
            LayerStatus::record('ai_spam_check', LayerStatus::SKIPPED, 'MASPIK Plus (free) required');

            return null;
        }

        [$license, $token] = $this->credentials();

        $payload = [
            // Mode 2 is IP-only: no form content is sent.
            'fields' => $mode === '2' ? [] : $this->prepareFields($submission),
            'context' => [
                'business_info' => mb_substr($this->settings->raw('maspik_ai_context'), 0, 170),
                'site_url' => home_url(),
                'plugin_version' => defined('MASPIK_VERSION') ? MASPIK_VERSION : 'dev',
                'site_title_and_tagline' => trim(get_bloginfo('name') . ' ' . get_bloginfo('description')),
                'client_ip' => $submission->ip !== '' ? $submission->ip : '127.0.0.1',
                'site_language' => get_locale(),
                'form_type' => $submission->sourceLabel,
                'mode' => (int) $mode,
                // 1 = low suspicion, 9 = high. Raised by the direct-POST signal
                // so Matrix can weigh a request that carries no page context.
                'plugin_spam_likelihood' => DirectPostSignal::floor(),
            ],
            // Where the submission came from, or the 'no_referrer' sentinel.
            'maspik_referrer' => DirectPostSignal::referrerFor($submission),
        ];

        // Observation only, under a key of its own.
        //
        // The separation from plugin_spam_likelihood is the point, not tidiness:
        // that floor is weighed when the verdict is formed, so anything routed
        // into it changes outcomes. This block is written down and nothing more.
        // The day it should count, that has to be a deliberate change on the
        // receiving side rather than something this key drifted into.
        //
        // Omitted entirely when there is nothing to report, so a site with the
        // setting off sends exactly the request it sent before.
        $observed = ObservedSignals::forApi();
        if ($observed !== null) {
            $payload['context']['observed_signals'] = $observed;
        }

        SignalDebugLog::noteRequest($payload);

        $body = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (! is_string($body)) {
            SignalDebugLog::noteSkipped('payload could not be encoded');

            return null;
        }

        $response = wp_remote_post(self::ENDPOINT, [
            'timeout' => 7,
            'sslverify' => true,
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $license,
                'X-Maspik-Token' => $token,
                'X-Maspik-Signature' => base64_encode(hash_hmac('sha256', $body, $token, true)),
            ],
            'body' => $body,
        ]);
        if (is_wp_error($response)) {
            LayerStatus::record('ai_spam_check', LayerStatus::TIMEOUT, 'Matrix unavailable');
            SignalDebugLog::noteResponse(0, $response->get_error_message());

            return null;
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $raw = (string) wp_remote_retrieve_body($response);
        SignalDebugLog::noteResponse($status, json_decode($raw, true) ?? $raw);

        if ($status === 401 && $this->isAnonymous() && is_array(json_decode($raw, true)) && (json_decode($raw, true)['error'] ?? '') === 'signup_required') {
            set_transient(FreeAccount::SIGNUP_REQUIRED_TRANSIENT, 1, DAY_IN_SECONDS);
            LayerStatus::record('ai_spam_check', LayerStatus::SKIPPED, 'MASPIK Plus (free) required');

            return null;
        }

        if ($status !== 200) {
            LayerStatus::record('ai_spam_check', LayerStatus::ERROR, 'Matrix error');

            return null;
        }

        $json = json_decode($raw, true);
        if (! is_array($json) || ! isset($json['is_spam'])) {
            LayerStatus::record('ai_spam_check', LayerStatus::ERROR, 'Matrix invalid response');

            return null;
        }

        $this->storeUsage($json);

        return [
            'is_spam' => (bool) $json['is_spam'],
            'reason' => isset($json['user_reason']) && is_string($json['user_reason']) && $json['user_reason'] !== ''
                ? $json['user_reason']
                : 'InputGate flagged this submission',
        ];
    }

    /**
     * Flatten submission fields to a name→value map, dropping guard/technical
     * fields and capping each value (mirrors v2 maspik_prepare_fields_for_ai).
     *
     * @return array<string, string>
     */
    private function prepareFields(Submission $submission): array
    {
        $skip = ['hidden', 'action', 'nonce', 'submit', 'referrer', 'time', 'key', 'url', 'redirect', 'link', 'ref', 'hash', 'maspik', 'honeypot', 'token', 'captcha', 'recaptcha'];
        $out = [];
        foreach ($submission->fields as $field) {
            $name = (string) $field->name;
            if ($name === '' || strpos($name, '_') === 0) {
                continue;
            }
            $lower = strtolower($name);
            foreach ($skip as $term) {
                if (strpos($lower, $term) !== false) {
                    continue 2;
                }
            }
            $value = is_array($field->value) ? implode(', ', array_map('strval', $field->value)) : (string) $field->value;
            $value = trim($value);
            if ($value === '') {
                continue;
            }
            $out[$name] = mb_substr($value, 0, 500);
        }

        return $out;
    }

    /**
     * Persist the server-reported monthly usage so the meter is accurate.
     * Pro/unlimited responses send `monthly_limit`/`monthly_remaining` as
     * null (licensed accounts aren't metered) — isset() is false for those,
     * so they're simply left unset rather than coerced to a misleading 0;
     * StatsController already derives "unlimited" from ProGate, not from
     * these cached values.
     */
    private function storeUsage(array $json): void
    {
        if (isset($json['monthly_used'])) {
            update_option('maspik_matrix_used_' . current_time('Y-m'), (int) $json['monthly_used'], false);
        }
        if (isset($json['monthly_remaining'])) {
            update_option('maspik_matrix_remaining_' . current_time('Y-m'), (int) $json['monthly_remaining'], false);
            if ((int) $json['monthly_remaining'] <= 0 && ! $this->pro->supports('pro')) {
                InputGateTally::markExhausted();
            }
        }
    }

    private function monthlyRemaining(): int
    {
        $remaining = get_option('maspik_matrix_remaining_' . current_time('Y-m'), null);
        if ($remaining === null) {
            // No call yet this month — assume the full free allowance is available.
            return self::FREE_MONTHLY_LIMIT;
        }

        return (int) $remaining;
    }
}
