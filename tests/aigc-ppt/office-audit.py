#!/usr/bin/env python3
"""Offline check of trusted pilot exports with a local Office renderer.

This is a collision screen, not approval of design or factual accuracy.
Run only on the known local test packages produced by the pilot.
"""
import argparse
import hashlib
import json
import subprocess
import tempfile
from pathlib import Path


def collisions(glyphs, width, height):
    """Conservative intersection of visible glyphs, independent of the source layout."""
    chars = sorted((c for c in glyphs if c['text'].strip() and c.get('upright')),
                   key=lambda c: c['x0'])
    outer = overlap = 0
    for i, g in enumerate(chars):
        if (g['x0'] < -0.8 or g['top'] < -0.8 or
                g['x1'] > width + 0.8 or g['bottom'] > height + 0.8):
            outer += 1
        for j in range(i + 1, len(chars)):
            h = chars[j]
            if h['x0'] >= g['x1']:
                break
            # Exclude minor kerning, punctuation and font ascent differences.
            smaller = min(g['width'], h['width'])
            if smaller < 2.5 or min(g['x1'], h['x1']) - h['x0'] < 0.38 * smaller:
                continue
            y = min(g['bottom'], h['bottom']) - max(g['top'], h['top'])
            if y >= 0.42 * min(g['height'], h['height']):
                overlap += 1
    return dict(text=len(chars), overlap=overlap, outside=outer)


def audit(source, command):
    import pdfplumber
    ppt = source / 'before.pptx'
    meta = json.loads((source / 'reopen.json').read_text(encoding='utf-8'))
    digest = hashlib.sha256(ppt.read_bytes()).hexdigest()
    if meta['sha256'] != digest or meta['reopened_office'] is not True:
        raise ValueError('package differs from the round-trip record')
    pages = []
    with tempfile.TemporaryDirectory() as work:
        profile = (Path(work) / 'profile').as_uri()
        args = [command, '-env:UserInstallation=' + profile, '--headless', '--convert-to',
                'pdf', '--outdir', work, str(ppt.resolve())]
        subprocess.run(args, timeout=150, check=True, capture_output=True)
        path = Path(work) / 'before.pdf'
        rendered = hashlib.sha256(path.read_bytes()).hexdigest()
        with pdfplumber.open(path) as doc:
            if len(doc.pages) != meta['slides'] or not doc.pages:
                raise ValueError('office did not reopen every page')
            for i, page in enumerate(doc.pages, 1):
                pages.append(dict(page=i, **collisions(page.chars, page.width, page.height)))
    if hashlib.sha256(ppt.read_bytes()).hexdigest() != digest:
        raise ValueError('package changed during rendering')
    warnings = [p['page'] for p in pages if p['overlap'] or p['outside'] or not p['text']]
    return dict(sha256=digest, pdf_sha256=rendered, revision=meta['revision'],
                slides=len(pages), flags=warnings, pages=pages)


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('directory', type=Path)
    parser.add_argument('--office', default='soffice')
    args = parser.parse_args()
    result = audit(args.directory, args.office)
    print(json.dumps(result))
    raise SystemExit(1 if result['flags'] else 0)
