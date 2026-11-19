<?php

declare(strict_types=1);

namespace Maspik\Premium;

use Maspik\Domain\Report\InputGateForecast;
use Maspik\Infrastructure\Matrix\InputGateTally;
use Maspik\Infrastructure\Settings\OptionValue;

if (! defined('ABSPATH')) {
    exit;
}


/**
 * "Email me when my 100 checks run out" for MASPIK Plus.
 *
 * Offered as a checkbox in the Plus signup and as a toggle on the Plus card.
 * When the month's free InputGate checks run out (InputGateTally reports it),
 * a one-off cron event asks wpmaspik.com to email the Plus account address:
 * InputGate has stopped checking until the 1st, so the spam only it catches now
 * gets through. Sent from wpmaspik.com so it is signed, arrives, is in the
 * customer's language and is counted; only if wpmaspik.com cannot be reached
 * does this site send it itself.
 * Never during a visitor's form submission, at most once a month, Plus only.
 */
final class QuotaAlert
{
    public const ENABLED_OPTION = 'maspik_quota_alert';
    private const SENT_OPTION = 'maspik_quota_alert_sent';
    private const CRON_HOOK = 'maspik_quota_alert_send';

    /** @var FreeAccount */
    private $account;

    /** @var ProGate */
    private $pro;

    public function __construct(FreeAccount $account, ProGate $pro)
    {
        $this->account = $account;
        $this->pro = $pro;
    }

    public function register(): void
    {
        add_action('maspik/inputgate_quota_exhausted', \Maspik\Kernel\Guard::wrap(static function (): void {
            if (! wp_next_scheduled(self::CRON_HOOK)) {
                wp_schedule_single_event(time() + 10, self::CRON_HOOK);
            }
        }));
        add_action(self::CRON_HOOK, \Maspik\Kernel\Guard::wrap(function (): void {
            $this->maybeSend();
        }));
    }

    public static function isEnabled(): bool
    {
        return OptionValue::string(get_option(self::ENABLED_OPTION, 'no')) === 'yes';
    }

    public static function setEnabled(bool $on): void
    {
        update_option(self::ENABLED_OPTION, $on ? 'yes' : 'no', false);
    }

    /**
     * Pure decision, for tests: Plus (and not Pro), asked for, not sent this month.
     */
    public static function shouldSend(bool $plus, bool $pro, bool $enabled, string $sentMonth, string $month): bool
    {
        return $plus && ! $pro && $enabled && $sentMonth !== $month;
    }

    /** @return bool whether an email went out */
    public function maybeSend(): bool
    {
        $month = current_time('Y-m');
        $sent = OptionValue::string(get_option(self::SENT_OPTION, ''));
        if (! self::shouldSend($this->account->isActive(), $this->pro->isActive(), self::isEnabled(), $sent, $month)) {
            return false;
        }

        // Marked first: a failure must not turn into one attempt per cron run.
        update_option(self::SENT_OPTION, $month, false);

        $forecast = InputGateForecast::forecast(InputGateTally::read(), current_time('Y-m-d'));
        $resetLabel = wp_date('F j', (int) strtotime('first day of next month 00:00', (int) current_time('timestamp')));
        $manageUrl = admin_url('admin.php?page=maspik-license');

        // Normally wpmaspik.com sends it (DKIM-signed, in the customer's language, counted).
        $result = $this->account->notifyQuotaExhausted([
            'blocked' => (int) ($forecast['blocked'] ?? 0),
            'reset_label' => (string) $resetLabel,
            'manage_url' => $manageUrl,
        ]);
        if ($result['reachable']) {
            return $result['sent'];
        }

        // wpmaspik.com could not be reached: send it from this site instead, so the admin still hears.
        $to = $this->account->status()['email'] ?: OptionValue::string(get_option('admin_email'));
        if (! is_email($to)) {
            return false;
        }
        [$subject, $html] = self::compose(
            wp_specialchars_decode(OptionValue::string(get_option('blogname')), ENT_QUOTES),
            (string) wp_parse_url(home_url(), PHP_URL_HOST),
            $forecast,
            FreeAccount::storeUrl() . '/pricing/?utm_source=maspik-plugin&utm_medium=quota-email&utm_campaign=upgrade',
            $manageUrl,
            is_rtl()
        );

        return (bool) wp_mail($to, $subject, $html, ['Content-Type: text/html; charset=UTF-8']);
    }

    /**
     * @param array<string, mixed> $f InputGateForecast::forecast()
     * @return array{0: string, 1: string} [subject, html]
     */
    public static function compose(string $siteName, string $host, array $f, string $upgradeUrl, string $manageUrl, bool $rtl = false): array
    {
        $resetDay = wp_date('F j', (int) strtotime('first day of next month 00:00', (int) current_time('timestamp')));
        $subject = sprintf(
            /* translators: %s: site name */
            __('[%s] Your free spam cloud checks ran out - spam can now get through', 'contact-forms-anti-spam'),
            $siteName !== '' ? $siteName : $host
        );

        $blocked = (int) ($f['blocked'] ?? 0);
        $lines = [];
        $lines[] = sprintf(
            /* translators: 1: site host, 2: date the checks reset */
            esc_html__('%1$s has used all 100 free InputGate cloud checks of MASPIK Plus for this month. Until %2$s, InputGate does not check this site’s form submissions.', 'contact-forms-anti-spam'),
            '<strong>' . esc_html($host) . '</strong>',
            '<strong>' . esc_html($resetDay) . '</strong>'
        );
        $lines[] = esc_html__('Your local MASPIK rules keep blocking the obvious spam - but the spam that only the cloud check catches now reaches your inbox.', 'contact-forms-anti-spam');
        if ($blocked > 0) {
            $lines[] = sprintf(
                /* translators: %s: number of spam submissions */
                esc_html__('This month InputGate already stopped %s spam submissions that your local rules missed.', 'contact-forms-anti-spam'),
                '<strong>' . esc_html(number_format_i18n($blocked)) . '</strong>'
            );
        }

        $font = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
        $body = '';
        foreach ($lines as $line) {
            $body .= '<p style="margin:0 0 14px">' . $line . '</p>';
        }

        $dir = $rtl ? 'rtl' : 'ltr';
        $html = '<!doctype html><html dir="' . $dir . '"><body dir="' . $dir . '" style="margin:0;padding:0;background:#f6f7f7;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:28px 16px;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fff;border:1px solid #dcdcde;border-radius:10px;">'
            . '<tr><td style="padding:28px;font-family:' . $font . ';font-size:15px;line-height:1.55;color:#1d2327;text-align:' . ($rtl ? 'right' : 'left') . ';">'
            . '<h1 style="margin:0 0 16px;font-size:20px;color:#b32d2e;">' . esc_html__('Your site is open to more spam until the checks reset', 'contact-forms-anti-spam') . '</h1>'
            . $body
            . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:6px 0 18px;"><tr><td style="border-radius:7px;background:#e8873a;">'
            . '<a href="' . esc_url($upgradeUrl) . '" style="display:inline-block;padding:12px 22px;font-family:' . $font . ';font-size:15px;font-weight:700;color:#fff;text-decoration:none;">' . esc_html__('Keep InputGate on all month with Pro', 'contact-forms-anti-spam') . '</a>'
            . '</td></tr></table>'
            . '<p style="margin:0;font-size:12px;color:#646970;">' . sprintf(
                /* translators: %s: link to the MASPIK plan screen */
                esc_html__('You asked MASPIK on this site to tell you when the free checks run out. %s', 'contact-forms-anti-spam'),
                '<a href="' . esc_url($manageUrl) . '" style="color:#646970;">' . esc_html__('Turn these emails off', 'contact-forms-anti-spam') . '</a>'
            ) . '</p>'
            . '</td></tr></table></td></tr></table></body></html>';

        return [$subject, $html];
    }
}
