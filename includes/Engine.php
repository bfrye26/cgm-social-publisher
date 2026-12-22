<?php
/**
 * Caption planning: metadata, routing, rules, templates and per-platform
 * validation. Template variables include CGM Nexus subjects when available.
 *
 * @package CGM\SocialPublisher
 */

namespace CGM\SocialPublisher;

defined('ABSPATH') || exit;

final class Engine {

    private const META_KEYS = [
        'headline' => ['_cgm_social_headline'],
        'social_description' => ['_cgm_social_description', '_keystone_seo_social_description', 'social_description', '_yoast_wpseo_opengraph-description', 'rank_math_facebook_description'],
        'meta_description' => ['_keystone_seo_description', '_yoast_wpseo_metadesc', 'rank_math_description', '_aioseo_description', 'meta_description'],
        'canonical_url' => ['_keystone_seo_canonical', '_yoast_wpseo_canonical', 'rank_math_canonical_url', '_aioseo_canonical_url', 'canonical_url'],
        'og_image' => ['_keystone_seo_social_image', '_yoast_wpseo_opengraph-image-id', '_yoast_wpseo_opengraph-image', 'rank_math_facebook_image_id', 'rank_math_facebook_image', 'og_image'],
        'pinterest_image' => ['_keystone_seo_pinterest_image', '_yoast_wpseo_pinterest-image'],
        'content_score' => ['_cgm_content_score', '_keystone_seo_score', 'content_score'],
        'review_score' => ['_cgm_review_score', 'blu_review_rating', 'review_score'],
        'product_name' => ['_cgm_product_name', 'blu_review_name', 'product_name'],
        'game_name' => ['_cgm_game_name', 'game_name'],
        'publisher' => ['_cgm_publisher', 'publisher'],
        'developer' => ['_cgm_developer', 'developer'],
        'release_date' => ['_cgm_release_date', 'release_date'],
        'title_name' => ['_cgm_title_name'],
        'title_type' => ['_cgm_title_type'],
        'title_url' => ['_cgm_title_url'],
        'creators' => ['_cgm_creators'],
        'series' => ['_cgm_series'],
        'platforms' => ['_cgm_platforms'],
        'sponsored' => ['_cgm_sponsored', '_keystone_seo_sponsored_mode', 'sponsored'],
        'syndicated' => ['_cgm_syndicated', 'syndicated'],
        'hashtags' => ['_cgm_hashtags', 'hashtags'],
        'tldr_1' => ['_cgm_tldr_1', 'cgm_tldr_1', 'tldr_1', 'blu_tldr_1'],
        'tldr_2' => ['_cgm_tldr_2', 'cgm_tldr_2', 'tldr_2', 'blu_tldr_2'],
        'tldr_3' => ['_cgm_tldr_3', 'cgm_tldr_3', 'tldr_3', 'blu_tldr_3'],
    ];

    private const CHARACTER_LIMITS = [
        'bluesky' => 300, 'discord' => 2000, 'dribbble' => 3000, 'facebook' => 5000,
        'google_business' => 1500, 'googlebusiness' => 1500, 'instagram' => 2200,
        'kick' => 500, 'linkedin' => 3000, 'mastodon' => 500, 'pinterest' => 500,
        'slack' => 40000, 'telegram' => 4096, 'threads' => 500, 'twitch' => 500,
        'twitter' => 280, 'x' => 280,
    ];

    private const VIDEO_PLATFORMS = ['tiktok', 'tik_tok', 'youtube', 'youtube_shorts', 'youtubeshorts', 'snapchat', 'instagram_reels'];

    private const DEFAULT_TEMPLATE = "{description}\n\n{article_url}";

    private const TLDR_FIELDS = ['cgm_tldr', 'tldr_bullets', 'tldr'];

    public static function metadataKeys(): array {
        return array_values(array_unique(array_merge(self::TLDR_FIELDS, ['_cgm_authors'], ...array_values(self::META_KEYS))));
    }

    public static function plan(int $id, array $overrides, ?array $previewSettings = null, bool $editorPreview = false): array {
        $result = ['items' => [], 'channels' => [], 'matches' => [], 'error' => '', 'route' => null, 'unavailable_accounts' => []];
        $settings = array_replace(Settings::get(), $previewSettings ?? []);
        $post = get_post($id);

        if (!$post || !in_array($post->post_type, $settings['post_types'] ?? [], true)) {
            return array_replace($result, ['error' => 'This post type is outside the publisher settings.']);
        }
        if (empty($settings['enabled'])) {
            return array_replace($result, ['error' => 'Social publishing is disabled in the publisher settings.']);
        }
        if (!in_array($post->post_status, ['draft', 'pending', 'future', 'publish'], true)) {
            return array_replace($result, ['error' => 'This WordPress status is outside the publishing workflow.']);
        }

        $publicationUrl = self::publicationUrl($post);
        $host = self::host($publicationUrl);
        if ($host === '') {
            return array_replace($result, ['error' => 'WordPress did not provide a valid article permalink.']);
        }

        $route = self::route($host, $settings['routes'] ?? []);
        if (is_string($route)) {
            return array_replace($result, ['error' => $route]);
        }

        $knownChannels = [];
        foreach (Settings::accounts() as $brand) {
            if ((string) ($brand['id'] ?? '') === (string) $route['brand_id']) {
                $knownChannels = array_column($brand['channels'] ?? [], null, 'id');
                $route['brand_name'] = $route['brand_name'] ?? $brand['name'] ?? $route['brand_id'];
                break;
            }
        }
        $result['route'] = ['brand_id' => (string) $route['brand_id'], 'domain' => $host];
        if (($overrides['enabled'] ?? false) !== true) {
            return $result;
        }

        $record = Store::post($id);
        $publication = self::timestamp($record['published_gmt'] ?? null);
        if (!$publication || $post->post_status !== 'publish') {
            $publication = self::postTimestamp($post);
        }
        $meta = self::metadata($post, $settings['fields'] ?? []);
        $canonical = self::plain($meta['canonical_url'] ?? '');
        if ($canonical === '' && $post->post_status === 'publish' && function_exists('wp_get_canonical_url')) {
            $canonical = wp_get_canonical_url($post->ID);
        }
        $canonicalUrl = self::url(apply_filters('cgm_sp_canonical_url', $canonical, $post, $publicationUrl));
        if ($canonicalUrl === '') {
            $canonicalUrl = $publicationUrl;
        }

        $terms = self::taxonomies($post);
        $subjectConfig = $settings['subjects'] ?? [];
        $subjects = Nexus::forPost($id, $subjectConfig);
        $context = self::context($post, $meta, $terms, $subjects, $route, $publicationUrl, $canonicalUrl, $host, $publication, $subjectConfig);
        $descriptions = [
            'social' => self::plain($meta['social_description'] ?? ''),
            'seo' => $context['meta_description'],
            'excerpt' => $context['excerpt'],
            'tldr' => implode(' ', array_filter([$context['tldr_1'], $context['tldr_2'], $context['tldr_3']])),
            'content' => wp_trim_words(self::plain(strip_shortcodes((string) $post->post_content)), 45, '…'),
            'headline' => $context['headline'],
        ];
        [$context['description'], $descriptionSource] = self::pick($descriptions, $settings['description_priority'] ?? []);
        $imageCandidates = [
            'og' => $meta['og_image'] ?? '',
            'featured' => get_post_thumbnail_id($id),
            'type' => $settings['type_images'][$post->post_type] ?? 0,
            'global' => $settings['fallback_image'] ?? 0,
        ];
        $images = array_map([self::class, 'image'], $imageCandidates);
        $embargo = self::timestamp($overrides['embargo_gmt'] ?? null);
        $manualSchedule = self::timestamp($overrides['schedule_gmt'] ?? null);
        $public = $post->post_status === 'publish' && empty($post->post_password) && is_post_publicly_viewable($post) && $embargo <= time();
        $allowMedia = (bool) apply_filters('cgm_sp_allow_media', $public || !empty($settings['allow_media']), $post, $route);
        $rules = array_values($settings['rules'] ?? []);
        usort($rules, static fn (array $a, array $b): int => (int) ($a['priority'] ?? 0) <=> (int) ($b['priority'] ?? 0));
        $templates = array_column($settings['templates'] ?? [], 'body', 'id');
        $fieldKeys = array_keys(array_replace(self::META_KEYS, $settings['fields'] ?? []));
        $conditionFields = array_replace(array_fill_keys($fieldKeys, ''), $meta);
        $assignedTaxonomies = array_filter($terms, static fn (array $taxonomy): bool => !empty($taxonomy['lookup']));
        $accountIds = [];
        $channelItems = [];
        $primarySubject = $subjects['primary'] ?: ($subjects['tags'][0] ?? null);
        $subjectRuleValues = [
            'subject' => array_values(array_filter([
                self::plain($primarySubject['name'] ?? ''),
                (string) ($primarySubject['slug'] ?? ''),
                (string) ($primarySubject['id'] ?? ''),
            ])),
            'subjects' => array_merge(
                $subjects['names'],
                array_column($subjects['tags'], 'slug'),
                array_map('strval', array_column($subjects['tags'], 'id'))
            ),
            'subject_type' => $subjects['types'],
        ];

        foreach ($route['accounts'] ?? [] as $account) {
            $accountId = (string) ($account['id'] ?? '');
            $platform = sanitize_key((string) ($account['platform'] ?? ''));
            if ($accountId === '' || $platform === '' || isset($accountIds[$accountId]) || !($account['enabled'] ?? true)) {
                continue;
            }
            $knownPlatform = (string) ($knownChannels[$accountId]['platform'] ?? '');
            if ($platform !== $knownPlatform && !($platform === 'x' && $knownPlatform === 'twitter') && !($platform === 'twitter' && $knownPlatform === 'x')) {
                $result['unavailable_accounts'][] = $accountId;
                continue;
            }
            $accountIds[$accountId] = true;
            $platformSettings = self::platform($settings['platforms'] ?? [], $platform);
            $platformOverride = self::platform($overrides['platforms'] ?? [], $platform);
            $channel = (string) ($account['name'] ?? $knownChannels[$accountId]['name'] ?? $accountId);
            $values = array_replace($context, ['platform' => $platform, 'channel' => $channel, 'account_id' => $accountId]);
            $ruleValues = [
                'author' => array_merge([$context['author'], (string) $post->post_author], (array) ($meta['author_rule_values'] ?? [])),
                'brand' => [$context['brand'], $context['brand_id']],
                'category' => $terms['category']['lookup'] ?? [],
                'tag' => $terms['post_tag']['lookup'] ?? [],
                'subject' => $subjectRuleValues['subject'],
                'subjects' => $subjectRuleValues['subjects'],
                'subject_type' => $subjectRuleValues['subject_type'],
                'channel' => [$channel, $accountId, $platform],
                'taxonomy' => array_merge(array_keys($assignedTaxonomies), ...array_column($assignedTaxonomies, 'lookup')),
                'sponsored' => self::truthy($context['sponsored']),
                'syndicated' => self::truthy($context['syndicated']),
            ];
            foreach ($terms as $taxonomy => $valuesForTaxonomy) {
                $ruleValues['taxonomy:' . $taxonomy] = $valuesForTaxonomy['lookup'];
            }
            foreach ($conditionFields as $key => $value) {
                $ruleValues['field:' . $key] = $value;
            }
            $policy = [
                'enabled' => $platformSettings['enabled'] ?? true,
                'mode' => $settings['mode'] ?? 'verified',
                'delay' => $settings['delay'] ?? 0,
                'template' => self::first($templates[$platformSettings['template_id'] ?? ''] ?? '', $platformSettings['template'] ?? '', $templates[$route['template_id'] ?? ''] ?? '', $route['template'] ?? '', $settings['template'] ?? '', self::DEFAULT_TEMPLATE),
                'account_ids' => null,
            ];

            foreach ($rules as $rule) {
                if (($rule['enabled'] ?? true) && self::matches($rule, array_replace($values, $ruleValues))) {
                    $policy = array_replace($policy, array_intersect_key($rule['actions'] ?? [], $policy));
                    $result['matches'][] = [
                        'id' => (string) ($rule['id'] ?? ''),
                        'name' => (string) ($rule['name'] ?? ''),
                        'priority' => (int) ($rule['priority'] ?? 0),
                        'account_id' => $accountId,
                        'platform' => $platform,
                    ];
                }
            }

            $policy = array_replace($policy, array_intersect_key($overrides, $policy));
            $targetAccounts = $policy['account_ids'];
            if (!($platformOverride['enabled'] ?? $policy['enabled']) || (is_array($targetAccounts) && !in_array($accountId, array_map('strval', $targetAccounts), true))) {
                continue;
            }

            $platformImages = $images;
            if ($platform === 'pinterest' && !empty($meta['pinterest_image'])) {
                $platformImages['og'] = self::first(self::image($meta['pinterest_image']), $images['og']);
            }
            [$image, $imageSource] = self::pick($platformImages, $settings['image_priority'] ?? []);
            $mediaId = (int) ($platformOverride['media_id'] ?? $overrides['media_id'] ?? 0);
            $selectedImage = $mediaId > 0 ? self::image($mediaId) : $image;
            $mediaUrl = $allowMedia ? $selectedImage : '';
            $values['media_url'] = $mediaUrl;
            $values['image_url'] = $mediaUrl;
            $values['featured_image'] = $allowMedia ? $images['featured'] : '';
            $values['featured_image_url'] = $values['featured_image'];
            foreach (['og_image', 'pinterest_image'] as $imageVariable) {
                $values['field:' . $imageVariable] = $values[$imageVariable] = $allowMedia ? self::image($meta[$imageVariable] ?? '') : '';
            }
            $values['hashtags'] = self::hashtags([$values['hashtags'], $platformSettings['hashtags'] ?? []]);
            $manual = self::plain($platformOverride['text'] ?? $platformOverride['caption'] ?? '');
            $templateId = (string) ($platformOverride['template_id'] ?? '');
            if ($manual === '' && !isset($templates[$templateId])) {
                $manual = self::plain($overrides['text'] ?? '');
            }
            $template = self::first($templates[$templateId] ?? '', $policy['template'], self::DEFAULT_TEMPLATE);
            $text = $manual !== '' ? $manual : self::render($template, $values);
            if (!preg_match('~(?:^|[\s(<])' . preg_quote($publicationUrl, '~') . '(?=$|[\s)>!?.,])~u', $text)) {
                $text = trim($text . "\n\n" . $publicationUrl);
            }

            $offset = (int) ($platformOverride['delay'] ?? $platformSettings['delay'] ?? 0);
            $release = $publication > 0 ? $publication + 60 * ((int) $policy['delay'] + $offset) : 0;
            $release = max($release, $publication, $manualSchedule, $embargo);
            $mode = (string) $policy['mode'];
            if (($record['recall_state'] ?? '') === 'replacement') $mode = 'manual';
            if (!in_array($mode, ['verified', 'direct', 'delayed', 'manual'], true)) {
                $mode = 'verified';
            }

            $validation = self::validate($platform, $text, $mediaUrl, $platformSettings);
            if ($mediaId > 0 && $selectedImage === '') {
                $validation = 'Select an available image attachment for this destination.';
            }
            $channelItem = [
                'post_id' => $id,
                'brand_id' => (string) $route['brand_id'],
                'account_id' => $accountId,
                'platform' => $platform,
                'channel' => $channel,
                'text' => $text,
                'url' => $publicationUrl,
                'publication_url' => $publicationUrl,
                'canonical_url' => $canonicalUrl,
                'media_url' => $mediaUrl,
                'media_deferred' => !$allowMedia && $selectedImage !== '',
                'release_gmt' => $release ? gmdate('Y-m-d H:i:s', $release) : null,
                'embargo_gmt' => $embargo ? gmdate('Y-m-d H:i:s', $embargo) : null,
                'mode' => $mode,
                'ownership' => $overrides['ownership'] ?? $settings['ownership'] ?? 'preserve',
                'validation' => $validation,
                'character_limit' => self::characterLimit($platform, $mediaUrl, $platformSettings),
                'customized' => ($manual !== '' || $templateId !== '' || !empty($platformOverride['media_id']) || isset($platformOverride['delay'])),
                'description_source' => $manual !== '' ? 'manual' : $descriptionSource,
                'image_source' => $mediaId > 0 ? 'manual' : $imageSource,
            ];
            if ($editorPreview) {
                $channelItem['preview_media_url'] = $selectedImage;
            }
            $channelItems[] = $channelItem;
        }

        $result['channels'] = $channelItems;
        $groups = [];
        foreach ($channelItems as $c) {
            $sig = hash('sha256', serialize([$c['brand_id'], $c['text'], $c['media_url'], $c['release_gmt'], $c['embargo_gmt'], $c['mode'], $c['ownership']]));
            $groups[$sig][] = $c;
        }
        $groups = array_values($groups);
        usort($groups, static function (array $a, array $b): int {
            $aCustomized = !in_array(false, array_column($a, 'customized'), true);
            $bCustomized = !in_array(false, array_column($b, 'customized'), true);
            if ($aCustomized !== $bCustomized) {
                return $aCustomized <=> $bCustomized;
            }
            return count($b) <=> count($a);
        });
        $usedKeys = [];
        foreach ($groups as $group) {
            $first = $group[0];
            $groupAccountIds = array_values(array_unique(array_column($group, 'account_id')));
            sort($groupAccountIds);
            $groupPlatforms = array_values(array_unique(array_column($group, 'platform')));
            $bundleKey = 'bundle:' . $first['brand_id'];
            if (!isset($usedKeys[$bundleKey])) {
                $groupKey = $bundleKey;
            } else {
                $platformKey = 'custom:' . $first['platform'];
                $groupKey = !isset($usedKeys[$platformKey]) ? $platformKey : ('custom:' . $first['account_id']);
            }
            $usedKeys[$groupKey] = true;

            $validations = [];
            $strictestLimit = 0;
            $limitPlatform = '';
            foreach ($group as $c) {
                if ($c['validation'] !== '') {
                    $validations[] = count($group) > 1 ? ucfirst($c['platform']) . ': ' . $c['validation'] : $c['validation'];
                }
                $cLimit = (int) ($c['character_limit'] ?? 0);
                if ($cLimit > 0 && ($strictestLimit === 0 || $cLimit < $strictestLimit)) {
                    $strictestLimit = $cLimit;
                    $limitPlatform = $c['platform'];
                }
            }
            $bundled = [
                'post_id' => $first['post_id'],
                'brand_id' => $first['brand_id'],
                'account_id' => $groupKey,
                'account_ids' => $groupAccountIds,
                'platform' => count($groupPlatforms) === 1 ? $groupPlatforms[0] : 'multi',
                'platforms' => $groupPlatforms,
                'text' => $first['text'],
                'url' => $first['url'],
                'publication_url' => $first['publication_url'],
                'canonical_url' => $first['canonical_url'],
                'media_url' => $first['media_url'],
                'media_deferred' => $first['media_deferred'],
                'release_gmt' => $first['release_gmt'],
                'embargo_gmt' => $first['embargo_gmt'],
                'mode' => $first['mode'],
                'ownership' => $first['ownership'],
                'validation' => implode(' ', $validations),
                'character_limit' => $strictestLimit,
                'limit_platform' => $limitPlatform,
                'description_source' => $first['description_source'],
                'image_source' => $first['image_source'],
                'channels' => array_map(static fn (array $c): array => [
                    'account_id' => $c['account_id'],
                    'platform' => $c['platform'],
                    'channel' => $c['channel'],
                    'validation' => $c['validation'],
                    'character_limit' => $c['character_limit'],
                ], $group),
            ];
            if ($editorPreview && array_key_exists('preview_media_url', $first)) {
                $bundled['preview_media_url'] = $first['preview_media_url'];
            }
            $result['items'][] = $bundled;
        }

        if (!$accountIds && $result['unavailable_accounts']) {
            $result['error'] = 'The brand route has no connected channels. Refresh Ocoya accounts and review this route.';
        }
        return $result;
    }

    private static function publicationUrl(object $post): string {
        $url = '';
        if (in_array($post->post_status, ['draft', 'pending', 'future'], true)) {
            if (!function_exists('get_sample_permalink') && defined('ABSPATH')) {
                require_once ABSPATH . 'wp-admin/includes/post.php';
            }
            if (function_exists('get_sample_permalink')) {
                [$sample, $slug] = get_sample_permalink($post->ID);
                $url = str_replace(['%postname%', '%pagename%'], $slug, $sample);
            }
        }
        if ($url === '') {
            $url = get_permalink($post->ID);
        }
        return self::url(apply_filters('cgm_sp_publication_url', $url, $post));
    }

    private static function url($value): string {
        $url = is_string($value) ? trim($value) : '';
        $parts = $url !== '' ? wp_parse_url($url) : false;
        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }
        return esc_url_raw($url, ['http', 'https']);
    }

    private static function host(string $url): string {
        return strtolower(rtrim((string) wp_parse_url($url, PHP_URL_HOST), '.'));
    }

    private static function route(string $host, array $routes): array|string {
        $exact = [];
        $fallback = [];
        foreach ($routes as $route) {
            $domains = array_map(static fn ($domain): string => strtolower(rtrim(trim((string) $domain), '.')), $route['domains'] ?? []);
            if (in_array($host, $domains, true)) {
                $exact[] = $route;
            } elseif (in_array('*', $domains, true)) {
                $fallback[] = $route;
            }
        }
        $matches = $exact ?: $fallback;
        if (!$matches) {
            return 'No brand route matches this article domain.';
        }
        $active = array_values(array_filter($matches, static fn (array $route): bool => (bool) ($route['enabled'] ?? true)));
        if (count($active) > 1) {
            return 'Multiple brand routes match this article domain.';
        }
        if (empty($active[0]['brand_id'])) {
            return 'The matching brand route is disabled or missing its brand ID.';
        }
        return $active[0];
    }

    private static function metadata(object $post, array $mapping): array {
        $id = (int) $post->ID;
        $metadata = [];
        foreach (array_replace(self::META_KEYS, $mapping) as $key => $sources) {
            $sources = array_unique(array_merge((array) $sources, self::META_KEYS[$key] ?? []));
            foreach ($sources as $source) {
                $value = self::metaValue($id, (string) $source, isset($mapping[$key]));
                if (self::present($value)) {
                    $metadata[$key] = $value;
                    break;
                }
            }
        }
        $metadata += self::integrationMetadata($post, $metadata);
        $filtered = apply_filters('cgm_sp_metadata', $metadata, $id);
        return is_array($filtered) ? $filtered : $metadata;
    }

    private static function metaValue(int $id, string $source, bool $mapped) {
        if (str_starts_with($source, 'acf:')) {
            $key = substr($source, 4);
            $field = function_exists('get_field') ? get_field($key, $id) : false;
            return $field === false || $field === null ? get_post_meta($id, $key, true) : $field;
        }
        if (str_starts_with($source, 'meta:')) {
            return get_post_meta($id, substr($source, 5), true);
        }
        // "nexus:" reads a field of the linked title. "cgmrs:" is the older name: the article's own value comes first there.
        if (preg_match('/^(nexus|cgmrs):(.+)$/', $source, $match)) {
            $own = $match[1] === 'cgmrs' ? get_post_meta($id, $match[2], true) : '';
            if (self::present($own)) {
                return $own;
            }
            if (function_exists('cgm_nexus_get_field')) {
                return cgm_nexus_get_field($match[2], $id);
            }
            return function_exists('cgmrs_get_field') ? cgmrs_get_field($match[2], $id) : '';
        }
        $value = get_post_meta($id, $source, true);
        if (!self::present($value) && $mapped && function_exists('get_field')) {
            $field = get_field($source, $id);
            return $field === false ? '' : $field;
        }
        return $value;
    }

    private static function integrationMetadata(object $post, array $known): array {
        $result = [];
        if (class_exists('CGM_Authors') && is_callable(['CGM_Authors', 'instance'])) {
            $authors = \CGM_Authors::instance();
            if (is_callable([$authors, 'get_author_credits'])) {
                $credits = $authors->get_author_credits((int) $post->ID);
                $names = array_values(array_filter(array_column($credits, 'name')));
                $result['author'] = $names[0] ?? '';
                $result['authors'] = $names;
                $result['author_rule_values'] = array_merge($names, array_column($credits, 'id'));
            }
        }
        if (class_exists('CGM_Kit') && is_callable(['CGM_Kit', 'resolve']) && is_callable(['CGM_Review', 'settings'])) {
            $review = \CGM_Review::settings();
            $score = $known['review_score'] ?? \CGM_Kit::resolve($review['score'] ?? '', $post);
            if (self::present($score)) {
                $result['review_score'] = $score;
                $result['product_name'] = \CGM_Kit::resolve($review['item_name'] ?? '', $post);
            }
        }
        $title = Nexus::title((int) $post->ID);
        if ($title) {
            $result += $title;
        } elseif (!defined('CGM_NEXUS_CONNECT') && function_exists('cgmrs_fields_api') && function_exists('cgmrs_field')) {
            $registry = cgmrs_fields_api();
            $game = is_callable([$registry, 'resolve_target']) ? $registry->resolve_target($post, 'game') : null;
            if ($game && is_post_publicly_viewable($game) && empty($game->post_password)) {
                $result['game_name'] = $game->post_title;
                foreach (['developer' => 'developers', 'publisher' => 'publishers', 'release_date' => 'release_date'] as $key => $gameField) {
                    $result[$key] = self::first(cgmrs_field($gameField, $game, ['format' => 'text', 'plain' => true]), cgmrs_field($key, $game));
                }
            }
        }
        foreach (self::TLDR_FIELDS as $key) {
            $bullets = self::metaValue((int) $post->ID, 'acf:' . $key, false);
            if (is_string($bullets) && trim($bullets) !== '' && !is_numeric($bullets)) {
                $bullets = preg_split('/\r?\n/u', $bullets);
            }
            if (!is_array($bullets)) {
                continue;
            }
            $bullets = array_values(array_filter(array_map([self::class, 'plain'], $bullets)));
            for ($index = 0; $index < min(3, count($bullets)); ++$index) {
                $result['tldr_' . ($index + 1)] = $bullets[$index];
            }
            if ($bullets) {
                break;
            }
        }
        return $result;
    }

    private static function taxonomies(object $post): array {
        $result = [];
        foreach (get_object_taxonomies($post->post_type) as $taxonomy) {
            $result[$taxonomy] = ['names' => [], 'lookup' => []];
            $terms = get_the_terms($post->ID, $taxonomy);
            if (!is_array($terms)) {
                continue;
            }
            foreach ($terms as $term) {
                $result[$taxonomy]['names'][] = $term->name;
                $result[$taxonomy]['lookup'][] = $term->name;
                $result[$taxonomy]['lookup'][] = $term->slug;
                $result[$taxonomy]['lookup'][] = (string) $term->term_id;
            }
        }
        return $result;
    }

    private static function context(object $post, array $meta, array $terms, array $subjects, array $route, string $url, string $canonicalUrl, string $host, int $publication, array $subjectConfig = []): array {
        $variables = array_fill_keys(array_keys(self::META_KEYS), '');
        foreach ($meta as $key => $value) {
            $variables[$key] = self::plain($value);
            $variables['field:' . $key] = $variables[$key];
        }
        $categories = $terms['category']['names'] ?? [];
        $tags = $terms['post_tag']['names'] ?? [];
        $subjectsEnabled = !empty($subjectConfig['enabled']);
        $subjectNames = $subjectsEnabled ? ($subjects['names'] ?? []) : [];
        $subjectHashtags = $subjectsEnabled ? ($subjects['hashtags'] ?? []) : [];
        $primary = $subjectsEnabled ? ($subjects['primary'] ?: ($subjects['tags'][0] ?? null)) : null;
        // Subjects replace raw post tags in {hashtags} only when configured and present.
        $useSubjects = $subjectsEnabled && $subjectNames;
        $source = $subjectConfig['source'] ?? 'nexus';
        $mergeSubjectHashtags = $useSubjects && !empty($subjectConfig['hashtags']) && $source !== 'tags';
        $replaceTags = $useSubjects && !empty($subjectConfig['hashtags']) && $source === 'nexus';
        $headline = self::first($variables['headline'], self::plain($post->post_title));
        $excerpt = self::plain($post->post_excerpt);
        $author = self::first(self::plain($meta['author'] ?? ''), self::plain(get_the_author_meta('display_name', (int) $post->post_author)));
        $siteName = self::plain(get_bloginfo('name'));
        $timezone = wp_timezone();
        if (!empty($route['timezone'])) {
            try {
                $timezone = new \DateTimeZone($route['timezone']);
            } catch (\Exception $exception) {
                // Keep the WordPress timezone when an imported route has an invalid identifier.
            }
        }
        $date = $publication > 0 ? (new \DateTimeImmutable('@' . $publication))->setTimezone($timezone) : null;

        return array_replace($variables, [
            'headline' => $headline,
            'title' => $headline,
            'article_url' => $url,
            'url' => $url,
            'permalink' => $url,
            'canonical_url' => $canonicalUrl,
            'excerpt' => $excerpt,
            'dek' => self::plain($meta['dek'] ?? $excerpt),
            'author' => $author,
            'authors' => self::first(self::plain($meta['authors'] ?? ''), $author),
            'publication' => $siteName,
            'site_name' => $siteName,
            'brand' => self::plain($route['brand_name'] ?? $route['brand_id']),
            'brand_id' => $route['brand_id'],
            'domain' => $host,
            'category' => self::plain($categories[0] ?? ''),
            'categories' => self::plain($categories),
            'tag' => self::plain($tags[0] ?? ''),
            'tags' => self::plain($tags),
            'subject' => self::plain($primary['name'] ?? ''),
            'subjects' => self::plain($subjectNames),
            'subject_hashtags' => implode(' ', $subjectHashtags),
            'subject_type' => self::plain($primary['type_label'] ?? ''),
            'hashtags' => self::hashtags([$mergeSubjectHashtags ? $subjectHashtags : [], $replaceTags ? [] : $tags, $meta['hashtags'] ?? '', $route['hashtags'] ?? []]),
            'post_type' => $post->post_type,
            'status' => $post->post_status,
            'publication_date' => $date?->format('Y-m-d') ?? '',
            'publish_date' => $date?->format('Y-m-d') ?? '',
            'publish_time' => $date?->format('H:i') ?? '',
            'publish_datetime' => $date?->format(DATE_ATOM) ?? '',
        ]);
    }

    private static function platform(array $platforms, string $platform): array {
        $alias = ['twitter' => 'x', 'x' => 'twitter'];
        return $platforms[$platform] ?? $platforms[$alias[$platform] ?? ''] ?? [];
    }

    private static function pick(array $candidates, array $priority): array {
        foreach (array_unique(array_merge($priority, array_keys($candidates))) as $source) {
            if (!empty($candidates[$source])) {
                return [$candidates[$source], $source];
            }
        }
        return ['', ''];
    }

    private static function image($value): string {
        if (is_array($value)) {
            $value = $value['ID'] ?? $value['id'] ?? $value['url'] ?? '';
        }
        if (is_numeric($value)) {
            $id = (int) $value;
            $value = $id && wp_attachment_is_image($id) ? wp_get_attachment_image_url($id, 'full') : '';
        }
        return self::url($value);
    }

    private static function first(string ...$options): string {
        foreach ($options as $option) {
            if (trim($option) !== '') {
                return $option;
            }
        }
        return '';
    }

    private static function present($value): bool {
        return $value !== '' && $value !== null && $value !== [];
    }

    private static function truthy($value): bool {
        return self::present($value) && !in_array(strtolower(self::plain($value)), ['', '0', 'false', 'no', 'off'], true);
    }

    private static function plain($value): string {
        if (is_array($value)) {
            return implode(', ', array_filter(array_map([self::class, 'plain'], $value), static fn (string $item): bool => $item !== ''));
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (!is_scalar($value)) {
            return '';
        }
        return trim(wp_strip_all_tags(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    private static function hashtags(array $inputs): string {
        $hashtags = [];
        foreach ($inputs as $input) {
            foreach ((array) $input as $entry) {
                foreach (preg_split('/[,;\r\n]+|\s+(?=#)/u', self::plain($entry)) ?: [] as $tag) {
                    $tag = preg_replace('/[^\p{L}\p{N}_]/u', '', $tag) ?? '';
                    if ($tag !== '' && !isset($hashtags[self::lower($tag)])) {
                        $hashtags[self::lower($tag)] = '#' . $tag;
                    }
                }
            }
        }
        return implode(' ', $hashtags);
    }

    private static function timestamp($value): int {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?$/', $value)) {
            return 0;
        }
        try {
            $date = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
            if (\DateTimeImmutable::getLastErrors()) {
                return 0;
            }
            return max(0, $date->getTimestamp());
        } catch (\Exception $exception) {
            return 0;
        }
    }

    private static function postTimestamp(object $post): int {
        if (!in_array($post->post_status, ['future', 'publish'], true)) {
            return 0;
        }
        $utc = self::timestamp($post->post_date_gmt);
        if ($utc) {
            return $utc;
        }
        $local = get_gmt_from_date($post->post_date);
        return self::timestamp($local);
    }

    private static function matches(array $rule, array $context): bool {
        $conditions = $rule['conditions'] ?? [];
        if (!$conditions) {
            return true;
        }
        $matchAny = ($rule['match'] ?? 'all') === 'any';
        foreach ($conditions as $condition) {
            $field = (string) ($condition['field'] ?? '');
            $operator = (string) ($condition['operator'] ?? 'equals');
            $matched = array_key_exists($field, $context) && self::condition($context[$field], $operator, $condition['value'] ?? '');
            if ($matched === $matchAny) {
                return $matchAny;
            }
        }
        return !$matchAny;
    }

    private static function condition($actual, string $operator, $expected): bool {
        if (in_array($operator, ['exists', 'not_exists'], true)) {
            return self::present($actual) === ($operator === 'exists');
        }
        if (in_array($operator, ['gt', 'gte', 'lt', 'lte'], true)) {
            if (!is_numeric($actual) || !is_numeric($expected)) {
                return false;
            }
            return match ($operator) {
                'gt' => $actual > $expected,
                'gte' => $actual >= $expected,
                'lt' => $actual < $expected,
                'lte' => $actual <= $expected,
            };
        }

        $baseOperator = match ($operator) {
            'not_equals', 'in', 'not_in' => 'equals',
            'not_contains' => 'contains',
            default => $operator,
        };
        if (in_array($operator, ['in', 'not_in'], true) && is_string($expected)) {
            $expected = explode(',', $expected);
        }
        $negative = in_array($operator, ['not_equals', 'not_contains', 'not_in'], true);
        foreach ((array) $actual as $left) {
            $isBoolean = is_bool($left);
            $left = self::lower(self::plain($left));
            foreach ((array) $expected as $right) {
                $right = self::lower(self::plain($right));
                if ($isBoolean && in_array($right, ['1', '0', 'yes', 'no', 'on', 'off'], true)) {
                    $right = self::plain(self::truthy($right));
                }
                $matched = match ($baseOperator) {
                    'equals' => $left === $right,
                    'contains' => $right !== '' && str_contains($left, $right),
                    'starts_with' => $right !== '' && str_starts_with($left, $right),
                    'ends_with' => $right !== '' && str_ends_with($left, $right),
                    default => false,
                };
                if ($matched) {
                    return !$negative;
                }
            }
        }
        return $negative;
    }

    private static function lower(string $value): string {
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    public static function render(string $template, array $context): string {
        $conditional = '/\[if\s+([\w:-]+)\]((?:(?!\[if\s|\[\/if\]).)*)\[\/if\]/s';
        for ($depth = 0; $depth < 10 && preg_match($conditional, $template); ++$depth) {
            $template = preg_replace_callback($conditional, static function (array $group) use ($context): string {
                [$yes, $no] = array_pad(explode('[else]', $group[2], 2), 2, '');
                return self::truthy($context[$group[1]] ?? '') ? $yes : $no;
            }, $template) ?? $template;
        }
        $text = preg_replace_callback('/\{([\w:-]+)\}/', static fn (array $group): string => self::plain($context[$group[1]] ?? ''), $template);
        return trim(preg_replace('/[ \t]+$/m', '', $text ?? $template) ?? $template);
    }

    public static function characterLimit(string $platform, string $mediaUrl = '', array $settings = []): int {
        $limit = (int) ($settings['character_limit'] ?? 0);
        if ($limit > 0) {
            return $limit;
        }
        return $platform === 'telegram' && $mediaUrl !== '' ? 1024 : (self::CHARACTER_LIMITS[$platform] ?? 0);
    }

    private static function validate(string $platform, string $text, string $mediaUrl, array $settings): string {
        if (in_array($platform, self::VIDEO_PLATFORMS, true) || ($settings['media_type'] ?? '') === 'video') {
            return 'This destination requires a video workflow. Image-only publishing is unavailable.';
        }
        $needsImage = in_array($platform, ['instagram', 'pinterest'], true) || !empty($settings['requires_media']);
        if ($needsImage && $mediaUrl === '') {
            return 'This destination requires an available image.';
        }
        if (preg_match('//u', $text) !== 1) {
            return 'This caption contains invalid Unicode characters.';
        }
        $limit = self::characterLimit($platform, $mediaUrl, $settings);
        $hashtagLimits = ['instagram' => 30, 'dribbble' => 12, 'tumblr' => 20];
        if (isset($hashtagLimits[$platform]) && preg_match_all('/(?<!\S)#[\p{L}\p{N}_]+/u', $text) > $hashtagLimits[$platform]) {
            return sprintf('This destination accepts up to %d hashtags.', $hashtagLimits[$platform]);
        }
        if (in_array($platform, ['twitter', 'x'], true)) {
            $text = preg_replace('~https?://[^\s]+~u', str_repeat('x', 23), $text) ?? $text;
            preg_match_all('/[\x{0000}-\x{10FF}\x{2000}-\x{200D}\x{2010}-\x{201F}\x{2032}-\x{2037}]|\X/u', $text, $characters);
            $length = 0;
            foreach ($characters[0] as $character) {
                $length += preg_match('/^[\x{0000}-\x{10FF}\x{2000}-\x{200D}\x{2010}-\x{201F}\x{2032}-\x{2037}]$/u', $character) ? 1 : 2;
            }
        } else {
            $length = preg_match_all('/\X/u', $text);
        }
        if ($limit > 0 && $length > $limit) {
            return sprintf('This caption exceeds the destination limit of %d characters.', $limit);
        }
        return '';
    }
}
