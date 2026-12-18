# Ocoya API integration

The adapter calls the REST API at `https://www.app.ocoya.com/api/_public/v1`. WordPress sends the key in the `X-API-Key` header over HTTPS with redirects disabled. Ocoya checks the key owner's current brand permissions on each request. [Authentication](https://docs.ocoya.com/authentication)

## Operations

| Operation | REST request | Handling |
| --- | --- | --- |
| Verify connection | `GET /me` | Validate the authenticated account ID. The adapter discards the email and other profile fields. |
| List and inspect brands | `GET /brands`, `GET /brands/{brandId}` | Return brand IDs and display names. |
| List channels | `GET /channels?brandId={brandId}` | Return the Ocoya channel ID, display name, and provider slug. X uses `twitter`. |
| Create a draft | `POST /post?brandId={brandId}` | Send `caption`, `mediaUrls`, and a `channelIds` array. Distribution is strictly opt-in per article; the worker bundles all selected channels sharing the same caption, media, and schedule into one Ocoya post (`channelIds`), only creating an additional post when a platform has explicit per-platform overrides. Omit `scheduledAt` for a draft. |
| Update a draft | `PATCH /post/{postId}` | Replace the caption, media, and channel selection. Send `scheduledAt: null` to keep the post unscheduled. An empty `mediaUrls` array removes previous media. |
| Schedule or unschedule | `PATCH /post/{postId}` | Send `scheduledAt` as UTC ISO 8601 to schedule or `null` to take it off the calendar. |
| Publish now | `PATCH /post/{postId}` | Send `publishNow: true` on the existing post. Read its status to confirm the outcome. |
| Read status | `GET /post/{postId}` | Read the group status, scheduled time, channel IDs, and caption from the post variation. |
| Delete | `DELETE /post/{postId}` | Remove the post and cancel provider schedules. Ocoya can also delete copies from social networks if the post was already published. Inspect `networkDeletes` for individual outcomes. |

[Account](https://docs.ocoya.com/api-reference/me) · [List brands](https://docs.ocoya.com/api-reference/list-all-owned-brands) · [Get brand](https://docs.ocoya.com/api-reference/get-a-brand) · [Channels](https://docs.ocoya.com/api-reference/list-all-connected-channels) · [Create](https://docs.ocoya.com/api-reference/create-a-scheduled-or-a-draft-post) · [Update](https://docs.ocoya.com/api-reference/update-post) · [Status](https://docs.ocoya.com/api-reference/get-post) · [Delete](https://docs.ocoya.com/api-reference/delete-post)

Create and update support an explicit adapter `scheduled_at` value for callers that intend to schedule. The WordPress `release_gmt` input is ignored by the HTTP adapter. The caption is sent as supplied, including the release permalink. Ocoya fetches media from publicly accessible URLs. The API allows up to ten attached URLs per post and the plugin sends at most one. Provider-specific size, format, caption, and media requirements still apply. [REST limitations](https://docs.ocoya.com/fundamentals/limitations) · [Channel limits](https://docs.ocoya.com/help/channel-limits)

Create and update responses acknowledge the post-group ID. The adapter uses that ID in subsequent REST calls and treats a publish-now acknowledgment as pending. A read of `POSTED` confirms publication. `NEEDS_ATTENTION` indicates partial success, so the adapter reports an unknown outcome and preserves the provider status. The REST status schema describes network variations in `posts[]` and channel references in `channels[]`. A variation alone does not confirm delivery. [Create](https://docs.ocoya.com/api-reference/create-a-scheduled-or-a-draft-post) · [Update](https://docs.ocoya.com/api-reference/update-post) · [Status](https://docs.ocoya.com/api-reference/get-post) · [Troubleshoot publishing](https://docs.ocoya.com/help/post-didnt-publish)

## Errors and retry timing

The adapter returns `WP_Error` with HTTP `status`, `retry_after` in seconds, and an `ambiguous` flag. It omits provider response bodies and transport messages from errors. WordPress transport failures, HTTP 408, server errors, unexpected redirects, and malformed successful mutation responses can leave the effect of the request uncertain. Ocoya's public references supply no idempotency key for post creation. Treat an ambiguous publish or schedule acknowledgment as a reason to reconcile the existing post before any repeat action. [Create](https://docs.ocoya.com/api-reference/create-a-scheduled-or-a-draft-post) · [Update](https://docs.ocoya.com/api-reference/update-post)

Ocoya documents a rate limit of 60 requests per minute. HTTP 429 uses the `Retry-After` or `X-RateLimit-Reset` header when available and the adapter falls back to 60 seconds. Ocoya's editor requires at least two minutes of lead time to schedule. The REST reference specifies a timezone-aware ISO 8601 timestamp and does not state a minimum. The adapter exposes two minutes as a conservative scheduling lead. [Rate limits](https://docs.ocoya.com/fundamentals/rate-limits) · [REST limitations](https://docs.ocoya.com/fundamentals/limitations) · [Editor scheduling](https://docs.ocoya.com/help/post-editor)

## Verification scope

The adapter is verified against the raw [OpenAPI YAML](https://docs.ocoya.com/openapi.yaml) (OpenAPI 3.1.0, Ocoya API v1.4.0). The server URL, `X-API-Key` security scheme, and all eight operations match: `GET /me`, `GET /brands`, `GET /brands/{brandId}`, `GET /channels?brandId=`, `POST /post?brandId=`, `PATCH /post/{postId}`, `GET /post/{postId}`, `DELETE /post/{postId}`. Request bodies (`caption`, `mediaUrls` up to ten, `channelIds`, `scheduledAt`, `publishNow`), the `postGroupId` acknowledgment, the eight-state status enum, the `networkDeletes` outcomes (`deleted`, `already-gone`, `unsupported`, `failed`), the no-delete-API networks (TikTok, Snapchat, Whop, Twitch), and the 60 requests per minute rate limit all match the adapter. `GET /post/{postId}` does not document `publishResults`; the adapter falls back to the `posts[]` variations, which the schema requires.

Live certification is still required before production release: scheduling and publication times on each connected platform, production cron execution, cache behaviour for the verified-release URL check, and recall outcomes against real network copies. The adapter test exercises the contracts with mocked WordPress HTTP responses; no external posts were published in development.

# CGM Nexus subjects integration

When the CGM Nexus plugin is active, the publisher pulls the subjects an article is classified with — games, topics, companies, franchises, platforms, people — as ready-to-use tags. The integration is read-only and never writes classification.

## Surfaces consumed

| Surface | Contract | Use |
| --- | --- | --- |
| PHP | `cgm_nexus_post_tags( $post_id, $args )` | Primary channel. Same-site call, no HTTP or authentication overhead. `$args`: `include_inherited` (bool), `types` (string[]), `limit` (int). |
| REST | `GET /cgm-nexus/v1/posts/{id}/tags` | Equivalent payload for external consumers; not called by this plugin. Published posts are public, drafts need edit access. |
| REST | `GET /cgm-nexus/v1/tags?post_ids=1,2,3` | Batch variant (up to 50 posts). |
| Action | `cgm_nexus_associations_changed( int $post_id, array $event )` | Fires after Nexus commits a subject change. The publisher flushes its per-request subject cache and requeues the article so captions re-plan. |

The payload contains `post_id`, `post_url`, `version`, `primary`, `tags[]` (id, name, disambiguator, type, type_label, role, origin, slug, hashtag, url, via), `names[]`, `hashtags[]` and `counts`. `CGM\SocialPublisher\Nexus::forPost()` normalizes it, drops malformed entries, caches per request only (queue workers always read fresh classification) and exposes the `cgm_sp_subjects` filter for adjustments.

## Settings

`Settings['subjects']` (saved under `cgm_sp_config`, editable under **Settings > Subjects and tags (CGM Nexus)**):

| Key | Default | Meaning |
| --- | --- | --- |
| `enabled` | `true` | Pull subjects from Nexus when available. |
| `source` | `nexus` | `{hashtags}` tag source: `nexus` (subjects replace raw post tags, falling back to tags when the article has no subjects), `both` (subjects then tags), `tags` (WordPress tags only). |
| `hashtags` | `true` | Include subject hashtags in `{hashtags}`. `{subject_hashtags}` is always available explicitly. |
| `include_inherited` | `false` | Also include subjects inherited from the Nexus relationship graph, not only editor choices. |
| `types` | `[]` | Restrict to subject types (for example `game`, `topic`); empty means all. |
| `limit` | `12` | Maximum subjects per article (1–50). |

Meta hashtags (`_cgm_hashtags`), route hashtags and platform hashtags are still merged after the tag source. Manual and platform captions are unaffected.

## Template variables and rules

| Variable | Value |
| --- | --- |
| `{subject}` | Primary subject name, or the first subject when no primary is set. |
| `{subjects}` | Comma-separated subject names. |
| `{subject_hashtags}` | Space-separated subject hashtags, for example `#ResidentEvil4 #SurvivalHorror`. |
| `{subject_type}` | Primary subject type label, for example `Game`. |

Rule conditions can match `subject` (primary name, slug or entity ID), `subjects` (all names, slugs and IDs) and `subject_type` (any subject type on the article). Conditional blocks work as usual: `[if subject_hashtags]{subject_hashtags}[/if]`.

The editor modal shows the article's subjects as chips, the article REST detail (`GET /cgm-sp/v1/posts/{id}`) includes a `subjects` payload, and Diagnostics lists CGM Nexus under Integrations. When Nexus is inactive, disabled, or the article has no subjects, every subject variable is empty and WordPress tags remain the hashtag source.
