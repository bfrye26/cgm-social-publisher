<?php
/**
 * Queue worker: reconcile one WordPress article and its current distribution
 * occurrence against Ocoya, with leases, retries and verified release checks.
 *
 * @package CGM\SocialPublisher
 */

namespace CGM\SocialPublisher;

defined('ABSPATH') || exit;

final class Worker {
    private const HOUR = 3600;
    private const DAY = 86400;

    private array $record;
    private array $settings;
    private Provider $provider;
    private string $plan_error = '';

    private function __construct(
        private int $post_id,
        private int $revision,
        private string $token
    ) {
        $this->record = Store::post($post_id);
        $this->settings = Settings::get();
        $this->provider = Settings::provider();
    }

    public static function run(int $post_id, int $revision): void {
        $token = Store::lease($post_id, $revision);
        if ($token === '') {
            return;
        }

        $retry = 0;
        try {
            $worker = new self($post_id, $revision, $token);
            $retry = $worker->reconcile();
        } catch (\Throwable $exception) {
            Store::log($post_id, 'error', 'Distribution stopped unexpectedly. Recorded operations will be checked on retry.');
            $retry = 60;
        } finally {
            Store::finish($post_id, $revision, $token, $retry);
        }
    }

    private function reconcile(): int {
        if (in_array($this->record['recall_state'] ?? '', ['queued', 'running', 'retry'], true)) {
            return Recall::run($this->record, $this->token, $this->provider);
        }
        $article = $this->article();
        $reason = $this->record['reason'] ?? '';
        $deliveries = [];
        foreach (Store::deliveries($this->post_id) as $delivery) {
            $deliveries[$delivery['account_id']] = $delivery;
        }

        $items = [];
        if ($this->can_prepare($article, $this->record)) {
            $plan = Engine::plan($this->post_id, $this->record['overrides'] ?? []);
            $this->plan_error = $plan['error'] ?? '';
            if ($this->plan_error && !$deliveries) {
                Store::log($this->post_id, 'warning', $this->plan_error);
            }
            foreach ($plan['items'] as $item) {
                $items[$item['account_id']] = $item;
            }
        }

        $retry = 0;
        $withdrawn = array_diff_key($deliveries, $items);
        foreach (array_merge(array_keys($withdrawn), array_keys($items)) as $account_id) {
            if (!$this->current()) {
                return 0;
            }
            $delivery = $deliveries[$account_id] ?? ['account_id' => (string) $account_id];
            $next = $this->destination($delivery, $items[$account_id] ?? null, $article);
            if ($next > 0) {
                $retry = $retry > 0 ? min($retry, $next) : $next;
            }
        }

        if ($reason === 'delete' && ($this->record['recall_state'] ?? 'none') === 'none' && $retry === 0 && $this->current()) {
            foreach (Store::deliveries($this->post_id) as $delivery) {
                if (!in_array($delivery['state'], ['cancelled', 'published'], true)) {
                    return 0; // Retain the information needed to investigate uncertain remote work.
                }
            }
            if (!Store::purge($this->post_id, $this->revision, $this->token)) {
                return 30;
            }
        }
        return $retry;
    }

    private function current(): bool {
        return Store::current($this->post_id, $this->revision, $this->token);
    }

    private function article(): ?\WP_Post {
        wp_cache_delete($this->post_id, 'posts');
        return get_post($this->post_id);
    }

    private function can_prepare(?\WP_Post $article, array $record): bool {
        if (!in_array($record['recall_state'] ?? 'none', ['none', 'replacement'], true)) {
            return false;
        }
        if (!$article || $article->post_password !== '' || empty($this->settings['enabled']) ||
            !in_array($article->post_type, $this->settings['post_types'], true) ||
            !empty($record['paused']) || !empty($record['cancelled']) ||
            ($record['overrides']['enabled'] ?? false) !== true ||
            in_array($record['reason'] ?? '', ['delete', 'unpublish', 'unschedule', 'cancel'], true)) {
            return false;
        }
        if (in_array($article->post_status, ['publish', 'future'], true)) {
            return !empty($record['eligible']);
        }
        return !empty($this->settings['drafts']) && empty($record['published_gmt']) &&
            empty($record['has_published']) && in_array($article->post_status, ['draft', 'pending'], true);
    }

    private function destination(array $row, ?array $item, ?\WP_Post $article): int {
        $state = $row['state'] ?? '';
        if (in_array($state, ['published', 'recalled'], true) || !empty($row['recall_result']) || (!$item && $state === 'cancelled')) {
            return 0;
        }

        $remote_id = $row['remote_id'] ?? '';
        $operation = $row['operation'] ?? '';
        $old_brand = $item && $remote_id && $item['brand_id'] !== $row['brand_id'];
        $changed_intent = false;
        if ($item && !$old_brand) {
            $desired_hash = $this->content_hash($item);
            $changed_intent = $desired_hash !== ($row['desired_hash'] ?? '') ||
                $item['release_gmt'] !== ($row['release_gmt'] ?? null) || $item['mode'] !== ($row['mode'] ?? '');
            $row = $this->write($row, [
                'brand_id' => $item['brand_id'],
                'platform' => $item['platform'],
                'platforms' => implode(',', $item['platforms'] ?? [$item['platform']]),
                'channel_ids' => $item['account_ids'] ?? [$item['account_id']],
                'desired_hash' => $desired_hash,
                'caption' => $item['text'],
                'media_url' => $item['media_url'],
                'release_gmt' => $item['release_gmt'],
                'mode' => $item['mode'],
            ]);
        }

        $explicit_retry = ($this->record['reason'] ?? '') === 'retry' &&
            !str_starts_with($row['operation_key'] ?? '', $this->revision . ':');
        $waiting_on_verification = str_contains($row['operation_key'] ?? '', ':verify-');
        $backoff_elapsed = self::timestamp($row['retry_gmt'] ?? null) <= time();
        if (($explicit_retry && ($backoff_elapsed || $waiting_on_verification)) ||
            ($changed_intent && !empty($row['attempts']) && ($backoff_elapsed || $waiting_on_verification))) {
            $row = $this->write($row, ['attempts' => 0, 'retry_gmt' => null, 'operation_key' => $this->revision . ':retry']);
        }
        $wait = self::timestamp($row['retry_gmt'] ?? null) - time();
        $ignore_verification_wait = $waiting_on_verification && (!$item || $old_brand || !empty($item['validation']) ||
            (($article->post_status ?? '') === 'publish' && str_ends_with($row['operation_key'] ?? '', ':verify-publication')));
        if ($wait > 0 && !$ignore_verification_wait) {
            return $wait;
        }
        if ($old_brand) {
            // The old brand owns the remote object.
            return $this->withdraw($row, 'This channel moved to a different Ocoya brand. Review the existing remote post before redistributing.');
        }

        if (!$remote_id) {
            if ($operation === 'create') {
                return $this->hold($row, 'unknown', 'Ocoya did not confirm the draft ID. Check Ocoya before redistributing.');
            }
            if (!$item) {
                return $this->hold($row, 'cancelled', '');
            }
            if (!empty($item['validation'])) {
                return $this->hold($row, 'blocked', $item['validation']);
            }
            return $this->mutate($row, 'create', $row['desired_hash'], $item);
        }

        if (!$item) {
            return $this->withdraw($row, $this->plan_error);
        }
        if ($this->request_held($row, 'inspect')) {
            return 0;
        }
        $remote = $this->provider->get_post_status($remote_id);
        if (is_wp_error($remote)) {
            return $this->request_error($row, $remote, 'inspect');
        }
        $row = $this->read_succeeded($row, 'inspect');
        if ($remote['state'] === 'published') {
            return $this->published($row, $remote);
        }
        if ($remote['state'] === 'failed') {
            $this->write($row, ['results' => $remote['results']]);
            return $this->hold($row, 'failed', 'Ocoya reported a delivery failure. Review the channel results in Ocoya.');
        }
        if ($operation === 'publish') {
            return $this->pending($row, $remote);
        }

        $target = $this->remote_release($item, $article);
        $scheduled = self::timestamp($remote['scheduled_at'] ?? null);
        $is_scheduled = $remote['state'] === 'scheduled' || $scheduled > 0;
        $previous_schedule = self::timestamp($row['remote_gmt'] ?? null);
        $remote_channels = array_values(array_unique(array_map('strval', $remote['channel_ids'] ?? [])));
        sort($remote_channels);
        $desired_channels = array_values(array_unique(array_map('strval', $item['account_ids'] ?? [$item['account_id']])));
        sort($desired_channels);
        $channels_differ = $remote_channels && $desired_channels !== $remote_channels;
        $needs_update = ($row['applied_hash'] ?? $row['hash'] ?? '') !== $row['desired_hash'];
        $channel_changed = $channels_differ && !$needs_update;
        if ($is_scheduled && (!$target || $target !== $scheduled) && in_array($remote['state'], ['draft', 'scheduled'], true)) {
            return $this->unschedule($row, $scheduled ?: $previous_schedule);
        }
        if (in_array($remote['state'], ['pending', 'unknown'], true)) {
            if (($remote['provider_status'] ?? '') === 'NEEDS_ATTENTION') {
                $this->write($row, ['results' => $remote['results']]);
                return $this->hold($row, 'unknown', 'Ocoya reported a partial or uncertain delivery. Review the channel results before redistributing.');
            }
            return $this->pending($row, $remote);
        }

        if (($operation === 'schedule' && (!$is_scheduled || $scheduled !== self::timestamp($row['operation_target'] ?? null))) ||
            $operation === 'update') {
            return $this->pending($row, $remote);
        }
        if ($operation === 'unschedule' && $is_scheduled) {
            return $this->pending($row, $remote);
        }
        if (!empty($item['validation'])) {
            return $this->hold($row, 'blocked', $item['validation']);
        }
        if (!$is_scheduled && $previous_schedule > 0 && $previous_schedule <= time() && $operation !== 'unschedule') {
            return $this->pending($row, $remote, 'The prior Ocoya schedule is no longer visible. Check whether the delivery was sent.');
        }
        if ($channel_changed) {
            if ($is_scheduled) {
                return $this->unschedule($row, $scheduled);
            }
            return $this->hold($row, 'conflict', 'The channels on the Ocoya post changed. Review the remote post before continuing.');
        }

        if (!($remote['caption_known'] ?? isset($remote['caption']))) {
            if ($is_scheduled) {
                return $this->unschedule($row, $scheduled);
            }
            return $this->hold($row, 'blocked', 'Ocoya did not return a caption for the remote post.');
        }
        $remote_caption = $remote['caption'];
        $managed_caption = $row['remote_caption'] ?? '';
        $ownership = $item['ownership'] ?? $this->settings['ownership'];
        $external = $remote_caption !== $managed_caption && $remote_caption !== $item['text'];
        $explicit_preserve = ($this->record['overrides']['ownership'] ?? '') === 'preserve';
        $keep_remote = $explicit_preserve && $remote_caption !== $item['text'];
        if (($external && $ownership !== 'wordpress' && !$explicit_preserve) ||
            ($keep_remote && !in_array($item['url'], wp_extract_urls($remote_caption), true))) {
            if ($is_scheduled) {
                return $this->unschedule($row, $scheduled);
            }
            return $this->hold($row, 'conflict', 'The Ocoya caption changed. Choose which caption to use before continuing.');
        }
        if (!$keep_remote && ($needs_update || $remote_caption !== $item['text'] || $channels_differ)) {
            if ($is_scheduled) {
                return $this->unschedule($row, $scheduled);
            }
            return $this->mutate($row, 'update', $row['desired_hash'], $item);
        }

        $row = $this->write($row, [
            'remote_gmt' => self::mysql($scheduled),
            'operation' => '',
            'operation_gmt' => null,
            'operation_target' => '',
            'results' => $remote['results'],
        ]);
        if ($is_scheduled) {
            $late = time() - $scheduled > 300;
            $this->hold($row, 'scheduled', $late ? 'The Ocoya release time passed without confirmation. Check Ocoya.' : '');
            if ($late) {
                return time() - $scheduled > self::DAY ? 0 : 300;
            }
            return min(300, max(15, $scheduled - time()));
        }
        $lead = max(1, (int) ($this->provider->get_capabilities()['schedule_lead_seconds'] ?? 1));
        if ($target - time() >= $lead) {
            $fresh = $this->fresh_item($item);
            if (!$fresh || $target !== $this->remote_release($fresh, $this->article()) || $target - time() < $lead) {
                return 15;
            }
            return $this->mutate($row, 'schedule', gmdate('Y-m-d\TH:i:s\Z', $target));
        }
        return $this->release($row, $item, $article);
    }

    private function withdraw(array $row, string $message = ''): int {
        if ($this->request_held($row, 'inspect-cancellation')) {
            return 0;
        }
        $remote = $this->provider->get_post_status($row['remote_id']);
        if (is_wp_error($remote)) {
            $data = $remote->get_error_data();
            if ((int) ($data['status'] ?? 0) === 404 && ($row['operation'] ?? '') !== 'publish') {
                return $this->cancelled($row, $message);
            }
            return $this->request_error($row, $remote, 'inspect-cancellation');
        }
        $row = $this->read_succeeded($row, 'inspect-cancellation');
        if ($remote['state'] === 'published') {
            return $this->published($row, $remote);
        }
        if (($row['operation'] ?? '') === 'publish') {
            return $this->pending($row, $remote, 'Cancellation is waiting for Ocoya to confirm an attempted publication.');
        }
        $scheduled = self::timestamp($remote['scheduled_at'] ?? null);
        if ($remote['state'] === 'scheduled' || ($remote['state'] === 'draft' && $scheduled > 0)) {
            return $this->unschedule($row, $scheduled ?: self::timestamp($row['remote_gmt'] ?? null));
        }
        if (in_array($remote['state'], ['draft', 'failed'], true) &&
            !in_array($row['operation'] ?? '', ['publish', 'schedule'], true) && !$scheduled) {
            return $this->cancelled($row, $message);
        }
        return $this->pending($row, $remote, 'Cancellation is waiting for Ocoya to confirm the remote post state.');
    }

    private function cancelled(array $row, string $message): int {
        $row = $this->write($row, [
            'operation' => '',
            'operation_gmt' => null,
            'operation_target' => '',
            'remote_gmt' => null,
            'attempts' => 0,
            'retry_gmt' => null,
        ]);
        return $this->hold($row, 'cancelled', $message);
    }

    private function remote_release(array $item, ?\WP_Post $article): int {
        $time = self::timestamp($item['release_gmt']);
        if (!$article || !in_array($article->post_status, ['future', 'publish'], true) ||
            !in_array($item['mode'], ['direct', 'delayed'], true) || !empty($item['validation']) ||
            !empty($item['media_deferred'])) {
            return 0;
        }
        return $time;
    }

    private function release(array $row, array $item, ?\WP_Post $article): int {
        $time = max(self::timestamp($item['release_gmt']), self::timestamp($item['embargo_gmt']));
        if ($item['mode'] === 'manual' && empty($this->record['approved'])) {
            return $this->hold($row, 'awaiting_approval', '');
        }
        if (!$time || $time > time()) {
            $this->hold($row, 'draft', '');
            return $time ? min(self::HOUR, max(15, $time - time())) : 0;
        }
        if (!$this->public_article($article)) {
            return $this->verification_failure($row, 'verify-publication', 'WordPress has not published the article at the expected time.');
        }
        if ($this->request_held($row, 'verify-url')) {
            return 0;
        }
        if (!$this->fresh_item($item)) {
            return 15;
        }
        if (!$this->verify_url($item['url'])) {
            return $this->verification_failure($row, 'verify-url', 'The public URL did not return the expected article.');
        }
        if (!$this->public_article($this->article()) || !$this->fresh_item($item)) {
            return 15;
        }
        return $this->mutate($row, 'publish');
    }

    private function verification_failure(array $row, string $request, string $message): int {
        if ($this->request_held($row, $request)) {
            return 0;
        }
        return $this->defer_failure($row, $request, $message, 'blocked', true, 60);
    }

    private function public_article(?\WP_Post $article): bool {
        return $article && $article->post_status === 'publish' && $article->post_password === '' &&
            is_post_publicly_viewable($article);
    }

    private function fresh_item(array $item): ?array {
        if (!$this->current()) {
            return null;
        }
        $this->settings = Settings::get();
        $record = Store::post($this->post_id);
        if (!$this->can_prepare($this->article(), $record) ||
            ($item['mode'] === 'manual' && empty($record['approved']))) {
            return null;
        }
        $plan = Engine::plan($this->post_id, $record['overrides'] ?? []);
        foreach ($plan['items'] as $fresh) {
            if ($fresh['account_id'] === $item['account_id'] && $fresh['brand_id'] === $item['brand_id'] &&
                $fresh['mode'] === $item['mode'] && $fresh['url'] === $item['url'] &&
                $fresh['release_gmt'] === $item['release_gmt'] && $fresh['embargo_gmt'] === $item['embargo_gmt'] &&
                ($fresh['ownership'] ?? '') === ($item['ownership'] ?? '') && empty($fresh['validation']) &&
                $this->content_hash($fresh) === $this->content_hash($item)) {
                return $fresh;
            }
        }
        return null;
    }

    private function verify_url(string $url): bool {
        $args = apply_filters('cgm_sp_verify_url_args', [
            'timeout' => 8,
            'redirection' => 0,
            'limit_response_size' => 1024 * 1024,
            'headers' => ['Cache-Control' => 'no-cache'],
        ], $url, $this->post_id);
        $response = wp_safe_remote_get($url, is_array($args) ? $args : []);
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return false;
        }
        $html = new \WP_HTML_Tag_Processor(wp_remote_retrieve_body($response));
        while ($html->next_tag('META')) {
            if ($html->get_attribute('name') === 'cgm-sp-article' &&
                (string) $this->post_id === $html->get_attribute('content')) {
                return true;
            }
        }
        return false;
    }

    private function mutate(array $row, string $operation, string $target = '', array $item = []): int {
        if (!$this->current() || $this->request_held($row, $operation)) {
            return 0;
        }
        $remote_id = $row['remote_id'] ?? '';
        $previous = $row;
        $row = $this->write($row, [
            'operation' => $operation,
            'operation_gmt' => gmdate('Y-m-d H:i:s'),
            'operation_key' => $this->revision . ':' . $operation,
            'operation_target' => $target,
            'retry_gmt' => null,
            'attempts' => str_ends_with($row['operation_key'] ?? '', ':' . $operation) ? (int) ($row['attempts'] ?? 0) : 0,
            'state' => 'unknown',
        ]);
        if (!$this->current() || ($operation === 'schedule' && self::timestamp($target) <= time())) {
            $this->write($row, [
                'operation' => $previous['operation'] ?? '',
                'operation_gmt' => $previous['operation_gmt'] ?? null,
                'operation_key' => $previous['operation_key'] ?? '',
                'operation_target' => $previous['operation_target'] ?? '',
                'retry_gmt' => $previous['retry_gmt'] ?? null,
                'attempts' => (int) ($previous['attempts'] ?? 0),
                'state' => $previous['state'] ?? 'draft',
            ]);
            return 15;
        }
        $result = match ($operation) {
            'create' => $this->provider->create_post($item),
            'update' => $this->provider->update_post($remote_id, $item),
            'schedule' => $this->provider->schedule_post($remote_id, $target),
            'unschedule' => $this->provider->unschedule_post($remote_id),
            'publish' => $this->provider->publish_post($remote_id),
        };
        if (is_wp_error($result)) {
            return $this->request_error($row, $result, $operation);
        }

        $state = $result['state'];
        $fields = [
            'remote_id' => $result['id'] ?: $remote_id,
            'results' => $result['results'],
            'attempts' => 0,
            'error' => '',
            'state' => $state,
        ];
        if ($state === 'draft' && in_array($operation, ['create', 'update'], true)) {
            $fields['applied_hash'] = $target;
            $fields['hash'] = $target;
            $fields['remote_caption'] = $item['text'];
        }
        if ($operation === 'schedule' && $state === 'scheduled') {
            $fields['remote_gmt'] = self::mysql(self::timestamp($target));
        }
        if ($operation === 'unschedule' && $state === 'draft') {
            $fields['remote_gmt'] = null;
        }
        if (($state === 'draft' && in_array($operation, ['create', 'update', 'unschedule'], true)) ||
            ($state === 'scheduled' && $operation === 'schedule')) {
            $fields['operation'] = '';
            $fields['operation_gmt'] = null;
            $fields['operation_target'] = '';
        }
        $row = $this->write($row, $fields);
        if ($state === 'published') {
            return $this->published($row, $result);
        }
        if (!$row['remote_id']) {
            return $this->hold($row, 'unknown', 'Ocoya did not return a draft ID. Check Ocoya before redistributing.');
        }
        return $state === 'pending' ? 45 : 5;
    }

    private function unschedule(array $row, int $scheduled): int {
        if ($this->request_held($row, 'unschedule')) {
            return 0;
        }
        if ($scheduled && $scheduled - time() <= 120) {
            $this->warn($row, 'Ocoya is close to or past the release time. Confirm cancellation in Ocoya.', 'urgent');
        }
        return $this->mutate($row, 'unschedule');
    }

    private function request_held(array $row, string $request): bool {
        return (int) ($row['attempts'] ?? 0) > 0 && empty($row['retry_gmt']) &&
            str_ends_with($row['operation_key'] ?? '', ':' . $request);
    }

    private function read_succeeded(array $row, string $request): array {
        if (str_ends_with($row['operation_key'] ?? '', ':' . $request)) {
            return $this->write($row, ['attempts' => 0, 'retry_gmt' => null]);
        }
        return $row;
    }

    private function request_error(array $row, \WP_Error $error, string $request): int {
        $data = (array) $error->get_error_data();
        $inspect = str_starts_with($request, 'inspect');
        $status = (int) ($data['status'] ?? 0);
        $message = $error->get_error_message();
        if (!empty($data['ambiguous']) && !$inspect) {
            $this->hold($row, 'unknown', $message);
            return empty($row['remote_id']) ? 0 : 45;
        }
        if (!$inspect) {
            $row = $this->write($row, ['operation' => '', 'operation_gmt' => null, 'operation_target' => '']);
        }
        $retryable = $status === 0 || in_array($status, [408, 409, 425, 429], true) || $status >= 500;
        if ($status === 404 && $inspect) {
            $message = 'The saved Ocoya post could not be found. Check Ocoya before redistributing.';
        }
        if (!empty($row['remote_gmt']) && self::timestamp($row['remote_gmt']) - time() <= 300) {
            $message .= ' The saved remote release time is close or has passed. Check Ocoya now.';
        }
        return $this->defer_failure(
            $row, $request, $message, $inspect ? 'unknown' : 'failed', $retryable, (int) ($data['retry_after'] ?? 0), true
        );
    }

    private function defer_failure(array $row, string $request, string $message, string $state, bool $retryable, int $minimum_delay, bool $keep_state = false): int {
        $attempts = str_ends_with($row['operation_key'] ?? '', ':' . $request) ? (int) ($row['attempts'] ?? 0) + 1 : 1;
        $retry = 0;
        if ($retryable && $attempts <= max(0, (int) ($this->settings['max_retries'] ?? 5))) {
            $base = min(1800, 30 * (2 ** min(6, $attempts - 1)));
            $retry = max($base + random_int(0, 15), min(self::DAY, $minimum_delay));
        } elseif ($retryable) {
            $message .= ' The automatic retry limit was reached.';
        }
        $row = $this->write($row, [
            'attempts' => $attempts,
            'operation_key' => $this->revision . ':' . $request,
            'retry_gmt' => $retry ? gmdate('Y-m-d H:i:s', time() + $retry) : null,
        ]);
        $this->hold($row, $retry && $keep_state ? ($row['state'] ?? 'unknown') : $state, $message);
        return $retry;
    }

    private function pending(array $row, array $remote, string $message = ''): int {
        $since = self::timestamp($row['operation_gmt'] ?? null) ?: time();
        $late = time() - $since > 900;
        if ($late && $message === '') {
            $message = 'Ocoya has not confirmed the operation. Review the remote post before attempting another delivery.';
        }
        $row = $this->write($row, ['results' => $remote['results'], 'operation_gmt' => self::mysql($since)]);
        $this->hold($row, $late || $remote['state'] === 'unknown' ? 'unknown' : 'pending', $message);
        return time() - $since > self::DAY ? 0 : ($late ? 300 : 60);
    }

    private function published(array $row, array $remote): int {
        $this->write($row, [
            'state' => 'published',
            'published_gmt' => self::mysql(self::timestamp($remote['published_at'] ?? null) ?: time()),
            'operation' => '',
            'operation_gmt' => null,
            'operation_target' => '',
            'error' => '',
            'attempts' => 0,
            'retry_gmt' => null,
            'results' => $remote['results'],
        ]);
        Store::log($this->post_id, 'info', 'Ocoya confirmed delivery for ' . $this->target_label($row) . '.');
        return 0;
    }

    private function hold(array $row, string $state, string $message): int {
        if ($state !== ($row['state'] ?? '') || $message !== ($row['error'] ?? '')) {
            $this->warn($row, $message);
            $this->write($row, ['state' => $state, 'error' => $message]);
        }
        return 0;
    }

    private function warn(array $row, string $message, string $level = 'warning'): void {
        if ($message !== '' && $message !== ($row['error'] ?? '')) {
            Store::log($this->post_id, $level, $this->target_label($row) . ': ' . $message);
        }
    }

    private function target_label(array $row): string {
        return ($row['platforms'] ?? '') ?: ($row['platform'] ?? '') ?: (string) ($row['account_id'] ?? '');
    }

    private function write(array $row, array $fields): array {
        $changed = array_diff_key($fields, $row);
        foreach ($fields as $key => $value) {
            if (array_key_exists($key, $row) && $row[$key] !== $value) {
                $changed[$key] = $value;
            }
        }
        if ($changed) {
            $changed['occurrence'] = $row['occurrence'] ?? $this->record['occurrence'] ?? 1;
            Store::put($this->post_id, $row['account_id'], $changed);
        }
        return array_replace($row, $fields);
    }

    private function content_hash(array $item): string {
        $channels = array_values(array_unique(array_map('strval', $item['account_ids'] ?? [$item['account_id']])));
        sort($channels);
        return hash('sha256', serialize([$item['brand_id'], $channels, $item['text'], $item['media_url']]));
    }

    private static function timestamp(?string $date): int {
        if (!$date || str_starts_with($date, '0000')) {
            return 0;
        }
        if (!str_contains($date, 'T')) {
            $date .= ' UTC';
        }
        return (int) strtotime($date);
    }

    private static function mysql(int $timestamp): ?string {
        return $timestamp > 0 ? gmdate('Y-m-d H:i:s', $timestamp) : null;
    }
}