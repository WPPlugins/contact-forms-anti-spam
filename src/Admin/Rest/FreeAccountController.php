<?php

declare(strict_types=1);

namespace Maspik\Admin\Rest;

use Maspik\Infrastructure\Matrix\MatrixClient;
use Maspik\Premium\FreeAccount;
use Maspik\Premium\License;
use Maspik\Premium\QuotaAlert;
use WP_REST_Request;
use WP_REST_Response;

use Maspik\Infrastructure\Settings\OptionValue;

if (! defined('ABSPATH')) {
    exit;
}


/**
 * /maspik/v1/free-account — the one-click free account for InputGate.
 *   GET     status; also collects the key if the email link was clicked
 *   POST    {email, terms} starts the signup (terms must be accepted)
 *   DELETE  forgets a pending signup
 */
final class FreeAccountController
{
    /** @var FreeAccount */
    private $account;

    /** @var MatrixClient */
    private $matrix;

    /** @var License */
    private $license;

    public function __construct(FreeAccount $account, MatrixClient $matrix, License $license)
    {
        $this->account = $account;
        $this->matrix = $matrix;
        $this->license = $license;
    }

    public function registerRoutes(): void
    {
        $can = static function (): bool {
            return current_user_can('manage_options');
        };

        register_rest_route('maspik/v1', '/free-account', [
            ['methods' => 'GET', 'callback' => [$this, 'index'], 'permission_callback' => $can],
            ['methods' => 'POST', 'callback' => [$this, 'start'], 'permission_callback' => $can],
            ['methods' => 'DELETE', 'callback' => [$this, 'cancel'], 'permission_callback' => $can],
        ]);
        register_rest_route('maspik/v1', '/free-account/upgrade-link', [
            ['methods' => 'POST', 'callback' => [$this, 'upgradeLink'], 'permission_callback' => $can],
        ]);
        register_rest_route('maspik/v1', '/free-account/disconnect', [
            ['methods' => 'POST', 'callback' => [$this, 'disconnect'], 'permission_callback' => $can],
        ]);
        register_rest_route('maspik/v1', '/free-account/quota-alert', [
            ['methods' => 'POST', 'callback' => [$this, 'quotaAlert'], 'permission_callback' => $can],
        ]);
        register_rest_route('maspik/v1', '/free-account/check-pro', [
            ['methods' => 'POST', 'callback' => [$this, 'checkPro'], 'permission_callback' => $can],
        ]);
    }

    public function index(): WP_REST_Response
    {
        if ($this->account->claim()) {
            // New credentials: show this site's own quota right away.
            $this->matrix->credentialsChanged();
        }

        $user = wp_get_current_user();

        return new WP_REST_Response($this->account->status() + [
            'suggested_email' => $user && $user->exists() ? (string) $user->user_email : OptionValue::string(get_option('admin_email')),
        ]);
    }

    public function start(WP_REST_Request $request): WP_REST_Response
    {
        $params = (array) $request->get_json_params();
        $email = isset($params['email']) && is_string($params['email']) ? $params['email'] : '';
        $terms = ! empty($params['terms']);
        $notify = ! empty($params['notify']);

        // Always 200: the SPA reads {ok, reason} from the body.
        return new WP_REST_Response($this->account->start($email, $terms, $notify), 200);
    }

    /** Where "Upgrade to Pro" opens. Falls back to the pricing page. */
    public function upgradeLink(): WP_REST_Response
    {
        $url = $this->account->upgradeUrl();

        return new WP_REST_Response([
            'url' => $url ?? FreeAccount::storeUrl() . '/pricing/?utm_source=maspik-plugin&utm_medium=free-account&utm_campaign=upgrade',
        ]);
    }

    /**
     * After the customer bought Pro: find the new key on their account and
     * activate it here. Only runs when the admin asked (the upgrade button's
     * waiting mode or "Check my account"), so a key is never put on a site
     * nobody chose.
     */
    public function checkPro(): WP_REST_Response
    {
        if ($this->license->isActive()) {
            return new WP_REST_Response(['ok' => true, 'activated' => true]);
        }
        $key = $this->account->findProKey();
        if ($key === '') {
            return new WP_REST_Response(['ok' => true, 'activated' => false]);
        }
        $result = $this->license->activate($key);

        return new WP_REST_Response([
            'ok' => true,
            'activated' => ! empty($result['ok']),
            'reason' => $result['reason'] ?? '',
        ]);
    }

    /** "Disconnect" in the plan panel: back to Free. */
    public function disconnect(): WP_REST_Response
    {
        $this->account->disconnect();
        // The quota shown now belongs to the shared free checks again.
        $this->matrix->credentialsChanged();

        return new WP_REST_Response(['ok' => true]);
    }

    /** The "email me when the checks run out" toggle on the Plus card. */
    public function quotaAlert(WP_REST_Request $request): WP_REST_Response
    {
        $params = (array) $request->get_json_params();
        QuotaAlert::setEnabled(! empty($params['enabled']));

        return new WP_REST_Response(['ok' => true, 'enabled' => QuotaAlert::isEnabled()]);
    }

    public function cancel(): WP_REST_Response
    {
        $this->account->cancel();

        return new WP_REST_Response(['ok' => true]);
    }
}
