<?php
/**
 * Plugin Name: CGM Social Publisher
 * Description: Prepare and verify editorial social distribution through Ocoya.
 * Version: 1.0.0-beta.5
 * Requires at least: 6.9
 * Requires PHP: 8.1
 * Author: CGMagazine
 * License: GPL-3.0-or-later
 * Text Domain: cgm-social-publisher
 *
 * @package CGM\SocialPublisher
 */

namespace CGM\SocialPublisher;

defined('ABSPATH') || exit;

const VERSION = '1.0.0-beta.5';
const CAPS = ['view', 'edit', 'approve', 'schedule', 'cancel', 'templates', 'rules', 'accounts', 'credentials', 'diagnostics', 'recall'];

if (is_file(__DIR__ . '/vendor/woocommerce/action-scheduler/action-scheduler.php')) {
    require_once __DIR__ . '/vendor/woocommerce/action-scheduler/action-scheduler.php';
}
require_once __DIR__ . '/includes/Provider.php';

spl_autoload_register(static function ($class) {
    if (str_starts_with($class, __NAMESPACE__ . '\\')) {
        $file = __DIR__ . '/includes/' . basename(str_replace('\\', '/', $class)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

function install(): void {
    Store::install();
    $roles = [
        'administrator' => CAPS,
        'editor' => ['view', 'edit', 'approve', 'schedule', 'cancel', 'recall'],
    ];
    foreach ($roles as $name => $caps) {
        $role = get_role($name);
        if ($role) {
            foreach ($caps as $cap) {
                $role->add_cap('cgm_sp_' . $cap);
            }
        }
    }
    update_option('cgm_sp_version', VERSION, false);
}
register_activation_hook(__FILE__, __NAMESPACE__ . '\install');

register_deactivation_hook(__FILE__, static function () {
    if (function_exists('as_unschedule_all_actions')) {
        foreach (['cgm_sp_sweep', 'cgm_sp_sync', 'cgm_sp_discover', 'cgm_sp_email', 'cgm_sp_ai_suggest'] as $hook) {
            as_unschedule_all_actions($hook, [], 'cgm-sp');
        }
    }
});

add_action('plugins_loaded', static function () {
    if (get_option(Store::SCHEMA_OPTION) !== Store::SCHEMA_VERSION || get_option('cgm_sp_version') !== VERSION) {
        install();
    }
    Hooks::boot();
    Rest::boot();
    Credentials::boot();
    if (class_exists(AI::class)) {
        AI::boot();
    }
}, 15);

add_action('action_scheduler_init', [Store::class, 'queueSweep']);
add_action('cgm_sp_sweep', [Store::class, 'sweep']);
add_action('cgm_sp_discover', [Settings::class, 'refresh']);
add_action('cgm_sp_sync', static function ($id, $revision) {
    global $wpdb;
    $parallel = Settings::get()['concurrency'];
    $prefix = 'cgmsp_' . md5(DB_NAME . $wpdb->prefix) . '_';
    for ($slot = 0; $slot < $parallel; $slot++) {
        $lock = $prefix . $slot;
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) === 1) {
            try {
                Worker::run((int) $id, (int) $revision);
            } finally {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
            return;
        }
    }
    // The durable due row is picked up by the next sweep.
}, 10, 2);

add_action('wp_head', static function () {
    if (!is_singular(Settings::get()['post_types']) || is_preview() || !Settings::get()['enabled']) {
        return;
    }
    $post = get_queried_object();
    if ($post instanceof \WP_Post && is_post_publicly_viewable($post) && $post->post_password === '' && $post->post_status === 'publish') {
        printf('<meta name="cgm-sp-article" content="%d">' . "\n", $post->ID);
    }
}, 1);

add_action('cgm_sp_logged', static function ($id, $level, $message) {
    if (!in_array($level, ['error', 'warning', 'critical', 'urgent'], true)) {
        return;
    }
    $key = 'cgm_sp_alert_' . md5($level . $message);
    if (get_transient($key)) {
        return;
    }
    set_transient($key, 1, HOUR_IN_SECONDS);
    do_action('cgm_sp_alert', $id, $level, $message);
    if (Settings::get()['email'] && function_exists('as_enqueue_async_action')) {
        as_enqueue_async_action('cgm_sp_email', [(int) $id, $level], 'cgm-sp', true);
    }
}, 10, 3);

add_action('cgm_sp_email', static function ($id, $level) {
    if (Settings::get()['email']) {
        wp_mail(
            get_option('admin_email'),
            'Social Publisher · ' . sanitize_key($level),
            'Review the activity log for article #' . (int) $id . "\n" . admin_url('admin.php?page=cgm-social-publisher')
        );
    }
}, 10, 2);

add_action('admin_notices', static function () {
    if (current_user_can('manage_options') && !function_exists('as_schedule_single_action')) {
        echo '<div class="notice notice-error"><p>CGM Social Publisher requires Action Scheduler. Distribution is paused.</p></div>';
    }
});

add_action('admin_menu', static function () {
    add_menu_page('Social Publisher', 'Social Publisher', 'cgm_sp_view', 'cgm-social-publisher', static function () {
        echo '<div id="cgm-sp"></div>';
    }, 'dashicons-share', 27);
});

function assets(string $app): void {
    $deps = ['wp-element', 'wp-components', 'wp-api-fetch', 'wp-date', 'wp-i18n'];
    if ($app === 'editor') {
        $deps = array_merge($deps, ['wp-plugins', 'wp-editor', 'wp-data', 'wp-block-editor', 'wp-edit-post']);
    }
    $handle = 'cgm-sp-' . $app;
    wp_enqueue_script($handle, plugins_url("assets/$app.js", __FILE__), $deps, VERSION, true);
    wp_enqueue_style($handle, plugins_url("assets/$app.css", __FILE__), ['wp-components', 'dashicons'], VERSION);
    $cfg = [
        'caps' => array_combine(CAPS, array_map([Rest::class, 'can'], CAPS)),
        'timezone' => wp_timezone_string(),
        'postTypes' => [],
        'isAdmin' => current_user_can('manage_options'),
        'nexus' => Nexus::available(),
    ];
    foreach (get_post_types(['public' => true], 'objects') as $slug => $type) {
        if ($slug !== 'attachment') {
            $cfg['postTypes'][$slug] = $type->label;
        }
    }
    if ($app === 'admin') {
        $cfg['credentials'] = Credentials::form();
    }
    if ($app === 'editor') {
        $s = Settings::get();
        $cfg['ai'] = !empty($s['ai']['enabled']);
        $cfg['templates'] = $s['templates'];
        $cfg['mode'] = $s['mode'];
        $cfg['routes'] = $s['routes'];
        $cfg['accounts'] = Settings::accounts();
        $cfg['platforms'] = $s['platforms'];
    }
    wp_add_inline_script($handle, 'window.CGMSP=' . wp_json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
}
add_action('admin_enqueue_scripts', static function ($page) {
    if ($page === 'toplevel_page_cgm-social-publisher') {
        assets('admin');
    }
});
add_action('enqueue_block_editor_assets', static function () {
    if (Rest::can('view') && in_array(get_current_screen()->post_type ?? '', Settings::get()['post_types'], true)) {
        assets('editor');
    }
});

if (defined('WP_CLI') && WP_CLI) {
    \WP_CLI::add_command('cgm-social diagnostics', static function () {
        \WP_CLI::line(wp_json_encode(Settings::diagnostics(), JSON_PRETTY_PRINT));
    });
    \WP_CLI::add_command('cgm-social reconcile', static function () {
        Store::sweep();
        \WP_CLI::success('Due intents reconciled.');
    });
    \WP_CLI::add_command('cgm-social run', static function () {
        \WP_CLI::runcommand('action-scheduler run --group=cgm-sp --batches=1', ['launch' => false]);
    });
}