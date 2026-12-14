<?php
/**
 * Encrypted Ocoya API key storage and verification.
 *
 * Only the native admin form accepts secrets. Queue arguments contain a random
 * version ID, never the key itself.
 *
 * @package CGM\SocialPublisher
 */

namespace CGM\SocialPublisher;

defined('ABSPATH') || exit;

final class Credentials {
    private const OPTION = 'cgm_sp_ocoya_credentials';
    private const ACTION = 'cgm_sp_ocoya_key';

    public static function boot(): void {
        add_action('admin_post_' . self::ACTION, [self::class, 'submit']);
        add_action('cgm_sp_validate_key', [self::class, 'validate']);
    }

    private static function external(): string {
        return defined('CGM_SP_OCOYA_KEY') ? trim((string) CGM_SP_OCOYA_KEY) : '';
    }

    private static function supported(): bool {
        return function_exists('openssl_encrypt') && function_exists('openssl_decrypt')
            && in_array('aes-256-gcm', openssl_get_cipher_methods(), true);
    }

    private static function encryptionKey(): string {
        return hash_hkdf('sha256', wp_salt('auth') . wp_salt('secure_auth'), 32, 'cgm-sp-ocoya-v1-' . get_current_blog_id());
    }

    private static function decrypt(string $value): string {
        $raw = base64_decode($value, true);
        if (!self::supported() || !$raw || strlen($raw) < 29) {
            return '';
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::encryptionKey(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return is_string($plain) ? $plain : '';
    }

    public static function key(): string {
        $key = self::external();
        if ($key !== '') {
            return $key;
        }
        $record = get_option(self::OPTION, []);
        return self::decrypt($record['active'] ?? '');
    }

    public static function status(): array {
        $record = get_option(self::OPTION, []);
        $config = self::external() !== '';
        $source = $config ? 'config' : (empty($record['active']) ? 'none' : (self::key() !== '' ? 'saved' : 'unreadable'));
        return [
            'source' => $source,
            'supported' => self::supported(),
            'status' => $config ? '' : ($record['status'] ?? ''),
            'pending' => !$config && !empty($record['pending']),
        ];
    }

    public static function form(): array {
        if (!Rest::can('credentials')) {
            return [];
        }
        return ['url' => admin_url('admin-post.php'), 'nonce' => wp_create_nonce(self::ACTION)] + self::status();
    }

    public static function submit(): void {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !Rest::can('credentials')) {
            wp_die('You cannot manage Ocoya credentials.', '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        $intent = $_POST['intent'] ?? '';
        $value = $_POST['ocoya_key'] ?? '';
        unset($_POST['ocoya_key'], $_REQUEST['ocoya_key']);
        if (!is_string($value) || !is_string($intent)) {
            wp_die('Invalid credential request.');
        }
        $result = self::change($intent, trim(wp_unslash($value)));
        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()), '', ['back_link' => true]);
        }
        wp_safe_redirect(admin_url('admin.php?page=cgm-social-publisher#accounts'), 303);
        exit;
    }

    public static function change(string $intent, string $key): bool|\WP_Error {
        if (!Rest::can('credentials') || self::external() !== '') {
            return new \WP_Error('locked', 'Credential changes are unavailable.');
        }
        $record = get_option(self::OPTION, []);
        if ($intent === 'remove') {
            if (!delete_option(self::OPTION) && get_option(self::OPTION, false) !== false) {
                return new \WP_Error('delete', 'Could not remove the saved key.');
            }
            delete_option('cgm_sp_health');
            delete_option('cgm_sp_accounts');
            delete_transient('cgm_sp_last_request');
            Store::log(0, 'warning', 'Ocoya credentials removed by user ' . get_current_user_id() . '. Check outstanding remote schedules.');
            return true;
        }
        if ($intent !== 'save' || $key === '' || strlen($key) > 4096 || preg_match('/[^\x21-\x7E]/', $key)) {
            return new \WP_Error('invalid', 'Paste the Ocoya API key without a header or spaces.');
        }
        if (!self::supported()) {
            return new \WP_Error('crypto', 'OpenSSL with AES-256-GCM is required for encrypted storage.');
        }
        if (!function_exists('as_enqueue_async_action') || !did_action('action_scheduler_init')) {
            return new \WP_Error('scheduler', 'Activate Action Scheduler to save and test an Ocoya key.');
        }
        $iv = random_bytes(12);
        $cipher = openssl_encrypt($key, 'aes-256-gcm', self::encryptionKey(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false || strlen($tag) !== 16) {
            return new \WP_Error('crypto', 'Could not securely save this key.');
        }
        $id = wp_generate_uuid4();
        $next = ['id' => $id, 'active' => $record['active'] ?? '', 'pending' => base64_encode($iv . $tag . $cipher), 'status' => 'checking'];
        if (!update_option(self::OPTION, $next, false)) {
            return new \WP_Error('storage', 'Could not save the encrypted key.');
        }
        if (!as_enqueue_async_action('cgm_sp_validate_key', [$id], 'cgm-sp')) {
            self::finish($next, 'queue_failed');
            return new \WP_Error('queue', 'The connection check could not be queued. Try again.');
        }
        Store::log(0, 'info', 'Ocoya key test requested by user ' . get_current_user_id() . '.');
        return true;
    }

    /** Match the complete prior row so a late result cannot undo removal or another edit. */
    private static function finish(array $record, string $status): bool {
        global $wpdb;
        $next = ['id' => $record['id'], 'status' => $status, 'active' => $status === 'verified' ? $record['pending'] : $record['active']];
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s",
            maybe_serialize($next),
            self::OPTION,
            maybe_serialize($record)
        ));
        wp_cache_delete(self::OPTION, 'options');
        return $updated === 1;
    }

    public static function validate(string $id): void {
        $record = get_option(self::OPTION, []);
        if (($record['id'] ?? '') !== $id || empty($record['pending']) || self::external() !== '') {
            return;
        }
        $candidate = self::decrypt($record['pending']);
        $api = new Ocoya($candidate);
        $result = $api->test_connection();
        if (is_wp_error($result)) {
            $code = (int) ($result->get_error_data()['status'] ?? 0);
            if (self::finish($record, in_array($code, [401, 403], true) ? 'rejected' : 'unavailable')) {
                Store::log(0, 'warning', 'Ocoya key verification failed. The prior connection was retained.');
            }
            return;
        }
        if (self::external() !== '' || !self::finish($record, 'verified')) {
            return;
        }
        delete_option('cgm_sp_health');
        Store::log(0, 'info', 'Ocoya API key verified and activated.');
        Settings::refresh();
    }
}