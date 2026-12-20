/**
 * Deterministic segmented renderer for aigc_motion Worker (1080P / 2K / 4K, up to 5 min).
 *
 * Generates a deterministic HTML stage (`window.__MOTION_SEEK__(tMs)`), renders each
 * segment to `seg_XXX.mp4` (H.264 / yuv420p), and merges all segments cleanly via
 * `ffmpeg -f concat -c copy` with `+faststart`.
 */
import fs from 'node:fs/promises'
import path from 'node:path'
import { execFile } from 'node:child_process'
import { promisify } from 'node:util'

const execFileAsync = promisify(execFile)

function escapeHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
}

/**
 * Build a self-contained deterministic HTML stage supporting exact `seek(tMs)`
 * for both legacy motion cards and V2 parameterized GSAP/SVG scenes (`v2_scene`).
 */
export function buildDeterministicStageHtml(payload, spec) {
    const timeline = payload?.timeline || { tracks: [] }
    const bg = timeline?.canvas?.background || '#0A0A0D'
    const timelineJson = JSON.stringify(timeline).replace(/</g, '\\u003c')
    const runtimeUrl = (process.env.MOTION_SCENE_RUNTIME_URL || '/aigc_motion_templates/scene-runtime.html').replace(/"/g, '&quot;')

    return `<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width,initial-scale=1" />
<title>Motion Stage ${escapeHtml(spec.width)}x${escapeHtml(spec.height)}</title>
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  html, body {
    width: ${spec.width}px;
    height: ${spec.height}px;
    overflow: hidden;
    background: ${escapeHtml(bg)};
    font-family: "Noto Sans CJK SC", "PingFang SC", "Microsoft YaHei", sans-serif;
    color: #fff;
  }
  #stage { position: relative; width: 100%; height: 100%; overflow: hidden; }
  #v2-frame {
    position: absolute;
    left: 0;
    top: 0;
    width: 1920px;
    height: 1080px;
    border: none;
    transform-origin: 0 0;
    transform: scale(${(spec.width / 1920).toFixed(6)}, ${(spec.height / 1080).toFixed(6)});
    display: none;
    z-index: 1;
  }
  #overlays { position: absolute; inset: 0; z-index: 4; pointer-events: none; }
  .motion-card {
    position: absolute;
    left: 50%;
    top: 10%;
    transform: translateX(-50%);
    max-width: 82%;
    padding: 28px 44px;
    border-radius: 28px;
    background: rgba(16, 18, 26, 0.88);
    border: 2px solid rgba(251, 191, 36, 0.55);
    text-align: center;
  }
  .motion-kicker { font-size: 24px; letter-spacing: 0.16em; color: #fcd34d; margin-bottom: 10px; }
  .motion-title { font-size: 56px; font-weight: 700; line-height: 1.25; word-break: keep-all; }
  .subtitle-bar {
    position: absolute;
    left: 50%;
    bottom: 4.5%;
    transform: translateX(-50%);
    max-width: 90%;
    padding: 12px 28px;
    border-radius: 16px;
    background: rgba(0, 0, 0, 0.78);
    text-align: center;
    font-weight: 600;
    line-height: 1.3;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    z-index: 6;
  }
</style>
</head>
<body>
<div id="stage">
  <iframe id="v2-frame" src="${runtimeUrl}"></iframe>
  <div id="overlays"></div>
</div>
<script>
window.__TIMELINE__ = ${timelineJson};
window.__ACTIVE_V2_ID__ = '';
window.__FALLBACK_BG_IMG__ = (function() {
  const tracks = (window.__TIMELINE__ && window.__TIMELINE__.tracks) || [];
  for (const t of tracks) {
    for (const it of (t.items || [])) {
      const url = it && it.props && it.props.v2_scene && it.props.v2_scene.props && (it.props.v2_scene.props.image_url || it.props.v2_scene.props.bg_image_url);
      if (url) return url;
    }
  }
  return '';
})();
window.__MOTION_SEEK__ = async function(tMs) {
  const overlays = document.getElementById('overlays');
  const v2Frame = document.getElementById('v2-frame');
  overlays.innerHTML = '';
  const tracks = (window.__TIMELINE__ && window.__TIMELINE__.tracks) || [];
  let activeV2 = null;
  let activeSub = null;
  for (const track of tracks) {
    if (track.muted) continue;
    for (const item of (track.items || [])) {
      const start = Number(item.start_ms || 0);
      const end = start + Number(item.duration_ms || 0);
      if (tMs < start || tMs >= end) continue;
      if (track.type === 'motion' && item.props && item.props.v2_scene) {
        activeV2 = { item, localMs: Math.max(0, tMs - start) };
      } else if (track.type === 'motion' && !item.sticker) {
        const el = document.createElement('div');
        el.className = 'motion-card';
        const k = document.createElement('div');
        k.className = 'motion-kicker';
        k.textContent = (item.props && item.props.kicker) || 'MOTION CARD';
        const h = document.createElement('div');
        h.className = 'motion-title';
        h.textContent = (item.props && item.props.title) || item.label || '';
        el.appendChild(k);
        el.appendChild(h);
        overlays.appendChild(el);
      } else if (track.type === 'subtitle') {
        activeSub = item;
      }
    }
  }
  if (activeSub) {
    const el = document.createElement('div');
    el.className = 'subtitle-bar';
    const txt = activeSub.text || activeSub.label || '';
    const basePx = Math.max(24, Math.min(48, Number(activeSub.font_size || 42)));
    const fontMap = {
      sans: '"Noto Sans CJK SC","PingFang SC","Microsoft YaHei",sans-serif',
      serif: '"Noto Serif CJK SC","Songti SC","SimSun",serif',
      rounded: '"PingFang SC","Hiragino Sans GB",sans-serif',
      calligraphy: '"Kaiti SC","STKaiti","KaiTi",cursive',
      mono: 'ui-monospace,SFMono-Regular,Menlo,monospace'
    };
    el.style.fontSize = (txt.length > 16 ? Math.max(24, basePx - 8) : basePx) + 'px';
    if (activeSub.font_family && fontMap[activeSub.font_family]) el.style.fontFamily = fontMap[activeSub.font_family];
    if (activeSub.color) el.style.color = activeSub.color;
    if (activeSub.bg_color) el.style.background = activeSub.bg_color;
    if (activeSub.stroke_color) el.style.textShadow = '0 0 4px ' + activeSub.stroke_color + ', 0 2px 6px ' + activeSub.stroke_color;
    if (activeSub.bold === false) el.style.fontWeight = '400';
    el.textContent = txt;
    overlays.appendChild(el);
  }
  if (activeV2 && v2Frame && v2Frame.contentWindow) {
    v2Frame.style.display = 'block';
    const win = v2Frame.contentWindow;
    if (window.__ACTIVE_V2_ID__ !== activeV2.item.id && typeof win.__loadScene === 'function') {
      window.__ACTIVE_V2_ID__ = activeV2.item.id;
      const sceneObj = JSON.parse(JSON.stringify(activeV2.item.props.v2_scene));
      win.__loadScene(sceneObj, activeV2.localMs, false);
      // Wait for scene images (COS/OSS) to finish loading before capturing the first frame of this scene
      try {
        const imgs = Array.from(v2Frame.contentDocument ? v2Frame.contentDocument.querySelectorAll('img') : []);
        await Promise.all(imgs.map((img) => {
          if (img.complete && img.naturalWidth > 0) return Promise.resolve();
          return new Promise((resolve) => {
            const done = () => resolve();
            img.addEventListener('load', done, { once: true });
            img.addEventListener('error', done, { once: true });
            setTimeout(done, 4000);
          });
        }));
      } catch (_) {}
    } else if (typeof win.__renderAt === 'function') {
      win.__renderAt(activeV2.localMs);
    }
  } else if (v2Frame) {
    v2Frame.style.display = 'none';
  }
};
</script>
</body>
</html>`
}

async function detectPlaywright() {
    for (const pkg of ['playwright-core', 'playwright']) {
        try {
            const mod = await import(pkg)
            if (mod.chromium) return mod.chromium
        } catch {
            // Try next package
        }
    }
    return null
}

async function resolveChromiumCandidates() {
    if (process.env.CHROMIUM_PATH) {
        return [process.env.CHROMIUM_PATH, undefined]
    }
    const candidates = []
    if (process.env.PLAYWRIGHT_PREFER_BUNDLED === '1') {
        candidates.push(undefined)
    }
    const systemPaths = [
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
        '/Applications/Chromium.app/Contents/MacOS/Chromium',
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
        '/usr/bin/google-chrome'
    ]
    for (const p of systemPaths) {
        try {
            await fs.access(p)
            candidates.push(p)
        } catch {
            // Try next
        }
    }
    // Always allow Playwright's own bundled Chromium as fallback
    if (!candidates.includes(undefined)) {
        candidates.push(undefined)
    }
    return candidates
}

async function launchBrowserWithFallback(chromium) {
    const args = ['--no-sandbox', '--disable-dev-shm-usage', '--disable-gpu-sandbox', '--disable-gpu', '--disable-software-rasterizer']
    const candidates = await resolveChromiumCandidates()
    let lastError = null
    for (const executablePath of candidates) {
        try {
            return await chromium.launch({ executablePath, args })
        } catch (err) {
            lastError = err
        }
    }
    throw lastError || new Error('No usable Chromium executable found')
}

async function renderSegmentWithChromium(chromium, stageHtmlPath, segment, spec, outFile, framesDir) {
    await fs.mkdir(framesDir, { recursive: true })
    // Render at 15fps capture duplicated cleanly to 30fps or full fps when <= 15s (fast & smooth)
    const captureFps = segment.duration_ms > 15000 ? Math.min(spec.fps, 15) : spec.fps
    const frameCount = Math.max(1, Math.round((segment.duration_ms / 1000) * captureFps))
    const browser = await launchBrowserWithFallback(chromium)
    const workRoot = path.resolve(process.env.WORK_ROOT || '/work')
    const port = Number(process.env.PORT || 4190)
    const relStage = path.relative(workRoot, stageHtmlPath).split(path.sep).join('/')
    const stageUrl = relStage && !relStage.startsWith('..')
        ? `http://127.0.0.1:${port}/work/${relStage}`
        : `file://${stageHtmlPath}`
    try {
        const page = await browser.newPage({ viewport: { width: spec.width, height: spec.height } })
        await page.goto(stageUrl, { waitUntil: 'load', timeout: 30000 })
        // Wait for iframe runtime to expose __loadScene
        await page.waitForFunction(() => {
            const f = document.getElementById('v2-frame')
            return !!(f && f.contentWindow && typeof f.contentWindow.__loadScene === 'function')
        }, { timeout: 15000 }).catch(() => {})
        for (let i = 0; i < frameCount; i++) {
            const tMs = segment.start_ms + Math.round((i / captureFps) * 1000)
            await page.evaluate(async (ms) => {
                await window.__MOTION_SEEK__(ms)
            }, tMs)
            const frameFile = path.join(framesDir, `f_${String(i).padStart(6, '0')}.jpg`)
            await page.screenshot({ path: frameFile, type: 'jpeg', quality: 90 })
        }
    } finally {
        await browser.close()
    }

    await execFileAsync('ffmpeg', [
        '-y', '-hide_banner', '-loglevel', 'error',
        '-framerate', String(captureFps),
        '-i', path.join(framesDir, 'f_%06d.jpg'),
        '-c:v', 'libx264',
        '-preset', 'veryfast',
        '-crf', String(spec.crf),
        '-pix_fmt', 'yuv420p',
        '-r', String(spec.fps),
        outFile
    ], { timeout: 180000 })
    await fs.rm(framesDir, { recursive: true, force: true }).catch(() => {})
}

async function renderSegmentWithFfmpegFallback(segment, spec, outFile) {
    const durationSec = Math.max(0.2, segment.duration_ms / 1000).toFixed(3)
    const palette = ['0x0c0d14', '0x111827', '0x17142a', '0x0f1f26']
    const color = palette[segment.index % palette.length]
    await execFileAsync('ffmpeg', [
        '-y', '-hide_banner', '-loglevel', 'error',
        '-f', 'lavfi',
        '-i', `color=c=${color}:s=${spec.width}x${spec.height}:r=${spec.fps}:d=${durationSec}`,
        '-f', 'lavfi',
        '-i', `anullsrc=r=48000:cl=stereo`,
        '-t', durationSec,
        '-c:v', 'libx264',
        '-preset', 'ultrafast',
        '-crf', String(spec.crf),
        '-pix_fmt', 'yuv420p',
        '-c:a', 'aac',
        '-b:a', '128k',
        '-shortest',
        outFile
    ], { timeout: 120000 })
}

/**
 * Download timeline audio clips (voiceover + BGM) and mix them onto video using FFmpeg
 * with exact millisecond adelay and BGM ducking (-12 dB under voiceover).
 */
async function mixTimelineAudio(payload, videoOnlyPath, finalOutputPath, jobDir, durationMs) {
    const tracks = payload?.timeline?.tracks || []
    const audioClips = []
    for (const track of tracks) {
        if (track.type !== 'audio' || track.muted) continue
        for (const item of (track.items || [])) {
            const url = String(item.src_url || '').trim()
            if (!/^https?:\/\//i.test(url)) continue
            audioClips.push({
                url,
                startMs: Math.max(0, Number(item.start_ms || 0)),
                role: String(item.audio_role || 'voiceover').toLowerCase(),
                volume: Math.max(0, Math.min(200, Number(item.volume ?? 100))) / 100
            })
        }
    }
    if (!audioClips.length) {
        await fs.rename(videoOnlyPath, finalOutputPath)
        return 0
    }

    const localClips = []
    for (let i = 0; i < Math.min(audioClips.length, 12); i++) {
        const clip = audioClips[i]
        try {
            const resp = await fetch(clip.url, { signal: AbortSignal.timeout(15000) })
            if (!resp.ok) continue
            const buf = Buffer.from(await resp.arrayBuffer())
            if (buf.length < 256) continue
            const filePath = path.join(jobDir, `audio_${i}.mp3`)
            await fs.writeFile(filePath, buf)
            localClips.push({ ...clip, filePath })
        } catch {
            // Skip unreachable audio gracefully
        }
    }

    if (!localClips.length) {
        await fs.rename(videoOnlyPath, finalOutputPath)
        return 0
    }

    const args = ['-y', '-hide_banner', '-loglevel', 'error', '-i', videoOnlyPath]
    for (const c of localClips) {
        args.push('-i', c.filePath)
    }

    const hasVo = localClips.some((c) => c.role !== 'bgm')
    const filterParts = []
    const mixLabels = []
    localClips.forEach((c, idx) => {
        const inputIdx = idx + 1
        // Duck BGM to 24% when voiceover is present
        const gain = (c.role === 'bgm' && hasVo) ? +(c.volume * 0.24).toFixed(3) : +c.volume.toFixed(3)
        const label = `a${idx}`
        filterParts.push(`[${inputIdx}:a]adelay=${c.startMs}|${c.startMs},volume=${gain}[${label}]`)
        mixLabels.push(`[${label}]`)
    })

    const durSec = Math.max(1, durationMs / 1000).toFixed(3)
    filterParts.push(`${mixLabels.join('')}amix=inputs=${mixLabels.length}:duration=longest:normalize=0,atrim=0:${durSec}[aout]`)

    args.push(
        '-filter_complex', filterParts.join(';'),
        '-map', '0:v:0',
        '-map', '[aout]',
        '-c:v', 'copy',
        '-c:a', 'aac',
        '-b:a', '192k',
        '-ar', '48000',
        '-shortest',
        '-movflags', '+faststart',
        finalOutputPath
    )

    await execFileAsync('ffmpeg', args, { timeout: 120000 })
    await fs.rm(videoOnlyPath, { force: true })
    return localClips.length
}

/**
 * Execute full segmented render pipeline and concatenate into `output.mp4`.
 */
export async function renderTimelineToMp4(payload, spec, jobDir) {
    await fs.mkdir(jobDir, { recursive: true })
    const stageHtmlPath = path.join(jobDir, 'stage.html')
    await fs.writeFile(stageHtmlPath, buildDeterministicStageHtml(payload, spec), 'utf8')

    const chromium = await detectPlaywright()
    const rendererBackend = chromium ? 'chromium-frame' : 'ffmpeg-segment'
    const segmentFiles = []

    for (const segment of spec.segments) {
        const segFile = path.join(jobDir, `seg_${String(segment.index).padStart(3, '0')}.mp4`)
        if (chromium) {
            const framesDir = path.join(jobDir, `frames_${segment.index}`)
            await renderSegmentWithChromium(chromium, stageHtmlPath, segment, spec, segFile, framesDir)
            await fs.rm(framesDir, { recursive: true, force: true })
        } else {
            await renderSegmentWithFfmpegFallback(segment, spec, segFile)
        }
        segmentFiles.push(segFile)
    }

    const concatListPath = path.join(jobDir, 'concat_list.txt')
    const concatLines = segmentFiles.map((f) => `file '${f.replace(/'/g, "'\\''")}'`).join('\n')
    await fs.writeFile(concatListPath, concatLines + '\n', 'utf8')

    const videoOnlyPath = path.join(jobDir, 'video_only.mp4')
    const outputPath = path.join(jobDir, 'output.mp4')
    await execFileAsync('ffmpeg', [
        '-y', '-hide_banner', '-loglevel', 'error',
        '-f', 'concat', '-safe', '0',
        '-i', concatListPath,
        '-c', 'copy',
        '-movflags', '+faststart',
        videoOnlyPath
    ], { timeout: 120000 })

    const audioTracksMixed = await mixTimelineAudio(payload, videoOnlyPath, outputPath, jobDir, spec.durationMs)
    const stat = await fs.stat(outputPath)
    return {
        status: 'success',
        renderer_backend: rendererBackend,
        audio_tracks_mixed: audioTracksMixed,
        resolution: spec.res,
        width: spec.width,
        height: spec.height,
        fps: spec.fps,
        duration_ms: spec.durationMs,
        segment_count: spec.segments.length,
        bytes: stat.size,
        stage_html: stageHtmlPath,
        output_file: outputPath
    }
}
