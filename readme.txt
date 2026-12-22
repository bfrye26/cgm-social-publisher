=== CGM Social Publisher ===
Requires at least: 6.9
Requires PHP: 8.1
Stable tag: 1.2.0
License: GPL-3.0-or-later

== Emergency social recall ==

The default 24-hour automatic policy can delete tracked social posts on unpublishing or password protection. For staging, choose confirm or disabled before enabling publishing. Review each destination in Overview. Manual recall applies to all tracked occurrences. Failed or ambiguous removals need direct inspection. Replacement drafts must be approved.

== Staging installation ==

1. Use a disposable WordPress staging site with an externally accessible HTTPS URL. Action Scheduler 4.2.0 is included under vendor/woocommerce/action-scheduler. An existing compatible installation can stay active.
2. Upload and activate CGM Social Publisher. As an administrator, open Social Publisher > Social Accounts, paste your Ocoya API key and select Save and test over HTTPS. Distribution starts disabled.
3. Action Scheduler checks the key and discovers accounts. Failed verification preserves the previous key. OpenSSL AES-256-GCM protects stored keys using WordPress salts. Re-enter the key after salt rotation. An optional non-empty CGM_SP_OCOYA_KEY constant in wp-config.php takes precedence. Removing it restores any previous plugin-managed key. Check or cancel pending remote schedules before switching accounts or removing access.
4. Map the full article hostname to a test brand and an isolated account. Avoid wildcard routes for editorial networks. Choose post types and enable publishing in Settings. Keep Verified publication selected and early image sharing off. Social drafts may still send unpublished text and the URL to Ocoya. Do not use confidential material without approval.
5. Schedule a disposable article. Confirm the draft in Ocoya. Change the title, image, slug and date. Verify the existing remote ID is retained. In Gutenberg click Social in the top toolbar or Social publishing in the More menu. Choose accounts, edit the shared caption, select an image and check the example post. Use Customize for one network. Save changes applies only to social settings. Advanced options contain approval, embargo, AI and delivery actions. Save article changes separately. Use Upcoming Releases to enrol selected existing future posts.
6. Confirm anonymous access to the published article returns HTTP 200 without redirection and the cgm-sp-article meta marker in wp_head. A challenge page, stale cache, redirect or missing marker blocks verified release. Test with a non-public test social account before enabling a production route.

== Modes and operations ==

Verified and manual release check public WordPress state, URL identity and timing. Manual also needs approval. Direct and delayed modes can publish independently if WordPress fails. Neither guarantees an embargo. Deferred media or insufficient lead time can hold distribution for local verification. Setting an embargo cannot recall an already published post.

The default remote edit policy preserves external changes. Investigate conflicts and unknown outcomes before retrying. A lost draft creation response without an ID requires manual reconciliation. Cancelling a schedule leaves the draft in Ocoya to avoid deleting published network copies. Check Ocoya directly for urgent failures. Never deactivate during a pending remote schedule without first confirming cancellation. Deactivation preserves local data.

Use a reliable cron runner at least every minute. With system cron, run wp cron event run --due-now regularly. Commands include wp cgm-social diagnostics, wp cgm-social reconcile and wp cgm-social run. The latter uses Action Scheduler's CLI runner. The plugin uses the cgm-sp action group. Check queue health in Diagnostics.

== Optional integrations ==

Map ACF, Meta Box or native meta keys in Settings. Use cgm_sp_publication_url to supply the primary public permalink, cgm_sp_metadata for metadata, cgm_sp_canonical_url for canonical selection and cgm_sp_provider for a replacement provider. Template example: {headline} [if review_score]({review_score})[/if] {article_url}. Alerts fire on cgm_sp_alert with article ID, severity and message.

When CGM Nexus is active, the publisher reads the subjects an article is classified with through the Nexus post tags API (cgm_nexus_post_tags; REST GET /cgm-nexus/v1/posts/{id}/tags). Subjects supply {subject}, {subjects}, {subject_hashtags} and {subject_type} template variables and the subject, subjects and subject_type rule fields. Settings > Subjects and tags controls the hashtag source (Nexus subjects, WordPress tags, or both), inherited subjects, subject types and the subject limit. Without Nexus or without subjects on an article, WordPress tags remain the fallback. Subject changes in Nexus requeue the article. The cgm_sp_subjects filter can adjust the normalized payload.

AI suggestions are manual. External services require CGM_SP_AI_KEY, model, pricing and a monthly budget. For a trusted local model define CGM_SP_AI_ENDPOINT as the full OpenAI-compatible chat completions URL in wp-config.php. Use a separate local credential where required. Keep unpublished AI input disabled unless approved. Review every suggestion, including links and scores.

== Changelog ==

= 1.2.0 =
* New, with CGM Nexus 7.4: captions can use facts of the title an article is about, for games, films, series, hardware, comics, books and tabletop games. New variables: {title_name}, {title_type}, {title_url}, {creators}, {series} and {platforms}. {developer}, {publisher}, {release_date} and {review_score} are filled for every type.
* Field sources can be written as nexus:field. The older cgmrs:field keeps working.
* Uses the public CGM Nexus functions. Older Nexus versions keep working.

= 1.1.0 =
* Bundled distribution: channels sharing the same caption, media and schedule are combined into one Ocoya post; explicit per-platform overrides create separate posts. Recall verifies removal per channel within a bundle.
* Strict per-article opt-in: nothing is sent to Ocoya unless sharing is explicitly enabled for the article (editor checkbox, post-list bulk actions, or the enroll action).
* Channel presets: reusable platform groups managed under Social Accounts, applied with one click in the editor.
* Social status column and Enable/Disable sharing bulk actions on the WordPress post lists.
* Editor sidebar panel with live status, toolbar status dot, and per-platform character limit display.
* Deliveries schema adds platforms and channel_ids columns (automatic upgrade); legacy per-channel rows remain readable.

= 1.0.0 =
* First stable release. The Ocoya adapter contract is verified against the raw OpenAPI specification (OpenAPI 3.1.0, API v1.4.0): endpoints, payloads, status enum, deletion outcomes and rate limits.
* Includes the beta.5 CGM Nexus subjects integration and the codebase cleanup pass.
* Operational certification (platform delivery, production cron, cache behaviour, recall) is completed as the first production act; see the certification checklist below.

= 1.0.0-beta.5 =
* Added CGM Nexus subjects integration: template variables, hashtag sources, rule fields, settings panel, editor subject chips and automatic requeue on subject changes.
* Cleanup pass: consistent formatting and file headers across all PHP classes, removed unused Store::recentDeliveries(), Store::logs() and Recall::WORKING, explicit editor capability list.

= 1.0.0-beta.4 =
* Staging beta baseline.

== Certification checklist ==

The adapter contract is verified against the raw Ocoya OpenAPI file (OpenAPI 3.1.0, API v1.4.0): endpoints, payloads, status enum, deletion outcomes and the 60 requests per minute limit all match; see API.md. Live credentials and account discovery are verified on the production install. Complete the remaining operational certification as the first production act, preferably with a disposable article and an isolated test destination before enabling a production route for editorial use:

1. Confirm Action Scheduler runs every minute on production (Diagnostics: queue health, next sweep). With system cron, run wp cron event run --due-now regularly.
2. Publish a disposable article in Verified publication mode. Confirm the draft appears in Ocoya with the expected caption, media and destination.
3. Confirm anonymous access to the article returns HTTP 200 without redirection and includes the cgm-sp-article meta marker; a challenge page, stale cache or redirect blocks verified release.
4. Let the verified release publish, then confirm the post on each destination network and check the actual publication time against the schedule.
5. Edit the article (title, image, slug, date) and confirm the existing remote ID is retained and the caption updates.
6. Unpublish or recall the test article and confirm removal on each network; networks without a delete API (TikTok, Snapchat, Whop, Twitch) need manual removal.
7. Spot-check UI accessibility and site-specific metadata (SEO plugins, custom fields) in the caption preview.

No external posts were published in development.
