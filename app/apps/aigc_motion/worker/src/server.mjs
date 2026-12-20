/**
 * Isolated HyperFrames + FFmpeg Render Worker for aigc_motion V1.
 *
 * Security invariants:
 * - Allowlisted actions ONLY (no arbitrary shell execution).
 * - All media paths must stay strictly inside WORK_ROOT (no path traversal / SSRF).
 * - Supports 1080P / 2K / 4K across 16:9 / 9:16 / 1:1, max duration 300,000 ms (5 min).
 * - Uses child_process.execFile (argument arrays, never shell interpolation).
 */
import http from 'node:http'
import { createReadStream } from 'node:fs'
import fs from 'node:fs/promises'
import path from 'node:path'
import { execFile } from 'node:child_process'
import { promisify } from 'node:util'
import { renderTimelineToMp4 } from './renderer.mjs'

const execFileAsync = promisify(execFile)

const PORT = Number(process.env.PORT || 4190)
const WORK_ROOT = path.resolve(process.env.WORK_ROOT || '/work')
const TEMPLATES_ROOT = path.resolve(
    process.env.TEMPLATES_ROOT || path.resolve(path.dirname(new URL(import.meta.url).pathname), '../../../../../public/aigc_motion_templates')
)
const WORKER_TOKEN = process.env.WORKER_TOKEN || ''
const MAX_DURATION_MS = Math.min(300000, Number(process.env.MAX_DURATION_MS || 300000))
const ALLOWED_RESOLUTIONS = new Set(['1080p', '2k', '4k'])

function resolveSafeWorkPath(relativePath) {
    if (typeof relativePath !== 'string' || relativePath.trim() === '') {
        throw new Error('media path is required')
    }
    const candidate = path.resolve(WORK_ROOT, relativePath)
    if (!candidate.startsWith(WORK_ROOT + path.sep) && candidate !== WORK_ROOT) {
        throw new Error('path escapes WORK_ROOT boundary')
    }
    return candidate
}

function validateRenderPayload(payload) {
    const out = payload?.output || {}
    const res = String(out.resolution || '1080p').toLowerCase()
    if (!ALLOWED_RESOLUTIONS.has(res)) {
        throw new Error(`unsupported resolution: ${res}`)
    }
    const durationMs = Number(out.duration_ms || 0)
    if (!Number.isFinite(durationMs) || durationMs <= 0 || durationMs > MAX_DURATION_MS) {
        throw new Error(`duration_ms must be between 1 and ${MAX_DURATION_MS}`)
    }
    const width = Number(out.width || 0)
    const height = Number(out.height || 0)
    if (width < 480 || height < 480 || width > 3840 || height > 3840) {
        throw new Error(`invalid output dimensions: ${width}x${height}`)
    }
    const segments = Array.isArray(payload?.segments) ? payload.segments : []
    if (segments.length === 0) {
        throw new Error('segments array is required')
    }
    return { res, durationMs, width, height, fps: Number(out.fps || 30), crf: Number(out.crf || 20), segments }
}

async function handleProbeMedia(body) {
    const file = resolveSafeWorkPath(body.path)
    const { stdout } = await execFileAsync('ffprobe', [
        '-v', 'error',
        '-print_format', 'json',
        '-show_format',
        '-show_streams',
        file
    ], { timeout: 30000 })
    return JSON.parse(stdout)
}

async function handleDetectSilence(body) {
    const file = resolveSafeWorkPath(body.path)
    const noiseDb = Number(body.noise_db ?? -32)
    const minDuration = Math.max(0.1, Math.min(5, Number(body.min_duration_sec ?? 0.35)))
    const { stderr } = await execFileAsync('ffmpeg', [
        '-hide_banner',
        '-i', file,
        '-af', `silencedetect=noise=${noiseDb}dB:d=${minDuration}`,
        '-f', 'null',
        '-'
    ], { timeout: 60000 })

    const silences = []
    let start = null
    for (const line of stderr.split('\n')) {
        const sMatch = line.match(/silence_start:\s*([0-9.]+)/)
        if (sMatch) start = Number(sMatch[1])
        const eMatch = line.match(/silence_end:\s*([0-9.]+)\s*\|\s*silence_duration:\s*([0-9.]+)/)
        if (eMatch && start !== null) {
            silences.push({ start_sec: start, end_sec: Number(eMatch[1]), duration_sec: Number(eMatch[2]) })
            start = null
        }
    }
    return { silences }
}

async function handleExtractFrames(body) {
    const file = resolveSafeWorkPath(body.path)
    const outDir = resolveSafeWorkPath(body.output_dir || `frames/${Date.now()}`)
    const timestamps = Array.isArray(body.timestamps_ms) ? body.timestamps_ms.slice(0, 20) : [500]
    await fs.mkdir(outDir, { recursive: true })

    const outputs = []
    for (let i = 0; i < timestamps.length; i++) {
        const sec = Math.max(0, Number(timestamps[i]) / 1000).toFixed(3)
        const outFile = path.join(outDir, `frame_${String(i).padStart(2, '0')}.jpg`)
        await execFileAsync('ffmpeg', [
            '-y', '-hide_banner', '-loglevel', 'error',
            '-ss', sec,
            '-i', file,
            '-frames:v', '1',
            '-q:v', '3',
            outFile
        ], { timeout: 30000 })
        outputs.push(path.relative(WORK_ROOT, outFile))
    }
    return { frames: outputs }
}

function handleValidateMotionHtml(body) {
    const html = String(body.html || '')
    if (!html.trim()) throw new Error('html content is empty')
    if (Buffer.byteLength(html, 'utf8') > 512 * 1024) throw new Error('html exceeds 512 KB limit')

    const warnings = []
    if (/fetch\s*\(|XMLHttpRequest|WebSocket/i.test(html)) {
        warnings.push('detected network API call inside motion HTML (blocked in sandbox)')
    }
    if (/setTimeout\s*\(|setInterval\s*\(/i.test(html)) {
        warnings.push('avoid setTimeout/setInterval; use deterministic timeline seek(t)')
    }
    return {
        valid: warnings.length === 0,
        warnings,
        bytes: Buffer.byteLength(html, 'utf8')
    }
}

async function handleRenderTimeline(body) {
    const spec = validateRenderPayload(body.payload)
    const jobDir = resolveSafeWorkPath(body.output_dir || `jobs/${Date.now()}`)
    await fs.mkdir(jobDir, { recursive: true })

    const manifestPath = path.join(jobDir, 'manifest.json')
    await fs.writeFile(manifestPath, JSON.stringify({
        engine: 'hyperframes-gsap',
        spec,
        created_at: new Date().toISOString()
    }, null, 2))

    const rendered = await renderTimelineToMp4(body.payload, spec, jobDir)
    return {
        ...rendered,
        manifest: path.relative(WORK_ROOT, manifestPath),
        output_file: path.relative(WORK_ROOT, rendered.output_file),
        stage_html: path.relative(WORK_ROOT, rendered.stage_html)
    }
}

function sendJson(res, status, data) {
    res.writeHead(status, { 'Content-Type': 'application/json; charset=utf-8' })
    res.end(JSON.stringify(data))
}

function readJsonBody(req) {
    return new Promise((resolve, reject) => {
        let total = 0
        const chunks = []
        req.on('data', (chunk) => {
            total += chunk.length
            if (total > 2 * 1024 * 1024) {
                reject(new Error('request body exceeds 2 MB'))
                req.destroy()
                return
            }
            chunks.push(chunk)
        })
        req.on('end', () => {
            try {
                const raw = Buffer.concat(chunks).toString('utf8').trim()
                resolve(raw ? JSON.parse(raw) : {})
            } catch {
                reject(new Error('invalid JSON body'))
            }
        })
        req.on('error', reject)
    })
}

const MIME_TYPES = {
    '.html': 'text/html; charset=utf-8',
    '.js': 'application/javascript; charset=utf-8',
    '.css': 'text/css; charset=utf-8',
    '.json': 'application/json; charset=utf-8',
    '.svg': 'image/svg+xml',
    '.png': 'image/png',
    '.jpg': 'image/jpeg',
    '.jpeg': 'image/jpeg',
    '.webp': 'image/webp',
    '.woff2': 'font/woff2',
    '.mp4': 'video/mp4',
    '.mp3': 'audio/mpeg'
}

async function serveStaticFile(res, rootDir, relPath) {
    const cleanRel = decodeURIComponent(relPath.split('?')[0]).replace(/^\/+/, '')
    const full = path.resolve(rootDir, cleanRel)
    if (!full.startsWith(rootDir + path.sep) && full !== rootDir) {
        res.writeHead(403)
        res.end('forbidden')
        return
    }
    try {
        const stat = await fs.stat(full)
        if (!stat.isFile()) {
            res.writeHead(404)
            res.end('not found')
            return
        }
        const ext = path.extname(full).toLowerCase()
        res.writeHead(200, {
            'Content-Type': MIME_TYPES[ext] || 'application/octet-stream',
            'Content-Length': String(stat.size)
        })
        createReadStream(full).pipe(res)
    } catch {
        res.writeHead(404)
        res.end('not found')
    }
}

const server = http.createServer(async (req, res) => {
    try {
        if (req.method === 'GET' && req.url === '/health') {
            return sendJson(res, 200, { ok: true, engine: 'hyperframes-gsap', max_duration_ms: MAX_DURATION_MS })
        }
        if (req.method === 'GET' && req.url?.startsWith('/aigc_motion_templates/')) {
            return await serveStaticFile(res, TEMPLATES_ROOT, req.url.slice('/aigc_motion_templates/'.length))
        }
        if (req.method === 'GET' && req.url?.startsWith('/work/')) {
            return await serveStaticFile(res, WORK_ROOT, req.url.slice('/work/'.length))
        }
        if (req.method !== 'POST' || req.url !== '/task') {
            return sendJson(res, 404, { ok: false, error: 'not found' })
        }
        if (WORKER_TOKEN && req.headers['x-worker-token'] !== WORKER_TOKEN) {
            return sendJson(res, 401, { ok: false, error: 'unauthorized' })
        }
        const body = await readJsonBody(req)
        const action = String(body.action || '')

        let result
        switch (action) {
            case 'probe_media':
                result = await handleProbeMedia(body)
                break
            case 'detect_silence':
                result = await handleDetectSilence(body)
                break
            case 'extract_frames':
                result = await handleExtractFrames(body)
                break
            case 'validate_motion_html':
                result = handleValidateMotionHtml(body)
                break
            case 'render_timeline':
                result = await handleRenderTimeline(body)
                break
            default:
                return sendJson(res, 400, { ok: false, error: `unsupported action: ${action}` })
        }
        return sendJson(res, 200, { ok: true, action, data: result })
    } catch (err) {
        return sendJson(res, 400, { ok: false, error: err instanceof Error ? err.message : 'worker error' })
    }
})

server.listen(PORT, '0.0.0.0', () => {
    console.log(`[aigc-motion-worker] listening on :${PORT} (work_root=${WORK_ROOT}, max_ms=${MAX_DURATION_MS})`)
})
