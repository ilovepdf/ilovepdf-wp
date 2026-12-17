#!/usr/bin/env node
// =============================================================================
// build-package.mjs — Build and verify the WordPress.org release package.
//
// Mirrors what the deploy job ships: it copies the working tree applying the
// .distignore rules (same rules 10up/action-wordpress-plugin-deploy uses),
// then verifies the result and zips it as dist/<slug>.zip with a single
// top-level <slug>/ folder (the layout WordPress expects).
//
// PREREQUISITES (the same steps the deploy job runs before packaging):
//   npm ci && npm run build
//   composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-scripts
//
// USAGE (from the plugin root):  node .github/scripts/build-package.mjs
//
// FAIL-CLOSED: any missing required file, forbidden file or PHP error exits 1.
// Uses only Node built-ins; PHP checks run when `php` is on PATH.
// =============================================================================
import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

const SLUG = 'ilovepdf';
const ROOT = process.cwd();
const DIST = path.join(ROOT, 'dist');
const STAGE = path.join(DIST, SLUG);
const ZIP = path.join(DIST, `${SLUG}.zip`);

// Must exist in the package, otherwise the plugin cannot load or is unstyled.
const REQUIRED = [
  'ilove-pdf.php',
  'README.txt',
  'index.php',
  'vendor/autoload.php',
  'vendor/composer/autoload_real.php',
  'vendor/composer/installed.php',
  'assets/build/main.min.js',
  'assets/build/main.css',
  'assets/build/main.min.asset.php',
  'languages',
];

// Must NOT exist in the package: build tooling, dev dependencies, secrets.
const FORBIDDEN_PATHS = [
  'node_modules', 'dev', '.github', '.git', 'dist', 'tests',
  'composer.json', 'composer.lock', 'package.json', 'package-lock.json',
  '.npmrc', 'phpcs.xml', 'phpstan.neon', 'webpack.config.js', 'eslint.config.js',
  '.prettierrc', '.prettierignore',
  'vendor/phpstan', 'vendor/squizlabs', 'vendor/wp-coding-standards',
  'vendor/szepeviktor', 'vendor/phpcompatibility', 'vendor/phpcsstandards',
  'vendor/dealerdirect',
];
const FORBIDDEN_PATTERNS = [/\.map$/, /\.log$/, /\.zip$/, /(^|\/)\.env/];

const toPosix = (p) => p.split(path.sep).join('/');

// --- .distignore (rsync-style subset: anchoring "/", "*", "**", "?") ----------
function compilePattern(line) {
  const anchored = line.startsWith('/');
  let pattern = anchored ? line.slice(1) : line;
  if (pattern.endsWith('/')) pattern = pattern.slice(0, -1);
  const body = pattern
    .replace(/[.+^${}()|[\]\\]/g, '\\$&')
    .replace(/\*\*/g, '\u0000')
    .replace(/\*/g, '[^/]*')
    .replace(/\?/g, '[^/]')
    .replace(/\u0000/g, '.*');
  return new RegExp(anchored ? `^${body}$` : `(^|/)${body}$`);
}

const distignore = fs
  .readFileSync(path.join(ROOT, '.distignore'), 'utf8')
  .split(/\r?\n/)
  .map((l) => l.trim())
  .filter((l) => l && !l.startsWith('#'))
  .map(compilePattern);

// A path is excluded when it, or any parent directory, matches a rule.
function isExcluded(rel) {
  const segments = rel.split('/');
  if (segments[0] === '.git' || segments[0] === 'dist') return true;
  for (let i = 1; i <= segments.length; i += 1) {
    const prefix = segments.slice(0, i).join('/');
    if (distignore.some((re) => re.test(prefix))) return true;
  }
  return false;
}

function walk(dir, base = dir, out = []) {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) walk(full, base, out);
    else out.push(toPosix(path.relative(base, full)));
  }
  return out;
}

// --- 1. Stage ------------------------------------------------------------------
fs.rmSync(DIST, { recursive: true, force: true });
fs.mkdirSync(STAGE, { recursive: true });

// Manual copy: fs.cpSync refuses to copy a directory into its own subdirectory
// (dist/ lives inside the plugin root), and this also skips excluded folders early.
function copyTree(srcDir, rel = '') {
  for (const entry of fs.readdirSync(srcDir)) {
    const childRel = rel ? `${rel}/${entry}` : entry;
    if (isExcluded(childRel)) continue;
    const src = path.join(srcDir, entry);
    const dest = path.join(STAGE, childRel);
    if (fs.statSync(src).isDirectory()) {
      fs.mkdirSync(dest, { recursive: true });
      copyTree(src, childRel);
    } else {
      fs.copyFileSync(src, dest);
    }
  }
}
copyTree(ROOT);

const files = walk(STAGE);
const errors = [];

// --- 2. Verify contents ----------------------------------------------------------
for (const rel of REQUIRED) {
  if (!fs.existsSync(path.join(STAGE, rel))) errors.push(`missing required: ${rel}`);
}
for (const rel of FORBIDDEN_PATHS) {
  if (fs.existsSync(path.join(STAGE, rel))) errors.push(`forbidden present: ${rel}`);
}
for (const file of files) {
  if (FORBIDDEN_PATTERNS.some((re) => re.test(file))) errors.push(`forbidden file: ${file}`);
}

// Composer must have been installed with --no-dev (no dev packages in the autoloader).
const installedPath = path.join(STAGE, 'vendor/composer/installed.json');
if (fs.existsSync(installedPath)) {
  const installed = JSON.parse(fs.readFileSync(installedPath, 'utf8'));
  if (installed.dev !== false) errors.push('vendor/composer/installed.json: installed with dev packages (expected --no-dev)');
}
const autoloadFiles = path.join(STAGE, 'vendor/composer/autoload_files.php');
if (fs.existsSync(autoloadFiles) && /phpstan/i.test(fs.readFileSync(autoloadFiles, 'utf8'))) {
  errors.push('vendor/composer/autoload_files.php references a dev dependency (phpstan)');
}

// --- 3. PHP syntax + autoloader smoke test (needs php on PATH) ---------------------
const phpCheck = `<?php
$root = $argv[1];
$bad = 0; $n = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    $n++;
    try { token_get_all(file_get_contents($f->getPathname()), TOKEN_PARSE); }
    catch (ParseError $e) { fwrite(STDERR, $f->getPathname() . ': ' . $e->getMessage() . PHP_EOL); $bad++; }
}
echo "  $n PHP files parsed, $bad syntax errors" . PHP_EOL;
if ($bad) { exit(1); }
require $root . '/vendor/autoload.php';
foreach (['Ilovepdf\\\\Ilovepdf'] as $class) {
    if (!class_exists($class)) { fwrite(STDERR, "autoload failed for $class" . PHP_EOL); exit(2); }
}
$loader = spl_autoload_functions()[0][0];
if (!isset($loader->getPrefixesPsr4()['Ilove_Pdf_WP\\\\'])) { fwrite(STDERR, 'plugin PSR-4 prefix missing from autoloader' . PHP_EOL); exit(3); }
echo '  autoloader OK (ilovepdf-php + plugin namespace resolved)' . PHP_EOL;
`;
const phpProbe = spawnSync('php', ['-v'], { encoding: 'utf8' });
if (phpProbe.error || phpProbe.status !== 0) {
  console.warn('! php not found on PATH: skipped PHP syntax/autoloader checks');
} else {
  const checkFile = path.join(DIST, 'php-check.php');
  fs.writeFileSync(checkFile, phpCheck);
  const run = spawnSync('php', [checkFile, STAGE], { encoding: 'utf8' });
  process.stdout.write(run.stdout);
  if (run.status !== 0) {
    errors.push(`PHP check failed (exit ${run.status}): ${(run.stderr || '').trim()}`);
  }
  fs.rmSync(checkFile);
}

// --- 4. Report / zip ---------------------------------------------------------------
if (errors.length) {
  console.error(`\nPackage check FAILED (${errors.length}):`);
  for (const e of errors) console.error(`  x ${e}`);
  process.exit(1);
}

fs.writeFileSync(path.join(DIST, 'manifest.txt'), `${files.sort().join('\n')}\n`);

if (process.platform === 'win32') {
  // bsdtar ships with Windows 10+; Compress-Archive writes "\\" paths that break on Linux.
  const tar = path.join(process.env.SystemRoot || 'C:\\Windows', 'System32', 'tar.exe');
  execFileSync(tar, ['-a', '-c', '-f', ZIP, '-C', DIST, SLUG]);
} else {
  execFileSync('zip', ['-rq', ZIP, SLUG], { cwd: DIST });
}

const kb = (fs.statSync(ZIP).size / 1024).toFixed(0);
console.log(`\nPackage check passed: ${files.length} files -> ${toPosix(path.relative(ROOT, ZIP))} (${kb} KB)`);
