# PDF Compressor & Watermark - iLovePDF

**PDF Compressor & Watermark - iLovePDF** is the official iLovePDF plugin for WordPress. It allows you to automatically compress your PDF files and add watermarks, saving storage space and enhancing your PDF's security. 

With seamless integration, you can optimize all PDFs in your Media Library and stamp them automatically—just like you do on [iLovePDF.com](https://www.ilovepdf.com/).

### Key Features

- **Automatic Compression:** PDFs are compressed upon upload using the iLovePDF API, saving up to 50% storage space without losing quality.
- **Watermarking:** Automatically add text or image watermarks to your PDFs upon upload to safeguard your files.
- **Manual & Bulk Actions:** Compress or add watermarks to existing PDFs individually or in bulk.
- **Easy to Use:** Configure it once, and the plugin handles the rest, automating PDF optimization for future uploads.

## How It Works

### PDF Compression

- **Automatic:** Every time a PDF is uploaded, it gets compressed via iLovePDF API, reducing file size while maintaining quality. This feature can be toggled off if needed.
- **Manual:** Compress PDFs one by one or all at once from the Media Library. On average, compression can save up to 50% of the disk space.

### Watermarking PDFs

- **Automatic:** Add watermarks to PDFs upon upload. This feature can also be disabled if not required.
- **Manual:** Watermark PDFs individually or apply watermarks in bulk to existing files. You can choose between text or image watermarks.

### Bulk Actions

Easily apply compression or watermarking actions to multiple files at once, streamlining your file management process. Bulk actions can be performed on all files in the Media Library with a single click.

### Automatic Processing

Set up the plugin to apply compression and watermarking automatically for all future PDF uploads, eliminating the need for manual intervention.

## Installation

### From the WordPress Admin Panel:
1. Navigate to **Plugins > Add New**.
2. Search for "iLovePDF" and click **Install Now**.
3. After installation, activate the plugin from your **Plugins page.**

### Manual Installation:
1. Upload the `ilovepdf` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Go to the plugin settings page and create a free account or log in with an existing iLoveAPI account.
4. Configure the settings as per your requirements.

### iLoveAPI Developer Account Setup:
- Go to **Register** to create an iLoveAPI Developer account (or use an existing one if you've already registered at [iLoveAPI Developer](https://iloveapi.com)).
- Select a project, which will determine which API keys to use. The "Default Project" is selected by default.
- Free accounts can process up to **2500 credits per month**. If more is needed, additional processing can be purchased.

## Development Setup

After cloning or switching branches, install dependencies before running any tooling:

```bash
composer install   # installs PHP dependencies including dev tools (PHPStan, etc.)
npm ci             # installs JS dependencies from the committed lockfile
npm run build      # compiles assets with webpack (output goes to assets/build/)
```

If you activate the plugin before running `npm run build`, WordPress shows an error notice asking you to build the assets. This is expected: `assets/build/` is generated, not committed.

## Build & Release

**`assets/build/` and `vendor/` are NOT committed to the repository.** CI builds them from the committed lockfiles and ships exactly that artifact — what is tested is what ships.

### Lockfiles are the source of truth

- `composer.lock` and `package-lock.json` are **committed** and must be kept up to date.
- CI uses `npm ci` and `composer install` (deterministic, locked installs) so builds are reproducible.
- Dependabot opens weekly PRs to refresh both lockfiles — review and merge these to keep known vulnerabilities from getting frozen.

### Local development

Developers run `npm ci && npm run build` (and `composer install`) locally for development only. **Do NOT commit `assets/build/` or `vendor/`** — both directories are gitignored and are built fresh by CI for every deploy.

When updating dependencies, run:

```bash
# JS: update package-lock.json, then commit it
npm update            # or: npm install <package>@<version>
git add package-lock.json

# PHP: update composer.lock, then commit it
composer update       # or: composer require <package>:<version>
git add composer.lock
```

### Plugin version sent to the iLovePDF API

Every request to the iLovePDF API carries a `v` parameter that identifies the client as `<plugin-slug>.<plugin-version>`, e.g. `ilovepdf-wp.3.1.0`. It reflects the version of **this plugin** (not of the `ilovepdf-php` SDK) and names the project explicitly, so the API can tell which plugin and version is calling. The sibling plugins use the same format with their own slug (`iloveimg-wp-compress.X.Y.Z`, `iloveimg-wp-watermark.X.Y.Z`).

- The value is built in `ilove-pdf.php` from the `ILOVE_PDF_VERSION` constant (`ILOVE_PDF_API_CLIENT_VERSION = 'ilovepdf-wp.' . ILOVE_PDF_VERSION`).
- Direct calls to `api.ilovepdf.com/v1/user` (`admin/Account/User_Auth.php`, `admin/Account/User_Data.php`) add `v` themselves.
- Calls made through the `ilovepdf/ilovepdf-php` SDK (compress and watermark tasks) use `Ilovepdf::setClientVersion()`. **This method is not in the upstream SDK**: the SDK hardcodes `v` as `php.X.Y.Z`. It is added by `patches/ilovepdf-php-client-version.patch`, which [`cweagans/composer-patches`](https://github.com/cweagans/composer-patches) applies on every `composer install` (local and CI). `composer-exit-on-patch-failure` is on, so a build fails if the patch stops applying.

When updating `ilovepdf/ilovepdf-php`:

1. Run `composer update ilovepdf/ilovepdf-php` and check the output says `Applying patches for ilovepdf/ilovepdf-php`.
2. If the patch fails, regenerate it against the new SDK version: replace every `self::VERSION` used as `v` with `self::getClientVersion()` and keep the `setClientVersion()` / `getClientVersion()` methods in `Ilovepdf.php`.
3. If the upstream SDK ever ships its own way to set the client version, drop the patch and `cweagans/composer-patches`, and call the upstream method instead.

### Release checklist: version number

On every release, bump the version in all of these places so they match:

- `ilove-pdf.php`: the `Version:` header and the `ILOVE_PDF_VERSION` constant.
- `README.txt`: `Version:` and `Stable tag:`, plus a new entry in the changelog.
- `composer.json`: `version`.

### Release process

The deploy workflow (`main.yml`) automatically:
1. Runs all quality gates (PHPStan, PHPCS, composer audit, npm audit, build check).
2. Builds JS/CSS assets from the committed `package-lock.json` via `npm ci && npm run build`.
3. Installs production PHP dependencies from the committed `composer.lock` via `composer install --no-dev --optimize-autoloader`.
4. Packages the resulting directory (minus `.distignore` exclusions) and deploys to WordPress.org SVN.

