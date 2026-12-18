#!/usr/bin/env python3
"""Verify power-market:price-sync supervision inside start-ai-task-worker.sh in an isolated directory."""
import os
import shutil
import signal
import subprocess
import sys
import tempfile
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
EXPECTED = {
    'ai:task-worker',
    'ai:task-worker/ppt-live1',
    'ai:task-worker/ppt-live2',
    'short-drama:episode-worker',
    'short-drama:planning-worker',
    'short-drama:canvas-agent-worker',
    'decoration:agent-worker',
    'brand:worker',
    'home-agent:worker',
    'product-video:worker',
    'product-video:worker/replication',
    'depth-replication:worker',
    'product-detail:worker',
    'copywriting:worker',
}


def until(fn, label):
    end = time.monotonic() + 8
    while time.monotonic() < end:
        if fn():
            return
        time.sleep(0.05)
    raise AssertionError(label)


with tempfile.TemporaryDirectory(prefix='price-sync-unified-') as tmp:
    site = Path(tmp) / 'site'
    (site / 'scripts').mkdir(parents=True)
    (site / 'runtime').mkdir()
    (site / 'think').touch()
    shutil.copy(ROOT / 'scripts/start-ai-task-worker.sh', site / 'scripts')
    shutil.copy(ROOT / 'scripts/home-agent-php.sh', site / 'scripts')

    fake = Path(tmp) / 'php'
    fake.write_text('''#!/usr/bin/env python3
import os, signal, sys, time
from pathlib import Path
if sys.argv[1] == '-r':
    sys.exit(0)
if sys.argv[1] == '-d':
    del sys.argv[1:3]
r = Path(sys.argv[1]).parent / 'runtime'
cmd = sys.argv[2]
if cmd == 'ai:task-worker' and '--ppt-live' in sys.argv:
    cmd += '/ppt-live' + os.environ['PPT_LIVE_SLOT']
if cmd == 'product-video:worker' and '--replication' in sys.argv:
    cmd += '/replication'
with (r / 'started').open('a') as f:
    f.write(f'{os.getpid()} {cmd}\\n')
if cmd == 'virtualpay:maintain':
    sys.exit(0)
if cmd == 'power-market:price-sync':
    if not (r / 'price_failed_once').exists():
        (r / 'price_failed_once').touch()
        sys.exit(7)
    (r / 'price_active').write_text(str(os.getpid()))
    while not (r / 'price_finish').exists():
        time.sleep(0.03)
    (r / 'price_finished').touch()
    sys.exit(0)
def stop(*args):
    signal.signal(signal.SIGTERM, signal.SIG_IGN)
    with (r / 'stopped').open('a') as f:
        f.write(f'{os.getpid()} {cmd}\\n')
    sys.exit(0)
signal.signal(signal.SIGTERM, stop)
while True:
    time.sleep(0.05)
''')
    fake.chmod(0o755)

    sleeper = Path(tmp) / 'sleep'
    sleeper.write_text(
        '#!/bin/sh\nif [ "$1" = 3600 ] || [ "$1" = 60 ]; then exec /bin/sleep 0.1; fi\nexec /bin/sleep "$@"\n'
    )
    sleeper.chmod(0o755)

    env = dict(os.environ, PHP_BIN=str(fake), PATH=tmp + ':' + os.environ['PATH'])
    shell = '/bin/dash' if '--dash' in sys.argv else '/bin/sh'
    p = subprocess.Popen(
        [shell, str(site / 'scripts/start-ai-task-worker.sh')],
        env=env,
        start_new_session=True,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
    )

    def entries():
        f = site / 'runtime/started'
        return f.read_text().splitlines() if f.exists() else []

    try:
        until(
            lambda: (site / 'runtime/price_active').exists(),
            'unified entry did not retry power-market:price-sync after a failed iteration',
        )
        rows = entries()
        ai = [r for r in rows if not r.endswith(('virtualpay:maintain', 'power-market:price-sync'))]
        assert {r.split()[1] for r in ai} == EXPECTED and len(ai) == len(EXPECTED), (
            'price-sync failure restarted or omitted core AI workers',
            ai,
        )
        price_runs = [r for r in rows if r.endswith('power-market:price-sync')]
        assert len(price_runs) == 2, ('failed price-sync did not retry once', price_runs)
        time.sleep(0.25)
        price_runs_after = [r for r in entries() if r.endswith('power-market:price-sync')]
        assert price_runs_after == price_runs, ('price-sync iterations overlapped', price_runs, price_runs_after)

        if '--group' in sys.argv:
            os.killpg(p.pid, signal.SIGTERM)
        else:
            p.send_signal(signal.SIGTERM)

        time.sleep(0.3)
        assert p.poll() is None, 'launcher did not wait for active power-market:price-sync to drain'
        assert not (site / 'runtime/price_finished').exists(), 'price-sync was not active at shutdown'

        (site / 'runtime/price_finish').touch()
        out, err = p.communicate(timeout=8)
        assert p.returncode == 143, (p.returncode, out, err)
        assert not (site / 'runtime/ai_task_worker.pid').exists(), 'stopped launcher left its PID file behind'
        assert (site / 'runtime/price_finished').exists(), 'active price-sync was killed before durable completion'
        final_price_runs = [r for r in entries() if r.endswith('power-market:price-sync')]
        assert final_price_runs == price_runs, ('shutdown started another price-sync iteration', price_runs, final_price_runs)
        until(lambda: (site / 'runtime/stopped').exists(), 'core workers did not stop')
        assert len((site / 'runtime/stopped').read_text().splitlines()) == len(EXPECTED), 'core shutdown contract changed'
    finally:
        (site / 'runtime/price_finish').touch()
        if p.poll() is None:
            os.killpg(p.pid, signal.SIGTERM)
            p.communicate(timeout=8)
        if (site / 'runtime/price_active').exists():
            until(lambda: (site / 'runtime/price_finished').exists(), 'fixture price-sync did not finish during teardown')

print('PASS unified power-market:price-sync startup/retry/non-overlap/graceful drain and core worker isolation')
