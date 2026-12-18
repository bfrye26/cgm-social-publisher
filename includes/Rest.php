<?php
/**
 * Admin REST API: settings, accounts, deliveries, article planning and
 * editorial actions under the cgm-sp/v1 namespace.
 *
 * @package CGM\SocialPublisher
 */

declare(strict_types=1);

namespace CGM\SocialPublisher;

defined('ABSPATH') || exit;

use DateTimeImmutable;
use DateTimeZone;
use WP_Error;
use WP_Post;
use WP_REST_Request;

final class Rest {
    private const NS = 'cgm-sp/v1';
    private const MODES = ['verified', 'direct', 'delayed', 'manual'];
    private const OWNERSHIP = ['preserve', 'wordpress', 'conflict'];
    private const ACTIONS = [
        'recall' => 'recall',
        'dismiss_recall' => 'recall',
        'resolve_recall' => 'recall',
        'prepare_replacement' => 'recall',
        'approve' => 'approve',
        'schedule' => 'schedule',
        'cancel' => 'cancel',
        'retry' => 'schedule',
        'sync' => 'schedule',
        'enroll' => 'schedule',
        'redistribute' => 'schedule',
        'resolve_wp' => 'schedule',
        'resolve_remote' => 'schedule',
    ];
    private const SETTINGS_FIELDS = [
        'templates' => ['template', 'templates', 'platforms', 'fallback_image', 'type_images', 'description_priority', 'image_priority', 'subjects'],
        'rules' => ['rules'],
        'accounts' => ['routes', 'presets'],
    ];

    public static function boot(): void {
        add_action('rest_api_init', [self::class, 'register']);
    }

    public static function can(string $capability = 'view'): bool {
        return current_user_can('manage_options') || current_user_can('cgm_sp_' . $capability);
    }

    public static function register(): void {
        $routes = [
            ['/overview', 'GET', 'overview', 'view'],
            ['/diagnostics', 'GET', 'diagnostics', 'diagnostics'],
            ['/settings', 'GET', 'getSettings', 'view'],
            ['/settings', 'PUT', 'saveSettings', 'view'],
            ['/accounts', 'GET', 'accounts', 'view'],
            ['/accounts/discover', 'POST', 'discover', 'accounts'],
            ['/deliveries', 'GET', 'deliveries', 'view'],
            ['/logs', 'GET', 'logs', 'view'],
            ['/upcoming', 'GET', 'upcoming', 'view'],
            ['/posts/(?P<id>\d+)', 'GET', 'getPost', 'view'],
            ['/posts/(?P<id>\d+)', 'PUT', 'savePost', 'edit'],
            ['/posts/(?P<id>\d+)/preview', 'POST', 'preview', 'view'],
            ['/posts/(?P<id>\d+)/actions', 'POST', 'act', 'view'],
            ['/bulk', 'POST', 'bulk', 'view'],
            ['/backfill', 'POST', 'backfill', 'view'],
        ];
        foreach ($routes as [$path, $method, $callback, $capability]) {
            register_rest_route(self::NS, $path, [
                'methods' => $method,
                'callback' => [self::class, $callback],
                'permission_callback' => static function (WP_REST_Request $request) use ($capability) {
                    if (!is_user_logged_in() || !wp_verify_nonce((string) $request->get_header('X-WP-Nonce'), 'wp_rest')) {
                        return self::error('session', 'Refresh your WordPress session to continue.', rest_authorization_required_code());
                    }
                    if (!self::can() || !self::can($capability)) {
                        return self::forbidden();
                    }
                    if (isset($request->get_url_params()['id'])) {
                        $post = self::article(self::routeId($request));
                        if (is_wp_error($post)) {
                            return $post;
                        }
                    }
                    return true;
                },
            ]);
        }
    }

    public static function getSettings(): array {
        return Settings::get();
    }

    public static function saveSettings(WP_REST_Request $request): array|WP_Error {
        $input = self::body($request);
        if (is_wp_error($input)) {
            return $input;
        }
        $permission = self::checkSettings($input);
        return is_wp_error($permission) ? $permission : Settings::save($input);
    }

    public static function accounts(WP_REST_Request $request): array|WP_Error {
        $items = Settings::accounts();
        if (!in_array($request['include_health'], ['1', 'true', true], true)) {
            return $items;
        }
        if (!self::can('accounts') && !self::can('diagnostics')) {
            return self::forbidden();
        }
        $health = Settings::diagnostics();
        return ['items' => $items, 'credential' => Credentials::status(), 'connection' => $health['connection'], 'key_configured' => $health['key_configured']];
    }

    public static function discover() {
        $result = Settings::discover();
        return is_wp_error($result) ? $result : rest_ensure_response(['queued' => (bool) $result]);
    }

    public static function diagnostics(): array {
        return Settings::diagnostics();
    }

    public static function overview(): array {
        $filters = self::scopeFilter();
        $recent = Store::queryDeliveries($filters, 5, 0);
        $states = Store::queryDeliveryCounts($filters);
        $upcoming = self::queryArticles($filters, 5, 0);

        return [
            'enabled' => (bool) Settings::get()['enabled'],
            'recalls' => Recall::alerts(),
            'queue_error' => function_exists('as_schedule_single_action') ? '' : 'Action Scheduler is unavailable.',
            'counts' => [
                'deliveries' => (int) $recent['total'],
                'drafts' => $states['draft'] ?? 0,
                'scheduled' => $states['scheduled'] ?? 0,
                'awaiting_approval' => $states['awaiting_approval'] ?? 0,
                'failed' => $states['failed'] ?? 0,
                'conflicts' => $states['conflict'] ?? 0,
                'upcoming' => (int) $upcoming['total'],
            ],
            'states' => $states,
            'recent' => self::formatRows($recent['items']),
            'upcoming' => $upcoming['items'],
        ];
    }

    public static function deliveries(WP_REST_Request $request): array|WP_Error {
        $filters = self::filters($request, ['search', 'state', 'platform', 'account_id', 'mode', 'post_id', 'from', 'to']);
        if (is_wp_error($filters)) {
            return $filters;
        }
        [$page, $perPage, $offset] = self::paging($request);
        $result = Store::queryDeliveries($filters, $perPage, $offset);
        $result['items'] = self::formatRows($result['items']);
        return self::paginated($result, $page, $perPage);
    }

    public static function logs(WP_REST_Request $request): array|WP_Error {
        $filters = self::filters($request, ['search', 'level', 'post_id']);
        if (is_wp_error($filters)) {
            return $filters;
        }
        [$page, $perPage, $offset] = self::paging($request);
        $result = Store::queryLogs($filters, $perPage, $offset);
        $result['items'] = self::formatRows($result['items']);
        return self::paginated($result, $page, $perPage);
    }

    public static function upcoming(WP_REST_Request $request): array|WP_Error {
        $filters = self::filters($request, ['search', 'status', 'post_type', 'from', 'to']);
        if (is_wp_error($filters)) {
            return $filters;
        }
        [$page, $perPage, $offset] = self::paging($request);
        return self::paginated(self::queryArticles($filters, $perPage, $offset), $page, $perPage);
    }

    public static function getPost(WP_REST_Request $request): array|WP_Error {
        $post = self::article(self::routeId($request));
        return is_wp_error($post) ? $post : self::detail($post);
    }

    public static function preview(WP_REST_Request $request): array|WP_Error {
        $input = self::body($request);
        if (is_wp_error($input)) {
            return $input;
        }
        $post = self::article(self::routeId($request));
        if (is_wp_error($post)) {
            return $post;
        }
        $overrides = $input['overrides'] ?? (array_key_exists('settings', $input) || !$input ? null : $input);
        if ($overrides !== null) {
            $overrides = self::cleanOverrides($overrides);
            if (is_wp_error($overrides)) {
                return $overrides;
            }
        }
        $settings = $input['settings'] ?? null;
        if ($settings !== null) {
            if (!is_array($settings)) {
                return self::error('settings', 'Preview settings must be an object.');
            }
            $permission = self::checkSettings($settings);
            if (is_wp_error($permission)) {
                return $permission;
            }
            $settings = Settings::sanitize($settings);
            if (is_wp_error($settings)) {
                return $settings;
            }
        }
        return self::detail($post, $overrides, $settings);
    }

    public static function savePost(WP_REST_Request $request): array|WP_Error {
        $input = self::body($request);
        if (is_wp_error($input)) {
            return $input;
        }
        $overrides = self::cleanOverrides(array_key_exists('overrides', $input) ? $input['overrides'] : $input);
        if (is_wp_error($overrides)) {
            return $overrides;
        }
        $post = self::article(self::routeId($request));
        if (is_wp_error($post)) {
            return $post;
        }
        $id = $post->ID;
        $state = Store::post($id);
        $snapshot = self::checkRevision($input, $state);
        if (is_wp_error($snapshot)) {
            return $snapshot;
        }
        if ($post->post_status === 'trash') {
            return self::forbidden();
        }
        $stored = $state['overrides'] ?? [];
        if (!self::can('schedule') && self::scheduleFields($overrides) !== self::scheduleFields($stored)) {
            return self::forbidden();
        }
        if ($overrides !== $stored) {
            $result = self::writeOverrides($id, $overrides, $state);
            if (is_wp_error($result)) {
                return $result;
            }
        }
        return self::detail($post);
    }

    public static function act(WP_REST_Request $request): array|WP_Error {
        $input = self::body($request);
        if (is_wp_error($input)) {
            return $input;
        }
        $action = self::action($input);
        if (is_wp_error($action)) {
            return $action;
        }
        $id = self::routeId($request);
        $result = self::applyAction($id, $action, $input);
        if (is_wp_error($result)) {
            return $result;
        }
        $post = self::article($id);
        return $result + (is_wp_error($post) ? [] : self::detail($post));
    }

    public static function bulk(WP_REST_Request $request): array|WP_Error {
        $input = self::body($request);
        if (is_wp_error($input)) {
            return $input;
        }
        $action = self::action($input);
        if (is_wp_error($action)) {
            return $action;
        }
        if (Recall::handles($action)) return self::forbidden();
        $ids = self::ids($input['ids'] ?? null);
        if (is_wp_error($ids)) {
            return $ids;
        }
        return ['items' => self::batch($ids, static fn(int $id) => self::applyAction($id, $action, $input)), 'action' => $action];
    }

    public static function backfill(WP_REST_Request $request): array|WP_Error {
        $input = self::body($request);
        if (is_wp_error($input)) {
            return $input;
        }
        $ids = self::ids($input['ids'] ?? null);
        if (is_wp_error($ids)) {
            return $ids;
        }
        $dryRun = $input['dry_run'] ?? true;
        if (!is_bool($dryRun)) {
            return self::error('dry_run', 'Set dry_run to true or false.');
        }
        if (!$dryRun && !self::can('schedule')) {
            return self::forbidden();
        }
        $items = self::batch($ids, static function (int $id) use ($dryRun) {
            $post = self::article($id);
            if (is_wp_error($post)) {
                return $post;
            }
            if ($post->post_status !== 'future') {
                return self::error('backfill_status', 'Backfill applies to upcoming WordPress articles.', 409);
            }
            $state = Store::post($id);
            $overrides = $state['overrides'] ?? [];
            $plan = Engine::plan($id, $overrides);
            $result = ['post' => self::postFields($post), 'plan' => $plan, 'eligible' => !empty($state['eligible'])];
            if (!$dryRun) {
                $applied = self::applyAction($id, 'enroll', []);
                if (is_wp_error($applied)) {
                    return $applied;
                }
                $result += $applied;
            }
            return $result;
        });
        return ['items' => $items, 'dry_run' => $dryRun];
    }

    private static function article(int $id): WP_Post|WP_Error {
        $post = $id > 0 ? get_post($id) : null;
        if (!$post || !in_array($post->post_type, Settings::get()['post_types'], true) || ($post->post_status === 'trash' && !self::can('recall'))) {
            return self::error('article', 'Article unavailable.', 404);
        }
        return current_user_can('edit_post', $id) ? $post : self::forbidden();
    }

    private static function detail(WP_Post $post, ?array $overrides = null, ?array $settings = null): array {
        $state = Store::post($post->ID);
        return [
            'post' => self::postFields($post),
            'state' => self::publicState($state),
            'plan' => Engine::plan($post->ID, $overrides ?? ($state['overrides'] ?? []), $settings, true),
            'deliveries' => Store::deliveries($post->ID),
            'recall' => Recall::detail($post->ID, $state),
            'subjects' => Nexus::forPost($post->ID, ($settings ?? Settings::get())['subjects'] ?? []),
            'permissions' => [
                'recall' => self::can('recall'),
                'edit' => self::can('edit'),
                'approve' => self::can('approve'),
                'schedule' => self::can('schedule'),
                'cancel' => self::can('cancel'),
            ],
        ];
    }

    private static function postFields(WP_Post $post): array {
        return [
            'id' => $post->ID,
            'title' => $post->post_title,
            'post_type' => $post->post_type,
            'status' => $post->post_status,
            'url' => get_permalink($post) ?: '',
            'edit_url' => get_edit_post_link($post, 'raw') ?: '',
            'date_gmt' => $post->post_date_gmt,
        ];
    }

    private static function publicState(array $state): array {
        unset($state['lease_token'], $state['queue_token'], $state['lease_until'], $state['queue_until'], $state['overrides_json']);
        return $state;
    }

    private static function action(array $input): string|WP_Error {
        $action = $input['action'] ?? '';
        if (!is_string($action) || !isset(self::ACTIONS[$action])) {
            return self::error('action', 'Choose a valid publishing action.');
        }
        return self::can(self::ACTIONS[$action]) ? $action : self::forbidden();
    }

    private static function applyAction(int $id, string $action, array $input): array|WP_Error {
        $post = self::article($id);
        if (is_wp_error($post)) {
            return $post;
        }
        $state = Store::post($id);
        $snapshot = self::checkRevision($input, $state);
        if (is_wp_error($snapshot)) {
            return $snapshot;
        }
        $expected = (int) ($state['revision'] ?? 0);
        $overrides = $state['overrides'] ?? [];
        if ($post->post_status === 'trash' && !Recall::handles($action)) {
            return self::forbidden();
        }
        if (Recall::handles($action)) {
            if (empty($state) || !isset($input['revision']) || ($input['confirm'] ?? false)!==true) {
                return self::error('confirm_recall', 'Confirm the action on the current article version.', 409);
            }
            return Recall::action($post, $state, $action);
        }
        if (in_array($action, ['redistribute', 'schedule', 'enroll'], true) && !in_array($state['recall_state'] ?? 'none', ['none', 'replacement'], true)) {
            return self::error('recall_freeze', 'Publishing is frozen. Resolve the recall and prepare a replacement first.', 409);
        }
        if ($action === 'enroll') {
            if ($post->post_status !== 'future') {
                return self::error('backfill_status', 'Backfill applies to upcoming WordPress articles.', 409);
            }
            $overrides['enabled'] = true;
            $revision = self::writeOverrides($id, $overrides, $state, 'enroll');
        } elseif ($action === 'redistribute') {
            if ($post->post_status !== 'publish') {
                return self::error('redistribute_status', 'Publish the WordPress article before redistributing it.', 409);
            }
            $revision = Store::redistribute($id, $expected);
            if (!$revision) {
                if ((int) (Store::post($id)['revision'] ?? 0) !== $expected) {
                    return self::revisionError();
                }
                return self::error('redistribute_busy', 'Redistribution requires a completed delivery and no active or unresolved deliveries.', 409);
            }
        } elseif ($action === 'schedule') {
            $date = self::isoDate($input['schedule_gmt'] ?? null);
            if ($date === null || strtotime($date) <= time()) {
                return self::error('schedule_date', 'Choose a valid future schedule time.');
            }
            if (!in_array($post->post_status, ['future', 'publish'], true)) {
                return self::error('schedule_status', 'Schedule or publish the WordPress article before setting a social release time.', 409);
            }
            $mode = $input['mode'] ?? ($overrides['mode'] ?? 'verified');
            if (!in_array($mode, self::MODES, true)) {
                return self::error('schedule_mode', 'Choose a valid delivery mode.');
            }
            $overrides = array_replace($overrides, ['mode' => $mode, 'schedule_gmt' => $date, 'enabled' => true]);
            $revision = self::writeOverrides($id, $overrides, $state, 'schedule_manual');
        } elseif ($action === 'resolve_wp' || $action === 'resolve_remote') {
            if (!$state) {
                return self::error('not_enrolled', 'Create a delivery before resolving conflicts.', 409);
            }
            $overrides['ownership'] = $action === 'resolve_wp' ? 'wordpress' : 'preserve';
            $revision = self::writeOverrides($id, $overrides, $state);
        } else {
            if ($action === 'approve' && empty($state['eligible'])) {
                return self::error('not_enrolled', 'Enroll the article before managing deliveries.', 409);
            }
            $revision = Store::touch($id, $action, $expected);
        }
        if (is_wp_error($revision)) {
            return $revision;
        }
        if ($revision < 1) {
            return self::queueError($id, $expected);
        }
        Store::log($id, 'info', sprintf('Editorial action %s requested by user %d.', $action, get_current_user_id()));
        return ['revision' => $revision, 'action' => $action];
    }

    private static function writeOverrides(int $id, array $overrides, array $state, string $reason = 'override'): int|WP_Error {
        $expected = (int) ($state['revision'] ?? 0);
        $revision = Store::overrides($id, $overrides, $reason, $expected);
        return $revision ?: self::queueError($id, $expected);
    }

    private static function checkRevision(array $input, array $state): bool|WP_Error {
        if (!array_key_exists('revision', $input)) {
            return true;
        }
        $revision = $input['revision'];
        if (!is_int($revision) || $revision < 0) {
            return self::error('revision', 'Send a valid article revision.');
        }
        return $revision === (int) ($state['revision'] ?? 0) ? true : self::revisionError();
    }

    private static function queueError(int $id, int $expected): WP_Error {
        return (int) (Store::post($id)['revision'] ?? 0) === $expected
            ? self::error('queue', 'WordPress could not queue the article.', 503)
            : self::revisionError();
    }

    private static function revisionError(): WP_Error {
        return self::error('revision', 'The article changed while you were editing. Refresh it and try again.', 409);
    }

    private static function cleanOverrides(mixed $input): array|WP_Error {
        if (!is_array($input)) {
            return self::error('overrides', 'Article overrides must be an object.');
        }
        $clean = [];
        foreach (['mode' => self::MODES, 'ownership' => self::OWNERSHIP] as $key => $allowed) {
            if (isset($input[$key]) && $input[$key] !== '') {
                if (!in_array($input[$key], $allowed, true)) {
                    return self::error('override_option', 'Choose a valid delivery mode and ownership policy.');
                }
                $clean[$key] = $input[$key];
            }
        }
        foreach (['schedule_gmt', 'embargo_gmt'] as $key) {
            if (isset($input[$key]) && $input[$key] !== '') {
                $date = self::isoDate($input[$key]);
                if ($date === null) {
                    return self::error('override_date', 'Use an ISO 8601 schedule or embargo time with a time zone.');
                }
                $clean[$key] = $date;
            }
        }
        if (isset($input['account_ids'])) {
            if (!is_array($input['account_ids']) || count($input['account_ids']) > 100) {
                return self::error('accounts', 'Choose up to 100 delivery accounts.');
            }
            $clean['account_ids'] = [];
            foreach ($input['account_ids'] as $account) {
                if ((!is_string($account) && !is_int($account)) || (string) $account === '' || strlen((string) $account) > 191 || sanitize_text_field((string) $account) !== (string) $account) {
                    return self::error('accounts', 'An account ID is invalid.');
                }
                $clean['account_ids'][] = (string) $account;
            }
            $clean['account_ids'] = array_values(array_unique($clean['account_ids']));
        }
        $controls = self::cleanControls($input);
        if (is_wp_error($controls)) {
            return $controls;
        }
        $clean += $controls;
        if (isset($input['text'])) {
            if (!is_string($input['text']) || strlen($input['text']) > 20000) {
                return self::error('caption', 'Enter a caption of up to 20,000 bytes.');
            }
            $text = sanitize_textarea_field($input['text']);
            if ($text !== '') {
                $clean['text'] = $text;
            }
        }
        if (isset($input['media_id']) && $input['media_id'] !== '' && $input['media_id'] !== 0 && $input['media_id'] !== '0') {
            $image = filter_var($input['media_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$image || !wp_attachment_is_image($image) || !current_user_can('read_post', $image)) {
                return self::error('media', 'Choose an image you can access from the media library.');
            }
            $clean['media_id'] = $image;
        }
        if (isset($input['platforms'])) {
            if (!is_array($input['platforms']) || count($input['platforms']) > 30) {
                return self::error('platforms', 'Choose valid platform overrides.');
            }
            foreach ($input['platforms'] as $platform => $values) {
                if (!is_string($platform) || $platform !== sanitize_key($platform) || !is_array($values)) {
                    return self::error('platforms', 'Choose valid platform overrides.');
                }
                $item = self::cleanControls($values);
                if (is_wp_error($item)) {
                    return $item;
                }
                if (isset($values['text'])) {
                    if (!is_string($values['text']) || strlen($values['text']) > 20000) {
                        return self::error('caption', 'Enter a caption of up to 20,000 bytes.');
                    }
                    $sanitized = sanitize_textarea_field($values['text']);
                    if ($sanitized !== '') {
                        $item['text'] = $sanitized;
                    }
                }
                if (isset($values['template_id']) && $values['template_id'] !== '') {
                    $template = $values['template_id'];
                    if (!is_string($template) || strlen($template) > 191 || sanitize_text_field($template) !== $template) {
                        return self::error('template', 'Choose a valid saved template.');
                    }
                    $item['template_id'] = $template;
                }
                if (isset($values['media_id']) && $values['media_id'] !== '') {
                    $mediaId = filter_var($values['media_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                    if ($mediaId === false || ($mediaId > 0 && (get_post_type($mediaId) !== 'attachment' || !current_user_can('read_post', $mediaId)))) {
                        return self::error('media', 'Choose an accessible WordPress media attachment.');
                    }
                    $item['media_id'] = $mediaId;
                }
                if ($item) {
                    $clean['platforms'][$platform] = $item;
                }
            }
        }
        return $clean;
    }

    private static function cleanControls(array $input): array|WP_Error {
        $clean = [];
        if (isset($input['enabled'])) {
            if (!is_bool($input['enabled'])) {
                return self::error('enabled', 'Set the delivery setting to true or false.');
            }
            $clean['enabled'] = $input['enabled'];
        }
        if (isset($input['delay']) && $input['delay'] !== '') {
            $delay = filter_var($input['delay'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 525600]]);
            if ($delay === false) {
                return self::error('delay', 'Enter a delay between zero and 525,600 minutes.');
            }
            $clean['delay'] = $delay;
        }
        return $clean;
    }

    private static function scheduleFields(array $overrides): array {
        $fields = array_intersect_key($overrides, array_flip(['mode', 'ownership', 'enabled', 'delay', 'schedule_gmt', 'embargo_gmt', 'account_ids']));
        foreach ($overrides['platforms'] ?? [] as $name => $platform) {
            $control = array_intersect_key($platform, array_flip(['enabled', 'delay']));
            if ($control) {
                ksort($control);
                $fields['platforms'][$name] = $control;
            }
        }
        if (isset($fields['platforms'])) {
            ksort($fields['platforms']);
        }
        ksort($fields);
        return $fields;
    }

    private static function checkSettings(array &$input): bool|WP_Error {
        $current = Settings::get();
        foreach ($input as $key => $value) {
            if (array_key_exists($key, $current) && $current[$key] === $value) {
                unset($input[$key]);
                continue;
            }
            $allowed = current_user_can('manage_options');
            foreach (self::SETTINGS_FIELDS as $capability => $fields) {
                if (in_array($key, $fields, true)) {
                    $allowed = self::can($capability);
                    break;
                }
            }
            if (!$allowed) {
                return self::forbidden();
            }
        }
        return true;
    }

    private static function filters(WP_REST_Request $request, array $keys): array|WP_Error {
        $filters = self::scopeFilter();
        foreach ($keys as $key) {
            $value = $key === 'state' ? ($request['state'] ?? $request['status']) : $request[$key];
            if ($value === null || $value === '') {
                continue;
            }
            if (!is_scalar($value)) {
                return self::error('filter', 'Use a single value for each list filter.');
            }
            if (in_array($key, ['from', 'to'], true) && self::isoDate((string) $value . 'T00:00:00Z') === null) {
                return self::error('date_range', 'Calendar filters use dates in YYYY-MM-DD format.');
            }
            $filters[$key] = $key === 'post_id' ? absint($value) : sanitize_text_field(substr((string) $value, 0, 250));
        }
        if (isset($filters['from'], $filters['to']) && $filters['from'] > $filters['to']) {
            return self::error('date_range', 'The calendar end date must follow its start date.');
        }
        return $filters;
    }

    private static function scopeFilter(): array {
        return current_user_can('manage_options') ? [] : ['post_scope' => self::postScope()];
    }

    private static function postScope(): array {
        $scope = [];
        foreach (get_post_types([], 'objects') as $type) {
            if (!$type->map_meta_cap) {
                if (current_user_can($type->cap->edit_post)) {
                    $scope[$type->name] = ['exclude_statuses' => ['trash']];
                }
                continue;
            }
            if (!current_user_can($type->cap->edit_posts)) {
                continue;
            }
            $restricted = !current_user_can($type->cap->edit_published_posts);
            $scope[$type->name] = [
                'author_id' => current_user_can($type->cap->edit_others_posts) ? 0 : get_current_user_id(),
                'exclude_statuses' => $restricted ? ['publish', 'future', 'trash'] : ['trash'],
                'others_exclude_statuses' => current_user_can($type->cap->edit_private_posts) ? [] : ['private'],
                'user_id' => get_current_user_id(),
            ];
        }
        return $scope;
    }

    private static function queryArticles(array $filters, int $limit, int $offset): array {
        global $wpdb;
        $types = Settings::get()['post_types'];
        if (isset($filters['post_type'])) {
            $types = array_values(array_intersect($types, [$filters['post_type']]));
        }
        $status = $filters['status'] ?? 'future';
        if (!$types || !in_array($status, ['future', 'publish'], true)) {
            return ['items' => [], 'total' => 0];
        }
        $where = [
            'p.post_type IN (' . implode(',', array_fill(0, count($types), '%s')) . ')',
            'p.post_status = %s',
        ];
        $params = array_merge($types, [$status]);
        if (isset($filters['post_scope'])) {
            [$predicate, $scopeParams] = Store::postScopeSql($filters['post_scope'], 'p');
            $where[] = $predicate;
            $params = array_merge($params, $scopeParams);
        }
        if (!empty($filters['search'])) {
            $where[] = 'p.post_title LIKE %s';
            $params[] = '%' . $wpdb->esc_like($filters['search']) . '%';
        }
        if (isset($filters['from'])) {
            $where[] = 'p.post_date_gmt >= %s';
            $params[] = $filters['from'] . ' 00:00:00';
        }
        if (isset($filters['to'])) {
            $where[] = 'p.post_date_gmt <= %s';
            $params[] = $filters['to'] . ' 23:59:59';
        }
        $where = implode(' AND ', $where);
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} p WHERE {$where}", $params));
        if ($offset >= $total) {
            return ['items' => [], 'total' => $total];
        }
        $order = $status === 'publish' ? 'p.post_date_gmt DESC, p.ID DESC' : 'p.post_date_gmt ASC, p.ID ASC';
        $ids = $wpdb->get_col($wpdb->prepare("SELECT p.ID FROM {$wpdb->posts} p WHERE {$where} ORDER BY {$order} LIMIT %d OFFSET %d", array_merge($params, [$limit, $offset])));
        $items = [];
        foreach ($ids as $id) {
            $post = self::article((int) $id);
            if (!is_wp_error($post)) {
                $items[] = self::postFields($post) + ['state' => self::publicState(Store::post($post->ID))];
            }
        }
        return ['items' => $items, 'total' => $total];
    }

    private static function formatRows(array $rows): array {
        $items = [];
        foreach ($rows as $row) {
            $id = (int) $row['post_id'];
            if (!current_user_can('manage_options') && (!$id || !current_user_can('edit_post', $id))) {
                continue;
            }
            $row['edit_url'] = $id ? (get_edit_post_link($id, 'raw') ?: '') : '';
            $items[] = $row;
        }
        return $items;
    }

    private static function paging(WP_REST_Request $request): array {
        $page = is_numeric($request['page']) ? max(1, min(1000000, (int) $request['page'])) : 1;
        $perPage = is_numeric($request['per_page']) ? max(1, min(100, (int) $request['per_page'])) : 25;
        return [$page, $perPage, ($page - 1) * $perPage];
    }

    private static function paginated(array $result, int $page, int $perPage): array {
        $total = (int) $result['total'];
        return ['items' => $result['items'], 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'total_pages' => (int) ceil($total / $perPage)];
    }

    private static function ids(mixed $input): array|WP_Error {
        if (!is_array($input) || !$input || count($input) > 100) {
            return self::error('ids', 'Select between one and 100 articles.');
        }
        $ids = [];
        foreach ($input as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ((!is_int($value) && !is_string($value)) || $id === false) {
                return self::error('ids', 'Each article ID must be a positive integer.');
            }
            $ids[$id] = $id;
        }
        return array_values($ids);
    }

    private static function batch(array $ids, callable $apply): array {
        $items = [];
        foreach ($ids as $id) {
            $result = $apply($id);
            $items[] = is_wp_error($result)
                ? ['id' => $id, 'ok' => false, 'error' => $result->get_error_message(), 'code' => $result->get_error_code()]
                : ['id' => $id, 'ok' => true] + $result;
        }
        return $items;
    }

    private static function isoDate(mixed $value): ?string {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            return null;
        }
        try {
            $date = new DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
        $errors = DateTimeImmutable::getLastErrors();
        if (($errors['warning_count'] ?? 0) || ($errors['error_count'] ?? 0) || !checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            return null;
        }
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private static function body(WP_REST_Request $request): array|WP_Error {
        $input = $request->get_json_params();
        return is_array($input) && preg_match('/^\s*\{/', $request->get_body()) ? $input : self::error('body', 'Send a JSON object.');
    }

    private static function routeId(WP_REST_Request $request): int {
        return filter_var($request->get_url_params()['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
    }

    private static function forbidden(): WP_Error {
        return self::error('forbidden', 'You do not have permission for this publishing action.', 403);
    }

    private static function error(string $code, string $message, int $status = 400): WP_Error {
        return new WP_Error('cgm_sp_' . $code, $message, ['status' => $status]);
    }
}
