<?php

declare(strict_types=1);

namespace Maspik\Premium;

use Maspik\Infrastructure\Settings\OptionValue;

if (! defined('ABSPATH')) {
    exit;
}


/**
 * The free MASPIK account: a free license from wpmaspik.com that gives this site
 * its own InputGate credentials for the 100 free monthly checks, instead of the
 * shared anonymous key. It is not Pro and never touches ProGate or License.
 *
 * Signup (wpmaspik.com theme, inc/free-signup.php):
 *   start()  POST /signup with the email, the site and sha256(secret); an email
 *            with a confirmation link goes to the admin.
 *   claim()  POST /claim with the request id and the secret. Once the link was
 *            clicked it returns the license key + activation token, one time.
 * The secret never leaves this site except to collect the key, so the key can
 * only land on the install that asked for it.
 */
final class FreeAccount
{
    private const KEY_OPTION = 'maspik_free_account_key';
    private const TOKEN_OPTION = 'maspik_free_account_token';
    private const EMAIL_OPTION = 'maspik_free_account_email';
    private const PENDING_OPTION = 'maspik_free_account_pending';

    /** Set for a day when InputGate answered "signup_required" to the anonymous key. */
    public const SIGNUP_REQUIRED_TRANSIENT = 'maspik_inputgate_signup_required';

    /** A pending signup is dropped after this long (the email link lives 48 hours). */
    private const PENDING_TTL = 2 * DAY_IN_SECONDS;

    /**
     * wpmaspik.com, or the store named by MASPIK_STORE_URL in wp-config.php
     * (local development against a copy of the store).
     */
    public static function storeUrl(): string
    {
        return defined('MASPIK_STORE_URL') && is_string(MASPIK_STORE_URL) && MASPIK_STORE_URL !== ''
            ? untrailingslashit(MASPIK_STORE_URL)
            : 'https://wpmaspik.com';
    }

    private static function apiBase(): string
    {
        return self::storeUrl() . '/wp-json/maspik-account/v1';
    }

    /** The Terms of Use the signup asks the admin to accept. */
    public static function termsUrl(): string
    {
        return self::storeUrl() . '/terms/';
    }

    /** Free account keys start with this; a Pro key never does. */
    public static function looksLikeFreeKey(string $key): bool
    {
        return stripos(trim($key), 'MFREE-') === 0;
    }

    public function key(): string
    {
        return OptionValue::string(get_option(self::KEY_OPTION, ''));
    }

    public function token(): string
    {
        return OptionValue::string(get_option(self::TOKEN_OPTION, ''));
    }

    public function isActive(): bool
    {
        return $this->key() !== '' && $this->token() !== '';
    }

    /**
     * @return array{state: string, email: string, signup_required: bool}
     *   state: none | pending | active
     */
    public function status(): array
    {
        if ($this->isActive()) {
            return ['state' => 'active', 'email' => OptionValue::string(get_option(self::EMAIL_OPTION, '')), 'signup_required' => false, 'quota_alert' => QuotaAlert::isEnabled()];
        }
        $pending = $this->pending();

        return [
            'state' => $pending ? 'pending' : 'none',
            'email' => $pending ? (string) $pending['email'] : '',
            'signup_required' => (bool) get_transient(self::SIGNUP_REQUIRED_TRANSIENT),
        ];
    }

    /**
     * @return array{ok: bool, reason?: string}
     */
    public function start(string $email, bool $acceptedTerms, bool $notifyWhenOut = false): array
    {
        if (! $acceptedTerms) {
            return ['ok' => false, 'reason' => __('Please accept the Terms of Use to continue.', 'contact-forms-anti-spam')];
        }
        $email = sanitize_email($email);
        if (! is_email($email)) {
            return ['ok' => false, 'reason' => __('Please enter a valid email address.', 'contact-forms-anti-spam')];
        }

        $secret = wp_generate_password(40, false, false);
        $response = $this->post('/signup', [
            'email' => $email,
            'site_url' => home_url(),
            // The store refuses a signup without it and records when it was accepted.
            'terms' => '1',
            // The confirmation email, the confirmation page and any error come back in this language.
            'locale' => function_exists('get_user_locale') ? get_user_locale() : get_locale(),
            'claim_hash' => hash('sha256', $secret),
        ]);

        if (! $response['ok'] || empty($response['body']['request_id'])) {
            return ['ok' => false, 'reason' => $response['message'] ?: __('Could not reach wpmaspik.com. Please try again.', 'contact-forms-anti-spam')];
        }

        QuotaAlert::setEnabled($notifyWhenOut);
        update_option(self::PENDING_OPTION, [
            'request_id' => (string) $response['body']['request_id'],
            'secret' => $secret,
            'email' => $email,
            'started' => time(),
        ], false);

        return ['ok' => true];
    }

    /**
     * Collect the key if the email link was clicked. Cheap no-op without a
     * pending signup. Returns true when the account just became active.
     */
    public function claim(): bool
    {
        $pending = $this->pending();
        if (! $pending) {
            return false;
        }

        $response = $this->post('/claim', [
            'request_id' => $pending['request_id'],
            'claim_secret' => $pending['secret'],
        ]);

        if ($response['code'] === 404) {
            // Expired or already collected elsewhere: start over.
            delete_option(self::PENDING_OPTION);

            return false;
        }

        $body = $response['body'];
        if (! $response['ok'] || ($body['status'] ?? '') !== 'verified' || empty($body['license_key']) || empty($body['token'])) {
            return false;
        }

        update_option(self::KEY_OPTION, sanitize_text_field((string) $body['license_key']), false);
        update_option(self::TOKEN_OPTION, sanitize_text_field((string) $body['token']), false);
        update_option(self::EMAIL_OPTION, sanitize_email((string) ($body['email'] ?? $pending['email'])), false);
        delete_option(self::PENDING_OPTION);
        delete_transient(self::SIGNUP_REQUIRED_TRANSIENT);

        return true;
    }

    /**
     * Where "Upgrade to Pro" goes for this account: the pricing page, already
     * signed in when the store allows it (a passwordless account from the free
     * signup). Null when the store could not be asked.
     */
    public function upgradeUrl(): ?string
    {
        if (! $this->isActive()) {
            return null;
        }
        $response = $this->post('/upgrade-link', $this->credentials());
        $url = isset($response['body']['url']) && is_string($response['body']['url']) ? esc_url_raw($response['body']['url']) : '';

        return $response['ok'] && $url !== '' ? $url : null;
    }

    /**
     * A Pro key this account owns with a free seat, or '' when there is none.
     */
    public function findProKey(): string
    {
        if (! $this->isActive()) {
            return '';
        }
        $response = $this->post('/pro-license', $this->credentials() + ['site_url' => home_url()]);
        if (! $response['ok'] || ($response['body']['status'] ?? '') !== 'found') {
            return '';
        }

        return sanitize_text_field((string) ($response['body']['license_key'] ?? ''));
    }

    /**
     * Ask wpmaspik.com to send the "your 100 checks ran out" email (QuotaAlert).
     * It is sent from there - signed, so it arrives - in the customer's language.
     *
     * @param array{blocked: int, reset_label: string, manage_url: string} $data
     * @return array{reachable: bool, sent: bool}
     */
    public function notifyQuotaExhausted(array $data): array
    {
        if (! $this->isActive()) {
            return ['reachable' => false, 'sent' => false];
        }
        $response = $this->post('/quota-exhausted', $this->credentials() + [
            'site_url' => home_url(),
            'locale' => function_exists('get_locale') ? get_locale() : '',
            'blocked' => (string) (int) ($data['blocked'] ?? 0),
            'reset_label' => (string) ($data['reset_label'] ?? ''),
            'manage_url' => (string) ($data['manage_url'] ?? ''),
        ]);

        // 0 = network failure; 5xx = the store failed. Anything else is an answer.
        $reachable = $response['code'] > 0 && $response['code'] < 500;

        return [
            'reachable' => $reachable,
            // ok + sent:false = already sent this month (the store sends once per site per month).
            'sent' => $response['ok'] && ! empty($response['body']['sent']),
        ];
    }

    /** @return array{license_key: string, token: string} */
    private function credentials(): array
    {
        return ['license_key' => $this->key(), 'token' => $this->token()];
    }

    /**
     * Leave MASPIK Plus: the site goes back to Free. The store is told first so
     * it frees the license and drops the site from the account; if it cannot be
     * reached the site still disconnects locally (the store side is tidy-up).
     */
    public function disconnect(): void
    {
        if ($this->isActive()) {
            $this->post('/disconnect', $this->credentials());
        }
        delete_option(self::KEY_OPTION);
        delete_option(self::TOKEN_OPTION);
        delete_option(self::EMAIL_OPTION);
        delete_option(self::PENDING_OPTION);
    }

    /** Forget a pending signup (wrong email typed). */
    public function cancel(): void
    {
        delete_option(self::PENDING_OPTION);
    }

    /** @return array{request_id: string, secret: string, email: string, started: int}|null */
    private function pending(): ?array
    {
        $pending = get_option(self::PENDING_OPTION, null);
        if (! is_array($pending) || empty($pending['request_id']) || empty($pending['secret'])) {
            return null;
        }
        if (time() - (int) ($pending['started'] ?? 0) > self::PENDING_TTL) {
            delete_option(self::PENDING_OPTION);

            return null;
        }

        return $pending;
    }

    /**
     * @param array<string, string> $body
     * @return array{ok: bool, code: int, body: array, message: string}
     */
    private function post(string $path, array $body): array
    {
        $base = (string) apply_filters('maspik/free_account_api_base', self::apiBase());
        $response = wp_remote_post($base . $path, [
            'timeout' => 10,
            'sslverify' => true,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => wp_json_encode($body),
        ]);
        if (is_wp_error($response)) {
            return ['ok' => false, 'code' => 0, 'body' => [], 'message' => ''];
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $json = json_decode((string) wp_remote_retrieve_body($response), true);
        $json = is_array($json) ? $json : [];

        return [
            'ok' => $code >= 200 && $code < 300,
            'code' => $code,
            'body' => $json,
            // The store's error messages are written for the site owner.
            'message' => isset($json['message']) && is_string($json['message']) ? wp_strip_all_tags($json['message']) : '',
        ];
    }
}
