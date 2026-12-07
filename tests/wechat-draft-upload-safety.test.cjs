const { test } = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const os = require('node:os')
const path = require('node:path')
const { spawnSync } = require('node:child_process')

const root = path.resolve(__dirname, '..')
const service = fs.readFileSync(path.join(root, 'app/common/service/wechat/OpenPlatformService.php'), 'utf8')
const controller = fs.readFileSync(path.join(root, 'app/platformapi/controller/OpenPlatformController.php'), 'utf8')
function php(code) {
  // Process fixtures need putenv/proc_open; only this isolated CLI invocation is changed.
  const r = spawnSync('docker', ['exec', '-i', process.env.WECHAT_TEST_PHP_CONTAINER || 'bt', '/www/server/php/82/bin/php', '-d', 'disable_functions='], { input: code, encoding: 'utf8', timeout: 10000 })
  assert.equal(r.status, 0, r.stderr || r.stdout)
  return r.stdout
}

test('isolated upload projects exclude the signed artifact inventory without altering the source', () => {
  const result = php(service + `
    $class = \\app\\common\\service\\wechat\\OpenPlatformService::class;
    $copy = new \\ReflectionMethod($class, 'copyTree');
    $remove = new \\ReflectionMethod($class, 'removeTree');
    $root = sys_get_temp_dir() . '/wechat-project-fixture-' . bin2hex(random_bytes(8));
    mkdir($root . '/source/pages', 0700, true);
    mkdir($root . '/upload', 0700, true);
    $meta = str_repeat('a', 224136);
    file_put_contents($root . '/source/.artifact.meta.json', $meta);
    file_put_contents($root . '/source/pages/index.js', 'Page({})');
    try {
      $copy->invoke(null, $root . '/source', $root . '/upload');
      echo json_encode([
        'inventoryCopied' => is_file($root . '/upload/.artifact.meta.json'),
        'sourceVerified' => file_get_contents($root . '/source/.artifact.meta.json') === $meta,
        'page' => file_get_contents($root . '/upload/pages/index.js'),
      ]);
    } finally {
      $remove->invoke(null, $root);
    }
  `);
  assert.deepEqual(JSON.parse(result), { inventoryCopied: false, sourceVerified: true, page: 'Page({})' });
});

function generatedRun(mode) {
  const work = fs.mkdtempSync(path.join(os.tmpdir(), 'wechat-ci-safety-'))
  const marker = work + '.upload-called'
  const modules = path.join(work, 'node_modules/miniprogram-ci')
  fs.mkdirSync(path.join(modules, 'config'), { recursive: true })
  fs.writeFileSync(path.join(modules, 'config/config.js'), 'exports.DefaultProjectAttr = { fallback: true };')
  fs.writeFileSync(path.join(modules, 'index.js'), `
    const fs = require('fs');
    exports.Project = class { constructor(options) {
      if (!options.ignores.includes('.artifact.meta.json') || !options.ignores.includes('node_modules/**/*')) {
        throw new Error('upload must exclude server-only artifact metadata and dependencies');
      }
    } async attr() {
      if (process.env.CI_TEST_MODE === 'auth-fail') {
        console.error('get project attr fail errCode: -1, errMsg: access_token missing');
        return require('./config/config').DefaultProjectAttr;
      }
      return { verified: true };
    }};
    exports.upload = async options => {
      fs.writeFileSync(process.env.CI_TEST_MARKER, 'called');
      if (process.env.CI_TEST_MODE === 'success' && options.threads !== 1) throw new Error('unsafe compiler concurrency');
      if (process.env.CI_TEST_MODE === 'success') {
        if (!options.setting?.useProjectConfig || !options.setting?.es6 || !options.setting?.es7 || !options.setting?.minify || options.setting?.minifyWXSS !== false) {
          throw new Error('upload must compile modern JavaScript and preserve pre-minified WXSS');
        }
      }
      if (process.env.CI_TEST_MODE === 'upload-fail') {
        setInterval(() => {}, 1000);
        throw Object.assign(new Error('provider rejected upload'), {errCode: 41001});
      }
      return { subPackageInfo: [] };
    };
  `)
  const args = [work, path.join(work, 'project'), path.join(work, 'private.key'), 'wx0000000000000000', '1.0.412', 'safety test']
  const encoded = Buffer.from(JSON.stringify(args)).toString('base64')
  const script = php(service + `\n$m = new \\ReflectionMethod(\\app\\common\\service\\wechat\\OpenPlatformService::class, 'manualUploadScript'); $m->setAccessible(true); echo $m->invokeArgs(null,json_decode(base64_decode('${encoded}'),true));`)
  const scriptPath = path.join(work, 'upload.mjs')
  fs.writeFileSync(scriptPath, script)
  const r = spawnSync(process.execPath, [scriptPath], {
    encoding: 'utf8', timeout: 4000,
    env: { ...process.env, CI_TEST_MODE: mode, CI_TEST_MARKER: marker }
  })
  const called = fs.existsSync(marker)
  const cleaned = !fs.existsSync(work)
  fs.rmSync(work, { recursive: true, force: true }); fs.rmSync(marker, { force: true })
  return { ...r, called, cleaned }
}

test('rejected CI authentication prevents compilation and removes temporary credentials', () => {
  const r = generatedRun('auth-fail')
  assert.equal(r.called, false, 'authentication failure must not start the compiler')
  assert.equal(r.status, 1, r.stderr)
  assert.equal(r.cleaned, true)
  assert.match(r.stderr, /WECHAT_UPLOAD_ERROR:/)
})
test('valid upload uses one compiler worker and emits provider confirmation', () => {
  const r = generatedRun('success')
  assert.equal(r.status, 0, r.stderr)
  assert.equal(r.called, true)
  assert.match(r.stdout, /微信小程序代码上传成功/)
  assert.equal(r.cleaned, true)
})
test('provider rejection exits promptly even when the SDK leaves handles open', () => {
  const r = generatedRun('upload-fail')
  assert.equal(r.status, 1, r.stderr)
  assert.match(r.stderr, /provider rejected upload/)
  assert.equal(r.cleaned, true)
})

test('Chinese provider diagnostics stay intact and JSON serializable', () => {
  const code = service + `\n$m = new \\ReflectionMethod(\\app\\common\\service\\wechat\\OpenPlatformService::class, 'manualUploadFailure');
    $m->setAccessible(true);
    $result = $m->invoke(null, "progress\\n微信小程序代码上传失败：小程序入口语法错误", 'npm install -g miniprogram-ci');
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);`;
  const result = JSON.parse(php(code));
  assert.equal(result.success, false);
  assert.equal(result.error_summary, '小程序入口语法错误');
  assert.match(result.output, /小程序入口语法错误/);
})

function controllerResult(result) {
  const encoded = Buffer.from(JSON.stringify(result)).toString('base64')
  const stubs = `<?php
  namespace app\\common\\service\\wechat { class OpenPlatformService {
    static function runIdempotent($a,$b,$c,$callback){return $callback();}
    static function uploadDraftForArtifact($id,$data){return json_decode(base64_decode('${encoded}'),true);}
  }}
  namespace app\\platformapi\\controller {
    class BaseAdminController { public $request; function __construct(){ $this->request=new FakeRequest(); }
      protected function data($r){return ['ok'=>true,'data'=>$r];}
      protected function fail($m,$d=[]){return ['ok'=>false,'message'=>$m];}
    }
    class FakeRequest { function header($a,$b){return $b;} function post(){return ['artifact_id'=>1];} }
  }
  namespace { eval(base64_decode('${Buffer.from(controller).toString('base64')}')); echo json_encode((new \\app\\platformapi\\controller\\OpenPlatformController())->uploadDraft()); }
  `
  return JSON.parse(php(stubs.replace("eval(base64_decode(", "eval('?>'.base64_decode(")))
}
test('failed upload is returned to the browser as an error', () => {
  const r = controllerResult({upload_status:'failed',error_message:'access_token missing'})
  assert.equal(r.ok, false)
  assert.match(r.message, /access_token missing/)
})
test('confirmed successful draft remains a successful response', () => {
  const r = controllerResult({upload_status:'success',draft_id:0})
  assert.equal(r.ok, true)
  assert.equal(r.data.draft_id, 0)
})

test('accepted upload without a verified WeChat draft is not reported as successful', () => {
  const r = controllerResult({upload_status:'uploaded_unconfirmed',error_message:'refresh draft list'})
  assert.equal(r.ok, false)
  assert.match(r.message, /refresh draft list/)
})

test('exited uploader cannot leave descendant processes holding output pipes open', () => {
  const code = `<?php
    function root_path(){return sys_get_temp_dir().'/wechat-test-nonexistent/';} function config($key,$default=null) { return $key === 'wechat_ci.process_group' ? true : $default; }
    eval('?>'.base64_decode('${Buffer.from(service).toString('base64')}'));
    $dir=sys_get_temp_dir().'/wechat-tree-'.bin2hex(random_bytes(6));
    mkdir($dir);mkdir($dir.'/node_modules');mkdir($dir.'/node_modules/miniprogram-ci');
    file_put_contents($dir.'/node',"#!/bin/sh\\nexec setsid sh -c '(sleep 30)& echo provider-rejected >&2; exit 1'\\n");
    chmod($dir.'/node',0700);
    putenv('WECHAT_UPLOAD_NODE='.$dir.'/node');putenv('NODE_PATH='.$dir.'/node_modules');
    pcntl_async_signals(true);pcntl_signal(SIGALRM,function(){exit(82);});pcntl_alarm(3);
    $m=new ReflectionMethod(app\\common\\service\\wechat\\OpenPlatformService::class,'executeManualUpload');$m->setAccessible(true);
    $result=$m->invoke(null,$dir,$dir.'/unused.mjs','npm');
    pcntl_alarm(0);echo json_encode(['success'=>$result['success'],'output'=>$result['output']]);
    unlink($dir.'/node');rmdir($dir.'/node_modules/miniprogram-ci');rmdir($dir.'/node_modules');rmdir($dir);
  `
  const r = JSON.parse(php(code))
  assert.equal(r.success, false)
  assert.match(r.output, /provider-rejected/)
})
