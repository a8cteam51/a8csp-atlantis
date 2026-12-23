# A8CSP Atlantis

> This is a public repository.

A8CSP Atlantis is a WordPress plugin from the Automattic Special Projects team
for operational management of partner sites. It provides a module framework for
admin messages, automatic update controls, tracking integrations, and footer
credit utilities.

## Using Atlantis Outside the Special Projects Team

Atlantis is built for the sites the Special Projects team manages, and the
repository is public so it can be read and forked. It is **unsupported** anywhere
else: use it at your own discretion.

A site that installs Atlantis is treated as an **unmanaged** site unless it is
explicitly marked otherwise. On an unmanaged site Atlantis:

- makes no request to any Special Projects service, and has no centralized
  autoupdate settings unless you configure an endpoint of your own;
- leaves automatic update emails to WordPress and your host;
- does not change the usage-tracking settings of WooCommerce or Sensei, and does
  not tag real-user-monitoring data;
- shows its admin screens to any administrator;
- outputs footer credit links with no referral parameters.

What it still does once activated is worth knowing before you install it. The
Autoupdates module takes over the automatic update schedule of plugins and core:
updates run inside fixed weekday windows, are held back for a few days after a
release, and stop over the year-end holidays. The Messages module creates a
database table and adds an encryption key to `wp-config.php`. Disable any module
you do not want from `Atlantis > Modules`, or with `wp atlantis module
deactivate <key>`.

See [Managed Sites](#managed-sites) for what marking a site as managed turns on.

Plugin metadata from `a8csp-atlantis.php`:

- Plugin name: `A8CSP Atlantis`
- Text domain: `a8csp-atlantis`
- Version: `1.7.1`
- Requires WordPress: `6.8+`
- Tested up to WordPress: `7.0`
- Requires PHP: `8.2+`
- License: GPL v3 or later

## Repository Layout

- `a8csp-atlantis.php` bootstraps the plugin, validates requirements, loads
  translations, registers the activation hook, and wires GitHub release update
  checks.
- `functions-bootstrap.php` contains bootstrap helpers, requirement notices, and
  activation-time compatibility with the legacy `plugin-autoupdate-filter`
  plugin.
- `functions.php` loads global helper wrappers from `includes/`.
- `src/` contains the PSR-4 plugin classes, module registry, settings UI,
  encryption component, REST controller, and WP-CLI commands.
- `src/Modules/` contains the Messages, Autoupdates, Tracking, Colophon, and Bot
  Protection modules. Each module has a nested README with more detailed
  behavior notes.
- `models/` contains the DB-backed message model and query/list-table support.
- `templates/` contains admin templates, including the message form.
- `assets/js/src/` and `assets/css/src/` are the editable JS and SCSS sources.
  Built assets are committed under `assets/js/build/` and `assets/css/build/`.
- `languages/` contains translation assets.
- `tests/` contains Codeception integration and end-to-end suites.
- `.agents/` and `AGENTS.md` contain assistant-facing project guidance.

## Modules

### Messages

The Messages module is mandatory. It creates the
`{$wpdb->prefix}a8csp_atlantis_messages` custom table and exposes an Atlantis
admin submenu for creating, editing, activating, deactivating, and deleting
messages. Message content is encrypted before storage. Messages can target or
exclude admin locations and render as admin notices for Automattician users.

More detail: `src/Modules/Messages/README.md`.

### Autoupdates

The Autoupdates module manages WordPress core, plugin, and theme automatic
updates through WordPress update filters. It applies allowed update windows,
holiday windows, plugin release delays, per-plugin filter toggles, and global
disable rules.

Core updates are only held back, never turned on: Atlantis keeps them inside the
update windows when WordPress or the host already allows them, and skips them
where core files are read-only, as on hosts that update core themselves. Major
core versions follow the site's own major-update setting
(`auto_update_core_major` or `allow_major_auto_core_updates`) instead of being
forced on inside the window.

Atlantis ships with no centralized settings endpoint. Without one the module
makes no remote request and runs on its local rules alone. To have a group of
sites follow shared settings, give each site the URL of an endpoint you run — see
[Centralized Autoupdate Settings](#centralized-autoupdate-settings). The payload
supports:

- `disable_all` to block all automatic updates.
- `canary_sites` to bypass plugin delay logic for selected hostnames.
- `disabled_plugins` to block specific plugins across connected sites.
- `notification_email` to send automatic update emails to one address instead
  of each site's own, and to force those emails on where a host turned them off.
  Where core files are read-only it also skips core's "update available" email,
  which would otherwise arrive for every release the host applies itself.

Once an endpoint is configured the module fails closed: if the endpoint cannot
be reached it keeps using the last payload it fetched for 24 hours, and after
that it stops all automatic updates until the endpoint answers again.

On activation, if `plugin-autoupdate-filter/plugin-autoupdate-filter.php` is
installed but inactive, Atlantis disables the Autoupdates module to avoid
unexpectedly taking over legacy update behavior.

More detail: `src/Modules/Autoupdates/README.md`.

### Tracking

The Tracking module only runs in production environments. On a
[managed site](#managed-sites) it automatically opts supported integrations into
usage or real-user monitoring:

- WooCommerce via `option_woocommerce_allow_tracking`.
- Sensei via the `sensei-settings` option.
- Bilmur via `https://s0.wp.com/wp-content/js/bilmur.min.js` and related RUM
  metadata.

On an unmanaged site the WooCommerce and Sensei settings are left as the site
owner set them, and Bilmur only runs when the site opts in with the
`WPCOMSP_BILMUR_*` constants.

More detail: `src/Modules/Tracking/README.md`.

### Colophon

The Colophon module registers a `team51_credits` action, the
`[team51-credits]` shortcode, and the `[team51-current-year]` shortcode for
standard footer credits. Output links can be adjusted with the
`team51_credit_links` filter. The links carry Special Projects referral
parameters on a [managed site](#managed-sites) only.

More detail: `src/Modules/Colophon/README.md`.

### Bot Protection

The Bot Protection module is the control plane for WP Cloud Bot Protection (the
external name for "blackbox") — login and password-reset gating shipped as the
`wpcloud-bot-protection` mu-plugin on WP Cloud sites. The module drives the
mu-plugin's `wpcloud_bot_protection_enable` filter from a single mandatory
`state` setting:

- `inherit` (default) registers nothing and leaves WP Cloud's own tiers to
  decide, so shipping the module changes no behavior.
- `off` forces protection disabled — a hard override even against a client-level
  rollout.

There is deliberately no `on`: in the currently deployed WP Cloud loader the
filter reliably *disables* but does not *enable*, so an `on` would be
indistinguishable from `inherit`. To enable a site, arm a tier — set
`WPC_BOT_PROTECTION_ENABLED = true` or have the client enabled via the platform
percentage rollout. The `off` setting is a no-op on non-WP-Cloud sites and where
the mu-plugin is absent.

The `state` applies uniformly across environments — staging/dev sites `inherit`
by default like production. A non-production site that runs login automation and
must stay clear is set to `off` explicitly.

More detail: `src/Modules/BotProtection/README.md`.

## Managed Sites

A managed site is one the Special Projects team runs. Atlantis reads that from
the `a8csp_atlantis_managed_site` option (`1` for managed), which the
`A8CSP_ATLANTIS_MANAGED_SITE` constant overrides when defined:

```sh
wp atlantis site status
wp atlantis site managed on
wp atlantis site managed off
```

A fresh install is unmanaged. A site that was already running Atlantis before
the flag existed is recorded as managed the first time it loads a release that
has it, so that an update changes nothing there; turn it off with
`wp atlantis site managed off`. The team's provisioning tools set the option
before installing the plugin.

Marking a site as managed turns on the behaviour that only makes sense for the
team's own sites:

- WooCommerce and Sensei usage tracking are forced on in production, and on
  WordPress.com the site's RUM data is tagged as a Special Projects site's.
- The `Atlantis` admin menu, the Modules and Messages screens, and message
  notices are limited to administrators with an Automattic email address.
- Only administrators can create application passwords. Existing ones keep
  working, and anyone can still revoke their own.
- Footer credit links carry Special Projects referral parameters.
- Admin notices about held-back updates name the Special Projects team as the
  contact.

It does not, by itself, connect the site to any centralized settings: that is a
separate setting, below.

## Centralized Autoupdate Settings

The Autoupdates module reads shared settings from an endpoint only when one is
configured. The URL comes from the `A8CSP_ATLANTIS_AUTOUPDATE_SETTINGS_URL`
constant when defined, otherwise from the `a8csp_atlantis_autoupdate_settings_url`
option, and can be changed with the `a8csp_atlantis_autoupdate_settings_url`
filter:

```sh
wp atlantis site settings-url https://example.com/wp-json/example/v1/settings/
wp atlantis site settings-url --clear
```

The endpoint must answer a `GET` with a JSON object holding any of the keys
listed under [Autoupdates](#autoupdates). The module asks with a two-second
timeout, caches the answer for five minutes, and only asks during admin, WP-Cron
and WP-CLI requests.

## Runtime Interfaces

Atlantis registers an `Atlantis` wp-admin menu for administrators — on a
[managed site](#managed-sites), only those with an Automattic email address.
Module enablement is managed from the `Atlantis > Modules` submenu.

The status REST endpoint is available to users who can `manage_options`:

```text
GET /wp-json/a8csp-atlantis/v1/status
```

The payload includes the plugin version, whether the site is managed, registered
module states, and the stored message count when the Messages table exists. The
Autoupdates entry reports whether a centralized settings endpoint is configured
(never the URL itself) and whether the site is currently failing closed.

A force-update-check REST endpoint, also gated on `manage_options`, lets fleet
tooling make the site re-detect a just-published plugin
release on demand — it clears the throttled `update_plugins` transient, flushes
WooCommerce.com's separate update cache, and re-runs the update check:

```text
POST /wp-json/a8csp-atlantis/v1/force-update-check
```

The payload reports whether the re-check completed (`refreshed`) and whether the
WooCommerce.com flush ran (`woocommerce`: `true`, `false`, or `null` when
WooCommerce is not present). When `refreshed` is `true` it also includes the
`last_checked` timestamp and the number of available `updates`; both keys are
omitted when `refreshed` is `false` (the re-check failed and the previous update
list was restored).

A file-hashes REST endpoint lets fleet tooling compare a site's code with the
repository it deploys from without downloading any files. It is gated on
`manage_options`, or `manage_network_options` on multisite:

```text
POST /wp-json/a8csp-atlantis/v1/file-hashes
{"paths": ["themes/example-theme", "mu-plugins/example-loader.php"], "exclude": ["themes/example-theme/node_modules"]}
```

Each path is a file or folder relative to `wp-content`; a path that leads outside
`wp-content`, or into `uploads`, is refused. The payload maps every file found,
relative to `wp-content`, to its git blob hash (`files`), the hash
`git hash-object --no-filters` gives the same contents, so it compares directly
with a repository tree. A symlink is hashed by its target, as git stores it, and
never followed.

An optional `exclude` list names files or folders to leave out of the folders in
`paths`, such as an installed `node_modules` that a deploy never touches. An
excluded folder is not opened, so what it holds does not count towards the limits
below. A path named in `paths` itself is always hashed, even if `exclude` covers it.

Paths that do not exist add nothing. What could not be read is listed in
`unreadable`: a file, a folder (standing for everything in it), or a requested
path below a symlinked or locked folder. A request naming more than 1,000 paths,
or holding more than 20,000 files and folders or 1 GB, is refused before any file is read.

When WP-CLI is available, the plugin registers:

```sh
wp atlantis module list
wp atlantis module status <key>
wp atlantis module activate <key>...
wp atlantis module deactivate <key>...
wp atlantis message list
wp atlantis message get <id>
wp atlantis module bot-protection status
wp atlantis module bot-protection set <inherit|off>
wp atlantis site status
wp atlantis site managed <on|off>
wp atlantis site settings-url <url>
wp atlantis site settings-url --clear
```

## Development Requirements

- PHP `8.2+`; CI currently runs PHP QA on `8.3` and syntax/tests across
  supported PHP versions.
- Composer.
- Node.js `20+`.
- npm `10+`.
- Docker for wp-env, integration tests, and end-to-end tests.

Install dependencies and build assets:

```sh
composer run-script packages-install
npm ci
npm run build
```

Run watch mode while editing assets:

```sh
npm run start
```

Start the wp-env environment:

```sh
npm run wp-env:start
```

The current `.wp-env.json` maps this repository into WordPress as
`wp-content/plugins/a8csp-plugin-scaffold`; the npm test scripts use that same
path.

## Quality Checks

Run the project lint commands before committing code changes:

```sh
composer run lint:php
npm run lint
```

The root README has an explicit markdown check:

```sh
npm run lint:readme-md
```

For README-only changes, also run:

```sh
git diff --check
```

## Tests

The Codeception suites are configured in `codeception.dist.yml`,
`tests/Integration.suite.yml`, and `tests/EndToEnd.suite.yml`. Local setup notes
are in `tests/README.md`.

Prepare the local test environment:

```sh
docker run -d --shm-size="2g" --net=host --name="selenium-chromium" selenium/standalone-chromium:latest
cp tests/.dist.env tests/.env
npm run wp-env:start
npm run tests:export-db
```

Run all tests:

```sh
npm run tests:run
```

Integration and end-to-end tests require Docker. On macOS, the test README notes
that Docker host networking must be enabled.

## Releases

GitHub releases trigger `.github/workflows/build-release.yml`. The workflow
validates Composer files, installs production PHP dependencies, runs `npm ci`
and `npm run build`, copies the plugin runtime files into an
`a8csp-atlantis/` release directory, and uploads a zip asset to the release.

Before publishing a release, update the version in:

- `a8csp-atlantis.php` (the plugin header `Version:` and the bootstrap `@version`)
- `package.json`
- `package-lock.json` (root `version` and `packages[""].version`)
- `README.md` (the `Version:` line above)

The `Version Consistency` workflow (`.github/workflows/version-consistency.yml`)
fails CI if these sources disagree.

Run `composer generate-autoloader` if local development reports missing
classmap-backed classes after changing generated/autoloaded PHP symbols.

## Maintenance Notes

- Edit source assets in `assets/js/src/` and `assets/css/src/`, then run
  `npm run build` so the committed build files stay current.
- Keep `composer.lock` and `package-lock.json` with dependency changes; CI and
  releases use both lockfiles.
- Do not edit generated dependency directories such as `vendor/` or
  `node_modules/`.
- Update `AGENTS.md` when architecture, module behavior, workflow commands, or
  assistant-facing project rules change.

## License

The plugin header and bundled `LICENSE` file identify this project as GPL v3 or
later.


