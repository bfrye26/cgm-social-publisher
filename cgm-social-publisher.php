<?php
/**
 * Plugin Name: CGM Social Publisher
 * Description: Prepare and verify editorial social distribution through Ocoya.
 * Version: 1.2.0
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

const VERSION = '1.2.0';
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
    if (isset($_GET['cgm_sp_bulk_action'], $_GET['cgm_sp_bulk_count']) && Rest::can('view')) {
        $action = sanitize_key((string) wp_unslash($_GET['cgm_sp_bulk_action']));
        $count = absint($_GET['cgm_sp_bulk_count']);
        if (in_array($action, ['cgm_sp_enable', 'cgm_sp_disable'], true)) {
            $message = $action === 'cgm_sp_enable'
                ? sprintf('Social sharing enabled for %d article(s).', $count)
                : sprintf('Social sharing disabled for %d article(s).', $count);
            printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html($message));
        }
    }
});

add_action('admin_menu', static function () {
    add_menu_page('Social Publisher', 'Social Publisher', 'cgm_sp_view', 'cgm-social-publisher', static function () {
        echo '<div id="cgm-sp"></div>';
    }, 'dashicons-share', 27);
});

add_action('admin_init', static function () {
    if (!Rest::can('view')) {
        return;
    }
    $summaries = null;
    $badges = [
        'published' => 'background:#edfaef;color:#007017;',
        'scheduled' => 'background:#e5f5fa;color:#005c83;',
        'draft' => 'background:#f0f0f1;color:#2c3338;',
        'queued' => 'background:#eef2ff;color:#3730a3;',
        'pending' => 'background:#eef2ff;color:#3730a3;',
        'awaiting_approval' => 'background:#fcf9e8;color:#7a5300;',
        'failed' => 'background:#fcf0f1;color:#b32d2e;',
        'conflict' => 'background:#fcf0f1;color:#b32d2e;',
        'ambiguous' => 'background:#fcf9e8;color:#7a5300;',
        'unknown' => 'background:#fcf9e8;color:#7a5300;',
        'cancelled' => 'background:#f0f0f1;color:#50575e;',
        'recalled' => 'background:#f0f0f1;color:#50575e;',
        'deleted' => 'background:#f0f0f1;color:#50575e;',
        'paused' => 'background:#f0f0f1;color:#50575e;',
    ];
    foreach ((array) (Settings::get()['post_types'] ?? []) as $type) {
        if (!is_string($type) || $type === '') {
            continue;
        }
        add_filter("manage_{$type}_posts_columns", static function (array $columns): array {
            $columns['cgm_sp_social'] = 'Social';
            return $columns;
        });
        add_action("manage_{$type}_posts_custom_column", static function (string $column, int $postId) use (&$summaries, $badges): void {
            if ($column !== 'cgm_sp_social') {
                return;
            }
            if ($summaries === null) {
                global $wp_query;
                $ids = [];
                if ($wp_query instanceof \WP_Query && is_array($wp_query->posts)) {
                    foreach ($wp_query->posts as $p) {
                        $ids[] = $p instanceof \WP_Post ? (int) $p->ID : (int) $p;
                    }
                }
                if (!$ids || !in_array($postId, $ids, true)) {
                    $ids[] = $postId;
                }
                $summaries = Store::summaries($ids);
            } elseif (!array_key_exists($postId, $summaries)) {
                $summaries += Store::summaries([$postId]);
            }
            $summary = $summaries[$postId] ?? ['opted_in' => false, 'state' => 'off', 'platforms' => [], 'count' => 0];
            $base = 'display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:9999px;font-size:12px;line-height:1.4;font-weight:500;white-space:nowrap;';
            if (!$summary['opted_in'] && (int) $summary['count'] === 0) {
                printf('<span class="cgm-sp-pill cgm-sp-pill--off" style="%s">%s</span>', esc_attr($base . 'background:#f0f0f1;color:#646970;'), esc_html('Off'));
                return;
            }
            $state = (string) ($summary['state'] ?? 'queued');
            $label = ucwords(str_replace('_', ' ', $state));
            $platforms = (array) ($summary['platforms'] ?? []);
            $platformCount = count($platforms) ?: (int) ($summary['count'] ?? 0);
            if ($platformCount > 0) {
                $label .= ' · ' . $platformCount;
            }
            $color = $badges[$state] ?? 'background:#f0f0f1;color:#2c3338;';
            $title = $platforms ? ' title="' . esc_attr(implode(', ', $platforms)) . '"' : '';
            printf('<span class="cgm-sp-pill cgm-sp-pill--%s" style="%s"%s>%s</span>', esc_attr(sanitize_html_class($state)), esc_attr($base . $color), $title, esc_html($label));
        }, 10, 2);
        if (Rest::can('schedule')) {
            add_filter("bulk_actions-edit-{$type}", static function (array $actions): array {
                $actions['cgm_sp_enable'] = 'Social: Enable sharing';
                $actions['cgm_sp_disable'] = 'Social: Disable sharing';
                return $actions;
            });
            add_filter("handle_bulk_actions-edit-{$type}", static function (string $redirect_to, string $doaction, array $post_ids): string {
                if (!in_array($doaction, ['cgm_sp_enable', 'cgm_sp_disable'], true) || !Rest::can('schedule')) {
                    return $redirect_to;
                }
                $count = 0;
                $enabled = $doaction === 'cgm_sp_enable';
                foreach ($post_ids as $id) {
                    $postId = (int) $id;
                    if ($postId <= 0 || !current_user_can('edit_post', $postId) || get_post_status($postId) === 'trash') {
                        continue;
                    }
                    $state = Store::post($postId);
                    $overrides = $state['overrides'] ?? [];
                    $overrides['enabled'] = $enabled;
                    $rev = Store::overrides($postId, $overrides, 'override', (int) ($state['revision'] ?? 0));
                    if ($rev > 0) {
                        $count++;
                        Store::log($postId, 'info', sprintf('Social sharing %s via bulk action by user %d.', $enabled ? 'enabled' : 'disabled', get_current_user_id()));
                    }
                }
                return add_query_arg(
                    ['cgm_sp_bulk_action' => $doaction, 'cgm_sp_bulk_count' => $count],
                    remove_query_arg(['cgm_sp_bulk_action', 'cgm_sp_bulk_count'], $redirect_to)
                );
            }, 10, 3);
        }
    }
});

function assets(string $app): void {
    wp_enqueue_script('cgm-sp-shared', plugins_url('assets/shared.js', __FILE__), ['wp-element', 'wp-components', 'wp-api-fetch'], VERSION, true);
    $deps = ['wp-element', 'wp-components', 'wp-api-fetch', 'wp-date', 'wp-i18n', 'cgm-sp-shared'];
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
        $cfg['presets'] = $s['presets'] ?? [];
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
