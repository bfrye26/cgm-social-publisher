<?php
/**
 * CGM Nexus subjects integration.
 *
 * Pulls the subjects an article is classified with (games, topics, companies,
 * franchises, platforms, people, …) from CGM Nexus through its public read-only
 * API. In PHP this is cgm_nexus_post_tags(); the same payload is served over
 * REST at GET /cgm-nexus/v1/posts/{id}/tags for external consumers.
 *
 * Results are cached per request only, so a queue worker always reads fresh
 * classification. The cgm_nexus_associations_changed action flushes the cache
 * and requeues the article (see Hooks::subjectsChanged()).
 *
 * @package CGM\SocialPublisher
 */

namespace CGM\SocialPublisher;

defined('ABSPATH') || exit;

final class Nexus {
    /** @var array<string, array> Per-request cache keyed by post ID and arguments. */
    private static array $cache = [];

    /** Whether the CGM Nexus public API is loaded on this site. */
    public static function available(): bool {
        return function_exists('cgm_nexus_post_tags');
    }

    /**
     * Normalized subject payload for a post.
     *
     * @param int   $postId Post ID.
     * @param array $config Settings['subjects']: enabled, source, include_inherited, hashtags, types, limit.
     * @return array{available: bool, tags: array, names: string[], hashtags: string[], primary: array|null, types: string[]}
     */
    public static function forPost(int $postId, array $config = []): array {
        $result = [
            'available' => self::available(),
            'tags' => [],
            'names' => [],
            'hashtags' => [],
            'primary' => null,
            'types' => [],
        ];
        if ($postId < 1 || empty($config['enabled']) || !self::available()) {
            return $result;
        }
        $args = [
            'include_inherited' => !empty($config['include_inherited']),
            'types' => array_values(array_filter(array_map('sanitize_key', (array) ($config['types'] ?? [])))),
            'limit' => max(1, min(50, (int) ($config['limit'] ?? 12))),
        ];
        $key = $postId . ':' . md5((string) wp_json_encode($args));
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }

        $payload = cgm_nexus_post_tags($postId, $args);
        $tags = [];
        foreach (is_array($payload['tags'] ?? null) ? $payload['tags'] : [] as $tag) {
            if (!is_array($tag) || !is_string($tag['name'] ?? null) || trim($tag['name']) === '') {
                continue;
            }
            $tags[] = [
                'id' => (int) ($tag['id'] ?? 0),
                'name' => trim($tag['name']),
                'type' => (string) ($tag['type'] ?? ''),
                'type_label' => (string) ($tag['type_label'] ?? $tag['type'] ?? ''),
                'slug' => (string) ($tag['slug'] ?? sanitize_title($tag['name'])),
                'hashtag' => (string) ($tag['hashtag'] ?? '#' . preg_replace('/[^A-Za-z0-9]/', '', $tag['name'])),
                'origin' => (string) ($tag['origin'] ?? 'direct'),
                'url' => (string) ($tag['url'] ?? ''),
            ];
        }
        $primary = is_array($payload['primary'] ?? null) ? $payload['primary'] : null;
        $result['tags'] = $tags;
        $result['names'] = array_column($tags, 'name');
        $result['hashtags'] = array_values(array_filter(array_column($tags, 'hashtag'), static fn (string $tag): bool => $tag !== '' && $tag !== '#'));
        $result['primary'] = $primary;
        $result['types'] = array_values(array_unique(array_filter(array_column($tags, 'type'))));

        $filtered = apply_filters('cgm_sp_subjects', $result, $postId, $config);
        $result = is_array($filtered) ? $filtered : $result;
        self::$cache[$key] = $result;
        return $result;
    }

    /**
     * Facts about the title an article is mostly about: a game, film, series, product, comic, book or tabletop game.
     * Needs CGM Nexus 7.4. Only what readers can see already: a draft record gives nothing.
     *
     * @return array<string, mixed> Template variable => value.
     */
    public static function title(int $postId): array {
        if (!defined('CGM_NEXUS_CONNECT') || CGM_NEXUS_CONNECT < 2 || !function_exists('cgm_nexus_article')) {
            return [];
        }
        $about = cgm_nexus_article($postId);
        $score = is_array($about['score'] ?? null) ? $about['score']['display'] : '';
        $title = $about['main'] ?? null;
        if (!is_array($title) || empty($title['published'])) {
            return $score === '' ? [] : ['review_score' => $score];
        }
        $date = (string) ($title['released']['date'] ?? '');
        $formats = ['day' => (string) get_option('date_format'), 'month' => 'F Y'];
        $format = $formats[$title['released']['precision'] ?? ''] ?? '';
        if ($format !== '') {
            $date = (string) wp_date($format, (int) strtotime(strlen($date) === 7 ? $date . '-15 12:00:00 UTC' : $date . ' 12:00:00 UTC'), new \DateTimeZone('UTC'));
        }
        return array_filter([
            'title_name' => $title['name'],
            'title_type' => $title['kind'] !== '' ? $title['kind'] : $title['type_label'],
            'title_url' => $title['url'],
            'game_name' => $title['subject'] === 'game' ? $title['name'] : '',
            'developer' => $title['makers'],
            'publisher' => $title['publishers'],
            'creators' => $title['directors'] ?: ($title['authors'] ?: $title['designers']),
            'series' => $title['series'],
            'platforms' => $title['platforms'],
            'release_date' => $date,
            'review_score' => $score,
        ], static fn ($value): bool => $value !== '' && $value !== []);
    }

    /** Drop cached payloads for one post, or every post when no ID is given. */
    public static function flush(int $postId = 0): void {
        if ($postId < 1) {
            self::$cache = [];
            return;
        }
        foreach (array_keys(self::$cache) as $key) {
            if (str_starts_with((string) $key, $postId . ':')) {
                unset(self::$cache[$key]);
            }
        }
    }
}