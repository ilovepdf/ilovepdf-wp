#!/usr/bin/env node
// =============================================================================
// package-local.mjs — Build the release zip from your working tree, locally.
//
// Replaces `git archive --format=zip ... <branch>`, which no longer works here:
//   - vendor/ is not tracked, so a git archive zip has no vendor/autoload.php
//     and the plugin fatals on activation;
//   - git archive ignores .distignore, so dev/, .github/, composer.json... ship.
//
// What it does (same steps as the deploy job), in a THROWAWAY temp directory so
// your dev vendor/ and node_modules/ are never touched:
//   copy working tree -> npm ci -> npm run build
//   -> composer install --no-dev -> build-package.mjs (verify + zip)
// and copies the result to ./dist/ilovepdf.zip
//
// USAGE (from the plugin root):   npm run package:local
//                          or:    node .github/scripts/package-local.mjs [--keep]
//   --keep   keep the temp build directory (default: it is deleted on success)
//
// Requires on PATH: node, npm, composer, php (with the openssl extension enabled).
// Includes uncommitted and untracked (non-ignored) files, i.e. what you see now.
// =============================================================================
import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const ROOT = process.cwd();
const KEEP = process.argv.includes('--keep');
const stamp = new Date().toISOString().replace(/[-:T]/g, '').slice(0, 14);
const WORK = path.join(os.tmpdir(), `ilovepdf-pkg-${stamp}`);

// 1. Copy tracked + untracked-not-ignored files (what `git status` would show).
const listed = execFileSync('git', ['ls-files', '-co', '--exclude-standard', '-z'], {
  cwd: ROOT,
  maxBuffer: 64 * 1024 * 1024,
})
  .toString('utf8')
  .split('\0')
  .filter(Boolean);

let copied = 0;
for (const rel of listed) {
  const src = path.join(ROOT, rel);
  if (!fs.existsSync(src)) continue; // deleted in the working tree but still in the index
  const dest = path.join(WORK, rel);
  fs.mkdirSync(path.dirname(dest), { recursive: true });
  fs.copyFileSync(src, dest);
  copied += 1;
}
console.log(`Copied ${copied} files to ${WORK}\n`);

// 2. Same steps as the deploy job. Commands are fixed strings (no user input).
const steps = [
  'npm ci',
  'npm run build',
  'composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-scripts',
  'node .github/scripts/build-package.mjs',
];
for (const cmd of steps) {
  console.log(`\n> ${cmd}`);
  const run = spawnSync(cmd, { cwd: WORK, stdio: 'inherit', shell: true });
  if (run.status !== 0) {
    console.error(`\nStep failed (exit ${run.status}): ${cmd}\nBuild directory kept for inspection: ${WORK}`);
    process.exit(run.status || 1);
  }
}

// 3. Save the zip next to your project and clean up.
const out = path.join(ROOT, 'dist');
fs.mkdirSync(out, { recursive: true });
const zip = path.join(out, 'ilovepdf.zip');
fs.copyFileSync(path.join(WORK, 'dist', 'ilovepdf.zip'), zip);

if (KEEP) {
  console.log(`\nBuild directory kept: ${WORK}`);
} else {
  fs.rmSync(WORK, { recursive: true, force: true });
}
console.log(`\nDone. Zip saved at: ${zip}`);
