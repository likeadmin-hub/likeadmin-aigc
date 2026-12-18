#!/usr/bin/env python3
"""Run the real launcher only in a disposable directory with fake PHP workers."""
import os,signal,subprocess,tempfile,time,shutil,sys
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
def until(fn,label):
 end=time.monotonic()+8
 while time.monotonic()<end:
  if fn():return
  time.sleep(.05)
 raise AssertionError(label)
with tempfile.TemporaryDirectory(prefix='virtual-unified-') as tmp:
 site=Path(tmp)/'site';(site/'scripts').mkdir(parents=True);(site/'runtime').mkdir();(site/'think').touch()
 shutil.copy(ROOT/'scripts/start-ai-task-worker.sh',site/'scripts')
 shutil.copy(ROOT/'scripts/home-agent-php.sh',site/'scripts')
 fake=Path(tmp)/'php';fake.write_text('''#!/usr/bin/env python3
import os,sys,time,signal
from pathlib import Path
if sys.argv[1]=='-r':sys.exit(0)
if sys.argv[1]=='-d':del sys.argv[1:3]
r=Path(sys.argv[1]).parent/'runtime';cmd=sys.argv[2]
if cmd=='ai:task-worker' and '--ppt-live' in sys.argv: cmd+='/ppt-live'+os.environ['PPT_LIVE_SLOT']
if cmd=='product-video:worker' and '--replication' in sys.argv:cmd+='/replication'
with (r/'started').open('a') as f:f.write(f'{os.getpid()} {cmd}\\n')
if cmd=='power-market:price-sync':sys.exit(0)
if cmd=='virtualpay:maintain':
 if not (r/'failed_once').exists():(r/'failed_once').touch();sys.exit(7)
 (r/'active').write_text(str(os.getpid()))
 while not (r/'finish').exists():time.sleep(.03)
 (r/'finished').touch();sys.exit(0)
def stop(*args):
 signal.signal(signal.SIGTERM,signal.SIG_IGN)
 with (r/'stopped').open('a') as f:f.write(f'{os.getpid()} {cmd}\\n')
 sys.exit(0)
signal.signal(signal.SIGTERM,stop)
while True:
 if os.environ.get('AIGC_PPT_WATCH')=='1' and (r/str(os.getpid())).exists():sys.exit(75)
 time.sleep(.05)
''');fake.chmod(0o755)
 sleeper=Path(tmp)/'sleep';sleeper.write_text('#!/bin/sh\nif [ "$1" = 60 ]; then exec /bin/sleep 0.1; fi\nexec /bin/sleep "$@"\n');sleeper.chmod(0o755)
 env=dict(os.environ,PHP_BIN=str(fake),PATH=tmp+':'+os.environ['PATH'])
 p=subprocess.Popen(['/bin/dash' if '--dash' in sys.argv else '/bin/sh',str(site/'scripts/start-ai-task-worker.sh')],env=env,start_new_session=True,stdout=subprocess.PIPE,stderr=subprocess.PIPE)
 def entries():return (site/'runtime/started').read_text().splitlines() if (site/'runtime/started').exists() else []
 expected={'ai:task-worker','ai:task-worker/ppt-live1','ai:task-worker/ppt-live2','short-drama:episode-worker','short-drama:planning-worker','short-drama:canvas-agent-worker','decoration:agent-worker','brand:worker','home-agent:worker','product-video:worker','product-video:worker/replication','depth-replication:worker','product-detail:worker','copywriting:worker'}
 try:
  until(lambda:(site/'runtime/active').exists(),'unified entry did not recover virtual maintenance after a failed iteration')
  rows=entries();ai=[r for r in rows if not r.endswith(('virtualpay:maintain','power-market:price-sync'))]
  assert {r.split()[1] for r in ai}==expected and len(ai)==len(expected),'existing workers restarted or omitted'
  assert any(r.endswith('power-market:price-sync') for r in rows),'unified entry did not start price sync maintenance'
  assert len([r for r in rows if r.endswith('virtualpay:maintain')])==2,'failed iteration did not retry once'
  time.sleep(.25);assert entries()==rows,'maintenance iterations overlapped'
  if '--ppt-reload' in sys.argv:
   for target in ('home-agent:worker','ai:task-worker','ai:task-worker/ppt-live1','ai:task-worker/ppt-live2'):
    old=next(row.split()[0] for row in ai if row.split()[1]==target)
    (site/'runtime'/old).touch()
    until(lambda:len(entries())>len(rows),'did not reload '+target)
    updated=entries()
    assert updated[:-1]==rows and updated[-1].split()[1]==target,'unexpected group reload'
    rows=updated
  if '--group' in sys.argv:os.killpg(p.pid,signal.SIGTERM)
  else:p.send_signal(signal.SIGTERM)
  time.sleep(.3)
  assert p.poll() is None,'launcher did not wait for active maintenance to drain'
  assert not (site/'runtime/finished').exists(),'maintenance was not active at shutdown'
  if '--repeat-signal' in sys.argv:
   p.send_signal(signal.SIGTERM)
   time.sleep(.2)
   assert p.poll() is None,'repeated stop killed launcher before children drained'
  (site/'runtime/finish').touch();out,err=p.communicate(timeout=8)
  assert p.returncode==143,(p.returncode,out,err)
  assert not (site/'runtime/ai_task_worker.pid').exists(),'stopped launcher left its PID file behind'
  assert (site/'runtime/finished').exists(),'active maintenance was killed before completion'
  assert entries()==rows,('shutdown started another iteration', rows,entries())
  until(lambda:(site/'runtime/stopped').exists(),'workers did not stop')
  assert len((site/'runtime/stopped').read_text().splitlines())==len(expected),'existing shutdown contract changed'
 finally:
  (site/'runtime/finish').touch()
  if p.poll() is None:
   os.killpg(p.pid,signal.SIGTERM);p.communicate(timeout=8)
  if (site/'runtime/active').exists():
   until(lambda:(site/'runtime/finished').exists(),'fixture maintenance did not finish during teardown')
print('PASS unified virtual maintenance startup/retry/non-overlap/graceful drain and all queue workers unchanged')
