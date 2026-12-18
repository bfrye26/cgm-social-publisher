<?php
/**
 * Durable queue storage: custom tables for article intents, deliveries and
 * logs, plus Action Scheduler enqueueing, leases and reconciliation sweeps.
 *
 * @package CGM\SocialPublisher
 */

declare(strict_types=1);

namespace CGM\SocialPublisher;

defined('ABSPATH') || exit;

final class Store {
    public const SCHEMA_VERSION = '1.1.0';
    public const SCHEMA_OPTION = 'cgm_sp_db_version';
    public const GROUP = 'cgm-sp';
    private const LEASE_SECONDS = 300;

    public static function table(string $name): string {
        global $wpdb;
        return $wpdb->prefix . 'cgm_sp_' . $name;
    }

    public static function install(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $posts = self::table('posts');
        $deliveries = self::table('deliveries');
        $logs = self::table('logs');
        $charset = $wpdb->get_charset_collate();

        dbDelta("CREATE TABLE $posts (
            post_id bigint(20) unsigned NOT NULL,
            revision bigint(20) unsigned NOT NULL DEFAULT 1,
            occurrence bigint(20) unsigned NOT NULL DEFAULT 1,
            reason varchar(24) NOT NULL DEFAULT '',
            eligible tinyint(1) unsigned NOT NULL DEFAULT 0,
            has_published tinyint(1) unsigned NOT NULL DEFAULT 0,
            published_gmt datetime DEFAULT NULL,
            paused tinyint(1) unsigned NOT NULL DEFAULT 0,
            cancelled tinyint(1) unsigned NOT NULL DEFAULT 0,
            approved tinyint(1) unsigned NOT NULL DEFAULT 0,
            recall_state varchar(20) NOT NULL DEFAULT 'none',
            recall_cutoff datetime DEFAULT NULL,
            recall_started datetime DEFAULT NULL,
            recall_user bigint(20) unsigned NOT NULL DEFAULT 0,
            overrides_json longtext NULL,
            due_at datetime DEFAULT NULL,
            lease_token varchar(36) NOT NULL DEFAULT '',
            lease_until datetime DEFAULT NULL,
            queue_token varchar(36) NOT NULL DEFAULT '',
            queue_until datetime DEFAULT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (post_id),
            KEY recall_status (recall_state,recall_started),
            KEY due_at (due_at,lease_until)
        ) ENGINE=InnoDB $charset;");

        dbDelta("CREATE TABLE $deliveries (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            post_id bigint(20) unsigned NOT NULL,
            occurrence bigint(20) unsigned NOT NULL DEFAULT 1,
            account_id varbinary(191) NOT NULL,
            platform varchar(32) NOT NULL DEFAULT '',
            platforms varchar(255) NOT NULL DEFAULT '',
            channel_ids text NULL,
            brand_id varbinary(191) NOT NULL DEFAULT '',
            remote_id varbinary(191) NOT NULL DEFAULT '',
            state varchar(32) NOT NULL DEFAULT '',
            hash varchar(64) NOT NULL DEFAULT '',
            desired_hash varchar(64) NOT NULL DEFAULT '',
            applied_hash varchar(64) NOT NULL DEFAULT '',
            operation varchar(32) NOT NULL DEFAULT '',
            operation_key varchar(64) NOT NULL DEFAULT '',
            operation_target varchar(64) NOT NULL DEFAULT '',
            recall_result varchar(24) NOT NULL DEFAULT '',
            recall_message text NULL,
            recall_attempts int unsigned NOT NULL DEFAULT 0,
            recall_retry datetime DEFAULT NULL,
            recall_updated datetime DEFAULT NULL,
            operation_gmt datetime DEFAULT NULL,
            attempts int(10) unsigned NOT NULL DEFAULT 0,
            error text NULL,
            release_gmt datetime DEFAULT NULL,
            retry_gmt datetime DEFAULT NULL,
            caption text NULL,
            media_url text NULL,
            remote_gmt datetime DEFAULT NULL,
            remote_caption text NULL,
            published_gmt datetime DEFAULT NULL,
            mode varchar(24) NOT NULL DEFAULT '',
            results longtext NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY post_occurrence_account (post_id,occurrence,account_id),
            KEY state_retry (state,retry_gmt),
            KEY remote_id (remote_id),
            KEY release_gmt (release_gmt),
            KEY updated_at (updated_at,id)
        ) ENGINE=InnoDB $charset;");

        dbDelta("CREATE TABLE $logs (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            level varchar(16) NOT NULL,
            message text NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY post_created (post_id,created_at),
            KEY level_created (level,created_at),
            KEY created_at (created_at,id)
        ) ENGINE=InnoDB $charset;");

        foreach ([$posts, $deliveries, $logs] as $table) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                return;
            }
        }
        update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, false);
    }

    public static function touch(int $postId, string $reason, ?int $expectedRevision = null): int {
        return self::mutate($postId, $reason, null, $expectedRevision);
    }

    public static function overrides(int $id, array $data, string $reason = 'override', ?int $expectedRevision = null): int {
        return self::mutate($id, $reason, $data, $expectedRevision);
    }

    private static function mutate(int $id, string $reason, ?array $overrides, ?int $expectedRevision): int {
        global $wpdb;
        $post = get_post($id);
        $before = self::post($id);
        if ($id < 1 || (!$post && !$before) || ($reason === 'delete' && !$before)) {
            return 0;
        }
        // Once permanent removal has begun, edits and stale editor requests cannot revive the queue.
        if (($before['reason'] ?? '') === 'delete' && $reason !== 'delete') {
            return 0;
        }
        if ($expectedRevision !== null && $expectedRevision !== ($before['revision'] ?? 0)) {
            return 0;
        }
        $table = self::table('posts');
        $now = time();
        $due = $now;
        if ($reason === 'edit' && empty($before['paused']) && empty($before['cancelled'])) {
            $due += max(0, (int) (Settings::get()['debounce'] ?? 30));
        }
        $publish = in_array($reason, ['publish', 'publish_edit'], true);
        $automatic = $publish || $reason === 'schedule';
        $explicitEnable = is_array($overrides) && ($overrides['enabled'] ?? null) === true;
        $explicitDisable = is_array($overrides) && ($overrides['enabled'] ?? null) === false;
        $optedIn = $explicitEnable || (!$explicitDisable && (($before['overrides']['enabled'] ?? false) === true));
        $enroll = in_array($reason, ['enroll', 'schedule_manual'], true)
            || ($explicitEnable && $post && in_array($post->post_status, ['publish', 'future'], true));
        $pause = in_array($reason, ['unpublish', 'unschedule', 'delete'], true);
        $wasPublished = $publish || $reason === 'unpublish' || ($post && $post->post_status === 'publish');
        $recordsPublication = $publish || in_array($reason, ['unpublish', 'historical'], true);
        $initialEligible = $enroll || ($automatic && $optedIn && (!$wasPublished || $publish));
        $initialPaused = (int) $pause;
        $approved = (int) ($reason === 'approve');
        $preserveApproval = in_array($reason, ['sync', 'retry', 'publish'], true);
        $cancel = (int) ($reason === 'cancel');
        $json = $overrides === null ? '' : wp_json_encode($overrides);
        if ($json === false) {
            return 0;
        }

        $eligible = 'eligible';
        $paused = 'paused';
        if ($automatic && $optedIn) {
            $eligible = 'IF(has_published = 0, 1, eligible)';
            $paused = 'IF(has_published = 0, 0, paused)';
        }
        if ($enroll || $pause) {
            $eligible = $enroll ? '1' : '0';
            $paused = $pause ? '1' : '0';
        }
        if ($explicitEnable) {
            $paused = '0';
            if ($enroll) {
                $eligible = '1';
            }
        }
        if ($explicitDisable) {
            $eligible = '0';
        }
        // MySQL evaluates these assignments in order, preserving the prior first-publication marker.
        $published = $publish ? 'IF(has_published = 0, VALUES(published_gmt), published_gmt)' : 'published_gmt';
        $hasPublished = $recordsPublication ? 'GREATEST(has_published, VALUES(has_published))' : 'has_published';
        $approval = $preserveApproval ? 'approved' : 'VALUES(approved)';
        $cancellation = $cancel ? '1' : (($overrides['enabled'] ?? null) === true ? '0' : 'cancelled');
        $overrideUpdate = $overrides !== null ? 'VALUES(overrides_json)' : 'overrides_json';
        $match = $expectedRevision === null ? '1 = 1' : $wpdb->prepare('revision = %d', $expectedRevision);
        $editable = "($match AND reason <> 'delete')";
        $replace = "($match AND (reason <> 'delete' OR VALUES(reason) = 'delete'))";
        $values = "%d, LAST_INSERT_ID(1), %s, %d, NULLIF(%s, ''), %d, %d, %d, %d, %s, %s, UTC_TIMESTAMP()";
        $source = $expectedRevision > 0
            ? 'SELECT ' . $values . $wpdb->prepare(
                " FROM (SELECT 1 AS source_match FROM $table WHERE post_id = %d AND revision = %d) prior WHERE source_match = 1",
                $id,
                $expectedRevision
            )
            : "VALUES ($values)";
        $sql = "INSERT INTO $table
            (post_id, revision, reason, eligible, published_gmt, has_published, paused, approved,
             cancelled, overrides_json, due_at, updated_at)
            $source
            ON DUPLICATE KEY UPDATE
                eligible = IF($editable, $eligible, eligible),
                paused = IF($editable, $paused, paused),
                published_gmt = IF($editable, $published, published_gmt),
                has_published = IF($editable, $hasPublished, has_published),
                approved = IF($editable, $approval, approved),
                cancelled = IF($editable, $cancellation, cancelled),
                overrides_json = IF($editable, $overrideUpdate, overrides_json),
                due_at = IF($replace, VALUES(due_at), due_at),
                updated_at = IF($replace, UTC_TIMESTAMP(), updated_at),
                reason = IF($editable, VALUES(reason), reason),
                revision = IF($replace, LAST_INSERT_ID(revision + 1), revision)";
        $changed = $wpdb->query($wpdb->prepare(
            $sql,
            $id,
            $reason,
            (int) $initialEligible,
            $publish ? gmdate('Y-m-d H:i:s', $now) : '',
            (int) $wasPublished,
            $initialPaused,
            $approved,
            $cancel,
            $json,
            gmdate('Y-m-d H:i:s', $due)
        ));
        if (!$changed) {
            return 0;
        }
        $revision = (int) $wpdb->insert_id;
        $current = self::post($id);
        self::unschedule($before);
        self::enqueue($current);
        return $revision ?: (int) ($current['revision'] ?? 0);
    }

    public static function post(int $id): array {
        global $wpdb;
        $table = self::table('posts');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE post_id = %d", $id), ARRAY_A);
        if (!is_array($row)) {
            return [];
        }
        foreach (['post_id', 'revision', 'occurrence', 'eligible', 'has_published', 'paused', 'cancelled', 'approved'] as $field) {
            $row[$field] = (int) $row[$field];
        }
        $row['overrides'] = self::decode($row['overrides_json']);
        if ($row['cancelled']) {
            $row['overrides']['enabled'] = false;
        }
        return $row;
    }

    public static function redistribute(int $id, ?int $expectedRevision = null): int {
        global $wpdb;
        $post = get_post($id);
        $before = self::post($id);
        if (!$before || $before['reason'] === 'delete' || !$post || $post->post_status !== 'publish' ||
            $post->post_password !== '' || ($expectedRevision !== null && $before['revision'] !== $expectedRevision)) {
            return 0;
        }
        $posts = self::table('posts');
        $deliveries = self::table('deliveries');
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE $posts p SET p.revision = p.revision + 1, p.occurrence = p.occurrence + 1,
                 p.reason = 'redistribute', p.eligible = 1, p.paused = 0, p.cancelled = 0,
                 p.approved = 0, p.due_at = UTC_TIMESTAMP(), p.updated_at = UTC_TIMESTAMP(),
                 p.lease_token = '', p.lease_until = NULL
             WHERE p.post_id = %d AND p.revision = %d AND (p.lease_until IS NULL OR p.lease_until <= UTC_TIMESTAMP())
               AND EXISTS (SELECT 1 FROM $deliveries d WHERE d.post_id = p.post_id AND d.occurrence = p.occurrence
                           AND d.state = 'published')
               AND NOT EXISTS (SELECT 1 FROM $deliveries d WHERE d.post_id = p.post_id AND d.occurrence = p.occurrence
                               AND (d.operation <> '' OR d.state IN ('scheduled', 'pending', 'unknown', 'ambiguous')
                                    OR (d.remote_id <> '' AND d.state NOT IN ('published', 'cancelled', 'deleted'))))",
            $id,
            $before['revision']
        ));
        if (!$changed) {
            return 0;
        }
        self::unschedule($before);
        self::enqueue(self::post($id));
        return $before['revision'] + 1;
    }

    public static function invalidate(): void {
        global $wpdb;
        $posts = self::table('posts');
        $deliveries = self::table('deliveries');
        $wpdb->query("UPDATE $posts p SET revision = revision + 1, reason = 'settings', approved = 0,
            due_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
            WHERE p.reason <> 'delete' AND (p.due_at IS NOT NULL OR EXISTS (
                SELECT 1 FROM $deliveries d WHERE d.post_id = p.post_id AND d.occurrence = p.occurrence
                 AND (d.operation <> '' OR d.state NOT IN ('published', 'cancelled', 'deleted'))
            ))");
        self::sweep();
    }

    public static function deliveries(int $postId, bool $historical = false): array {
        global $wpdb;
        $deliveries = self::table('deliveries');
        $posts = self::table('posts');
        $join = $historical ? '' : "INNER JOIN $posts p ON p.post_id = d.post_id AND p.occurrence = d.occurrence";
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT d.* FROM $deliveries d $join WHERE d.post_id = %d ORDER BY d.id ASC", $postId
        ), ARRAY_A);
        return array_map([self::class, 'decodeDelivery'], $rows ?: []);
    }

    public static function put(int $postId, string $accountId, array $fields): void {
        global $wpdb;
        $occurrence = (int) ($fields['occurrence'] ?? self::post($postId)['occurrence'] ?? 0);
        if ($postId < 1 || $accountId === '' || $occurrence < 1) {
            return;
        }
        $strings = ['platform', 'platforms', 'brand_id', 'remote_id', 'state', 'hash', 'desired_hash', 'applied_hash',
            'operation', 'operation_key', 'operation_target', 'error', 'caption', 'media_url', 'remote_caption', 'mode'];
        $dates = ['operation_gmt', 'release_gmt', 'retry_gmt', 'remote_gmt', 'published_gmt'];
        $columns = ['post_id', 'occurrence', 'account_id', 'updated_at'];
        $format = ['%d', '%d', '%s', 'UTC_TIMESTAMP()'];
        $values = [$postId, $occurrence, $accountId];
        $updates = ['updated_at = UTC_TIMESTAMP()'];
        foreach (array_intersect_key($fields, array_flip(array_merge($strings, $dates, ['attempts', 'results', 'channel_ids']))) as $key => $value) {
            $columns[] = $key;
            $updates[] = "$key = VALUES($key)";
            if ($value === null && in_array($key, $dates, true)) {
                $format[] = 'NULL';
                continue;
            }
            if ($key === 'attempts') {
                $format[] = '%d';
                $values[] = max(0, (int) $value);
                continue;
            }
            $format[] = '%s';
            if ($key === 'channel_ids') {
                $values[] = wp_json_encode(array_values(array_unique(array_filter(array_map('strval', (array) $value))))) ?: '[]';
            } else {
                $values[] = $key === 'results' ? (wp_json_encode($value) ?: '[]') : (string) $value;
            }
        }
        $table = self::table('deliveries');
        $sql = "INSERT INTO $table (" . implode(', ', $columns) . ') VALUES (' . implode(', ', $format) .
            ') ON DUPLICATE KEY UPDATE ' . implode(', ', $updates);
        if ($wpdb->query($wpdb->prepare($sql, $values)) === false) {
            throw new \RuntimeException('A delivery checkpoint could not be saved.');
        }
    }

    public static function log(int $id, string $level, string $message): void {
        global $wpdb;
        $message = preg_replace('/\b(Bearer\s+)[^\s,]+/i', '$1[redacted]', $message) ?? '';
        $message = preg_replace('/\b(api[_ -]?key|access[_ -]?token|authorization|password)\s*[:=]\s*[^\s,&]+/i',
            '$1=[redacted]', $message) ?? '';
        $level = substr(sanitize_key($level), 0, 16);
        $message = sanitize_text_field($message);
        $saved = $wpdb->insert(self::table('logs'), [
            'post_id' => $id,
            'level' => $level,
            'message' => $message,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ], ['%d', '%s', '%s', '%s']);
        if ($saved) {
            do_action('cgm_sp_logged', $id, $level, $message);
        }
    }

    public static function lease(int $id, int $revision): string {
        global $wpdb;
        $table = self::table('posts');
        $token = wp_generate_uuid4();
        $claimed = $wpdb->query($wpdb->prepare(
            "UPDATE $table SET lease_token = %s, lease_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL %d SECOND)
             WHERE post_id = %d AND revision = %d AND due_at <= UTC_TIMESTAMP()
               AND (lease_until IS NULL OR lease_until <= UTC_TIMESTAMP())",
            $token,
            self::LEASE_SECONDS,
            $id,
            $revision
        ));
        return $claimed === 1 ? $token : '';
    }

    public static function current(int $id, int $revision, string $token): bool {
        global $wpdb;
        if ($token === '') {
            return false;
        }
        $table = self::table('posts');
        $extended = $wpdb->query($wpdb->prepare(
            "UPDATE $table SET lease_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL %d SECOND)
             WHERE post_id = %d AND revision = %d AND lease_token = %s
               AND lease_until > UTC_TIMESTAMP() AND lease_until < DATE_ADD(UTC_TIMESTAMP(), INTERVAL 120 SECOND)",
            self::LEASE_SECONDS,
            $id,
            $revision,
            $token
        ));
        return $extended === 1 || (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM $table WHERE post_id = %d AND revision = %d AND lease_token = %s AND lease_until > UTC_TIMESTAMP()",
            $id,
            $revision,
            $token
        ));
    }

    public static function finish(int $id, int $revision, string $token, int $retrySeconds = 0): void {
        global $wpdb;
        if ($token === '') {
            return;
        }
        $table = self::table('posts');
        $due = $retrySeconds > 0 ? gmdate('Y-m-d H:i:s', time() + $retrySeconds) : '';
        $released = $wpdb->query($wpdb->prepare(
            "UPDATE $table SET due_at = IF(revision = %d, NULLIF(%s, ''), due_at), lease_token = '', lease_until = NULL
             WHERE post_id = %d AND lease_token = %s AND lease_until > UTC_TIMESTAMP()",
            $revision,
            $due,
            $id,
            $token
        ));
        if ($released === 1) {
            self::enqueue(self::post($id));
        }
    }

    public static function purge(int $id, int $revision, string $token = ''): bool {
        global $wpdb;
        $table = self::table('posts');
        if ($wpdb->query('START TRANSACTION') === false) {
            return false;
        }
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT reason, revision, lease_token, (lease_until > UTC_TIMESTAMP()) AS leased
             FROM $table WHERE post_id = %d FOR UPDATE", $id
        ), ARRAY_A);
        $nativePost = $wpdb->get_var($wpdb->prepare("SELECT ID FROM $wpdb->posts WHERE ID = %d", $id));
        $leaseMatches = !empty($row['leased']) ? $token !== '' && hash_equals($row['lease_token'], $token) : $token === '';
        if (!$row || $row['reason'] !== 'delete' || (int) $row['revision'] !== $revision || !$leaseMatches || $nativePost || $wpdb->last_error) {
            $wpdb->query('ROLLBACK');
            return false;
        }
        foreach (['deliveries', 'logs', 'posts'] as $name) {
            if ($wpdb->delete(self::table($name), ['post_id' => $id], ['%d']) === false) {
                $wpdb->query('ROLLBACK');
                return false;
            }
        }
        return $wpdb->query('COMMIT') !== false;
    }

    public static function queueSweep(): void {
        if (self::actionSchedulerReady() && function_exists('as_has_scheduled_action') &&
            function_exists('as_schedule_recurring_action') && !as_has_scheduled_action('cgm_sp_sweep', [], self::GROUP)) {
            as_schedule_recurring_action(time() + 60, 60, 'cgm_sp_sweep', [], self::GROUP, true);
        }
    }

    public static function sweep(): void {
        global $wpdb;
        if (!self::actionSchedulerReady()) {
            return;
        }
        $settings = Settings::get();
        $batchSize = max(1, min(100, (int) ($settings['batch_size'] ?? 20)));
        $table = self::table('posts');
        $rows = $wpdb->get_results($wpdb->prepare("SELECT post_id, revision, due_at, recall_state FROM $table
            WHERE due_at <= UTC_TIMESTAMP() AND (lease_until IS NULL OR lease_until <= UTC_TIMESTAMP())
            ORDER BY due_at, post_id LIMIT %d", $batchSize), ARRAY_A);
        foreach ($rows ?: [] as $row) {
            self::enqueue($row);
        }
        $logs = self::table('logs');
        $retention = max(1, min(365, (int) ($settings['retention'] ?? 30)));
        $wpdb->query($wpdb->prepare(
            "DELETE FROM $logs WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY)
             ORDER BY created_at LIMIT 500", $retention
        ));
    }

    private static function actionSchedulerReady(): bool {
        return did_action('action_scheduler_init') > 0 && function_exists('as_schedule_single_action');
    }

    private static function actionArgs(array $row): array {
        return [(int) $row['post_id'], (int) $row['revision'], strtotime($row['due_at'] . ' UTC')];
    }

    public static function enqueue(array $row): void {
        global $wpdb;
        if (empty($row['due_at']) || !self::actionSchedulerReady()) {
            return;
        }
        $args = self::actionArgs($row);
        if (self::actionExists($args)) {
            return;
        }
        $token = wp_generate_uuid4();
        $table = self::table('posts');
        // Older Action Scheduler releases match unique actions by hook and group only.
        $locked = $wpdb->query($wpdb->prepare(
            "UPDATE $table SET queue_token = %s, queue_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 SECOND)
             WHERE post_id = %d AND revision = %d AND due_at = %s
               AND (queue_until IS NULL OR queue_until <= UTC_TIMESTAMP())",
            $token,
            $args[0],
            $args[1],
            $row['due_at']
        ));
        if ($locked !== 1) {
            return;
        }
        try {
            if (!self::actionExists($args)) {
                $priority = in_array($row['recall_state'] ?? '', ['queued','running','retry'], true) ? 0 : 10;
                as_schedule_single_action($args[2], 'cgm_sp_sync', $args, self::GROUP, false, $priority);
            }
        } finally {
            $wpdb->query($wpdb->prepare(
                "UPDATE $table SET queue_token = '', queue_until = NULL WHERE post_id = %d AND queue_token = %s",
                $args[0],
                $token
            ));
        }
    }

    private static function actionExists(array $args): bool {
        if (function_exists('as_has_scheduled_action')) {
            return as_has_scheduled_action('cgm_sp_sync', $args, self::GROUP);
        }
        return function_exists('as_next_scheduled_action') && as_next_scheduled_action('cgm_sp_sync', $args, self::GROUP) !== false;
    }

    private static function unschedule(array $row): void {
        if (!empty($row['due_at']) && self::actionSchedulerReady() && function_exists('as_unschedule_action')) {
            as_unschedule_action('cgm_sp_sync', self::actionArgs($row), self::GROUP);
        }
    }

    public static function queryDeliveries(array $filters, int $limit = 100, int $offset = 0): array {
        return self::queryRows('deliveries', $filters, $limit, $offset);
    }

    public static function queryLogs(array $filters, int $limit = 100, int $offset = 0): array {
        return self::queryRows('logs', $filters, $limit, $offset);
    }

    public static function queryDeliveryCounts(array $filters = []): array {
        global $wpdb;
        [$from, $params] = self::filterQuery('deliveries', $filters);
        $rows = $wpdb->get_results(self::prepare("SELECT r.state, COUNT(*) AS total $from GROUP BY r.state", $params), ARRAY_A);
        $counts = [];
        foreach ($rows ?: [] as $row) {
            $counts[$row['state']] = (int) $row['total'];
        }
        return $counts;
    }

    public static function postScopeSql(array $scope, string $alias = 'p'): array {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z_0-9]*$/D', $alias)) {
            return ['0 = 1', []];
        }
        $clauses = [];
        $args = [];
        foreach ($scope as $type => $rule) {
            if (!is_string($type) || !is_array($rule)) {
                continue;
            }
            $typeClauses = ["$alias.post_type = %s"];
            $args[] = $type;
            if (!empty($rule['author_id'])) {
                $typeClauses[] = "$alias.post_author = %d";
                $args[] = (int) $rule['author_id'];
            }
            foreach (['include_statuses' => 'IN', 'exclude_statuses' => 'NOT IN'] as $key => $operator) {
                $statuses = array_values(array_filter((array) ($rule[$key] ?? []), 'is_string'));
                if ($statuses) {
                    $typeClauses[] = "$alias.post_status $operator (" . self::placeholders(count($statuses)) . ')';
                    array_push($args, ...$statuses);
                } elseif ($key === 'include_statuses' && array_key_exists($key, $rule)) {
                    $typeClauses[] = '0 = 1';
                }
            }
            $others = array_values(array_filter((array) ($rule['others_exclude_statuses'] ?? []), 'is_string'));
            if ($others) {
                $typeClauses[] = "($alias.post_author = %d OR $alias.post_status NOT IN (" . self::placeholders(count($others)) . '))';
                $args[] = (int) ($rule['user_id'] ?? 0);
                array_push($args, ...$others);
            }
            $clauses[] = '(' . implode(' AND ', $typeClauses) . ')';
        }
        return [$clauses ? '(' . implode(' OR ', $clauses) . ')' : '0 = 1', $args];
    }

    private static function queryRows(string $type, array $filters, int $limit, int $offset): array {
        global $wpdb;
        [$from, $params] = self::filterQuery($type, $filters);
        $total = (int) $wpdb->get_var(self::prepare("SELECT COUNT(*) $from", $params));
        if (!$total || $limit < 1 || $offset >= $total) {
            return ['items' => [], 'total' => $total];
        }
        $dateField = $type === 'logs' ? 'created_at' : 'updated_at';
        $sql = "SELECT r.*, p.post_title $from ORDER BY r.$dateField DESC, r.id DESC LIMIT %d OFFSET %d";
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge($params, [min(250, $limit), max(0, $offset)])), ARRAY_A);
        $rows = $rows ?: [];
        if ($type === 'deliveries') {
            $rows = array_map([self::class, 'decodeDelivery'], $rows);
        } else {
            foreach ($rows as &$row) {
                $row['id'] = (int) $row['id'];
                $row['post_id'] = (int) $row['post_id'];
            }
            unset($row);
        }
        return ['items' => $rows, 'total' => $total];
    }

    private static function filterQuery(string $type, array $filters): array {
        global $wpdb;
        $table = self::table($type);
        $clauses = [];
        $params = [];
        $postId = (int) ($filters['post_id'] ?? 0);
        if ($postId > 0) {
            $clauses[] = 'r.post_id = %d';
            $params[] = $postId;
        }
        if (array_key_exists('post_scope', $filters)) {
            [$scope, $paramsScope] = self::postScopeSql((array) $filters['post_scope']);
            $clauses[] = $scope;
            array_push($params, ...$paramsScope);
        }
        $fields = $type === 'logs' ? ['level'] : ['state', 'platform', 'account_id', 'mode', 'brand_id'];
        foreach ($fields as $field) {
            $value = $filters[$field] ?? '';
            if (is_string($value) && $value !== '') {
                if ($type === 'deliveries' && $field === 'platform') {
                    $clauses[] = '(r.platform = %s OR FIND_IN_SET(%s, r.platforms) > 0)';
                    array_push($params, $value, $value);
                } elseif ($type === 'deliveries' && $field === 'account_id') {
                    $clauses[] = '(r.account_id = %s OR r.channel_ids LIKE %s)';
                    array_push($params, $value, '%"' . $wpdb->esc_like($value) . '"%');
                } else {
                    $clauses[] = "r.$field = %s";
                    $params[] = $value;
                }
            }
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $targets = $type === 'logs' ? ['r.message', 'r.level', 'p.post_title'] :
                ['r.account_id', 'r.remote_id', 'r.brand_id', 'r.state', 'r.platform', 'r.platforms', 'r.channel_ids', 'r.caption', 'r.error', 'p.post_title'];
            $clauses[] = '(' . implode(' LIKE %s OR ', $targets) . ' LIKE %s)';
            array_push($params, ...array_fill(0, count($targets), '%' . $wpdb->esc_like($search) . '%'));
        }
        if ($type === 'deliveries') {
            foreach (['from' => '>=', 'to' => '<'] as $key => $operator) {
                $date = $filters[$key] ?? '';
                if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
                    continue;
                }
                $time = strtotime($date . ' UTC');
                if ($time !== false) {
                    $clauses[] = "COALESCE(r.release_gmt, r.published_gmt) $operator %s";
                    $params[] = gmdate('Y-m-d H:i:s', $time + ($key === 'to' ? 86400 : 0));
                }
            }
        }
        $from = "FROM $table r LEFT JOIN $wpdb->posts p ON p.ID = r.post_id";
        return [$clauses ? $from . ' WHERE ' . implode(' AND ', $clauses) : $from, $params];
    }

    private static function placeholders(int $count): string {
        return implode(', ', array_fill(0, $count, '%s'));
    }

    private static function prepare(string $sql, array $params): string {
        global $wpdb;
        return $params ? $wpdb->prepare($sql, $params) : $sql;
    }

    private static function decode(?string $json): array {
        $value = json_decode($json ?? '', true);
        return is_array($value) ? $value : [];
    }

    public static function summaries(array $postIds): array {
        global $wpdb;
        $ids = array_values(array_unique(array_filter(array_map('intval', $postIds), static fn(int $id): bool => $id > 0)));
        if (!$ids) {
            return [];
        }
        $posts = self::table('posts');
        $deliveries = self::table('deliveries');
        $in = implode(', ', array_fill(0, count($ids), '%d'));

        $postRows = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, occurrence, eligible, paused, cancelled, overrides_json FROM $posts WHERE post_id IN ($in)",
            $ids
        ), ARRAY_A) ?: [];

        $deliveryRows = $wpdb->get_results($wpdb->prepare(
            "SELECT d.post_id, d.state, d.platform, d.platforms, d.channel_ids
             FROM $deliveries d
             INNER JOIN $posts p ON p.post_id = d.post_id AND p.occurrence = d.occurrence
             WHERE d.post_id IN ($in)",
            $ids
        ), ARRAY_A) ?: [];

        $postMap = [];
        foreach ($postRows as $row) {
            $postMap[(int) $row['post_id']] = $row;
        }

        $grouped = [];
        foreach ($deliveryRows as $row) {
            $grouped[(int) $row['post_id']][] = $row;
        }

        $priority = [
            'failed' => 1,
            'conflict' => 2,
            'ambiguous' => 3,
            'unknown' => 4,
            'awaiting_approval' => 5,
            'pending' => 6,
            'queued' => 7,
            'scheduled' => 8,
            'draft' => 9,
            'published' => 10,
            'recalled' => 11,
            'cancelled' => 12,
            'deleted' => 13,
        ];

        $result = [];
        foreach ($ids as $id) {
            $postRow = $postMap[$id] ?? null;
            $overrides = $postRow ? self::decode($postRow['overrides_json'] ?? null) : [];
            $cancelled = $postRow && !empty($postRow['cancelled']);
            $optedIn = $postRow && !$cancelled && (($overrides['enabled'] ?? false) === true);

            $rows = $grouped[$id] ?? [];
            $platforms = [];
            $channelSet = [];
            $legacyCount = 0;
            $bestState = '';
            $bestRank = PHP_INT_MAX;

            foreach ($rows as $d) {
                $pRaw = (string) ($d['platforms'] ?? '');
                if ($pRaw !== '') {
                    foreach (array_filter(array_map('trim', explode(',', $pRaw))) as $p) {
                        $platforms[$p] = $p;
                    }
                } elseif (($d['platform'] ?? '') !== '') {
                    $p = (string) $d['platform'];
                    $platforms[$p] = $p;
                }

                $channels = self::decode($d['channel_ids'] ?? null);
                $channels = $channels ? array_values(array_unique(array_filter(array_map('strval', $channels)))) : [];
                if ($channels) {
                    foreach ($channels as $ch) {
                        $channelSet[$ch] = true;
                    }
                } else {
                    $legacyCount++;
                }

                $dState = (string) ($d['state'] ?? '');
                $normalized = $dState !== '' ? $dState : 'queued';
                $rank = $priority[$normalized] ?? 50;
                if ($rank < $bestRank) {
                    $bestRank = $rank;
                    $bestState = $normalized;
                }
            }

            if ($bestState === '') {
                if ($cancelled) {
                    $bestState = 'cancelled';
                } elseif (!$optedIn) {
                    $bestState = 'off';
                } elseif (!empty($postRow['paused'])) {
                    $bestState = 'paused';
                } else {
                    $bestState = 'queued';
                }
            }

            $result[$id] = [
                'opted_in' => $optedIn,
                'state' => $bestState,
                'platforms' => array_values($platforms),
                'count' => count($channelSet) + $legacyCount,
            ];
        }

        return $result;
    }

    private static function decodeDelivery(array $row): array {
        foreach (['id', 'post_id', 'occurrence', 'attempts'] as $field) {
            $row[$field] = (int) $row[$field];
        }
        $row['results'] = self::decode($row['results']);
        $channels = self::decode($row['channel_ids'] ?? null);
        $row['channel_ids'] = $channels
            ? array_values(array_unique(array_filter(array_map('strval', $channels))))
            : (($row['account_id'] ?? '') !== '' && !str_starts_with((string) $row['account_id'], 'bundle:') ? [(string) $row['account_id']] : []);
        $platformsRaw = (string) ($row['platforms'] ?? '');
        $row['platforms_list'] = $platformsRaw !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $platformsRaw))))
            : (($row['platform'] ?? '') !== '' ? [(string) $row['platform']] : []);
        return $row;
    }
}
