// Draws the logo files from logo.html: node render.mjs
import puppeteer from 'puppeteer-core';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
const here = path.dirname(fileURLToPath(import.meta.url));
const b = await puppeteer.launch({ executablePath: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', headless: true, args: ['--allow-file-access-from-files'] });
const p = await b.newPage();
await p.setViewport({ width: 1400, height: 1200, deviceScaleFactor: 2 });
await p.goto('file://' + path.join(here, 'logo.html'), { waitUntil: 'networkidle0' });
await p.evaluate(() => document.fonts.ready);
await (await p.$('#light')).screenshot({ path: path.join(here, 'pharmaco-logo.png') });
await (await p.$('#dark')).screenshot({ path: path.join(here, 'pharmaco-logo-on-dark.png') });
await p.setViewport({ width: 1024, height: 1024, deviceScaleFactor: 1 });
await (await p.$('#icon')).screenshot({ path: path.join(here, 'pharmaco-icon-1024.png'), omitBackground: true });
await b.close();
