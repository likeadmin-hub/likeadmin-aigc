#!/usr/bin/env python3
"""Build two offline review packets. Only the coordinator gets the binding key."""
import argparse
import base64
import hashlib
import json
import re
import secrets
from pathlib import Path

AXES = ["信息层级", "叙事推进", "图文适配", "全稿一致性", "可读性"]


def validate(condition, message):
    if not condition:
        raise ValueError(message)


def read(path):
    return json.loads(Path(path).read_text(encoding="utf-8"))


def write(path, result):
    with path.open("x", encoding="utf-8") as f:
        json.dump(result, f, ensure_ascii=False, indent=2)
        f.write("\n")


def prepare(manifest, directory):
    sources = read(manifest)
    validate(isinstance(sources, list) and len(sources) == 8, "expected eight decks")
    data, private, seen = [], {}, set()
    for src in sources:
        name = src["name"]
        validate(re.fullmatch(r"[a-z0-9_-]{1,48}", name), "invalid sample id")
        path = (Path(manifest).parent / src["directory"]).resolve()
        meta = read(path / "reopen.json")
        digest = hashlib.sha256((path / "before.pptx").read_bytes()).hexdigest()
        validate(digest == meta["sha256"] and digest not in seen and name not in seen, "duplicate or changed package")
        validate(meta["revision"] == src["revision"] and meta["reopened_office"] is True, "unverified export")
        seen.update((name, digest))
        pages = meta["slides"]
        validate(type(pages) is int and 1 <= pages <= 50, "invalid page count")
        images = []
        for index in range(1, pages + 1):
            file = path / ("preview-" + str(index).zfill(len(str(pages))) + ".png")
            raw = file.read_bytes()
            validate(raw.startswith(b"\x89PNG\r\n\x1a\n"), "not a page preview")
            images.append(base64.b64encode(raw).decode("ascii"))
        binding = secrets.token_hex(10)
        private[binding] = dict(name=name, sha256=digest, revision=meta["revision"], pages=pages,
                                previews=hashlib.sha256("".join(images).encode()).hexdigest())
        axes = AXES.copy()
        if meta["images"] == 0:
            axes[2] = "留白与信息密度"
        data.append(dict(binding=binding, images=images, axes=axes))
    dest = Path(directory)
    dest.mkdir(parents=True, exist_ok=False)
    keys = {}
    for arm in "AB":
        nonce = secrets.token_hex(12)
        keys[arm] = nonce
        secrets.SystemRandom().shuffle(data)
        spec = {"packet": nonce, "decks": data}
        (dest / ("review-" + arm + ".html")).write_text(
            FORM.replace("@@SPEC@@", json.dumps(spec, ensure_ascii=False)), encoding="utf-8")
    write(dest / "private-key.json", dict(samples=private, packets=keys))


def score(key, reviews):
    validate(len(reviews) == 2, "two reviews required")
    validate(len(key["samples"]) == 8 and set(key["packets"]) == {"A", "B"}, "invalid binding key")
    validate(len({r["packet"] for r in reviews}) == 2 and
             {r["packet"] for r in reviews} == set(key["packets"].values()), "wrong or repeated packet")
    ids = [r["reviewer"].strip().casefold() for r in reviews]
    validate(all(ids) and len(set(ids)) == 2, "two distinct reviewer aliases required")
    for review in reviews:
        validate(set(review["ratings"]) == set(key["samples"]), "missing or unrelated sample")
    results = {}
    for binding, meta in key["samples"].items():
        columns = [r["ratings"][binding] for r in reviews]
        for column in columns:
            validate(len(column) == 5, "five axes required")
            for item in column:
                validate(type(item["score"]) is int and 1 <= item["score"] <= 5 and
                         type(item["page"]) is int and 1 <= item["page"] <= meta["pages"] and
                         isinstance(item["note"], str) and item["note"].strip(), "score, page and reason required")
        pairs = list(zip(*columns))
        means = [(a["score"] + b["score"]) / 2 for a, b in pairs]
        disputes = [i + 1 for i, (a, b) in enumerate(pairs) if abs(a["score"] - b["score"]) >= 2]
        overall = sum(means) / 5
        decision = "review" if disputes else ("pass" if min(means) >= 3 and overall >= 4 else "fail")
        results[meta["name"]] = dict(revision=meta["revision"], digest=meta["sha256"], decision=decision,
                                     differences=disputes, means=means, overall=overall)
    return {"visual_only": True, "decks": results,
            "passed": len(results) == 8 and all(v["decision"] == "pass" for v in results.values())}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    actions = parser.add_subparsers(dest="action", required=True)
    prepare_cmd = actions.add_parser("prepare")
    prepare_cmd.add_argument("manifest")
    prepare_cmd.add_argument("new_directory")
    review_cmd = actions.add_parser("score")
    review_cmd.add_argument("key")
    review_cmd.add_argument("reviews", nargs=2)
    args = parser.parse_args()
    if args.action == "prepare":
        prepare(args.manifest, args.new_directory)
    else:
        result = score(read(args.key), [read(p) for p in args.reviews])
        print(json.dumps(result, ensure_ascii=False, indent=2))
        return 0 if result["passed"] else 1
    return 0


FORM = r"""<!doctype html>
<html lang="zh-CN"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data:; script-src 'unsafe-inline'; style-src 'unsafe-inline'">
<title>演示文稿 · 独立评审</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f4f5f3;color:#1c2928;font:15px/1.6 system-ui,sans-serif}
header{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:16px 3vw;background:#15392f;color:white}
h1{font-size:20px;font-weight:600;margin:0}button,input,select,textarea{border:1px solid #c8d4cd;border-radius:8px;font:inherit;padding:7px 10px;background:white;color:inherit}
button{cursor:pointer}button:hover{border-color:#28705c}button:focus-visible{outline:3px solid #b18a36}button:disabled{opacity:.4}
header input{color:#162821;width:135px}header button{border:none;color:#172f29;background:#c9ebd2}
main{display:grid;grid-template-columns:minmax(0,1fr) minmax(300px,375px);gap:22px;padding:22px 3vw}
nav{display:flex;align-items:center;gap:8px;flex-wrap:wrap}nav button.active{background:#1b5343;color:white}
img{display:block;width:100%;aspect-ratio:16/9;object-fit:contain;background:white;border:1px solid #e3e6e4}
article{margin-top:18px}small{color:#536461}aside{position:sticky;top:15px;max-height:calc(100vh - 36px);overflow:auto;background:#fff;border-radius:14px;padding:16px}
label{font-weight:600}aside div{border-top:1px solid #e6e8e6;margin:11px 0;padding-top:10px}
aside input{width:84px}aside select{width:78px}textarea{display:block;width:100%;min-height:50px;margin-top:6px;resize:vertical}
aside small{display:block}output{display:block;font-size:14px}
@media(max-width:850px){main{grid-template-columns:auto}aside{position:static;max-height:none}}
</style>
<header><h1>演示文稿独立评审</h1><label>评审代号 <input id="alias" maxlength="32" required></label><output id="status" aria-live="polite"></output><button id="save">导出评分</button></header>
<main><section><nav aria-label="样本"></nav><div id="pages"></div></section><aside></aside></main>
<script>
const source=@@SPEC@@, storeKey='review-'+source.packet, alias=document.querySelector('#alias')
const report={packet:source.packet,reviewer:'',ratings:{}}, fields=['score','page','note']
for(const d of source.decks)report.ratings[d.binding]=d.axes.map(()=>({score:null,page:null,note:''}))
try{const saved=JSON.parse(localStorage.getItem(storeKey));if(saved?.packet===report.packet)Object.assign(report,saved)}catch{}
alias.value=report.reviewer
function sync(){
 report.reviewer=alias.value.trim()
 let persisted=true
 try{localStorage.setItem(storeKey,JSON.stringify(report))}catch{persisted=false}
 const done=source.decks.reduce((n,d)=>n+report.ratings[d.binding].filter(r=>Number.isInteger(r.score)&&r.score>=1&&r.score<=5&&Number.isInteger(r.page)&&r.page>=1&&r.page<=d.images.length&&r.note.trim()).length,0)
 document.querySelector('#status').textContent=done+' / 40 项'+(persisted?' · 已本地暂存':' · 请保持页面开启')
 document.querySelector('#save').disabled=done!==40||!report.reviewer
}
function show(index){
 const d=source.decks[index],container=document.querySelector('#pages'),aside=document.querySelector('aside')
 container.replaceChildren()
 document.querySelectorAll('nav button').forEach((b,i)=>b.classList.toggle('active',i===index))
 d.images.forEach((data,i)=>{
  const a=document.createElement('article'),t=document.createElement('small'),p=document.createElement('img')
  t.textContent='第 '+(i+1)+' 页，共 '+d.images.length+' 页';p.alt=t.textContent;p.src='data:image/png;base64,'+data
  a.append(t,p);container.append(a)
 })
 aside.innerHTML='<b>样本 '+(index+1)+' · 逐项评分</b><small>1 分表示严重影响理解，3 分表示基本可用，5 分表示表现出色。每项请给出一个代表页和判断依据。独立完成后导出评分文件。</small>'
 d.axes.forEach((axis,i)=>{
  const block=document.createElement('div'),row=report.ratings[d.binding][i]
  block.innerHTML='<label>'+axis+'</label><br><select aria-label="'+axis+'评分"><option value="">分数</option>'+[1,2,3,4,5].map(v=>'<option value="'+v+'">'+v+' 分</option>').join('')+'</select>　<input aria-label="'+axis+'页码" type="number" min="1" max="'+d.images.length+'" placeholder="页码"><textarea aria-label="'+axis+'依据" maxlength="500" placeholder="哪一处影响了判断？"></textarea>'
  block.querySelectorAll('select,input,textarea').forEach((el,k)=>{
   el.value=row[fields[k]]??''
   el.oninput=()=>{row[fields[k]]=k===2?el.value:(el.value?Number(el.value):null);sync()}
  })
  aside.append(block)
 })
 aside.scrollTop=0;window.scrollTo(0,0);sync()
}
source.decks.forEach((_,i)=>{const b=document.createElement('button');b.textContent='样本 '+(i+1);b.onclick=()=>show(i);document.querySelector('nav').append(b)})
alias.oninput=sync
document.querySelector('#save').onclick=()=>{
 const file=new Blob([JSON.stringify(report)],{type:'application/json'}),a=document.createElement('a')
 a.href=URL.createObjectURL(file);a.download='ratings-'+report.packet+'.json';a.click();setTimeout(()=>URL.revokeObjectURL(a.href),1000)
}
show(0)
</script></html>"""


if __name__ == "__main__":
    raise SystemExit(main())
