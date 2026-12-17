# Proposal: Send the plugin version to the iLovePDF API

Jira: IA209875-1549

> Retroactive documentation: this change was implemented before its OpenSpec artifacts were written
> (branch `feature/api-client-version`, PR #105 → `feature/php84-migration`).

## Intent

The iLovePDF API cannot tell which version of the WordPress plugin is calling it. Requests made through
the `ilovepdf/ilovepdf-php` SDK send `v=php.X.Y.Z` (the SDK version), and the direct calls to
`api.ilovepdf.com/v1/user` send no version at all. The team needs every integration to report its own
version so it can be tracked, the same way other iLovePDF integrations already do.

## Scope

### In scope
- Send a `v` parameter on every request to the iLovePDF API with the format
  `<plugin-slug>.<plugin-version>`, e.g. `ilovepdf-wp.3.1.0`.
- Single source of truth for the plugin version in code (`ILOVE_PDF_VERSION`).
- Make the SDK client version configurable, since the upstream SDK hardcodes it.
- Document the mechanism, the SDK update procedure and the release version checklist.

### Out of scope
- The iLoveIMG plugins (`iloveimg-wp-compress`, `iloveimg-wp-watermark`). They live in other
  repositories and will follow the same format with their own slug.
- Any change to the API itself or to how it stores/uses the value.

## Approach

- `ilove-pdf.php` defines `ILOVE_PDF_VERSION` and `ILOVE_PDF_API_CLIENT_VERSION = 'ilovepdf-wp.' . ILOVE_PDF_VERSION`.
- `User_Auth` (register, login) sends `v` in the request body; `User_Data` (account data) sends it as a
  query parameter.
- The SDK is patched with `cweagans/composer-patches` to add `Ilovepdf::setClientVersion()`; the plugin
  calls it once on bootstrap.

### Format decision
A first iteration used `wp.v<version>`. Review feedback asked for a value that (1) reflects the
plugin version, not the PHP SDK version, and (2) names the project explicitly. The final format is
`<plugin-slug>.<version>`: `ilovepdf-wp.3.1.0`, `iloveimg-wp-compress.3.0.0`,
`iloveimg-wp-watermark.3.0.0`.

## Affected modules

| Module | Change |
|--------|--------|
| `ilove-pdf.php` (bootstrap) | New constants, SDK client version set on load |
| `admin/Account/` | `User_Auth.php`, `User_Data.php` send `v` |
| `composer.json` / `composer.lock` | Adds `cweagans/composer-patches` and the patch config |
| `patches/` (new) | `ilovepdf-php-client-version.patch` |
| `README.md`, `.distignore` | Documentation; `patches/` excluded from the release zip |

## Risks

| Risk | Mitigation |
|------|------------|
| A future SDK release changes the patched code and the patch stops applying | `composer-exit-on-patch-failure: true` makes `composer install` fail loudly; README lists the regeneration steps |
| Version constant drifts from the plugin header / `README.txt` | Release checklist in README; comment next to the constant |
| New runtime dependency (`cweagans/composer-patches`) | Composer plugin only, runs at install time; not loaded at runtime |

## Rollback plan

Revert the branch commits. The API accepts requests without `v` (previous behaviour), so removing it
has no functional impact. Remove `cweagans/composer-patches` and run `composer install` to restore the
unpatched SDK.
