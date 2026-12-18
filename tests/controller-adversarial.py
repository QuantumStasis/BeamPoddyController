#!/usr/bin/env python3
"""Adversarial Controller transport tests. Synthetic PHP/PG fixtures only."""
import base64, concurrent.futures, http.client, json, os, re, socket, subprocess, sys, tempfile, time
from pathlib import Path
ROOT=Path(__file__).resolve().parent.parent
PHP=os.environ.get("PHP_BIN","php")
ENV=dict(os.environ,BEAMPODDY_PUBLIC_URL="https://controller.example.test/controller/remote.php")
FIXTURE_ENV=ENV.copy()
for key in ("DATABASE_DSN","DATABASE_USER","DATABASE_PASSWORD"):
    val=os.environ.get("BEAMPODDY_TEST_FIXTURE_"+key)
    if val is not None:
        FIXTURE_ENV["BEAMPODDY_"+key]=val
results=[]
def check(ok,why):
    if not ok: raise AssertionError(why)
def db(op,**a):
    p=subprocess.run([PHP,str(ROOT/"tests/controller-qa-db.php"),op,json.dumps(a,ensure_ascii=False)],
       env=FIXTURE_ENV,capture_output=True,text=True,timeout=20)
    check(p.returncode==0,"Fixture operation failed: "+op)
    return json.loads(p.stdout)
def req(port,op,token=None,method="GET",data=None,raw=None,query=""):
    headers={}
    if token: headers["Authorization"]="Bearer "+token
    body=raw
    if data is not None:
        body=json.dumps(data,ensure_ascii=False,separators=(",",":")).encode()
        headers["Content-Type"]="application/json"
    c=http.client.HTTPConnection("127.0.0.1",port,timeout=10)
    try:
        c.request(method,"/remote.php?op="+op+query,body=body,headers=headers)
        r=c.getresponse();buf=r.read()
        out=json.loads(buf) if buf.startswith(b"{") else {}
        return r.status,out,{k.lower():v for k,v in r.getheaders()}
    finally: c.close()
def expect(port,op,status,**kw):
    got,data,headers=req(port,op,**kw)
    check(got in (status if isinstance(status,tuple) else (status,)),
      "Expected "+str(status)+" got "+str(got)+" on "+op)
    check("no-store" in headers.get("cache-control",""),"Missing no-store")
    return data
def offer(account=None,expires=300):
    code=base64.urlsafe_b64encode(os.urandom(32)).decode().rstrip("=")
    a=db("offer",code=code,account=account,expiry=expires)
    return code,a["account"]
def claim(port,account=None):
    code,account=offer(account)
    got,d,_=req(port,"claim",method="POST",data={"code":code,"deviceName":"QA player"})
    check(got==200 and d["schemaVersion"]==2 and d["pollIntervalSeconds"]==5,"Claim version/polling")
    check(len(d["token"])==48 and d["api"]==ENV["BEAMPODDY_PUBLIC_URL"],"Claim token or API")
    return dict(id=d["deviceId"],token=d["token"],account=account)
def api(port,p,op="device.version",**kw):
    return expect(port,op,200,token=p["token"],**kw)
def enqueue(p,count=1,args=None,action="state.request"):
    return db("enqueue",id=p["id"],count=count,args={} if args is None else args,action=action)
def case(name,fn):
    started=time.monotonic();db("reset")
    print("START",name,flush=True)
    try: fn()
    except Exception as e:
        results.append(dict(name=name,passed=False,error=str(e)[:200],seconds=round(time.monotonic()-started,2)))
        print("FAIL",name,str(e)[:200],flush=True)
    else:
        results.append(dict(name=name,passed=True,seconds=round(time.monotonic()-started,2)))
        print("PASS",name,flush=True)
    report=os.getenv("BEAMPODDY_QA_REPORT")
    if report:
        p=Path(report);tmp=Path(str(p)+".tmp")
        tmp.write_text(json.dumps({"cases":results,"passed":sum(v["passed"] for v in results),
          "failed":sum(not v["passed"] for v in results)},indent=2)+"\n")
        os.replace(tmp,p)
def basics(a,b):
    p=claim(a)
    check(api(a,p)["latestId"]==0 and api(b,p)["schemaVersion"]==2,"Fresh version")
    for route in ("unknown","device.unsupported","not.an.operation"):
        expect(a,route,404)
    for route in ("device.version","device.poll","device.sync"):
        expect(a,route,401)
    expect(a,"device.push",401,method="POST",data={"schemaVersion":2,"lastApplied":0,"state":{}})
    for op,method in (("claim","GET"),("device.version","POST"),("device.poll","POST"),("device.push","GET")):
        expect(a,op,405,method=method,token=p["token"])
    expect(a,"unknown",404,token=p["token"])
    check(api(a,p,"device.sync")["documents"]=={},"Fresh sync")
def database_contract(a,b):
    player=claim(a)
    for action,payload in (("not.an.action",{}),("playback.pause",[]),
                           ("playback.pause",{"blob":"x"*66000})):
        proc=subprocess.run([PHP,str(ROOT/"tests/controller-qa-db.php"),"enqueue",
          json.dumps({"id":player["id"],"action":action,"args":payload})],
          env=FIXTURE_ENV,capture_output=True,text=True,timeout=20)
        check(proc.returncode!=0 and "SQLSTATE[22023]" in proc.stderr,
              "Invalid database command was accepted")
    check(api(a,player)["pending"]==0,"Rejected command changed the queue")
    enqueue(player,action="playback.pause")
    check(api(a,player)["pending"]==1,"Database command was not delivered")
    db("revoke",id=player["id"])
    proc=subprocess.run([PHP,str(ROOT/"tests/controller-qa-db.php"),"enqueue",
      json.dumps({"id":player["id"],"action":"playback.pause","args":{}})],
      env=FIXTURE_ENV,capture_output=True,text=True,timeout=20)
    check(proc.returncode!=0 and "SQLSTATE[22023]" in proc.stderr,
          "Revoked device accepted new SQL commands")
    queued=claim(b)
    enqueue(queued,count=200)
    check(api(b,queued)["pending"]==200,"200-command queue was not filled")
    proc=subprocess.run([PHP,str(ROOT/"tests/controller-qa-db.php"),"enqueue",
      json.dumps({"id":queued["id"],"action":"playback.pause","args":{}})],
      env=FIXTURE_ENV,capture_output=True,text=True,timeout=20)
    check(proc.returncode!=0 and "SQLSTATE[54000]" in proc.stderr,
          "Queue capacity limit was not enforced")

def claim_races(a,b):
    code,account=offer()
    for name in ("","  ","A"*101):
        expect(a,"claim",400,method="POST",data={"code":code,"deviceName":name})
    for invalid in (None,[],{},17,"!"*43):
        expect(a,"claim",(400,410),method="POST",data={"code":invalid,"deviceName":"QA"})
    expect(a,"claim",200,method="POST",data={"code":code,"deviceName":"Valid"})
    expect(a,"claim",410,method="POST",data={"code":code,"deviceName":"Replay"})
    expired,_=offer(expires=-1)
    expect(a,"claim",410,method="POST",data={"code":expired,"deviceName":"Late"})
    racing,_=offer()
    def one(port):
        return req(port,"claim",method="POST",data={"code":racing,"deviceName":"Race"})[0]
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        codes=list(pool.map(one,(a,b)))
    check(sorted(codes)==[200,410],"Concurrent claim must be one-use")
def accounts(a,b):
    first=claim(a);second=claim(b);third=claim(a,account=first["account"])
    enqueue(first,action="playback.pause")
    check(api(a,first,"device.poll")["commands"][0]["action"]=="playback.pause","Own command")
    check(api(b,second,"device.poll")["commands"]==[],"Cross-account queue leakage")
    check(api(a,third,"device.poll")["commands"]==[],"Cross-device queue leakage")
    expect(a,"device.version",401,token="0"*48)
    db("revoke",id=first["id"])
    for op in ("device.version","device.poll","device.sync"):
        expect(a,op,401,token=first["token"])
    check(api(a,third)["latestId"]==0 and api(b,second)["latestId"]==0,
          "Revocation affected unrelated devices")
def paging(a,b):
    p=claim(a);check(enqueue(p,count=121)=={"from":1,"through":121},"Batch enqueue")
    check(api(a,p)["pending"]==121 and api(a,p)["latestId"]==121,"Version count")
    for old,n,new in ((0,50,50),(50,50,100),(100,21,121)):
        # Advancing the client cursor must never skip unacknowledged DB work.
        commands=api(b,p,"device.poll",query="&after=999999")["commands"]
        check(len(commands)==n and [x["id"] for x in commands]==list(range(old+1,new+1)),
              "Ordered page bounded at 50")
        check(all(isinstance(x["args"],dict) for x in commands),"Empty args became arrays")
        response=api(a,p,"device.push",method="POST",
            data={"schemaVersion":2,"lastApplied":new,"state":{"page":new}})
        check(response["acknowledged"]==new,"ACK mismatch")
    check(api(a,p)["pending"]==0 and api(a,p,"device.poll")["commands"]==[],
          "ACKed commands remained")
def gaps(a,b):
    p=claim(a);enqueue(p,count=3)
    for body,code in [
        ({"schemaVersion":1,"lastApplied":1,"state":{}},400),
        ({"schemaVersion":2,"lastApplied":-1,"state":{}},400),
        ({"schemaVersion":2,"lastApplied":4,"state":{}},409),
        ({"schemaVersion":2,"lastApplied":"1","state":{}},400),
        ({"schemaVersion":2,"lastApplied":1,"state":[]},400),
    ]:
        expect(a,"device.push",code,token=p["token"],method="POST",data=body)
    check(int(db("device",id=p["id"])["last_applied_id"])==0,"Bad ACK changed cursor")
    api(a,p,"device.push",method="POST",
        data={"schemaVersion":2,"lastApplied":1,"state":{"applied":1}})
    expect(a,"device.push",409,token=p["token"],method="POST",
        data={"schemaVersion":2,"lastApplied":0,"state":{}})
    db("drop",id=p["id"],command=2)
    expect(b,"device.push",409,token=p["token"],method="POST",
        data={"schemaVersion":2,"lastApplied":3,"state":{"applied":3}})
    d=db("device",id=p["id"])
    check(int(d["last_applied_id"])==1 and json.loads(d["state"])["applied"]==1,
          "Gapped ACK changed state/DB")
def fidelity(a,b):
    p=claim(a)
    sample={"obj":{},"list":[],"ids":{"0":"zero","01":"leading"},
      "mixed":[{},[],{"sub":{}}],"unicode":"München 東京 ☃",
      "null":None,"false":False}
    enqueue(p,args=sample)
    cmd=api(a,p,"device.poll")["commands"][0]
    check(cmd["args"]==sample,"Queued JSON object/array fidelity")
    api(a,p,"device.push",method="POST",
        data={"schemaVersion":2,"lastApplied":1,"state":sample})
    check(json.loads(db("device",id=p["id"])["state"])==sample,
          "Device state object/array fidelity")
    response=api(a,p,"device.sync",method="POST",
        data={"key":"playlists","expectedRevision":0,"body":sample})
    check(response["revision"]==1,"Sync revision")
    d=db("document",account=p["account"],key="playlists")
    check(json.loads(d["body"])==sample,"Sync DB object/array fidelity")
    check(api(b,p,"device.sync")["documents"]["playlists"]["body"]==sample,
          "Sync GET JSON fidelity")
def sync(a,b):
    first=claim(a);second=claim(b,account=first["account"]);stranger=claim(a)
    for key in ("playlists","queue","subscriptions","schedules","settings"):
        result=api(a,first,"device.sync",method="POST",
            data={"key":key,"expectedRevision":0,"body":{"test":key}})
        check(result["revision"]>=1,"Sync update "+key)
        check(api(b,second,"device.sync")["documents"][key]["body"]["test"]==key,
              "Same-account sync "+key)
    check(api(a,stranger,"device.sync")["documents"]=={},"Cross-account sync leaked")
    expect(a,"device.sync",409,token=second["token"],method="POST",
        data={"key":"playlists","expectedRevision":0,"body":{"stale":True}})
    for key in ("shell","",100,None):
        expect(a,"device.sync",400,token=first["token"],method="POST",
            data={"key":key,"expectedRevision":0,"body":{}})
    doc=db("document",account=first["account"],key="playlists")
    def update(port,token):
        return req(port,"device.sync",token=token,method="POST",
            data={"key":"playlists","expectedRevision":int(doc["revision"]),
                  "body":{"racing":True}})[0]
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        status=list(pool.map(lambda x:update(*x),
            [(a,first["token"]),(b,second["token"])]))
    check(sorted(status)==[200,409],"Concurrent sync revision race")
def malformed(a,b):
    p=claim(a)
    for raw in (b'{',b'[]',b'null',b'"hi"'):
        expect(a,"device.push",400,token=p["token"],method="POST",raw=raw)
    for raw in (b'',b' '*1048600):
        expect(a,"device.push",413,token=p["token"],method="POST",raw=raw)
    for cursor in ("-1","bad","1.5","999999999999999999999999"):
        expect(a,"device.poll",400,token=p["token"],query="&after="+cursor)
    for value in (-1,"0"):
        expect(a,"device.sync",400,token=p["token"],method="POST",
            data={"key":"queue","expectedRevision":value,"body":{}})
    expect(a,"device.sync",413,token=p["token"],method="POST",
        data={"key":"queue","expectedRevision":0,"body":{"large":"x"*1049000}})
    expect(a,"device.push",413,token=p["token"],method="POST",
        data={"schemaVersion":2,"lastApplied":0,"state":{"large":"x"*1049000}})
    check(api(a,p)["latestId"]==0 and db("device",id=p["id"])["state"] is False,
          "Rejected payload changed state")
def recovery(a,b):
    p=claim(a)
    q=enqueue(p,count=3)
    check([x["id"] for x in api(a,p,"device.poll")["commands"]]==[1,2,3],
          "Commands before synthetic disconnect")
    # Simulate the client losing the HTTP response after the server committed.
    api(a,p,"device.push",method="POST",
        data={"schemaVersion":2,"lastApplied":3,"state":{"attempts":[1,2,3]}})
    check(api(b,p)["pending"]==0 and api(b,p,"device.poll")["commands"]==[],
          "ACK was lost across independent PHP worker")
    replay=api(b,p,"device.push",method="POST",
        data={"schemaVersion":2,"lastApplied":3,"state":{"attempts":[1,2,3]}})
    check(replay["acknowledged"]==3 and api(a,p)["pending"]==0,
          "Idempotent ACK retry after response loss")
    enqueue(p,action="playback.next")
    check([x["id"] for x in api(b,p,"device.poll")["commands"]]==[4],
          "Later work lost after reconnect")
def commands(a,b):
    actions=("state.request settings.update playlist.create playlist.delete "
      "playlist.rename playlist.replace playlist.add playlist.remove "
      "playlist.move playlist.link playlist.pause playlist.detach "
      "playlist.sync playlist.options playlist.source feed.subscribe "
      "feed.unsubscribe feed.rename feed.refresh queue.replace queue.add "
      "queue.remove queue.move queue.clear playback.play playback.pause "
      "playback.resume playback.next playback.previous playback.seek "
      "playback.stop schedule.list schedule.create schedule.update "
      "schedule.enable schedule.delete").split()
    check(len(actions)==36 and len(set(actions))==36,"Action inventory")
    p=claim(a)
    for i,action in enumerate(actions):
        result=enqueue(p,action=action,args={"index":i,"params":{},"list":[]})
        check(result["through"]==i+1,"PostgreSQL enqueue order")
    pending=api(b,p,"device.poll")["commands"]
    check([x["action"] for x in pending]==actions,"Action transport inventory mismatch")
    check(all(x["args"]=={"index":i,"params":{},"list":[]} for i,x in enumerate(pending)),
          "Action arguments corrupted")
    api(a,p,"device.push",method="POST",
        data={"schemaVersion":2,"lastApplied":36,"state":{"last":actions[-1]}})
    check(api(a,p)["pending"]==0,"Action inventory queue not cleared")
def concurrent_enqueue(a,b):
    p=claim(a)
    with concurrent.futures.ThreadPoolExecutor(max_workers=8) as pool:
        out=list(pool.map(lambda i:enqueue(p,args={"i":i}),range(16)))
    check(sorted(x["through"] for x in out)==list(range(1,17)),
          "Concurrent PostgreSQL writes did not allocate unique IDs")
    commands=api(a,p,"device.poll")["commands"]
    check([c["id"] for c in commands]==list(range(1,17)),
          "Concurrent queue not ordered or complete")
    check({x["args"]["i"] for x in commands}==set(range(16)),
          "Concurrent enqueue lost or duplicated arguments")
def token_storage(a,b):
    p=claim(a)
    v=db("credential",id=p["id"],token=p["token"])
    check(v["digestMatches"] is True and v["rawStored"] is False
          and v["storedSize"]==64,"Bearer is not stored as SHA-256 digest")
def main():
    if ENV.get("BEAMPODDY_TEST_DB")!="1" or not re.search(
       r"dbname=beampoddy_test(?:_qa_[a-z0-9_]+)?(?:;|$)",
       ENV.get("BEAMPODDY_DATABASE_DSN","")):
        raise SystemExit("REFUSED: expected disposable Hub QA database")
    dbname=lambda d: re.search(r"dbname=(beampoddy_test(?:_qa_[a-z0-9_]+)?)(?:;|$)",d).group(1)
    if dbname(ENV["BEAMPODDY_DATABASE_DSN"])!=dbname(FIXTURE_ENV["BEAMPODDY_DATABASE_DSN"]):
        raise SystemExit("REFUSED: runtime and fixture databases must match")
    with tempfile.TemporaryDirectory(prefix="hub-v2-qa-") as directory:
        servers=[]
        try:
            for n in range(2):
                with socket.socket() as sock:
                    sock.bind(("127.0.0.1",0));port=sock.getsockname()[1]
                log=open(os.path.join(directory,f"php-{n}.log"),"w")
                p=subprocess.Popen([PHP,"-d",
                    "auto_prepend_file="+str(ROOT/"tests/mock_https.php"),
                    "-S",f"127.0.0.1:{port}","-t",str(ROOT/"public")],
                    env=ENV,stdout=log,stderr=subprocess.STDOUT,
                    start_new_session=True)
                servers.append((p,port,log))
            a,b=servers[0][1],servers[1][1]
            for p,port,_ in servers:
                for attempt in range(40):
                    try: req(port,"device.version");break
                    except (ConnectionError,OSError):time.sleep(.1)
                else:raise RuntimeError("QA PHP server not listening")
            for name,fn in [
               ("schema v2 and operation routing",basics),
               ("PostgreSQL command validation and revocation",database_contract),
               ("pairing validation expiry replay and concurrent claim",claim_races),
               ("HTTP authentication revocation account and device isolation",accounts),
               ("121 command paging advanced cursor and ordered ACK",paging),
               ("ACK monotonicity sequence gap transaction rollback",gaps),
               ("JSON objects arrays Unicode in command state sync",fidelity),
               ("five sync keys same account cross account and revision race",sync),
               ("malformed payload invalid cursor size limits",malformed),
               ("disconnect response loss replay and resumed queue",recovery),
               ("all 36 command actions preserved over SQL transport",commands),
               ("16 concurrent PostgreSQL enqueue operations",concurrent_enqueue),
               ("device bearer hashed in PostgreSQL",token_storage),
            ]:
                case(name,lambda fn=fn:fn(a,b))
        finally:
            for p,port,log in servers:
                if p.poll() is None:p.terminate()
            for p,port,log in servers:
                try:p.wait(timeout=3)
                except subprocess.TimeoutExpired:p.kill()
                log.close()
    passed=sum(x["passed"] for x in results)
    print(f"{passed} passed, {len(results)-passed} failed",flush=True)
    return int(passed!=len(results))
if __name__=="__main__":sys.exit(main())
