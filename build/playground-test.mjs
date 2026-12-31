// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

// Loads a snapshot in the live playground and follows the test steps of its profile.
//
// node build/playground-test.mjs <version-folder> <files-url> <output-dir>
//
// - <files-url> is where a browser can fetch the version folder, such as http://localhost:8765/data/.../2026082701.
// - The steps are in profiles/<profile>/playground-test.json. Each page step has a screenshot in <output-dir>.
// - The script exits 0 when every step passes, 1 on bad arguments and 2 when a step fails.
//
// Copyright and licence: 2026 onwards University College London, GNU GPL v3 or later.

import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright';

const PLAYGROUND = 'https://ucl-isd.github.io/moodle-playground/';
// Booting the playground and restoring the snapshot takes a few minutes.
const BOOT_SECONDS = 600;

if (process.argv.length !== 5) {
    console.error('playground-test: needs three arguments, <version-folder> <files-url> <output-dir>');
    process.exit(1);
}
const [versionDir, filesUrl, outputDir] = process.argv.slice(2);
const record = JSON.parse(fs.readFileSync(path.join(versionDir, 'snapshot.json'), 'utf8'));
const profileDir = path.join(path.dirname(new URL(import.meta.url).pathname), 'profiles', record.profile.name);
const testFile = path.join(profileDir, 'playground-test.json');
if (!fs.existsSync(testFile)) {
    console.error(`playground-test: ${testFile} does not exist`);
    process.exit(1);
}
const test = JSON.parse(fs.readFileSync(testFile, 'utf8'));
const recipe = JSON.parse(fs.readFileSync(path.join(profileDir, 'recipe.mrecipe.json'), 'utf8'));
fs.mkdirSync(outputDir, { recursive: true });

// The playground has no code of the version plugin. Install it at the commit the snapshot was built from.
const steps = [
    { step: 'unzip', critical: true, data: { url: `${filesUrl}/files.zip` }, destination: '/persist/moodledata/filedir' },
    { step: 'restoreDatabase', critical: true, url: `${filesUrl}/db.sq3` },
];
for (const plugin of recipe.plugins) {
    if (plugin.repo.replace(/\.git$/, '').endsWith(`/moodle-${record.profile.versionPlugin}`)) {
        const repo = plugin.repo.replace(/\.git$/, '');
        steps.push({ step: 'installMoodlePlugin', url: `${repo}/archive/${record.profile.commit}.zip` });
    }
}
const [major, minor] = record.moodle.release.split('.');
const blueprint = { preferredVersions: { php: '8.3', moodle: `${major}.${minor}` }, steps };

// The public playground page fetches the files from this runner. Chromium blocks that unless these checks are off.
const browser = await chromium.launch({
    args: [
        '--disable-features=' +
            'BlockInsecurePrivateNetworkRequests,PrivateNetworkAccessRespectPreflightResults,LocalNetworkAccessChecks',
    ],
});
const page = await browser.newPage({ viewport: { width: 1400, height: 900 } });
const consoleLines = [];
page.on('console', message => consoleLines.push(`[${message.type()}] ${message.text()}`));
page.on('pageerror', error => consoleLines.push(`[pageerror] ${error.message}`));

// moodle runs in a frame of the playground page, under a path such as /playground/tab-<id>/php83-moodle45/.
const moodleFrame = () => page.frames().find(frame => /\/playground\/tab-[^/]+\/php\d+-moodle\d+\//.test(frame.url()));
const moodleRoot = () => moodleFrame().url().match(/^(.*\/php\d+-moodle\d+)\//)[1];

let count = 0;
let failed = false;

/**
 * Runs one step, takes its screenshot and checks the page shows the expected text.
 */
async function step(name, expect, action) {
    count++;
    const shot = path.join(outputDir, `${String(count).padStart(2, '0')}.png`);
    try {
        await action();
        await page.waitForTimeout(4000);
        const text = (await moodleFrame().evaluate(() => document.body.innerText)).replace(/\s+/g, ' ');
        await page.screenshot({ path: shot });
        if (!text.includes(expect)) {
            throw new Error(`the page does not show "${expect}"`);
        }
        console.log(`PASS ${name}`);
    } catch (error) {
        await page.screenshot({ path: shot }).catch(() => {});
        console.log(`FAIL ${name}: ${error.message}`);
        failed = true;
    }
    return !failed;
}

await page.goto(PLAYGROUND + '?blueprint=' + encodeURIComponent(JSON.stringify(blueprint)));
let passed = await step('the playground boots with the snapshot', test.bootText, async () => {
    for (let waited = 0; waited < BOOT_SECONDS && !(moodleFrame() && /\/my\/$/.test(moodleFrame().url())); waited += 5) {
        await page.waitForTimeout(5000);
    }
});
if (passed) {
    passed = await step('the admin logs out', 'Log in', async () => {
        await moodleFrame().goto(moodleRoot() + '/login/logout.php');
        await page.waitForTimeout(3000);
        const button = moodleFrame().locator('button:has-text("Continue"), input[type=submit][value="Continue"]');
        if (await button.count()) {
            await button.first().click();
        }
    });
}
if (passed) {
    passed = await step(`${test.username} logs in`, test.loginText, async () => {
        await moodleFrame().goto(moodleRoot() + '/login/index.php');
        await moodleFrame().fill('#username', test.username);
        await moodleFrame().fill('#password', test.password);
        await moodleFrame().click('#loginbtn');
    });
}
for (const pageStep of test.pages) {
    if (!passed) {
        break;
    }
    passed = await step(`${pageStep.path} opens`, pageStep.expect, async () => {
        await moodleFrame().goto(moodleRoot() + pageStep.path);
    });
}

fs.writeFileSync(path.join(outputDir, 'console.log'), consoleLines.join('\n') + '\n');
await browser.close();
if (failed) {
    console.error(`playground-test: ${versionDir} failed in the playground. The screenshots are in ${outputDir}`);
    process.exit(2);
}
console.log(`playground-test: ${versionDir} passed every step in the playground`);
