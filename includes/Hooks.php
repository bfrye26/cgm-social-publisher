<?php
/**
 * WordPress change detection: status transitions, saves, term and metadata
 * edits, deletions and CGM Nexus subject changes feed the durable queue.
 *
 * @package CGM\SocialPublisher
 */

declare(strict_types=1);

namespace CGM\SocialPublisher;

defined('ABSPATH') || exit;

final class Hooks {
    private static array $pending = [];
    private static array $deleting = [];
    private static ?array $watchedMetaKeys = null;

    public static function boot(): void {
        add_action('transition_post_status', [self::class, 'transition'], 10, 3);
        add_action('wp_after_insert_post', [self::class, 'saved'], 10, 4);
        add_action('rest_api_init', [self::class, 'registerRestHooks']);
        add_action('shutdown', [self::class, 'finishSaves']);

        add_action('set_object_terms', [self::class, 'termsChanged'], 10, 6);
        add_action('deleted_term_relationships', [self::class, 'relationshipRemoved']);
        add_action('cgm_game_linker_relationships_updated', [self::class, 'legacyRelationshipsUpdated']);
        add_action('cgm_nexus_associations_changed', [self::class, 'subjectsChanged'], 10, 2);
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
            add_action($hook, [self::class, 'metadataChanged'], 10, 3);
        }
        add_action('before_delete_post', [self::class, 'beforeDelete'], 10, 2);

        foreach (['cgm_sp_config', 'cgm_sp_accounts'] as $option) {
            add_action('add_option_' . $option, [Store::class, 'invalidate'], 10, 0);
            add_action('update_option_' . $option, [Store::class, 'invalidate'], 10, 0);
            add_action('delete_option_' . $option, [Store::class, 'invalidate'], 10, 0);
        }
        foreach (['add_option_cgm_sp_config', 'update_option_cgm_sp_config', 'delete_option_cgm_sp_config'] as $hook) {
            add_action($hook, [self::class, 'clearWatchedMetaKeys'], 5, 0);
        }
    }

    public static function clearWatchedMetaKeys(): void {
        self::$watchedMetaKeys = null;
    }

    private static function isOptedIn(int $id, ?array $record = null): bool {
        return (($record ?? Store::post($id))['overrides']['enabled'] ?? false) === true;
    }

    public static function registerRestHooks(): void {
        foreach (get_post_types(['show_in_rest' => true]) as $type) {
            add_action('rest_after_insert_' . $type, [self::class, 'restSaved'], 10, 1);
        }
    }

    public static function transition(string $new, string $old, \WP_Post $post): void {
        if ($new === $old || !self::supported($post)) {
            return;
        }
        $reason = self::transitionReason($new, $old);
        if ($reason === '') {
            return;
        }
        $id = (int) $post->ID;
        $record = Store::post($id);
        if ($reason === 'unpublish' || $reason === 'unschedule') {
            if (!$record) {
                return;
            }
            Store::touch($id, $reason);
            if (class_exists(Recall::class)) Recall::automatic($id, $old . ' to ' . $new);
            self::$pending[$id] = ['status' => $new, 'reason' => ''];
            return;
        }
        if (!self::isOptedIn($id, $record)) {
            return;
        }
        // REST changes media, terms and custom fields after the core status transition.
        self::$pending[$id] = ['status' => $new, 'reason' => $reason];
    }

    private static function transitionReason(string $new, string $old): string {
        if ($new === 'publish') {
            return empty(Settings::get()['enabled']) ? 'historical' : 'publish';
        }
        if ($old === 'publish') {
            return 'unpublish';
        }
        if ($new === 'future') {
            return !empty(Settings::get()['enabled']) ? 'schedule' : '';
        }
        if ($old === 'future' || $new === 'trash') {
            return 'unschedule';
        }
        return '';
    }

    public static function restSaved(\WP_Post $post): void {
        $id = (int) $post->ID;
        if (!isset(self::$pending[$id]) && self::supported($post) && Store::post($id)) {
            // Core will also emit wp_after_insert_post. Keep a fallback for custom controllers.
            self::$pending[$id] = ['status' => $post->post_status, 'reason' => 'edit'];
        }
    }

    public static function saved(int $id, \WP_Post $post, bool $update, ?\WP_Post $before): void {
        $pending = self::$pending[$id] ?? null;
        unset(self::$pending[$id]);
        if (!self::supported($post)) {
            return;
        }
        $record = Store::post($id);
        if (!$record) {
            return;
        }
        $status = $post->post_status;
        if ($before && $before->post_password === '' && $post->post_password !== '' &&
            in_array($before->post_status, ['publish', 'future'], true) && class_exists(Recall::class)) {
            Store::touch($id, 'unpublish');
            Recall::automatic($id, 'password protection');
            return;
        }
        if ($pending && $pending['status'] === $status && $pending['reason'] !== 'edit') {
            if ($pending['reason'] !== '' && self::isOptedIn($id, $record)) {
                $reason = $pending['reason'] === 'publish' && self::contentChanged($post, $before)
                    ? 'publish_edit' : $pending['reason'];
                Store::touch($id, $reason);
            }
            return;
        }
        $old = $before->post_status ?? ($update ? $status : 'new');
        if ($old !== $status) {
            $reason = self::transitionReason($status, $old);
            if ($reason !== '') {
                if ($reason === 'unpublish' || $reason === 'unschedule') {
                    Store::touch($id, $reason);
                    if (class_exists(Recall::class)) {
                        Recall::automatic($id, $old . ' to ' . $status);
                    }
                    return;
                }
                if (self::isOptedIn($id, $record)) {
                    if ($reason === 'publish' && self::contentChanged($post, $before)) {
                        $reason = 'publish_edit';
                    }
                    Store::touch($id, $reason);
                }
                return;
            }
        }
        self::edit($post, true);
    }

    public static function finishSaves(): void {
        foreach (self::$pending as $id => $pending) {
            if ($pending['reason'] === '') {
                continue;
            }
            $post = get_post($id);
            if (!$post || $post->post_status !== $pending['status'] || !self::supported($post)) {
                continue;
            }
            if ($pending['reason'] === 'edit') {
                self::edit($post, true);
            } elseif (self::isOptedIn($id)) {
                Store::touch($id, $pending['reason']);
            }
        }
        self::$pending = [];
    }

    public static function termsChanged(int $id, $terms, array $new, string $taxonomy, bool $append, array $old): void {
        if ((!$append && !array_diff($old, $new) && !array_diff($new, $old)) || ($append && !$new)) {
            return;
        }
        self::relationshipRemoved($id);
    }

    public static function relationshipRemoved(int $id): void {
        self::relatedContentChanged($id);
    }

    /** Relationship Suite's hook. CGM Nexus also fires it, after cgm_nexus_associations_changed, so skip it there. */
    public static function legacyRelationshipsUpdated(int $id): void {
        if (defined('CGM_NEXUS_VERSION')) {
            return;
        }
        self::relatedContentChanged($id);
    }

    /** CGM Nexus reclassified an article: drop cached subjects and re-plan its captions. */
    public static function subjectsChanged(int $id, array $event = []): void {
        Nexus::flush($id);
        self::relatedContentChanged($id);
    }

    public static function metadataChanged($metaId, int $id, string $key): void {
        if (isset(self::$deleting[$id])) {
            return;
        }
        if (self::$watchedMetaKeys === null) {
            $keys = array_merge(['_thumbnail_id'], Engine::metadataKeys());
            $fields = (array) (Settings::get()['fields'] ?? []);
            array_walk_recursive($fields, static function ($value) use (&$keys): void {
                if (is_string($value) && $value !== '') {
                    $keys[] = preg_replace('/^(meta|acf|cgmrs|nexus):/', '', $value);
                }
            });
            self::$watchedMetaKeys = array_values(array_unique($keys));
        }
        if (in_array($key, self::$watchedMetaKeys, true)) {
            self::relatedContentChanged($id);
        }
    }

    private static function relatedContentChanged(int $id): void {
        if (isset(self::$pending[$id])) {
            if (self::$pending[$id]['reason'] === 'publish') {
                self::$pending[$id]['reason'] = 'publish_edit';
            }
            return;
        }
        self::edit(get_post($id));
    }

    private static function contentChanged(\WP_Post $after, ?\WP_Post $before): bool {
        if (!$before) {
            return false;
        }
        foreach (['post_title', 'post_excerpt', 'post_content', 'post_name', 'post_password', 'post_author',
            'post_type', 'post_parent'] as $field) {
            if ($before->$field !== $after->$field) {
                return true;
            }
        }
        return false;
    }

    private static function edit(?\WP_Post $post, bool $track = false): void {
        if (!$post || !self::supported($post)) {
            return;
        }
        $id = (int) $post->ID;
        $tracked = Store::post($id);
        if ($tracked && (self::isOptedIn($id, $tracked) || !empty(Store::deliveries($id)))) {
            Store::touch($id, 'edit');
        }
    }

    private static function supported(\WP_Post $post): bool {
        $id = (int) $post->ID;
        if (isset(self::$deleting[$id]) || $post->post_type === 'revision' || $post->post_status === 'auto-draft' ||
            (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) {
            return false;
        }
        return in_array($post->post_type, (array) Settings::get()['post_types'], true) || (bool) Store::post($id);
    }

    public static function beforeDelete(int $id, \WP_Post $post): void {
        if ($post->post_type === 'revision') {
            return;
        }
        self::$deleting[$id] = true;
        unset(self::$pending[$id]);
        if (!Store::post($id)) {
            return;
        }
        Store::touch($id, 'delete');
        if (class_exists(Recall::class) && $post->post_status === 'publish') {
            Recall::automatic($id, 'permanent deletion');
        }
    }
}
