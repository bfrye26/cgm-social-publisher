<?php
/**
 * Emergency social recall: freeze distribution, verify remote removals and
 * prepare replacement drafts.
 *
 * @package CGM\SocialPublisher
 */

namespace CGM\SocialPublisher;

defined('ABSPATH') || exit;

final class Recall {
    private const DONE = ['deleted', 'already-gone', 'cancelled', 'resolved'];

    public static function handles(string $action): bool {
        return in_array($action, ['recall', 'dismiss_recall', 'resolve_recall', 'prepare_replacement'], true);
    }

    public static function alerts(): array {
        global $wpdb;
        if (!Rest::can('recall')) {
            return [];
        }
        $table = Store::table('posts');
        $alerts = [];
        foreach ($wpdb->get_results("SELECT post_id,recall_state FROM $table WHERE recall_state IN ('confirm','queued','running','retry','manual') ORDER BY recall_started DESC LIMIT 100", ARRAY_A) as $row) {
            $id = (int) $row['post_id'];
            if (current_user_can('edit_post', $id)) {
                $alerts[] = ['post_id' => $id, 'title' => get_the_title($id), 'state' => $row['recall_state']];
            }
        }
        return $alerts;
    }

    public static function detail(int $id, array $post): array {
        $state = $post['recall_state'] ?? 'none';
        $rows = [];
        $available = false;
        foreach (Store::deliveries($id, true) as $d) {
            $r = $d['recall_result'] ?? '';
            if (!in_array($r, self::DONE, true) && $d['state'] !== 'cancelled' && ($d['remote_id'] !== '' || $d['operation'] !== '')) {
                $available = true;
            }
            if ($state !== 'none' && ($r !== '' || $d['remote_id'] !== '')) {
                $rows[] = [
                    'platform' => $d['platform'],
                    'platforms' => $d['platforms_list'] ?? ($d['platform'] ? [$d['platform']] : []),
                    'account_id' => $d['account_id'],
                    'channel_ids' => $d['channel_ids'] ?? [$d['account_id']],
                    'state' => $r ?: $d['state'],
                    'message' => $d['recall_message'] ?? '',
                    'attempts' => (int) $d['recall_attempts'],
                    'occurrence' => (int) $d['occurrence'],
                ];
            }
        }
        return [
            'state' => $state, 'rows' => $rows,
            'can_recall' => $available && !in_array($state, ['queued', 'running', 'retry', 'manual'], true),
            'can_prepare' => in_array($state, ['complete', 'dismissed'], true) && in_array(get_post_status($id), ['future', 'publish'], true) && get_post_field('post_password', $id) === '',
        ];
    }

    public static function automatic(int $id, string $event): void {
        $s = Settings::get();
        if (empty($s['enabled']) || $s['recall_policy'] === 'disabled') {
            return;
        }
        $p = Store::post($id);
        if (!$p || !in_array($p['recall_state'], ['none', 'replacement'], true)) {
            return;
        }
        $rows = Store::deliveries($id, true);
        if (!$rows) {
            return;
        }
        $cutoff = $s['recall_policy'] === 'window' ? gmdate('Y-m-d H:i:s', time() - 3600 * $s['recall_hours']) : null;
        $found = false;
        foreach ($rows as $row) {
            if (in_array($row['recall_result'], self::DONE, true) || $row['state'] === 'cancelled') {
                continue;
            }
            if ($row['state'] === 'published' && $cutoff && $row['published_gmt'] && $row['published_gmt'] < $cutoff) {
                continue;
            }
            if (in_array($row['state'], ['published', 'pending', 'unknown', 'scheduled'], true) || in_array($row['operation'], ['publish', 'schedule'], true)) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            return;
        }
        self::start($p, $s['recall_policy'] === 'confirm' ? 'confirm' : 'queued', $cutoff, $event);
    }

    private static function start(array $p, string $state, ?string $cutoff, string $event): bool {
        global $wpdb;
        $table = Store::table('posts');
        $id = $p['post_id'];
        $actor = get_current_user_id();
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE $table SET recall_state=%s, recall_user=%d, recall_started=UTC_TIMESTAMP(),
            recall_cutoff=NULLIF(%s,''), paused=1, eligible=0, approved=0, revision=revision+1,
            due_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP() WHERE post_id=%d AND revision=%d AND recall_state=%s",
            $state, $actor, $cutoff ?? '', $id, $p['revision'], $p['recall_state']
        ));
        if (!$changed) {
            return false;
        }
        Store::log($id, $state === 'confirm' ? 'urgent' : 'warning', "Social recall $state by user $actor ($event). Distribution frozen.");
        Store::enqueue(Store::post($id));
        return true;
    }

    public static function action(\WP_Post $article, array $p, string $action): array|\WP_Error {
        global $wpdb;
        $id = $article->ID;
        $state = $p['recall_state'];
        $info = self::detail($id, $p);
        $posts = Store::table('posts');
        $deliveries = Store::table('deliveries');
        $changed = false;
        if ($action === 'recall' && $info['can_recall']) {
            $changed = self::start($p, 'queued', null, 'explicit recall of all occurrences');
        } elseif ($action === 'dismiss_recall' && $state === 'confirm') {
            $changed = $wpdb->update($posts, ['recall_state' => 'dismissed', 'revision' => $p['revision'] + 1, 'due_at' => gmdate('Y-m-d H:i:s')], ['post_id' => $id, 'revision' => $p['revision'], 'recall_state' => 'confirm']);
        } elseif ($action === 'resolve_recall' && $state === 'manual') {
            $changed = $wpdb->query($wpdb->prepare("UPDATE $posts SET recall_state='complete',revision=revision+1 WHERE post_id=%d AND revision=%d AND recall_state='manual' AND (lease_until IS NULL OR lease_until<UTC_TIMESTAMP())", $id, $p['revision']));
            if ($changed) {
                $wpdb->query($wpdb->prepare("UPDATE $deliveries SET recall_result='resolved',recall_message='Removal verified manually by editor.',state='recalled',operation='',recall_updated=UTC_TIMESTAMP() WHERE post_id=%d AND recall_result='manual'", $id));
            }
        } elseif ($action === 'prepare_replacement' && $info['can_prepare'] && Rest::can('schedule')) {
            $changed = $wpdb->query($wpdb->prepare(
                "UPDATE $posts p SET recall_state='replacement',occurrence=occurrence+1,revision=revision+1,
                approved=0,paused=0,cancelled=0,eligible=1,has_published=%d,published_gmt=NULLIF(%s,''),reason='replacement',due_at=UTC_TIMESTAMP(),
                updated_at=UTC_TIMESTAMP() WHERE post_id=%d AND revision=%d AND recall_state IN ('complete','dismissed')
                AND (lease_until IS NULL OR lease_until<UTC_TIMESTAMP()) AND NOT EXISTS (SELECT 1 FROM $deliveries d WHERE d.post_id=p.post_id
                AND d.occurrence=p.occurrence AND (d.operation<>'' OR d.state NOT IN ('published','cancelled','recalled','deleted')))",
                (int) ($article->post_status === 'publish'), $article->post_status === 'publish' ? gmdate('Y-m-d H:i:s') : '', $id, $p['revision']
            ));
        }
        if (!$changed) {
            return new \WP_Error('recall_changed', 'Refresh the article and check outstanding deliveries before continuing.', ['status' => 409]);
        }
        $post = Store::post($id);
        Store::log($id, 'info', 'Recall action ' . $action . ' by user ' . get_current_user_id() . '.');
        Store::enqueue($post);
        return ['action' => $action, 'revision' => $post['revision']];
    }

    private static function save(array $row, string $result, string $message, ?int $retry = null): void {
        global $wpdb;
        $fields = [
            'recall_result' => $result, 'recall_message' => $message,
            'recall_updated' => gmdate('Y-m-d H:i:s'), 'recall_retry' => $retry ? gmdate('Y-m-d H:i:s', time() + $retry) : null,
            'recall_attempts' => (int) $row['recall_attempts'],
        ];
        if (in_array($result, self::DONE, true)) {
            $fields += ['state' => $result === 'cancelled' ? 'cancelled' : 'recalled', 'operation' => '', 'remote_gmt' => null, 'retry_gmt' => null, 'error' => ''];
        }
        if ($wpdb->update(Store::table('deliveries'), $fields, ['id' => $row['id']]) === false) {
            throw new \RuntimeException('Recall checkpoint unavailable');
        }
        if ($result !== $row['recall_result']) {
            Store::log((int) $row['post_id'], $result === 'manual' ? 'urgent' : 'info', 'Recall ' . $row['platform'] . ' ' . $row['account_id'] . ' #' . $row['occurrence'] . ': ' . $message);
        }
    }

    private static function defer(array $row, ?\WP_Error $error = null): int {
        $data = $error ? (array) $error->get_error_data() : [];
        $status = (int) ($data['status'] ?? 0);
        if ((int) $row['recall_attempts'] >= Settings::get()['max_retries'] ||
            ($status && $status < 500 && !in_array($status, [408, 409, 425, 429], true))) {
            self::save($row, 'manual', 'Unable to verify removal. Check the social network immediately.');
            return 0;
        }
        $wait = max(5 * (2 ** min(6, (int) $row['recall_attempts'])), (int) ($data['retry_after'] ?? 0)) + wp_rand(0, 3);
        self::save($row, 'retry', 'Waiting to verify remote status again.', $wait);
        return $wait;
    }

    private static function destination(array $p, array $row, string $token, Provider $api): int {
        $id = $p['post_id'];
        if (in_array($row['recall_result'], self::DONE, true) || $row['recall_result'] === 'manual' || $row['state'] === 'cancelled') {
            return 0;
        }
        if ($row['recall_result'] === 'deleting') {
            self::save($row, 'manual', 'Deletion was interrupted. Confirm the result on the network.');
            return 0;
        }
        $wait = $row['recall_retry'] ? strtotime($row['recall_retry'] . ' UTC') - time() : 0;
        if ($wait > 0) {
            return $wait;
        }
        if ($row['state'] === 'published' && $p['recall_cutoff'] && $row['published_gmt'] && $row['published_gmt'] < $p['recall_cutoff']) {
            self::save($row, 'outside', 'Outside the automatic recall window. Use an explicit recall if needed.');
            return 0;
        }
        if (!$row['remote_id']) {
            if ($row['operation'] !== '' || in_array($row['state'], ['unknown', 'published', 'scheduled', 'pending'], true)) {
                self::save($row, 'manual', 'Missing remote ID. Check Ocoya and the network.');
            } else {
                self::save($row, 'cancelled', 'No remote post was created.');
            }
            return 0;
        }
        ++$row['recall_attempts'];
        $remote = $api->get_post_status($row['remote_id']);
        if (is_wp_error($remote)) {
            return self::defer($row, $remote);
        }
        if (!Store::current($id, $p['revision'], $token)) {
            return 1;
        }
        $expected_channels = array_values(array_unique(array_map('strval', $row['channel_ids'] ?: [$row['account_id']])));
        sort($expected_channels);
        $remote_channels = array_values(array_unique(array_map('strval', $remote['channel_ids'] ?? [])));
        sort($remote_channels);
        if ($remote_channels !== $expected_channels || $remote['id'] !== $row['remote_id']) {
            self::save($row, 'manual', 'Remote destinations do not match the saved account. Review in Ocoya.');
            return 0;
        }
        if ($remote['state'] === 'scheduled' || ($remote['state'] === 'draft' && !empty($remote['scheduled_at']))) {
            $result = $api->unschedule_post($row['remote_id']);
            if (is_wp_error($result)) {
                return self::defer($row, $result);
            }
            self::save($row, 'retry', 'Schedule cancellation requested. Verifying.', 3);
            return 3;
        }
        if ($remote['state'] === 'draft' && !empty($remote['scheduled_at_known']) && $row['operation'] !== 'publish' && $row['state'] !== 'published') {
            self::save($row, 'cancelled', 'Confirmed unscheduled draft.');
            return 0;
        }
        if ($remote['state'] !== 'published') {
            return self::defer($row);
        }
        if ($p['recall_cutoff']) {
            $date = $row['published_gmt'] ?: ($row['remote_gmt'] ?: ($row['operation'] === 'publish' ? $row['operation_gmt'] : null));
            if (!$date || $date < $p['recall_cutoff']) {
                self::save($row, 'manual', 'Publication time is outside the window or unverified. Check the network.');
                return 0;
            }
        }
        $row_platforms = $row['platforms_list'] ?: ($row['platform'] ? [$row['platform']] : []);
        $unsupported = ['tiktok', 'snapchat', 'whop', 'twitch'];
        $all_unsupported = $row_platforms !== [] && array_diff(array_map('strtolower', $row_platforms), $unsupported) === [];
        if (empty($api->get_capabilities()['delete_post']) || $all_unsupported) {
            self::save($row, 'manual', 'Remove this post in the network app. Automatic removal is unsupported.');
            return 0;
        }
        self::save($row, 'deleting', 'Requesting network deletion.');
        if (!Store::current($id, $p['revision'], $token)) {
            return 1;
        }
        $result = $api->delete_post($row['remote_id']);
        if (is_wp_error($result)) {
            $data = (array) $result->get_error_data();
            if (empty($data['ambiguous']) && ($data['status'] ?? 0) === 429) {
                return self::defer($row, $result);
            }
            self::save($row, 'manual', 'Deletion was not confirmed. Inspect the network before taking further action.');
            return 0;
        }
        $results = $result['results'] ?? [];
        $by_account = [];
        foreach ($results as $entry) {
            if (($entry['account_id'] ?? '') !== '') {
                $by_account[(string) $entry['account_id']] = $entry;
            }
        }
        $all_gone = $expected_channels !== [];
        $all_already_gone = $expected_channels !== [];
        $incomplete = [];
        foreach ($expected_channels as $ch) {
            $entry = $by_account[$ch] ?? [];
            $status = $entry['status'] ?? '';
            if (!in_array($status, ['deleted', 'already-gone'], true)) {
                $all_gone = false;
                $label = ($entry['platform'] ?? '') !== '' ? $entry['platform'] . ' (' . $ch . ')' : $ch;
                $incomplete[] = $label . ': ' . ($status !== '' ? $status : 'unconfirmed');
            } elseif ($status !== 'already-gone') {
                $all_already_gone = false;
            }
        }
        if ($all_gone) {
            $final = $all_already_gone ? 'already-gone' : 'deleted';
            self::save($row, $final, $final === 'already-gone' ? 'Network reports the post was already gone.' : 'Network confirmed removal.');
        } else {
            self::save($row, 'manual', 'Manual removal needed (' . implode('; ', $incomplete) . ').');
        }
        return 0;
    }

    public static function run(array $p, string $token, Provider $api): int {
        global $wpdb;
        $posts = Store::table('posts');
        $id = $p['post_id'];
        $retry = 0;
        $where = ['post_id' => $id, 'revision' => $p['revision'], 'lease_token' => $token];
        $wpdb->update($posts, ['recall_state' => 'running'], $where);
        $rows = Store::deliveries($id, true);
        usort($rows, static fn ($a, $b) => ($a['state'] === 'published') <=> ($b['state'] === 'published'));
        foreach ($rows as $row) {
            if (!Store::current($id, $p['revision'], $token)) {
                return 1;
            }
            $next = self::destination($p, $row, $token, $api);
            if ($next > 0) {
                $retry = $retry ? min($retry, $next) : $next;
            }
        }
        $results = array_column(Store::deliveries($id, true), 'recall_result');
        $state = $retry ? 'retry' : (in_array('manual', $results, true) ? 'manual' : 'complete');
        if ($wpdb->update($posts, ['recall_state' => $state], $where) === false) {
            return 15;
        }
        if (!$retry) {
            Store::log($id, $state === 'manual' ? 'urgent' : 'info', 'Recall review ' . $state . '. Redistribution remains frozen.');
        }
        return $retry;
    }
}