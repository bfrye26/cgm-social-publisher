<?php
/**
 * Social provider contract and the Ocoya REST adapter.
 *
 * @package CGM\SocialPublisher
 */

declare(strict_types=1);

namespace CGM\SocialPublisher;

defined('ABSPATH') || exit;

interface Provider {
    public function test_connection(): array|\WP_Error;
    public function get_brands(): array|\WP_Error;
    public function get_brand(string $id): array|\WP_Error;
    public function get_channels(string $brand): array|\WP_Error;
    public function create_post(array $payload): array|\WP_Error;
    public function update_post(string $id, array $payload): array|\WP_Error;
    public function schedule_post(string $id, string $iso): array|\WP_Error;
    public function unschedule_post(string $id): array|\WP_Error;
    public function publish_post(string $id): array|\WP_Error;
    public function delete_post(string $id): array|\WP_Error;
    public function get_post_status(string $id): array|\WP_Error;
    public function get_capabilities(): array;
}

final class Ocoya implements Provider {
    private const BASE_URL = 'https://www.app.ocoya.com/api/_public/v1';

    private const POST_STATES = [
        'DRAFT' => 'draft',
        'GENERATING' => 'pending',
        'PENDING_CLIENT_APPROVAL' => 'pending',
        'PENDING_INTERNAL_APPROVAL' => 'pending',
        'SCHEDULED' => 'scheduled',
        'POSTED' => 'published',
        'NEEDS_ATTENTION' => 'unknown',
        'ERROR' => 'failed',
    ];

    public function __construct(private readonly string $key) {}

    public function get_capabilities(): array {
        return [
            'create_post' => true,
            'update_post' => true,
            'schedule_post' => true,
            'unschedule_post' => true,
            'publish_post' => true,
            'delete_post' => true,
            'get_post_status' => true,
            'schedule_lead_seconds' => 120,
            'idempotency' => false,
        ];
    }

    public function test_connection(): array|\WP_Error {
        $response = $this->request('GET', '/me');
        if (is_wp_error($response)) {
            return $response;
        }
        $id = $this->identifier($response['id'] ?? null);
        if ($id === '') {
            return $this->unrecognized_response();
        }
        return ['connected' => true, 'id' => $id];
    }

    public function get_brands(): array|\WP_Error {
        return $this->list_entries($this->request('GET', '/brands'));
    }

    public function get_brand(string $id): array|\WP_Error {
        if ($this->identifier($id) === '') {
            return $this->error('invalid_brand', 'Choose an Ocoya brand.', 400);
        }
        $brand = $this->request('GET', '/brands/' . rawurlencode($id));
        if (is_wp_error($brand)) {
            return $brand;
        }
        if ($id !== ($brand['id'] ?? null)) {
            return $this->unrecognized_response();
        }
        return ['id' => $id, 'name' => $this->label($brand['name'] ?? null, $id)];
    }

    public function get_channels(string $brand): array|\WP_Error {
        if ($this->identifier($brand) === '') {
            return $this->error('invalid_brand', 'Choose an Ocoya brand.', 400);
        }
        return $this->list_entries($this->request('GET', '/channels', ['brandId' => $brand]), true);
    }

    public function create_post(array $payload): array|\WP_Error {
        $brand = $this->identifier($payload['brand_id'] ?? null);
        if ($brand === '') {
            return $this->error('invalid_brand', 'Choose an Ocoya brand.', 400);
        }
        $body = $this->content_body($payload);
        if (is_wp_error($body)) {
            return $body;
        }
        $response = $this->request('POST', '/post', ['brandId' => $brand], $body);
        return $this->post_acknowledgment($response, isset($body['scheduledAt']) ? 'scheduled' : 'draft');
    }

    public function update_post(string $id, array $payload): array|\WP_Error {
        $body = $this->content_body($payload);
        if (is_wp_error($body)) {
            return $body;
        }
        $body['scheduledAt'] = $body['scheduledAt'] ?? null;
        return $this->patch_post($id, $body, isset($body['scheduledAt']) ? 'scheduled' : 'draft');
    }

    public function schedule_post(string $id, string $iso): array|\WP_Error {
        $time = $this->iso_utc($iso);
        if ($time === '') {
            return $this->error('invalid_schedule', 'Enter an ISO 8601 schedule time with a time zone.', 400);
        }
        return $this->patch_post($id, ['scheduledAt' => $time], 'scheduled');
    }

    public function unschedule_post(string $id): array|\WP_Error {
        return $this->patch_post($id, ['scheduledAt' => null], 'draft');
    }

    public function publish_post(string $id): array|\WP_Error {
        return $this->patch_post($id, ['publishNow' => true], 'pending');
    }

    public function delete_post(string $id): array|\WP_Error {
        if ($this->identifier($id) === '') {
            return $this->error('invalid_post', 'An Ocoya post ID is required.', 400);
        }
        $response = $this->request('DELETE', '/post/' . rawurlencode($id));
        if (is_wp_error($response)) {
            return $response;
        }
        $deletions = $response['networkDeletes'] ?? null;
        if (!is_array($deletions) || !array_is_list($deletions)) {
            return $this->unrecognized_response(true);
        }
        return ['id' => $id, 'state' => 'unknown', 'results' => $this->normalize_results($deletions, true)];
    }

    public function get_post_status(string $id): array|\WP_Error {
        if ($this->identifier($id) === '') {
            return $this->error('invalid_post', 'An Ocoya post ID is required.', 400);
        }
        $response = $this->request('GET', '/post/' . rawurlencode($id));
        if (is_wp_error($response)) {
            return $response;
        }
        if ($id !== ($response['id'] ?? null) || !is_string($response['status'] ?? null)) {
            return $this->unrecognized_response();
        }
        $provider_status = strtoupper($response['status']);
        $state = self::POST_STATES[$provider_status] ?? 'unknown';
        $posts = is_array($response['posts'] ?? null) ? $response['posts'] : [];
        $variation = is_array($posts[0] ?? null) ? $posts[0] : $response;
        $caption = $variation['caption'] ?? null;
        $schedule = $this->iso_utc($response['scheduledAt'] ?? null);
        $results = is_array($response['publishResults'] ?? null) ? $response['publishResults'] : $posts;
        $channels = [];
        foreach ((array) ($response['channels'] ?? []) as $channel) {
            if (is_array($channel)) {
                $account_id = $this->identifier($channel['id'] ?? null);
                if ($account_id !== '') {
                    $channels[] = $account_id;
                }
            }
        }
        return [
            'id' => $id,
            'state' => $state,
            'provider_status' => isset(self::POST_STATES[$provider_status]) ? $provider_status : '',
            'scheduled_at' => $schedule,
            'scheduled_at_known' => array_key_exists('scheduledAt', $response) && ($response['scheduledAt'] === null || $schedule !== ''),
            'caption' => $this->redact_key($caption),
            'caption_known' => is_string($caption),
            'channel_ids' => $channels,
            'results' => $this->normalize_results($results),
        ];
    }

    private function list_entries(array|\WP_Error $response, bool $channels = false): array|\WP_Error {
        if (is_wp_error($response)) {
            return $response;
        }
        if (!array_is_list($response)) {
            return $this->unrecognized_response();
        }
        $entries = [];
        foreach ($response as $entry) {
            $id = $this->identifier($entry['id'] ?? null);
            if ($id === '') {
                return $this->unrecognized_response();
            }
            $item = ['id' => $id, 'name' => $this->label($entry['name'] ?? null, $id)];
            if ($channels) {
                $item['platform'] = $this->platform($entry['provider'] ?? null);
                if ($item['platform'] === '') {
                    return $this->unrecognized_response();
                }
            }
            $entries[] = $item;
        }
        return $entries;
    }

    private function content_body(array $payload): array|\WP_Error {
        $ids = $payload['account_ids'] ?? [$payload['account_id'] ?? null];
        $channels = is_array($ids) ? array_map([$this, 'identifier'], $ids) : [];
        if (!$channels || in_array('', $channels, true)) {
            return $this->error('invalid_channel', 'Choose an Ocoya channel.', 400);
        }
        $caption = $payload['text'] ?? '';
        $media_url = $payload['media_url'] ?? '';
        if (!is_string($caption) || !is_string($media_url)) {
            return $this->error('invalid_content', 'Enter a caption or a public media URL.', 400);
        }
        if ($media_url !== '' && (!filter_var($media_url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $media_url) || (function_exists('wp_http_validate_url') && !wp_http_validate_url($media_url)))) {
            return $this->error('invalid_media', 'Ocoya requires a public HTTP or HTTPS media URL.', 400);
        }
        if (trim($caption) === '' && $media_url === '') {
            return $this->error('invalid_content', 'Enter a caption or a public media URL.', 400);
        }
        $body = [
            'caption' => $caption,
            'mediaUrls' => $media_url === '' ? [] : [$media_url],
            'channelIds' => array_values(array_unique($channels)),
        ];
        if (isset($payload['scheduled_at']) && $payload['scheduled_at'] !== '') {
            $time = $this->iso_utc($payload['scheduled_at']);
            if ($time === '') {
                return $this->error('invalid_schedule', 'Enter an ISO 8601 schedule time with a time zone.', 400);
            }
            $body['scheduledAt'] = $time;
        }
        return $body;
    }

    private function patch_post(string $id, array $body, string $state): array|\WP_Error {
        if ($this->identifier($id) === '') {
            return $this->error('invalid_post', 'An Ocoya post ID is required.', 400);
        }
        $response = $this->request('PATCH', '/post/' . rawurlencode($id), [], $body);
        return $this->post_acknowledgment($response, $state, $id);
    }

    private function post_acknowledgment(array|\WP_Error $response, string $state, string $expected_id = ''): array|\WP_Error {
        if (is_wp_error($response)) {
            return $response;
        }
        $id = $this->identifier($response['postGroupId'] ?? null);
        if ($id === '' || ($expected_id !== '' && $expected_id !== $id)) {
            return $this->unrecognized_response(true);
        }
        return ['id' => $id, 'state' => $state, 'results' => []];
    }

    private function normalize_results(array $entries, bool $deletions = false): array {
        $results = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $id = $this->identifier($entry['id'] ?? null);
            $account_id = $this->identifier($entry['channelId'] ?? $entry['socialProfileId'] ?? null);
            $platform = $this->platform($entry['provider'] ?? null);
            if ($id === '' && $account_id === '' && $platform === '') {
                continue;
            }
            $status = is_string($entry['status'] ?? null) ? $entry['status'] : '';
            $status = $deletions ? strtolower($status) : strtoupper($status);
            if ($deletions) {
                $status = in_array($status, ['deleted', 'already-gone', 'unsupported', 'failed'], true) ? $status : '';
                $state = $status === 'failed' ? 'failed' : 'unknown';
            } else {
                $status = isset(self::POST_STATES[$status]) ? $status : '';
                $state = self::POST_STATES[$status] ?? 'unknown';
            }
            $results[] = [
                'id' => $id,
                'account_id' => $account_id,
                'platform' => $platform,
                'status' => $status,
                'state' => $state,
            ];
        }
        return $results;
    }

    private function request(string $method, string $path, array $query = [], ?array $data = null): array|\WP_Error {
        if (trim($this->key) === '' || preg_match('/[\x00-\x20\x7f]/', $this->key)) {
            return $this->error('invalid_key', 'Enter a valid Ocoya API key.', 401);
        }
        $url = self::BASE_URL . $path;
        if ($query) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $args = [
            'method' => $method,
            'timeout' => 15,
            'redirection' => 0,
            'reject_unsafe_urls' => true,
            'limit_response_size' => 1024 * 1024,
            'headers' => [
                'Accept' => 'application/json',
                'X-API-Key' => $this->key,
            ],
        ];
        if ($data !== null) {
            $args['body'] = wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($args['body'] === false) {
                return $this->error('invalid_content', 'The Ocoya request content could not be encoded.', 400);
            }
            $args['headers']['Content-Type'] = 'application/json';
        }
        $mutating = $method !== 'GET';
        // Share a provider cooldown across articles and queue runners.
        if (function_exists('get_transient')) {
            $remaining = (int) get_transient('cgm_sp_cooldown') - time();
            if ($remaining > 0) {
                return $this->error('http_429', 'Ocoya requests are paused until the rate limit resets.', 429, $remaining, false);
            }
        }
        $start = microtime(true);
        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) {
            return $this->error('transport', 'The request to Ocoya did not receive a response.', 0, 0, $mutating);
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        if (function_exists('set_transient')) {
            if ($status === 429) {
                $wait = max(1, $this->retry_after($response, 429));
                set_transient('cgm_sp_cooldown', time() + $wait, $wait);
            }
            if ($status >= 200 && $status < 300) {
                $remaining = wp_remote_retrieve_header($response, 'x-ratelimit-remaining');
                set_transient('cgm_sp_last_request', [
                    'last_success' => gmdate('c'),
                    'latency_ms' => (int) round(1000 * (microtime(true) - $start)),
                    'remaining' => is_numeric($remaining) ? (int) $remaining : null,
                ], 86400);
            }
        }
        if ($status < 200 || $status >= 300) {
            return $this->http_error($status, $response, $mutating);
        }
        $raw = wp_remote_retrieve_body($response);
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || ($decoded === [] && str_starts_with(ltrim($raw), '{'))) {
            return $this->unrecognized_response($mutating);
        }
        return $decoded;
    }

    private function http_error(int $status, array $response, bool $mutating): \WP_Error {
        $ambiguous = $mutating && ($status < 400 || $status === 408 || $status >= 500);
        $retry_after = ($status === 429 || $status >= 500) ? $this->retry_after($response, $status) : 0;
        $message = match ($status) {
            400, 422 => 'Ocoya rejected the request. Check the caption, media, channel, and schedule.',
            401 => 'Ocoya did not accept the API key.',
            403 => 'Ocoya denied access. Check the API key and brand permissions.',
            404 => 'Ocoya could not find the requested resource.',
            409 => 'Ocoya reported a conflict with the current post state.',
            429 => 'Ocoya rate-limited the request. Wait before trying again.',
            default => 'Ocoya could not complete the request.',
        };
        return $this->error('http_' . $status, $message, $status, $retry_after, $ambiguous);
    }

    private function retry_after(array $response, int $status): int {
        $header = wp_remote_retrieve_header($response, 'retry-after');
        if (is_string($header) && trim($header) !== '') {
            $header = trim($header);
            if (ctype_digit($header)) {
                return (int) $header;
            }
            $retry_time = strtotime($header);
            if ($retry_time !== false) {
                return max(0, $retry_time - time());
            }
        }
        $reset = wp_remote_retrieve_header($response, 'x-ratelimit-reset');
        if (is_string($reset) && trim($reset) !== '') {
            $reset = trim($reset);
            if (ctype_digit($reset)) {
                $reset = (int) $reset;
                $reset = $reset > 9999999999 ? intdiv($reset, 1000) : $reset;
            } else {
                $reset = strtotime($reset);
            }
            if ($reset !== false) {
                return max(0, $reset - time());
            }
        }
        return $status === 429 ? 60 : 0;
    }

    private function identifier(mixed $value): string {
        if (!is_string($value) || $this->key === $value || !preg_match('/\A[a-zA-Z0-9_-]{1,191}\z/', $value)) {
            return '';
        }
        return $value;
    }

    private function platform(mixed $value): string {
        $platform = strtolower($this->identifier($value));
        return $platform === 'x' ? 'twitter' : $platform;
    }

    private function label(mixed $value, string $fallback): string {
        $name = trim(wp_strip_all_tags($this->redact_key($value)));
        return $name === '' ? $fallback : $name;
    }

    private function redact_key(mixed $value): string {
        if (!is_string($value)) {
            return '';
        }
        return $this->key === '' ? $value : str_replace($this->key, '[redacted]', $value);
    }

    private function iso_utc(mixed $value): string {
        $pattern = '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:\.[0-9]{1,6})?(?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])\z/';
        if (!is_string($value) || !preg_match($pattern, $value)) {
            return '';
        }
        try {
            $when = new \DateTimeImmutable($value);
        } catch (\Exception $exception) {
            return '';
        }
        $errors = \DateTimeImmutable::getLastErrors();
        return $errors && ($errors['error_count'] || $errors['warning_count']) ? '' : gmdate('Y-m-d\TH:i:s\Z', $when->getTimestamp());
    }

    private function unrecognized_response(bool $ambiguous = false): \WP_Error {
        return $this->error('response', 'Ocoya returned an unexpected response.', 502, 0, $ambiguous);
    }

    private function error(string $code, string $message, int $status, int $retry_after = 0, bool $ambiguous = false): \WP_Error {
        return new \WP_Error(
            'ocoya_' . $code,
            $message,
            ['status' => $status, 'retry_after' => $retry_after, 'ambiguous' => $ambiguous]
        );
    }
}