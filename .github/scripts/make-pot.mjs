#!/usr/bin/env node
// =============================================================================
// make-pot.mjs — Regenerate languages/ilove-pdf.pot WITHOUT churning its header.
//
// `wp i18n make-pot` rewrites the whole .pot header (copyright year, translator,
// team, creation date, generator...). We only want two header values to follow
// each release:
//   - "Project-Id-Version"  (plugin name + version, from the plugin header)
//   - "PO-Revision-Date"    (when the file was regenerated)
// Every other header line (comments included) is kept exactly as committed.
//
// The "original" header is read from the committed file (git HEAD), so running
// this twice, or after a plain `wp i18n make-pot`, still yields the same result.
// If the file is not tracked yet, the file currently on disk is used instead.
//
// USAGE (from the plugin root; build assets first, make-pot reads main.min.js):
//   npm run i18n:pot
//   node .github/scripts/make-pot.mjs [--out=languages/ilove-pdf.pot]
//
// WP-CLI is auto-detected (`wp` on PATH, or a bare `wp` file on PATH run through php).
// To force a specific command set WP_CLI_CMD, e.g.  WP_CLI_CMD="php C:/wp/wp"
// =============================================================================
import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

const ROOT = process.cwd();
const POT_REL = 'languages/ilove-pdf.pot';
const outArg = process.argv.find((a) => a.startsWith('--out='));
const OUT = path.resolve(ROOT, outArg ? outArg.slice('--out='.length) : POT_REL);

// Finds the WP-CLI command. Order: WP_CLI_CMD override -> `wp` on PATH -> a bare `wp` /
// `wp.phar` file found on PATH, run through php. The last case is common on Windows,
// where WP-CLI is a single extensionless file (no wp.bat) that cmd.exe cannot execute.
function resolveWpCommand() {
  if (process.env.WP_CLI_CMD) return process.env.WP_CLI_CMD;
  if (spawnSync('wp --version', { shell: true, stdio: 'ignore' }).status === 0) return 'wp';
  for (const dir of (process.env.PATH || '').split(path.delimiter).filter(Boolean)) {
    for (const name of ['wp', 'wp.phar']) {
      const candidate = path.join(dir, name);
      if (fs.existsSync(candidate) && fs.statSync(candidate).isFile()) return `php "${candidate}"`;
    }
  }
  return 'wp'; // not found: the failure message below explains how to fix it
}
const WP = resolveWpCommand();

const PLUGIN_FILE = 'ilove-pdf.php';

// The header is the first entry: everything up to the first blank line.
const splitHeader = (text) => {
  const end = text.indexOf('\n\n');
  if (end === -1) throw new Error('Unexpected .pot format: header block not found');
  return { header: text.slice(0, end), rest: text.slice(end) };
};

// Matches e.g.  "Project-Id-Version: ... \n"   (a literal backslash + n at the end)
const headerLine = (key) => new RegExp(`^"${key}: .*\\\\n"$`, 'm');

// 1. Original header: committed version, falling back to the file on disk.
let original = null;
try {
  original = execFileSync('git', ['show', `HEAD:${POT_REL}`], { cwd: ROOT, stdio: ['ignore', 'pipe', 'ignore'] }).toString('utf8');
} catch {
  const onDisk = path.join(ROOT, POT_REL);
  if (fs.existsSync(onDisk)) original = fs.readFileSync(onDisk, 'utf8');
}
original = original?.replace(/\r\n/g, '\n') ?? null;

// 2. Generate. Command string is fixed apart from the output path (no user input).
console.log(`> ${WP} i18n make-pot . ${path.relative(ROOT, OUT) || OUT}`);
const run = spawnSync(
  `${WP} i18n make-pot . "${OUT}" --exclude="dev" --include="*.php,assets/*js"`,
  { cwd: ROOT, stdio: 'inherit', shell: true },
);
if (run.status !== 0) {
  console.error(`\nmake-pot failed (exit ${run.status}) running: ${WP}\nIs WP-CLI installed and on your PATH? Otherwise set WP_CLI_CMD, e.g. WP_CLI_CMD="php C:/wp/wp"`);
  process.exit(run.status || 1);
}

// 3. Restore the original header, keeping only the new version and revision date.
if (!original) {
  console.log('\nNo previous .pot found: keeping the generated header as is.');
  process.exit(0);
}
const generated = fs.readFileSync(OUT, 'utf8').replace(/\r\n/g, '\n');
const { rest } = splitHeader(generated);
let { header } = splitHeader(original);

// The two values that follow each release are computed here, not taken from the
// generated header: WP-CLI only merges them properly when the target file already
// exists, otherwise it writes defaults ("ilove-pdf x.y.z", "YEAR-MO-DA HO:MI+ZONE").
const version = fs
  .readFileSync(path.join(ROOT, PLUGIN_FILE), 'utf8')
  .match(/^[ \t*]*Version:\s*(\S+)/m)?.[1];
if (!version) throw new Error(`Could not read "Version:" from ${PLUGIN_FILE}`);
const revisionDate = new Date().toISOString().replace(/\.\d+Z$/, '+00:00');

// Keep the project name of the original line ("<name> <version>"), swap only the version.
const projectName = header.match(/^"Project-Id-Version: (.*) \S+\\n"$/m)?.[1];
if (!projectName) throw new Error('Previous header has no parsable "Project-Id-Version" line');

const setHeader = (key, value) => {
  if (!headerLine(key).test(header)) throw new Error(`Previous header has no "${key}" line`);
  header = header.replace(headerLine(key), () => `"${key}: ${value}\\n"`);
};
setHeader('Project-Id-Version', `${projectName} ${version}`);
setHeader('PO-Revision-Date', revisionDate);

fs.writeFileSync(OUT, header + rest);

console.log('\nHeader preserved from the committed .pot. Updated lines:');
for (const key of ['Project-Id-Version', 'PO-Revision-Date']) console.log(`  ${header.match(headerLine(key))?.[0]}`);
