// Draws index.html frame by frame, with the narration, into an MP4.
//
//   node render.mjs                  wide, for laptops and screens  -> out/pharmaco-intro.mp4
//   node render.mjs --vertical       standing up, for phones        -> out/pharmaco-intro-vertical.mp4
//   node render.mjs --stills [--vertical] [--at=4,10,48]   a few frames as PNGs in out/stills
//   --silent                         no voice
//   VOICE="en-US-AndrewNeural" node render.mjs   another voice
//
// The voice is Microsoft's neural "Ryan" (British), spoken by edge-tts, which
// sends the sentences in PLAN (index.html) to Microsoft's speech service.
// Set it up once: python3 -m venv .venv && .venv/bin/pip install edge-tts
// (.venv/bin/edge-tts --list-voices lists the voices). Without it, the Mac's
// own voice is used (VOICE="Samantha", the `say` command), which sends
// nothing anywhere but sounds robotic.
// Each part of the video lasts as long as its sentence takes to say.
import puppeteer from 'puppeteer-core';
import ffmpeg from 'ffmpeg-static';
import { spawn, execFileSync } from 'node:child_process';
import { mkdirSync, renameSync, writeFileSync, existsSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const here = path.dirname(fileURLToPath(import.meta.url));
const FPS = 30;
const arg = n => process.argv.includes(n);
const stills = arg('--stills');
const vertical = arg('--vertical');
const silent = arg('--silent') || process.platform !== 'darwin';
const EDGE = path.join(path.dirname(fileURLToPath(import.meta.url)), '.venv/bin/edge-tts');
const neural = existsSync(EDGE);
const VOICE = process.env.VOICE || (neural ? 'en-GB-RyanNeural' : 'Samantha');
// edge-tts takes a percentage ("+0%"), say words a minute ("180").
const RATE = process.env.RATE || (neural ? '+8%' : '180');
const [W, H] = vertical ? [1080, 1920] : [1920, 1080];
const chrome = process.env.CHROME || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const out = (...p) => path.join(here, 'out', ...p);

mkdirSync(out('stills'), { recursive: true });
mkdirSync(out('voice'), { recursive: true });

const browser = await puppeteer.launch({ executablePath: chrome, headless: true, args: ['--allow-file-access-from-files', '--force-color-profile=srgb'] });
const page = await browser.newPage();
await page.setViewport({ width: W, height: H, deviceScaleFactor: 1 });
await page.goto('file://' + path.join(here, 'index.html') + (vertical ? '?render&v' : '?render'), { waitUntil: 'networkidle0' });
await page.evaluate(async () => {
  await document.fonts.ready;
  // The screens are loaded up front so no frame shows one half-drawn.
  const srcs = [...document.documentElement.innerHTML.matchAll(/'([^']+\.png)'/g)].map(m => m[1]);
  await Promise.all(srcs.map(s => new Promise(r => { const i = new Image(); i.onload = i.onerror = r; i.src = s; })));
});

// ---- The voice: one clip per part, kept until its words change. ----------
const plan = await page.evaluate(() => window.PLAN.map(p => p.say || ''));
const clips = [];
if (!silent) {
  for (const text of plan) {
    if (!text) { clips.push(null); continue; }
    const name = createHash('sha1').update(`${VOICE}|${RATE}|${text}`).digest('hex').slice(0, 12);
    const file = out('voice', `${name}.${neural ? 'mp3' : 'aiff'}`);
    if (!existsSync(file)) {
      if (neural) execFileSync(EDGE, ['--voice', VOICE, `--rate=${RATE}`, '--text', text, '--write-media', file], { stdio: 'ignore' });
      else execFileSync('say', ['-v', VOICE, '-r', RATE, '-o', file, text]);
    }
    clips.push(file);
  }
}
const lengthOf = file => {
  try { execFileSync(ffmpeg, ['-i', file], { stdio: 'pipe' }); } catch (e) {
    const m = String(e.stderr).match(/Duration: (\d+):(\d+):([\d.]+)/);
    return m ? +m[1] * 3600 + +m[2] * 60 + +m[3] : 0;
  }
  return 0;
};
const voice = clips.map(f => (f ? lengthOf(f) : 0));
const timing = await page.evaluate(v => window.setTiming(v), voice);
const duration = await page.evaluate(() => window.duration());
// So the page, opened in a browser, plays with the same timing.
writeFileSync(out('voice', 'timing.js'), `window.VOICE = ${JSON.stringify(voice)};\n`);

const shot = async t => {
  await page.evaluate(async t => {
    window.seek(t);
    const img = document.getElementById('shotImg');
    if (img.src && !img.complete) await new Promise(r => (img.onload = r));
  }, t);
  return page.screenshot({ type: 'png' });
};

if (stills) {
  const at = (process.argv.find(a => a.startsWith('--at='))?.slice(5)
    ?? timing.map(s => ((s.start + s.end) / 2).toFixed(1)).join(',')).split(',').map(Number);
  for (const t of at) writeFileSync(out('stills', `${vertical ? 'v' : 'w'}${String(t).padStart(5, '0')}.png`), await shot(t));
  console.log(`stills written to out/stills (video would be ${duration.toFixed(1)}s)`);
  await browser.close();
  process.exit(0);
}

// ---- The picture. ---------------------------------------------------------
// Written under another name and renamed at the end, so the finished video
// is never a half-written file that will not open.
const final = out(vertical ? 'pharmaco-intro-vertical.mp4' : 'pharmaco-intro.mp4');
const picture = out(vertical ? 'rendering-vertical-picture.mp4' : 'rendering-picture.mp4');
const enc = spawn(ffmpeg, ['-y', '-f', 'image2pipe', '-framerate', String(FPS), '-i', '-',
  '-c:v', 'libx264', '-preset', 'medium', '-crf', '18', '-pix_fmt', 'yuv420p', picture],
  { stdio: ['pipe', 'ignore', 'inherit'] });
const frames = Math.round(duration * FPS);
for (let f = 0; f < frames; f++) {
  const buf = await shot(f / FPS);
  if (!enc.stdin.write(buf)) await new Promise(r => enc.stdin.once('drain', r));
  if (f % 300 === 0) console.log(`frame ${f} / ${frames}`);
}
enc.stdin.end();
await new Promise(r => enc.on('close', r));
await browser.close();

// ---- The sound: each sentence placed where its part starts. --------------
const partial = out(vertical ? 'rendering-vertical.mp4' : 'rendering.mp4');
const used = clips.map((f, i) => [f, timing[i].voiceAt]).filter(([f]) => f);
if (used.length) {
  const inputs = used.flatMap(([f]) => ['-i', f]);
  const delays = used.map(([, at], i) => `[${i + 1}:a]aresample=48000,adelay=${Math.round(at * 1000)}:all=1[a${i}]`);
  const mix = `${delays.join(';')};${used.map((_, i) => `[a${i}]`).join('')}amix=inputs=${used.length}:normalize=0,apad,atrim=0:${duration.toFixed(3)},loudnorm=I=-16:TP=-1.5[voice]`;
  execFileSync(ffmpeg, ['-y', '-loglevel', 'error', '-i', picture, ...inputs, '-filter_complex', mix,
    '-map', '0:v', '-map', '[voice]', '-c:v', 'copy', '-c:a', 'aac', '-b:a', '160k', '-ar', '48000',
    '-movflags', '+faststart', partial], { stdio: 'inherit' });
} else {
  execFileSync(ffmpeg, ['-y', '-loglevel', 'error', '-i', picture, '-c', 'copy', '-movflags', '+faststart', partial]);
}
renameSync(partial, final);
execFileSync('rm', ['-f', picture]);
console.log('written', final, `(${duration.toFixed(1)}s)`);
