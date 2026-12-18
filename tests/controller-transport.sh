#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
if [ "${BEAMPODDY_TEST_DB:-}" != "1" ]; then
  echo 'Controller transport requires isolated BEAMPODDY_TEST_DB=1' >&2
  exit 1
fi
db_name="$(printf '%s' "${BEAMPODDY_DATABASE_DSN:-}" | sed -n 's/.*dbname=\([^;]*\).*/\1/p')"
case "$db_name" in
  beampoddy_test) ;;
  beampoddy_test_qa_*)
    case "$db_name" in *[!a-z0-9_]*) echo 'Invalid QA database name' >&2; exit 1 ;; esac ;;
  *) echo 'Refusing to reset any non-test database' >&2; exit 1 ;;
esac
php -l src/DeviceController.php >/dev/null
php -l public/remote.php >/dev/null

php -r '
$db=new PDO(getenv("BEAMPODDY_DATABASE_DSN"),
 getenv("BEAMPODDY_DATABASE_USER"),getenv("BEAMPODDY_DATABASE_PASSWORD"),
 [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec(file_get_contents("database/install.sql"));
$db->exec(file_get_contents("tests/controller-fixture.sql"));
'
scratch="$(mktemp -d)"
server=""
trap 'if [ -n "$server" ]; then kill "$server" 2>/dev/null || true; fi; rm -rf "$scratch"' EXIT INT TERM
code="$(php -r 'echo rtrim(strtr(base64_encode(random_bytes(32)),"+/","-_"),"=");')"
php -r '
$db=new PDO(getenv("BEAMPODDY_DATABASE_DSN"),
 getenv("BEAMPODDY_DATABASE_USER"),getenv("BEAMPODDY_DATABASE_PASSWORD"),
 [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$id=$db->query("INSERT INTO accounts DEFAULT VALUES RETURNING id")->fetchColumn();
$db->prepare("INSERT INTO pairing_codes(code_digest,account_id,expires_at)
 VALUES(?,?,now()+interval '\''5 minutes'\'')")->execute([hash("sha256",$argv[1]),$id]);
' "$code"

port="$((23000 + $$ % 10000))"
export BEAMPODDY_PUBLIC_URL=https://controller.example.test/controller/remote.php
php -d "auto_prepend_file=$PWD/tests/mock_https.php" \
 -S "127.0.0.1:$port" -t public > "$scratch/server.log" 2>&1 &
server="$!"
base="http://127.0.0.1:$port/remote.php"
tries=0
while ! curl --silent --max-time 1 -o /dev/null "$base?op=device.version"; do
 tries=$((tries+1))
 if [ "$tries" -ge 20 ]; then echo "Local PHP transport server failed" >&2; exit 1; fi
 sleep .1
done
status() {
 curl -sS -o "$scratch/response.json" -w '%{http_code}' "$@"
}
assert_json() {
 php -r '
 $x=json_decode(file_get_contents($argv[1]),true,32,JSON_THROW_ON_ERROR);
 foreach(explode(".",$argv[2]) as $key){
   if(!is_array($x)||!array_key_exists($key,$x))exit(1);$x=$x[$key];
 }
 if((string)$x!==$argv[3])exit(1);
 ' "$scratch/response.json" "$1" "$2"
}
# Unknown operation names return 404 for both methods.
for op in unknown invalid device.unsupported; do
  test "$(status "$base?op=$op")" = 404
  test "$(status -X POST "$base?op=$op")" = 404
done
test "$(status "$base?op=device.version")" = 401
test "$(status -H 'Content-Type: application/json' --data "{\"code\":\"$code\",\"deviceName\":\"QA living room\"}" "$base?op=claim")" = 200
assert_json schemaVersion 2
assert_json pollIntervalSeconds 5
device="$(php -r '$x=json_decode(file_get_contents($argv[1]),true);echo $x["token"];' "$scratch/response.json")"
id="$(php -r '$x=json_decode(file_get_contents($argv[1]),true);echo $x["deviceId"];' "$scratch/response.json")"
test "${#device}" -eq 48
test "$(status -H 'Content-Type: application/json' --data "{\"code\":\"$code\",\"deviceName\":\"Replay\"}" "$base?op=claim")" = 410
test "$(status -H "Authorization: Bearer $device" "$base?op=device.version")" = 200
assert_json latestId 0

# The management website inserts commands through PostgreSQL.
php -r '
$db=new PDO(getenv("BEAMPODDY_DATABASE_DSN"),
 getenv("BEAMPODDY_DATABASE_USER"),getenv("BEAMPODDY_DATABASE_PASSWORD"),
 [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->beginTransaction();
$d=$db->prepare("SELECT account_id,next_command_id FROM devices WHERE id=? FOR UPDATE");
$d->execute([$argv[1]]);$row=$d->fetch(PDO::FETCH_ASSOC);
$db->prepare("SELECT controller_enqueue(CAST(? AS uuid),CAST(? AS uuid),?,CAST(? AS jsonb))")
 ->execute([$row["account_id"],$argv[1],"playback.pause","{}"]);
$db->commit();
' "$id"
test "$(status -H "Authorization: Bearer $device" "$base?op=device.poll&after=999")" = 200
assert_json commands.0.id 1
assert_json commands.0.action playback.pause
test "$(status -H 'Content-Type: application/json' -H "Authorization: Bearer $device" \
 --data '{"schemaVersion":2,"lastApplied":1,"state":{"playback":{"isPlaying":false}}}' "$base?op=device.push")" = 200
assert_json acknowledged 1
test "$(status -H "Authorization: Bearer $device" "$base?op=device.version")" = 200
assert_json pending 0

php -r '
$db=new PDO(getenv("BEAMPODDY_DATABASE_DSN"),
 getenv("BEAMPODDY_DATABASE_USER"),getenv("BEAMPODDY_DATABASE_PASSWORD"));
$d=$db->prepare("SELECT state FROM device_states WHERE device_id=?");
$d->execute([$argv[1]]);$state=json_decode($d->fetchColumn(),true);
if($state["playback"]["isPlaying"]!==false)exit(1);
$d=$db->prepare("SELECT count(*) FROM device_commands WHERE device_id=?");
$d->execute([$argv[1]]);if((int)$d->fetchColumn()!==0)exit(1);
' "$id"

test "$(status -H "Authorization: Bearer $device" "$base?op=device.sync")" = 200
assert_json revision 0
test "$(status -H 'Content-Type: application/json' -H "Authorization: Bearer $device" \
 --data '{"key":"playlists","expectedRevision":0,"body":{"items":["QA"]}}' "$base?op=device.sync")" = 200
assert_json revision 1
test "$(status -H 'Content-Type: application/json' -H "Authorization: Bearer $device" \
 --data '{"key":"playlists","expectedRevision":0,"body":{"items":[]}}' "$base?op=device.sync")" = 409

php -r '
$db=new PDO(getenv("BEAMPODDY_DATABASE_DSN"),
 getenv("BEAMPODDY_DATABASE_USER"),getenv("BEAMPODDY_DATABASE_PASSWORD"));
$db->prepare("UPDATE devices SET revoked_at=now() WHERE id=?")->execute([$argv[1]]);
' "$id"
test "$(status -H "Authorization: Bearer $device" "$base?op=device.poll&after=0")" = 401

# Two accounts may be serviced by the same Controller without leaking commands
# or shared documents between their paired players.
pairs="$(php -r '
$db=new PDO(getenv("BEAMPODDY_DATABASE_DSN"),
 getenv("BEAMPODDY_DATABASE_USER"),getenv("BEAMPODDY_DATABASE_PASSWORD"),
 [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
for($n=0;$n<2;$n++){
 $code=rtrim(strtr(base64_encode(random_bytes(32)),"+/","-_"),"=");
 $account=$db->query("INSERT INTO accounts DEFAULT VALUES RETURNING id")->fetchColumn();
 $db->prepare("INSERT INTO pairing_codes(code_digest,account_id,expires_at)
 VALUES(?,?,now()+interval '\''5 minutes'\'')")->execute([hash("sha256",$code),$account]);
 echo $code,PHP_EOL;
}
')"
code_a="$(printf '%s\n' "$pairs" | sed -n '1p')"
code_b="$(printf '%s\n' "$pairs" | sed -n '2p')"
test "${#code_a}" -eq 43
test "${#code_b}" -eq 43
test "$(status -H 'Content-Type: application/json' --data "{\"code\":\"$code_a\",\"deviceName\":\"Device A\"}" "$base?op=claim")" = 200
token_a="$(php -r '$x=json_decode(file_get_contents($argv[1]),true);echo $x["token"];' "$scratch/response.json")"
id_a="$(php -r '$x=json_decode(file_get_contents($argv[1]),true);echo $x["deviceId"];' "$scratch/response.json")"
test "$(status -H 'Content-Type: application/json' --data "{\"code\":\"$code_b\",\"deviceName\":\"Device B\"}" "$base?op=claim")" = 200
token_b="$(php -r '$x=json_decode(file_get_contents($argv[1]),true);echo $x["token"];' "$scratch/response.json")"

# Website inserts commands for account A through PostgreSQL.
php -r '
$db=new PDO(getenv("BEAMPODDY_DATABASE_DSN"),
 getenv("BEAMPODDY_DATABASE_USER"),getenv("BEAMPODDY_DATABASE_PASSWORD"),
 [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->beginTransaction();
$q=$db->prepare("SELECT account_id,next_command_id FROM devices WHERE id=? FOR UPDATE");
$q->execute([$argv[1]]);$device=$q->fetch(PDO::FETCH_ASSOC);
$db->prepare("SELECT controller_enqueue(CAST(? AS uuid),CAST(? AS uuid),?,CAST(? AS jsonb))")
 ->execute([$device["account_id"],$argv[1],"playback.next","{}"]);
$db->commit();
' "$id_a"
test "$(status -H "Authorization: Bearer $token_a" "$base?op=device.poll&after=0")" = 200
assert_json commands.0.action playback.next
test "$(status -H "Authorization: Bearer $token_b" "$base?op=device.poll&after=0")" = 200
php -r '$x=json_decode(file_get_contents($argv[1]),true);exit(count($x["commands"]??[])===0?0:1);' "$scratch/response.json"
test "$(status -H "Authorization: Bearer $token_b" "$base?op=device.version")" = 200
assert_json latestId 0
test "$(status -H 'Content-Type: application/json' -H "Authorization: Bearer $token_b" \
 --data '{"schemaVersion":2,"lastApplied":1,"state":{}}' "$base?op=device.push")" = 409

test "$(status -H 'Content-Type: application/json' -H "Authorization: Bearer $token_a" \
 --data '{"key":"playlists","expectedRevision":0,"body":{"items":["A only"]}}' "$base?op=device.sync")" = 200
assert_json revision 1
test "$(status -H "Authorization: Bearer $token_b" "$base?op=device.sync")" = 200
assert_json revision 0
php -r '$x=json_decode(file_get_contents($argv[1]),true);exit(count($x["documents"]??[])===0?0:1);' "$scratch/response.json"

echo 'PASS: shared PostgreSQL, direct SQL enqueue, ordered delivery, acknowledgement, sync revisions, revocation and two-account device isolation'

