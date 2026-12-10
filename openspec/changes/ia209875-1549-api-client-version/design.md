# Design: Send the plugin version to the iLovePDF API

## Technical approach

One constant holds the client identifier and every outbound call reads it:

```
ilove-pdf.php
  ILOVE_PDF_VERSION            = '3.1.0'
  ILOVE_PDF_API_CLIENT_VERSION = 'ilovepdf-wp.' . ILOVE_PDF_VERSION
  Ilovepdf::setClientVersion( ILOVE_PDF_API_CLIENT_VERSION )   // on bootstrap

admin/Account/User_Auth.php   register / login  → body  'v' => ILOVE_PDF_API_CLIENT_VERSION
admin/Account/User_Data.php   account data (x2) → query add_query_arg( 'v', ... )
vendor ilovepdf-php (patched) Ilovepdf / Task   → 'v' => self::getClientVersion()
```

## Architecture decisions

### AD-1: Format `<plugin-slug>.<version>`
- **Choice**: `ilovepdf-wp.3.1.0`.
- **Alternatives**: `wp.v3.1.0` (first iteration), keeping the SDK default `php.X.Y.Z`.
- **Rationale**: review feedback — the value must reflect the plugin version (not the SDK's) and name
  the project unambiguously, since three WordPress plugins (ilovepdf-wp, iloveimg-wp-compress,
  iloveimg-wp-watermark) call the same API.

### AD-2: Patch the SDK with `cweagans/composer-patches`
- **Choice**: a versioned `.patch` in `patches/`, applied on every `composer install`.
- **Alternatives**: edit `vendor/` by hand (lost on every install; `vendor/` is git-ignored);
  fork the SDK (more to maintain); subclass the SDK (the version is read via `self::VERSION` in many
  methods of `Ilovepdf` and `Task`, so it cannot be overridden cleanly).
- **Rationale**: smallest reversible change; CI and local installs get the same code.
  `composer-exit-on-patch-failure` makes a broken patch fail the build.
- **Exit**: if upstream adds a way to set the client version, drop the patch and the dependency.

### AD-3: Patch keeps the SDK default when unset
`getClientVersion()` returns `self::VERSION` when `setClientVersion()` was never called (or was called
with `null`), so the patched SDK behaves like upstream unless configured.

## Patch contents (`patches/ilovepdf-php-client-version.patch`)
- `Ilovepdf.php`: adds `private static $clientVersion`, `setClientVersion(?string)`,
  `getClientVersion(): string`; replaces `self::VERSION` used as `v`.
- `Task.php`: replaces every `self::VERSION` used as `v` (8 call sites, covering the task request
  lifecycle) with `self::getClientVersion()`.

## Files changed

| File | Action |
|------|--------|
| `ilove-pdf.php` | Modified — constants + `setClientVersion()` call |
| `admin/Account/User_Auth.php` | Modified — `v` in register/login body |
| `admin/Account/User_Data.php` | Modified — `v` query arg on both account-data GETs |
| `composer.json`, `composer.lock` | Modified — `cweagans/composer-patches`, `extra.patches` |
| `patches/ilovepdf-php-client-version.patch` | Created |
| `README.md` | Modified — mechanism, SDK update steps, release checklist |
| `.distignore` | Modified — exclude `patches/` from release zip |
