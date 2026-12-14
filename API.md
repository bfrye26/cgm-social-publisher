# Ocoya API integration

The adapter calls the REST API at `https://www.app.ocoya.com/api/_public/v1`. WordPress sends the key in the `X-API-Key` header over HTTPS with redirects disabled. Ocoya checks the key owner's current brand permissions on each request. [Authentication](https://docs.ocoya.com/authentication)

## Operations

| Operation | REST request | Handling |
| --- | --- | --- |
| Verify connection | `GET /me` | Validate the authenticated account ID. The adapter discards the email and other profile fields. |
| List and inspect brands | `GET /brands`, `GET /brands/{brandId}` | Return brand IDs and display names. |
| List channels | `GET /channels?brandId={brandId}` | Return the Ocoya channel ID, display name, and provider slug. X uses `twitter`. |
| Create a draft | `POST /post?brandId={brandId}` | Send `caption`, `mediaUrls`, and a `channelIds` array. The worker uses one destination per draft for independent retries and overrides. Omit `scheduledAt` for a draft. |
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

The [documentation index](https://docs.ocoya.com/llms.txt) links the [OpenAPI YAML](https://docs.ocoya.com/openapi.yaml). The raw YAML was unavailable in this environment. The rendered OpenAPI-backed REST reference and [Ocoya's REST example](https://www.ocoya.com/blog/n8n-social-media-posting-with-ocoya-api) supplied the endpoint and payload contracts. The adapter test exercises those contracts with mocked WordPress HTTP responses. An authenticated Ocoya account and connected social channels are needed to verify live scheduling, platform delivery, and the actual publication times.
