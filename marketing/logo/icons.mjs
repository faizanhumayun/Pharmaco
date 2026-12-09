// Draws every icon the application and the shop kits use from
// pharmaco-mark.svg: node icons.mjs (from marketing/logo).
//   public/favicon.ico, public/icons/*, shop/windows/Pharmaco.ico,
//   shop/mac/AppIcon.icns (macOS only: it needs iconutil).
import puppeteer from 'puppeteer-core';
import { writeFileSync, readFileSync, mkdirSync, copyFileSync, rmSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, '../..');
const b = await puppeteer.launch({ executablePath: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', headless: true, args: ['--allow-file-access-from-files'] });
const page = await b.newPage();

// One PNG of the mark: `size` square, the tile `pad` in from each edge.
async function png(size, { svg = 'pharmaco-mark.svg', pad = 0 } = {}) {
  await page.setViewport({ width: size, height: size, deviceScaleFactor: 1 });
  const inner = size - 2 * pad;
  await page.setContent(`<html><body style="margin:0;background:transparent">
    <img src="data:image/svg+xml;base64,${readFileSync(path.join(here, svg)).toString('base64')}" style="position:absolute;left:${pad}px;top:${pad}px;width:${inner}px;height:${inner}px"></body></html>`);
  await page.waitForFunction(() => document.images[0].complete && document.images[0].naturalWidth > 0);
  return page.screenshot({ omitBackground: true, clip: { x: 0, y: 0, width: size, height: size } });
}

// An .ico holding PNG images, which every Windows since Vista reads.
function ico(images) {
  const head = Buffer.alloc(6 + 16 * images.length);
  head.writeUInt16LE(0, 0); head.writeUInt16LE(1, 2); head.writeUInt16LE(images.length, 4);
  let offset = head.length;
  images.forEach(([size, data], i) => {
    const e = 6 + 16 * i;
    head.writeUInt8(size >= 256 ? 0 : size, e); head.writeUInt8(size >= 256 ? 0 : size, e + 1);
    head.writeUInt16LE(1, e + 4); head.writeUInt16LE(32, e + 6);
    head.writeUInt32LE(data.length, e + 8); head.writeUInt32LE(offset, e + 12);
    offset += data.length;
  });
  return Buffer.concat([head, ...images.map(([, d]) => d)]);
}

const icons = path.join(root, 'public/icons');
writeFileSync(path.join(icons, 'pharmaco-192.png'), await png(192));
writeFileSync(path.join(icons, 'pharmaco-512.png'), await png(512));
// iOS rounds the corners itself, so its icon is the full square.
writeFileSync(path.join(icons, 'apple-touch-icon.png'), await png(180, { svg: 'pharmaco-mark-square.svg' }));
copyFileSync(path.join(here, 'pharmaco-mark.svg'), path.join(icons, 'pharmaco-mark.svg'));

const set = async sizes => { const out = []; for (const s of sizes) out.push([s, await png(s)]); return out; };
writeFileSync(path.join(root, 'public/favicon.ico'), ico(await set([16, 32, 48])));
writeFileSync(path.join(root, 'shop/windows/Pharmaco.ico'), ico(await set([16, 24, 32, 48, 64, 128, 256])));

// macOS: the tile sits inside the icon grid with a margin, as Apple's own do.
if (process.platform === 'darwin') {
  const dir = path.join(here, 'AppIcon.iconset');
  rmSync(dir, { recursive: true, force: true });
  mkdirSync(dir);
  for (const s of [16, 32, 128, 256, 512]) {
    writeFileSync(path.join(dir, `icon_${s}x${s}.png`), await png(s, { pad: Math.round(s * 0.09) }));
    writeFileSync(path.join(dir, `icon_${s}x${s}@2x.png`), await png(s * 2, { pad: Math.round(s * 2 * 0.09) }));
  }
  execFileSync('iconutil', ['-c', 'icns', dir, '-o', path.join(root, 'shop/mac/AppIcon.icns')]);
  rmSync(dir, { recursive: true, force: true });
}

await b.close();
console.log('icons written');
