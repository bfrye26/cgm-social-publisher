<?php
/**
 * Plugin configuration: defaults, sanitization, account discovery and diagnostics.
 *
 * @package CGM\SocialPublisher
 */

namespace CGM\SocialPublisher;

defined('ABSPATH') || exit;

final class Settings {
    public static function get(): array {
        return array_replace([
            'enabled' => false, 'post_types' => ['post'], 'drafts' => false, 'debounce' => 20, 'delay' => 0,
            'mode' => 'verified', 'ownership' => 'preserve', 'allow_media' => false, 'routes' => [], 'presets' => [],
            'templates' => [], 'platforms' => [], 'rules' => [], 'template' => "{description}\n\n{article_url}",
            'fields' => [
                'meta_description' => '_keystone_seo_description',
                'canonical_url' => '_keystone_seo_canonical',
                'social_description' => '_keystone_seo_social_description',
            ],
            'subjects' => ['enabled' => true, 'source' => 'nexus', 'include_inherited' => false, 'hashtags' => true, 'types' => [], 'limit' => 12],
            'recall_policy' => 'window', 'recall_hours' => 24, 'retention' => 30, 'batch_size' => 20, 'concurrency' => 2, 'max_retries' => 5, 'email' => false,
            'fallback_image' => 0, 'type_images' => [], 'description_priority' => [], 'image_priority' => [],
            'ai' => [
                'enabled' => false, 'provider' => 'local', 'model' => '', 'temperature' => 0.3, 'max_tokens' => 300,
                'timeout' => 20, 'monthly_limit' => 0, 'article_limit' => 5, 'voice' => '', 'instructions' => '',
                'allow_unpublished' => false, 'input_price' => 0, 'output_price' => 0,
            ],
        ], (array) get_option('cgm_sp_config', []));
    }

    public static function provider(): Provider {
        return apply_filters('cgm_sp_provider', new Ocoya(Credentials::key()));
    }

    public static function accounts(): array {
        return (array) get_option('cgm_sp_accounts', []);
    }

    public static function sanitize(array $input): array|\WP_Error {
        $base = self::get();
        $v = array_replace($base, array_intersect_key($input, $base));
        $bad = static fn ($s) => new \WP_Error('invalid_settings', $s, ['status' => 400]);
        foreach ($base as $key => $default) {
            if (is_array($default) !== is_array($v[$key]) || is_object($v[$key]) || is_null($v[$key])) {
                return $bad('Invalid value for ' . $key);
            }
        }
        foreach (['post_types', 'description_priority', 'image_priority', 'templates', 'rules', 'routes', 'presets'] as $key) {
            if (!array_is_list($v[$key])) {
                return $bad('Expected a list for ' . $key);
            }
        }
        foreach (['post_types', 'description_priority', 'image_priority', 'type_images', 'ai'] as $key) {
            foreach ($v[$key] as $value) {
                if (!is_scalar($value)) {
                    return $bad('Invalid value in ' . $key);
                }
            }
        }
        foreach ($v['templates'] as $tpl) {
            if (!is_array($tpl) || !is_scalar($tpl['id'] ?? null) || !is_string($tpl['name'] ?? null) || !is_string($tpl['body'] ?? null)) {
                return $bad('Enter a template name and body.');
            }
        }
        if (!in_array($v['recall_policy'], ['window', 'automatic', 'confirm', 'disabled'], true)
            || !filter_var($v['recall_hours'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 8760]])) {
            return $bad('Choose a recall policy and a window between 1 and 8760 hours.');
        }
        $v['recall_hours'] = (int) $v['recall_hours'];
        $modes = ['verified', 'direct', 'delayed', 'manual'];
        if (!in_array($v['mode'], $modes, true) || !in_array($v['ownership'], ['wordpress', 'preserve', 'conflict'], true)) {
            return $bad('Invalid publishing policy.');
        }
        foreach (['enabled', 'email', 'drafts', 'allow_media'] as $k) {
            $v[$k] = rest_sanitize_boolean($v[$k]);
        }
        foreach (['delay' => [0, 525600], 'debounce' => [0, 600], 'retention' => [1, 365], 'batch_size' => [1, 100],
            'concurrency' => [1, 10], 'max_retries' => [1, 12], 'fallback_image' => [0, PHP_INT_MAX]] as $k => [$lo, $hi]) {
            $v[$k] = max($lo, min($hi, (int) $v[$k]));
        }
        $v['post_types'] = array_values(array_diff(array_intersect((array) $v['post_types'], get_post_types(['public' => true])), ['attachment']));
        $v['template'] = sanitize_textarea_field($v['template']);
        foreach (['templates', 'routes', 'rules', 'platforms', 'fields', 'type_images', 'ai', 'subjects', 'description_priority', 'image_priority', 'presets'] as $k) {
            if (!is_array($v[$k]) || strlen(wp_json_encode($v[$k])) > 250000) {
                return $bad('Invalid ' . $k);
            }
            $v[$k] = map_deep($v[$k], static fn ($x) => is_string($x) ? sanitize_textarea_field($x) : $x);
        }
        $known = [];
        foreach (self::accounts() as $b) {
            foreach ($b['channels'] as $c) {
                $known[$b['id']][$c['id']] = $c['platform'];
            }
        }
        $seen = [];
        foreach ($v['routes'] as &$r) {
            if (!is_array($r) || !is_string($r['brand_id'] ?? null) || !is_array($r['accounts'] ?? null) || !is_array($r['domains'] ?? null)) {
                return $bad('Choose a brand, domain and accounts.');
            }
            $r['enabled'] = rest_sanitize_boolean($r['enabled'] ?? true);
            foreach ($r['domains'] as &$host) {
                $host = strtolower(trim((string) $host));
                if (($host !== '*' && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) || ($r['enabled'] && isset($seen[$host]))) {
                    return $bad('Use unique hostnames without a scheme or path.');
                }
                if ($r['enabled']) {
                    $seen[$host] = 1;
                }
            }
            unset($host);
            foreach ($r['accounts'] as &$a) {
                if (!is_string($a['id'] ?? null)) {
                    return $bad('Invalid account.');
                }
                $platform = $known[$r['brand_id']][$a['id']] ?? null;
                if (!$platform && $v['enabled'] && $r['enabled']) {
                    return $bad('Refresh accounts and select channels belonging to this brand.');
                }
                if ($platform) {
                    $a['platform'] = $platform;
                }
            }
            unset($a);
        }
        unset($r);
        foreach ($v['rules'] as $rule) {
            if (!is_array($rule) || !is_array($rule['conditions'] ?? null) || !is_array($rule['actions'] ?? null)) {
                return $bad('Invalid publishing rule.');
            }
            foreach ($rule['conditions'] as $condition) {
                if (!is_array($condition) || !is_string($condition['field'] ?? null)) {
                    return $bad('Invalid rule condition.');
                }
            }
            if (isset($rule['actions']['account_ids']) && !is_array($rule['actions']['account_ids'])) {
                return $bad('Invalid account list.');
            }
            if (!empty($rule['actions']['mode']) && !in_array($rule['actions']['mode'], $modes, true)) {
                return $bad('Invalid rule mode.');
            }
        }
        foreach ($v['platforms'] as $p) {
            if (!is_array($p)) {
                return $bad('Invalid platform settings.');
            }
        }
        $presets = [];
        foreach ($v['presets'] as $preset) {
            if (!is_array($preset) || (isset($preset['id']) && !is_scalar($preset['id'])) || !is_string($preset['name'] ?? null) || trim($preset['name']) === '' || (isset($preset['brand_id']) && !is_string($preset['brand_id'])) || !is_array($preset['account_ids'] ?? null)) {
                return $bad('Enter a preset name and select at least one channel.');
            }
            $id = trim((string) ($preset['id'] ?? ''));
            if ($id === '') {
                $id = wp_generate_uuid4();
            }
            $ids = [];
            foreach ($preset['account_ids'] as $accountId) {
                if (!is_string($accountId) || trim($accountId) === '') {
                    return $bad('Enter a preset name and select at least one channel.');
                }
                $ids[] = trim($accountId);
            }
            $ids = array_values(array_unique($ids));
            if (!$ids) {
                return $bad('Enter a preset name and select at least one channel.');
            }
            $presets[] = [
                'id' => $id,
                'name' => trim($preset['name']),
                'brand_id' => trim((string) ($preset['brand_id'] ?? '')),
                'account_ids' => $ids,
            ];
        }
        $v['presets'] = $presets;
        $ai = array_replace($base['ai'], array_intersect_key($v['ai'], $base['ai']));
        foreach (['enabled', 'allow_unpublished'] as $k) {
            $ai[$k] = rest_sanitize_boolean($ai[$k]);
        }
        foreach (['max_tokens' => [32, 2048], 'temperature' => [0, 2], 'timeout' => [3, 60], 'monthly_limit' => [0, 100000],
            'article_limit' => [1, 100], 'input_price' => [0, 10000], 'output_price' => [0, 10000]] as $k => [$lo, $hi]) {
            $ai[$k] = max($lo, min($hi, (float) $ai[$k]));
        }
        $v['ai'] = $ai;
        $subjects = array_replace($base['subjects'], array_intersect_key($v['subjects'], $base['subjects']));
        foreach (['enabled', 'include_inherited', 'hashtags'] as $k) {
            $subjects[$k] = rest_sanitize_boolean($subjects[$k]);
        }
        if (!in_array($subjects['source'], ['nexus', 'tags', 'both'], true)) {
            return $bad('Choose a subject source: nexus, tags or both.');
        }
        $subjects['limit'] = max(1, min(50, (int) $subjects['limit']));
        $subjects['types'] = array_values(array_unique(array_filter(array_map('sanitize_key', (array) $subjects['types']))));
        $v['subjects'] = $subjects;
        return $v;
    }

    public static function save(array $input): array|\WP_Error {
        $v = self::sanitize($input);
        if (!is_wp_error($v) && update_option('cgm_sp_config', $v, false)) {
            Store::log(0, 'info', 'Configuration saved by user ' . get_current_user_id());
        }
        return $v;
    }

    public static function discover() {
        if (!function_exists('as_enqueue_async_action')) {
            return new \WP_Error('queue_offline', 'Activate Action Scheduler first.', ['status' => 503]);
        }
        return as_enqueue_async_action('cgm_sp_discover', [], 'cgm-sp', true);
    }

    public static function refresh(): void {
        $start = microtime(true);
        $api = self::provider();
        $r = $api->test_connection();
        if (!is_wp_error($r)) {
            $r = $api->get_brands();
        }
        $brands = [];
        if (!is_wp_error($r)) {
            foreach ($r as $brand) {
                $channels = $api->get_channels($brand['id']);
                if (is_wp_error($channels)) {
                    $r = $channels;
                    break;
                }
                $brands[] = ['id' => $brand['id'], 'name' => $brand['name'], 'channels' => $channels];
            }
        }
        $ok = !is_wp_error($r);
        if ($ok) {
            update_option('cgm_sp_accounts', $brands, false);
        }
        $health = [
            'connected' => $ok,
            'checked_at' => gmdate('c'),
            'latency_ms' => round((microtime(true) - $start) * 1000),
            'error' => $ok ? '' : sanitize_key($r->get_error_code()),
        ];
        update_option('cgm_sp_health', $health, false);
        Store::log(0, $ok ? 'info' : 'error', $ok ? 'Accounts refreshed.' : 'Discovery failed. ' . $health['error']);
    }

    public static function diagnostics(): array {
        global $wpdb, $wp_version;
        return [
            'wordpress' => $wp_version, 'php' => PHP_VERSION, 'timezone' => wp_timezone_string(), 'schema' => get_option(Store::SCHEMA_OPTION),
            'action_scheduler' => function_exists('as_schedule_single_action'), 'external_cron' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
            'object_cache' => wp_using_ext_object_cache(), 'redis_extension' => extension_loaded('redis'), 'rest' => rest_get_server() instanceof \WP_REST_Server,
            'key_configured' => Credentials::key() !== '', 'connection' => get_option('cgm_sp_health', []),
            'capabilities' => self::provider()->get_capabilities(), 'brands' => count(self::accounts()),
            'channels' => array_sum(array_map('count', array_column(self::accounts(), 'channels'))),
            'last_request' => get_transient('cgm_sp_last_request') ?: [], 'cooldown_seconds' => max(0, (int) get_transient('cgm_sp_cooldown') - time()),
            'next_sweep' => function_exists('as_next_scheduled_action') ? as_next_scheduled_action('cgm_sp_sweep', [], 'cgm-sp') : false,
            'integrations' => [
                'ACF' => function_exists('get_field'),
                'Meta Box' => function_exists('rwmb_meta'),
                'CGM Authors' => class_exists('CGM_Authors'),
                'CGM Nexus' => Nexus::available(),
                'custom_metadata' => has_filter('cgm_sp_metadata') !== false,
                'custom_router' => has_filter('cgm_sp_publication_url') !== false,
            ],
            'queue' => $wpdb->get_row("SELECT COUNT(*) AS pending,MIN(due_at) AS oldest FROM {$wpdb->prefix}cgm_sp_posts WHERE due_at IS NOT NULL", ARRAY_A),
            'ai_usage' => get_option('cgm_sp_usage_' . gmdate('Ym'), [])['cost'] ?? 0,
        ];
    }
}