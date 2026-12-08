# Configuration

This document explains how to run and configure DLSite List.

For runtime architecture and data flow, see [ARCHITECTURE.md](ARCHITECTURE.md).  
For test setup, commands, and coverage, see [TESTING.md](TESTING.md).

## Run the Application

### Docker

Docker is the recommended self-hosted setup.

Requires [Docker Engine 26.0+](https://docs.docker.com/engine) and [Docker Compose 2.34.0+](https://docs.docker.com/compose).

#### Published Docker Installation

Run the latest published release with:

```bash
docker compose -f oci://ghcr.io/arednel/dlsite-list:latest up -d -y
```

This fetches the published Compose application and pre-built application/web images from GHCR.

This starts:
- Laravel/PHP-FPM
- Laravel queue worker
- Nginx
- MySQL 8

The app container runs migrations during startup.

**After startup**

- DLSite List is available at `http://localhost:8080`.
- Authentication is disabled by default. To add a username and password, open `Options -> Authentication` and turn on `Require administrator login`.

Re-running the same command updates a `latest` installation to the current published Compose application and referenced images.

#### Local Docker Build

To build the Docker images from the checked-out source, run from the project root:

```bash
docker compose --env-file docker/.env.docker -f compose.dev.yaml up --build -d
```

**After startup**

- DLSite List is available at `http://localhost:8080`.
- Optional phpMyAdmin is disabled/commented out by default. If enabled in `compose.dev.yaml`, it is available at `http://localhost:8888`.
- Authentication is disabled by default. To add a username and password, open `Options -> Authentication` and turn on `Require administrator login`.

`compose.dev.yaml` is used for local Docker builds from the checked-out source. It builds the application and web server images from `docker/app.dockerfile` and `docker/web.dockerfile`, and reads local Docker settings from `docker/.env.docker`.

Local builds use the `dlsite-list-dev` Compose project name by default, keeping their containers, volumes, and other Docker resources separate from the published `dlsite-list` installation.

The test database/services are behind the Compose `test` profile and do not start with the normal application command.

Docker supports individual import ZIP parts up to 256 MiB by default. See [Docker Import Limits](#docker-import-limits) for configuration details.

#### Docker Secrets

For a published Docker installation, `APP_KEY` and `DB_PASSWORD` are generated automatically on first startup. Docker saves them in the `secrets` volume and reuses them on later starts.

For a local Docker build, leave `APP_KEY` and `DB_PASSWORD` empty in `docker/.env.docker` to use the same automatic generation. Non-empty values in the environment file override and replace the saved values.

Changing `DB_PASSWORD` after first startup does not change an existing MySQL account's password.

#### Upgrade an Existing Docker Installation

When upgrading from a version before v2.0.0, provide the password used by your existing MySQL database. The previous default was `laravel`; if you changed it, use your existing value instead.

First, run `docker compose ls --all` to find your existing project name. Replace `<existing-project-name>` below with that name.

**Local builds:** set `DB_PASSWORD` in `docker/.env.docker`, then start the updated application using your existing project name:

```bash
docker compose -p <existing-project-name> -f compose.dev.yaml --env-file docker/.env.docker up --build -d
```

**Published images:** run `secrets-init` once with the existing password, replacing `laravel` below if needed. After it succeeds, run the second command to start the updated application:

```bash
docker compose -p <existing-project-name> -f oci://ghcr.io/arednel/dlsite-list:latest run --rm -e DB_PASSWORD=laravel secrets-init

docker compose -p <existing-project-name> -f oci://ghcr.io/arednel/dlsite-list:latest up -d
```

### Run Artisan Commands in Docker

For a running published Docker installation, use its project name. The default is `dlsite-list`; use `docker compose ls` to check yours.

```bash
docker compose -p dlsite-list exec app php artisan <command>
```

For a local Docker build:

```bash
docker compose --env-file docker/.env.docker -f compose.dev.yaml exec app php artisan <command>
```

Examples (using local Docker build):

```bash
docker compose --env-file docker/.env.docker -f compose.dev.yaml exec app php artisan admin:reset-password
docker compose --env-file docker/.env.docker -f compose.dev.yaml exec app php artisan admin:reset
docker compose --env-file docker/.env.docker -f compose.dev.yaml exec app php artisan works:cleanup-images
```

### Local / Manual Setup

Requirements:
- PHP 8.3
  - Required extensions: `pdo_mysql`, `gd` (with JPEG, PNG, GIF, and WebP support), `curl`, `zip`, `fileinfo`, `mbstring`, `openssl`, `ctype`, `dom`, `filter`, `hash`, `iconv`, `json`, `libxml`, `pcre`, `session`, `tokenizer`
- A web server configured to run PHP, for example Apache or Nginx
- Composer
- MySQL 8
- Python 3.14.6 (currently tested version) and pip

Manual installation is tested with WAMP on Windows. Docker serves the application through Nginx with PHP-FPM.

From the project root:

1. Copy `.env.example` to `.env`.

2. Configure the database and other environment values.

    - In `.env`, configure your MySQL database:
        ```dotenv
        DB_CONNECTION=mysql
        DB_HOST=
        DB_PORT=
        DB_DATABASE=
        DB_USERNAME=
        DB_PASSWORD=
        ```
    - See [Environment Files](#environment-files) for other settings.

3. Configure the web server:

    - Set the site's document root to the project's `public/` directory and `APP_URL` in `.env` to the site's address.
    - **Apache / WAMP:** enable `mod_rewrite` and set `AllowOverride All` for the site's directory so the bundled [`public/.htaccess`](../public/.htaccess) handles application routes.
    - **Nginx:** configure PHP-FPM and route application requests through `public/index.php`. See [`docker/vhost.conf`](../docker/vhost.conf) for the Nginx and PHP-FPM configuration.
    - Give the PHP process write access to `storage/` and `bootstrap/cache`.

4. Install PHP dependencies:

```bash
composer install
```

5. Generate the application key:

```bash
php artisan key:generate
```

6. Run migrations:

```bash
php artisan migrate
```

7. Create the scraper python virtual environment:

```bash
python -m venv python/venv
```

8. Activate the virtual environment:

Windows:

```bat
python\venv\Scripts\activate
```

Linux/macOS:

```bash
source python/venv/bin/activate
```

9. Install scraper dependencies:

```bash
pip install -r python/requirements.txt
```

10. Keep a Laravel queue worker running when using Refetch, Bulk Import, or Import / Export:

```bash
php artisan queue:work
```

**After startup**

- DLSite List is available at the site address configured in step 3.
- Authentication is disabled by default. To add a username and password, open `Options -> Authentication` and turn on `Require administrator login`.

## Recovery and Maintenance

### Reset Administrator Password

If an administrator account exists:

```bash
php artisan admin:reset-password
```

This command:
- prompts for a new password and confirmation without echoing the password
- refuses to choose an account when there are zero or multiple user rows

Local Docker build:

```bash
docker compose --env-file docker/.env.docker -f compose.dev.yaml exec app php artisan admin:reset-password
```

Published Docker installation (GHCR):

```bash
docker compose -p dlsite-list exec app php artisan admin:reset-password
```

### Reset Administrator Account

To delete all administrator user rows and return authentication to setup:

```bash
php artisan admin:reset
```

The command requires destructive confirmation and does not disable the Authentication option.

If authentication remains enabled, the next application request opens administrator setup.

Local Docker build:

```bash
docker compose --env-file docker/.env.docker -f compose.dev.yaml exec app php artisan admin:reset
```

Published Docker installation (GHCR):

```bash
docker compose -p dlsite-list exec app php artisan admin:reset
```

### Trusted Environment Password Recovery

Use this only when:
- administrator authentication is enabled
- console recovery is unavailable
- application is on a trusted local environment/network

1. For manual installations or local Docker builds, set in `.env` or `docker/.env.docker`:

```dotenv
ADMIN_PASSWORD_RESET=true
```

For published Docker installations, create `compose.recovery.yaml` in your current directory:

```yaml
services:
  app:
    environment:
      ADMIN_PASSWORD_RESET: "true"
```

2. Restart the PHP/web process for manual installations. For Docker, recreate the app container using the appropriate command:

Local Docker build:

```bash
docker compose --env-file docker/.env.docker -f compose.dev.yaml up -d --force-recreate app
```

Published Docker installation (GHCR):

Replace `<installed-version>` with your currently installed release tag (without the leading `v`).

```bash
docker compose -f oci://ghcr.io/arednel/dlsite-list:<installed-version> -f compose.recovery.yaml up -d --no-deps app
```

3. Open the application and complete the forced password reset.
4. Set `ADMIN_PASSWORD_RESET` back to `false`.
5. Restart the PHP/web process or rerun the same Docker command to recreate the app container.

After one recovery is consumed, normal pages remain blocked until the running process sees the flag disabled after restart.

### Clean Obsolete Work Images

Run:

```bash
php artisan works:cleanup-images
```

Local Docker build:

```bash
docker compose --env-file docker/.env.docker -f compose.dev.yaml exec app php artisan works:cleanup-images
```

Published Docker installation (GHCR):

```bash
docker compose -p dlsite-list exec app php artisan works:cleanup-images
```

The command scans existing product folders and removes obsolete cover/sample images that are no longer referenced by their work.

It deliberately skips:
- orphan product folders without a matching work
- unknown filenames
- nested files
- non-image files

Normal create/update/refetch flows perform their own image cleanup where applicable. This command is for maintenance/recovery.

### Refetch Cleanup

`Options -> Refetch` includes cleanup for stored Refetch runs and staged Refetch files.

Cleanup:
- disabled while Refetch status is `running` or `cancelling`
- deletes Refetch run/result history
- clears staged Refetch content
- preserves works
- preserves canonical `storage/app/Works`
- preserves canonical `storage/app/public/Works`

## Environment Files

Runtime files:

| File | Purpose |
| --- | --- |
| `.env` | Local/manual application runtime |
| `.env.example` | Local/manual environment template |
| `.env.testing` | Local test runtime |
| `.env.testing.example` | Local test environment template |
| `docker/.env.docker` | Local Docker source-build runtime and optional secret overrides |
| `docker/.env.testing.docker` | Local Docker test runtime and optional test secret overrides |

Testing-specific configuration is documented in [TESTING.md](TESTING.md).

### Application Environment

Important values include:

```dotenv
APP_NAME=
APP_ENV=
APP_KEY=
APP_DEBUG=
APP_URL=
ADMIN_PASSWORD_RESET=false
```

Generate `APP_KEY` for a local/manual setup with:

```bash
php artisan key:generate
```

`ADMIN_PASSWORD_RESET` is a recovery switch, not a normal authentication setting. Keep it `false` unless intentionally performing trusted-environment recovery.

### Database

Relevant variables:

```dotenv
DB_CONNECTION=mysql
DB_HOST=
DB_PORT=3306
DB_DATABASE=
DB_USERNAME=
DB_PASSWORD=
```

Docker uses `database` as the application database host.

### Queue

Refetch, Bulk Import, and Import / Export use Laravel's database queue.

Normal setting:

```dotenv
QUEUE_CONNECTION=database
```

For a local/manual installation, keep this worker running while Refetch, Bulk Import, or Import / Export is in use:

```bash
php artisan queue:work
```

Refetch and Import / Export cancellation is cooperative. After pressing Cancel, keep the worker running so active work can finish and queued jobs can record their cancelled state.

### Storage, Cache, and Session

The supplied environment templates use:

```dotenv
FILESYSTEM_DISK=local
CACHE_DRIVER=file
SESSION_DRIVER=file
SESSION_LIFETIME=120
```

These are the project's supplied defaults. Work images and Refetch staging explicitly use the named `local` and `public` disks from `config/filesystems.php`; changing `FILESYSTEM_DISK` alone does not move those files to another storage backend.

When authentication is enabled, files in `storage/app/public` also require authentication.

Refetch, Bulk Import, and Import / Export lifecycle/concurrency protection use Laravel atomic cache locks. If `CACHE_DRIVER` is changed, use a configured cache store that supports Laravel atomic locks.

### Logs

Laravel and the DLSite scraper write weekly logs under `storage/logs`:

```text
laravel-YYYY-MM-DD.log
DLSiteScraper-YYYY-MM-DD.log
```

The filename date is the UTC Monday starting that log week.

Retention is configured with:

```dotenv
LOG_RETENTION_DAYS=90
```

Rules:
- default: `90`
- value must be a positive integer
- missing/invalid/zero/negative values fall back to `90`
- cleanup happens lazily during log writes
- current week is not deleted
- retention is based on completed whole log weeks, so a 90-day setting effectively retains an archive for 90–96 days

## Options

Application UI settings are stored in the `options` table and configured from `/options`.

Tabs:
- `General`
- `Display`
- `Authentication`
- `Refetch`
- `Import / Export`
- `Bulk Imports`

`Reset All Options` is available on both General and Display. Using it resets all settings from both tabs to their defaults. Authentication settings are not affected.

### General

#### UI Language

Default: `English`

Choices:
- `English` (`en`)
- `日本語` (`ja`)
- `简体中文` (`zh_CN`)
- `繁體中文` (`zh_TW`)
- `한국어` (`ko`)
- `Deutsch` (`de`)
- `Français` (`fr`)
- `Español` (`es`)
- `Italiano` (`it`)
- `Português` (`pt_BR`)
- `Svenska` (`sv`)
- `Bahasa Indonesia` (`id`)
- `ภาษาไทย` (`th`)
- `Tiếng Việt` (`vi`)
- `Беларуская` (`be`)
- `Nederlands` (`nl`)
- `Filipino` (`fil`)
- `Polski` (`pl`)
- `Română` (`ro`)
- `Русский` (`ru`)
- `Türkçe` (`tr`)
- `Українська` (`uk`)

`UI Language` sets the interface language for the whole application.

`Follow UI language automatically` is enabled by default:
- `English` (`en`) → English metadata
- `日本語` (`ja`) → Japanese metadata
- `简体中文` (`zh_CN`) → Simplified Chinese metadata
- `繁體中文` (`zh_TW`) → Traditional Chinese metadata
- `한국어` (`ko`) → Korean metadata
- `Deutsch` (`de`) → German metadata
- `Français` (`fr`) → French metadata
- `Español` (`es`) → Spanish metadata
- `Italiano` (`it`) → Italian metadata
- `Português` (`pt_BR`) → Brazilian Portuguese metadata
- `Svenska` (`sv`) → Swedish metadata
- `Bahasa Indonesia` (`id`) → Indonesian metadata
- `ภาษาไทย` (`th`) → Thai metadata
- `Tiếng Việt` (`vi`) → Vietnamese metadata
- `Беларуская` (`be`) → English metadata (fallback)
- `Nederlands` (`nl`) → English metadata (fallback)
- `Filipino` (`fil`) → English metadata (fallback)
- `Polski` (`pl`) → English metadata (fallback)
- `Română` (`ro`) → English metadata (fallback)
- `Русский` (`ru`) → English metadata (fallback)
- `Türkçe` (`tr`) → English metadata (fallback)
- `Українська` (`uk`) → English metadata (fallback)

Turn off automatic selection to choose `Preferred metadata language` independently.

`Preferred metadata language` selects which translated titles and descriptions are shown and which Fetched Tags appear on the Index and Edit form. Selecting Japanese hides the extra translation fields and the translated description filter.

Quick Add, Bulk Import, and Refetch always request Japanese and the preferred metadata language. Use `Fetched languages` to include additional languages for titles, descriptions, and tags. English is selected by default. To fill in missing translations for existing works, use Refetch. See [Languages](ARCHITECTURE.md#languages) for the supported UI and metadata locales.

#### Index Pagination

Default: `100`

Choices:
- `10`
- `25`
- `50`
- `100`
- `250`
- `500`
- `1000`
- `unlimited`

A custom positive integer is also accepted.

`unlimited` renders every matching work without pagination.

#### Index Search

General Index search always checks the Japanese title and all stored translated titles. The Title filter checks Japanese and the preferred metadata language.

`Search hidden descriptions` is disabled by default.

When disabled:
- general Index search includes Japanese Description only when that Index column is visible
- general Index search includes the preferred translated Description only when that Index column is visible

When enabled:
- general Index search can match all stored descriptions even while their Index columns are hidden

The explicit Japanese and localized Description filters are independent of this setting. The Japanese Description filter always searches Japanese. The localized Description filter searches the preferred metadata language and is hidden when Japanese is selected.

#### Optional Statuses

Defaults:
- On Hold: disabled
- Dropped: disabled

Enabling a status exposes it in:
- DLSite Quick Add
- Custom Quick Add
- Edit Details
- Index progress navigation
- Advanced Filter

Disabling a status hides it from the available choices but does not change the status of existing works that already use it.

#### Image Viewer

Default: disabled.

When enabled:
- clicking an Index cover thumbnail or `No image` placeholder opens the saved cover and sample images in "Image Viewer"
- coverless works can still open sample-only galleries
- the viewer operates only while the Image Index field is visible
- the Index viewer keeps Cherry styling independently of the Form Page Theme

Hiding the Image field does not reset the saved Image Viewer option.

#### Series Metadata

`Set Series from DLsite metadata when no Series is entered in Quick Add` is enabled by default.

When enabled, DLsite Quick Add and Bulk Import use the series name from the Japanese DLsite metadata if you leave Series blank.

It does not apply to Custom Quick Add or Refetch.

#### DLsite Links

Index DLsite links use each work's stored Site ID (`site_id`) as their section when present. **Use age-appropriate fallback when Site ID is missing** setting applies only when `site_id` is missing and is disabled by default:

Disabled:
- works missing `site_id` use Maniax URL

Enabled:
- `ALL_AGES` -> DLsite Home URL
- `R15`, `R18`, missing, or malformed values -> Maniax URL

Announcement links are enabled by default and independent of Home/Maniax selection.

Disabled:
- all Index image/title links use regular `work/` URLs

Enabled:
- works with a stored announcement date -> `announce/` URL
- works without an announcement date -> regular `work/` URL

#### DLsite Image Downloads

Default: `4`

Choices:
- `1`
- `2`
- `4`
- `8`
- `16`
- `32`

A custom positive integer is also accepted.

Controls how many cover and sample images are downloaded concurrently per work during Quick Add, Bulk Import, and Refetch.

#### Add/Edit Modals

Default:
- disabled
- completion action: `redirect`

Completion choices:
- `redirect` - navigate the host page to calculated Index return URL
- `refresh` - close the modal and reload the page that opened it
- `close` - close without navigation; the host page may remain stale

The modal applies to ordinary primary-click Quick Add/Edit navigation. Real standalone links remain available for modified/middle-click navigation.

#### Autocomplete

Controls how Tag and Series autocomplete suggestions are ordered.

Tag autocomplete order:

- `usage` - default; most-used matching tags are shown first
- `first_word` - prioritizes matches at the start of the tag, then at the start of later words; usage breaks ties

Series autocomplete order:

- `usage` - default; most-used matching series are shown first
- `first_word` - prioritizes matches at the start of the series name, then at the start of later words; usage breaks ties

### Display

#### Custom CSS

Custom CSS is stored as entered by user in `storage/app/public/generated/user.css` and applied throughout the application. The stylesheet is loaded after the normal application styles so saved rules can override them.

#### Field Layouts

Seven layouts are configurable:

1. [Index Table Columns](#index-table-columns-default-order)
2. [Index Filter Fields](#index-filter-default-order)
3. [Index Sort Menu](#index-sort-menu-default-order)
4. [Edit Form Fields](#edit-form-default-order)
5. [Quick Add Form Fields](#quick-add-default-order)
6. [Bulk Import Form Fields](#bulk-import-default-order)
7. [Custom Quick Add Form Fields](#custom-quick-add-default-order)

Each layout can be saved independently. `Save all field layouts` saves all seven.

Rows can be reordered and shown/hidden where allowed. Edit rows can also expose an `Editable` setting where supported.

Required fields remain visible.

Index Title is locked visible but reorderable. Its independent `Notes below Title` switch is enabled by default.

Index Tags has separate visibility switches for:
- Custom Tags
- selected-language Fetched Tags

Edit uses separate rows for:
- Custom Tags
- selected-language Fetched Tags

Fetched Tags are readonly by default. If made editable, editing changes only the selected language's fetched bucket.

##### Index Table Columns Default Order

- `image` - shown as `Cover Image` in Field Layout settings; the Index table column is `Image`.
- `title` - locked visible; Notes below Title enabled
- `rating` - hidden; combines DLsite Rating first and personal Score second
- `score`
- `dlsite_rating` - hidden
- `series`
- `age_category`
- `site_id` - hidden
- `product_format` - hidden
- `progress`
- `circle` - hidden
- `publisher` - hidden
- `brand` - hidden
- `maker_names` (Circle / Publisher / Brand) - hidden
- `scenario` - hidden
- `illustration` - hidden
- `voice_actor` - hidden
- `author` - hidden
- `description_japanese` - hidden
- `description_localized` - hidden
- `tags` - Custom and selected-language Fetched Tags visible
- `notes` - hidden
- `start_date` - hidden
- `end_date` - hidden
- `announce_date` - hidden
- `num_re_listen_times` - hidden
- `re_listen_value` - hidden
- `priority` - hidden
- `created_at` - hidden
- `updated_at` - hidden
- `edit` - displays the Edit action

Index columns also have a width mode:
- `Default` - use the existing Index CSS
- `Custom` - uses the entered width. Supports `px`, `rem`, `em`, `%`, or `vw`

Custom widths for `rating`, `score`, and `dlsite_rating` take precedence over the minimum widths applied by the Rating Visual Style setting.

##### Index Filter Default Order

- `title`
- `score`
- `dlsite_rating` - hidden
- `series`
- `age_category`
- `site_id` - hidden
- `product_format` - hidden
- `progress`
- `notes`
- `priority`
- `num_re_listen_times`
- `re_listen_value`
- `tags`
- `start_date` - hidden
- `end_date` - hidden
- `announce_date` - hidden
- `created_at` - hidden
- `updated_at` - hidden
- `circle` - hidden
- `publisher` - hidden
- `brand` - hidden
- `maker_names` (Circle / Publisher / Brand) - hidden
- `scenario` - hidden
- `illustration` - hidden
- `voice_actor` - hidden
- `author` - hidden
- `description_japanese` - hidden
- `description_localized` - hidden

##### Index Sort Menu Default Order

- `product_code`
- `score`
- `dlsite_rating` - hidden
- `dlsite_rating_count` - hidden
- `series`
- `age_category`
- `site_id` - hidden
- `product_format` - hidden
- `announce_date` - hidden
- `progress`
- `priority`
- `num_re_listen_times`
- `re_listen_value`
- `start_date`
- `end_date`
- `created_at`
- `updated_at` - hidden
- `circle` - hidden
- `publisher` - hidden
- `brand` - hidden
- `maker_names` (Circle / Publisher / Brand) - hidden
- `scenario` - hidden
- `illustration` - hidden
- `voice_actor` - hidden
- `author` - hidden
- `random_order` - hidden (primary only)

Hiding a value from the Index Sort Menu only removes it from that dropdown. It does not invalidate otherwise supported URL/table-header sorting. If a hidden sort is already active through the URL, the Advanced Filters sort selector can display `None` until another sort is selected or the filters are cleared.

Pressing **Apply** generates a new random order, including when Random Order is active through a URL while hidden. Refresh, pagination, search, and returning from Edit keep the seed. The order repeats while the same works match. A search or edit that changes which works match can also change their order.

##### Edit Form Default Order

- `progress`
- `score`
- `dlsite_rating` - hidden and read-only by default
- `series`
- `title` - locked visible
- `image` - hidden
- `sample_images` - hidden
- `fetched_tags`
- `tags`
- `notes`
- `start_date`
- `end_date`
- `num_re_listen_times`
- `re_listen_value`
- `priority`
- `age_category` - hidden
- `product_format` - hidden
- `circle` - hidden
- `publisher` - hidden
- `brand` - hidden
- `scenario` - hidden
- `illustration` - hidden
- `voice_actor` - hidden
- `author` - hidden
- `description_japanese` - hidden
- `description_localized` - hidden

##### Quick Add Default Order

- `product_code` - locked visible
- `progress`
- `score`
- `dlsite_rating` - hidden
- `series`
- `title`
- `tags`
- `notes`
- `start_date`
- `end_date`
- `num_re_listen_times`
- `re_listen_value`
- `priority`
- `age_category` - hidden
- `product_format` - hidden
- `circle` - hidden
- `publisher` - hidden
- `brand` - hidden
- `scenario` - hidden
- `illustration` - hidden
- `voice_actor` - hidden
- `author` - hidden
- `description_japanese` - hidden
- `description_localized` - hidden

Hidden DLsite Quick Add metadata fields are not accepted as user overrides, but their scraped values are still preserved.

##### Bulk Import Default Order

- `product_code` - locked visible
- `progress`
- `score`
- `dlsite_rating` - hidden
- `series`
- `title`
- `tags`
- `notes`
- `start_date`
- `end_date`
- `num_re_listen_times`
- `re_listen_value`
- `priority`
- `age_category` - hidden
- `product_format` - hidden
- `circle` - hidden
- `publisher` - hidden
- `brand` - hidden
- `scenario` - hidden
- `illustration` - hidden
- `voice_actor` - hidden
- `author` - hidden
- `description_japanese` - hidden
- `description_localized` - hidden

##### Custom Quick Add Default Order

- `product_code` - locked visible
- `progress`
- `score`
- `dlsite_rating` - hidden
- `series`
- `title` - locked visible
- `tags`
- `notes`
- `age_category` - locked visible
- `product_format` - hidden
- `image`
- `sample_images`
- `start_date`
- `end_date`
- `num_re_listen_times`
- `re_listen_value`
- `priority`
- `circle` - hidden
- `publisher` - hidden
- `brand` - hidden
- `scenario` - hidden
- `illustration` - hidden
- `voice_actor` - hidden
- `author` - hidden
- `description_japanese` - hidden
- `description_localized` - hidden

Custom Quick Add has no scraper fallback.

#### Index Table Width

Default: `default` choice

Choices:
- `default` - 1024px
- `wide` - 1400px
- `full` - 100%
- custom width - supports `px`, `rem`, `em`, `%`, or `vw`

Table side margins are optional. Leave empty for no side margin. Enter a value to apply that margin to both sides. Supports `px`, `rem`, `em`, `%`, or `vw`.

#### Overflow

Three independent targets:
- Notes below Title
- Notes column
- Tags

Defaults for each are:
- disabled
- `80px`

When enabled, each target accepts a positive value using `px`, `rem`, `em`, `%`, `vw`, `vh`, `vmin`, `vmax`, `svh`, `lvh`, or `dvh`

Disabled targets are normalized back to the default `80px`.

#### Rating

Rating Scale default: `Up to 10`.

Choices:
- `Up to 10`
- `Up to 5`

Personal Score is always entered and stored on the existing 1-10 scale. Rating Scale changes only how Score is displayed; for example, Score `9` appears as `4.5` on the 5-point scale.

Rating Visual Style default: `Simple`.

Choices:
- `Simple` - number only
- `DLsite` - five stars plus the number
- `Extended DLsite` - five stars plus the number and the DLsite vote count

With `Extended DLsite`, the combined Rating field spans the full mobile card row at viewport widths of 768px or less.

#### Tag Library

Defaults:
- "All Tags" list collapsed
- Index tag group ordering disabled

When Index tag group ordering is enabled:
1. grouped tags follow saved group order
2. tags within groups follow saved per-group order
3. ungrouped tags follow alphabetically

Tag/group color defaults:
- Index - enabled
- Tag Library - enabled
- Autocomplete suggestions - disabled
- Edit readonly tags - disabled
- Refetch review tags - disabled

#### Theme

##### Authentication Page Theme

Default: `cherry`.

Choices:
- `cherry`
- `black`

This theme applies to authentication pages such as administrator sign-in and setup.

##### Form Page Theme

Default: `black`.

Choices:
- `cherry`
- `black`

This theme applies to:
- DLSite Quick Add
- Custom Quick Add
- Edit Details

The cover/sample image editor and viewer inside Custom Quick Add/Edit follow this theme. The Index Image Viewer does not; it keeps Cherry styling.

Use **Save theme** to save both page theme choices together. Use the Theme section reset to restore both page themes to their defaults together.

#### UI Wording

Default: `General` (`general`)

Choices:
- `General` (`general`)
- `Listening (Voice / ASMR / Voice Dramas)` (`listening`)
- `Reading (Manga / Comics / Light Novels / Novels / Books)` (`reading`)
- `Games (Games, PC Games)` (`games`)
- `Video (Anime / Videos)` (`video`)
- `Music (Music)` (`music`)
- `Artwork (CG)` (`artwork`)

Controls which UI wording profile is used in the interface.

### Authentication

Administrator authentication is disabled by default.

`Authentication` configures:

- administrator login enabled/disabled
- authenticated password change

When authentication is enabled, application supports a single administrator account.

Username matching is case-sensitive. Passwords must be 8–256 characters long.

### Refetch

`Refetch` contains:
- Refetch All Works
- Refetch Selected Works
- run-wide `Refetch Images` choice
- progress/cancel state
- latest-run link
- review/apply/reject controls
- Refetch cleanup

Refetch requires the Laravel queue worker and the application's database, storage, and cache configuration.

### Import / Export

`Import / Export` can transfer Works, Images, the Tag Library, Options, and Custom CSS style. See [ARCHITECTURE.md](ARCHITECTURE.md) for archive structure and runtime flow.

For completed exports, `Download all` asks for a destination folder and saves every ZIP part there.

#### Export Part Size

- Default - `256 MiB`
- Presets - `8`, `16`, `32`, `64`, `128`, `256`, `512`, `1024`, `2048`, `4096`, `8192 MiB`
- Custom - supported
- Unlimited - supported

The export part-size setting is reset by `Reset All Options`.

#### Docker Import Limits

- PHP `upload_max_filesize` - `256M`
- PHP `post_max_size` - `260M`
- Nginx `client_max_body_size` - `260M`

The supplied Docker configuration supports individual import ZIP parts up to `256 MiB`. When importing larger parts, increase the PHP and Nginx limits together, keeping `post_max_size` and `client_max_body_size` above `upload_max_filesize`.

### Bulk Imports

`Options -> Bulk Imports` shows Bulk Import history, 10 runs per page. Active runs update independently and show the current product code, progress counts, warnings, and errors; completed and failed runs remain static.

Cleanup permanently deletes all Bulk Import history and is unavailable while a run is queued or running.
