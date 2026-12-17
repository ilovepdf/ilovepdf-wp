# Tasks: Send the plugin version to the iLovePDF API

Jira: IA209875-1549 · Branch: `feature/api-client-version` · PR #105

## 1. Infrastructure

- [x] 1.1 Add `cweagans/composer-patches` to `composer.json` (`require`, `allow-plugins`) and enable `composer-exit-on-patch-failure`.
- [x] 1.2 Create `patches/ilovepdf-php-client-version.patch` (adds `Ilovepdf::setClientVersion()` / `getClientVersion()`, replaces `self::VERSION` used as `v` in `Ilovepdf.php` and `Task.php`) and register it under `extra.patches`.
- [x] 1.3 Exclude `patches/` from the release zip (`.distignore`).

## 2. Implementation

- [x] 2.1 Define `ILOVE_PDF_VERSION` and `ILOVE_PDF_API_CLIENT_VERSION` in `ilove-pdf.php`; call `Ilovepdf::setClientVersion()` on bootstrap.
- [x] 2.2 Send `v` in the register and login request bodies (`admin/Account/User_Auth.php`).
- [x] 2.3 Send `v` as a query arg on both account-data requests (`admin/Account/User_Data.php`).
- [x] 2.4 Review fix: change the format from `wp.v<version>` to `ilovepdf-wp.<version>`.

## 3. Documentation

- [x] 3.1 README: client version format, patch mechanism and SDK update steps.
- [x] 3.2 README: release checklist for the version number (`ilove-pdf.php` header + constant, `README.txt`, `composer.json`).

## 4. Verification

- [x] 4.1 `php -l ilove-pdf.php`.
- [ ] 4.2 Run quality gates: `phpstan`, `phpcs`.
- [ ] 4.3 Manual check: confirm requests to the API carry `v=ilovepdf-wp.3.1.0` (SDK task + register/login + account data).
