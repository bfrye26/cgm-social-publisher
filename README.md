# CGM Social Publisher

CGM Social Publisher is a WordPress plugin for preparing and verifying editorial social distribution through the [Ocoya](https://www.ocoya.com/) API.

> **Release status:** `1.2.0` adds captions for every type of title through CGM Nexus 7.4. `1.1.0` added bundled multi-channel Ocoya posts, strict per-article opt-in, channel presets, and post-list social status/bulk actions on top of the first stable release. The Ocoya adapter contract is verified against the raw OpenAPI specification (API v1.4.0) and live credentials and account discovery are verified. Operational certification — platform delivery, production cron, cache behaviour, and recall against real network copies — is completed with a disposable article; review the certification checklist and operational warnings in [readme.txt](readme.txt) before relying on it for editorial distribution.

## Requirements

- WordPress 6.9 or later
- PHP 8.1 or later
- An Ocoya API key for the intended brands and connected channels
- Action Scheduler 4.2.0 (bundled under `vendor/woocommerce/action-scheduler`; an existing compatible installation can stay active)
- Optional: CGM Nexus for curated article subjects (tags and hashtags)

## Installation

Download the installable ZIP from the [Releases page](https://github.com/bfrye26/cgm-social-publisher/releases), then upload it under **Plugins > Add New > Upload Plugin** and activate it. The release ZIP is self-contained and includes Action Scheduler.

After activation:

1. Open **Social Publisher > Social Accounts**.
2. Enter an Ocoya API key and save. Distribution starts disabled.
3. Map the article hostname to a test brand and isolated accounts.
4. Select post types and enable publishing in **Social Publisher > Settings**.

See [readme.txt](readme.txt) for installation steps, operating modes, recall behaviour, integrations, and the certification checklist. See [API.md](API.md) for the Ocoya REST integration details.

## CGM Nexus subjects

When CGM Nexus is active, the publisher pulls the subjects an article is classified with (games, topics, companies, franchises, platforms, people) through Nexus's read-only post tags API. Subjects feed the `{subject}`, `{subjects}`, `{subject_hashtags}` and `{subject_type}` template variables, the `{hashtags}` variable, and the `subject`, `subjects` and `subject_type` rule fields. Configure the behaviour under **Social Publisher > Settings > Subjects and tags (CGM Nexus)**; without Nexus, WordPress tags remain the source. Subject changes in Nexus requeue the article automatically. See [API.md](API.md) for the contract.

With CGM Nexus 7.4 or later, captions can also use facts of the title the article is mostly about: `{title_name}`, `{title_type}` ("Movie", "Webcam"), `{title_url}` (only when readers can open its page), `{creators}` (directors, authors or designers), `{series}`, `{platforms}`, `{developer}`, `{publisher}`, `{release_date}` and `{review_score}`. A custom field on the article with the same meaning wins. `{game_name}` is filled for games only.

## Development

The plugin loads its PHP classes from `includes/` and enqueues the prebuilt assets in `assets/`. There is no asset build step in this repository.

Composer installs the bundled scheduling dependency:

```sh
composer install
```

`vendor/` is committed because the plugin ZIP must be self-contained.

## License

GPL-3.0-or-later. See [LICENSE](LICENSE). Action Scheduler is distributed under GPLv3; its license is included at `vendor/woocommerce/action-scheduler/license.txt`.
