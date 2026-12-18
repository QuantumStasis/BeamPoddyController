<?php
declare(strict_types=1);
// Database fixture driver; runs only against an explicitly named test database.
$dsn=(string)getenv('BEAMPODDY_DATABASE_DSN');
if (getenv('BEAMPODDY_TEST_DB') !== '1' ||
    !preg_match('/(?:^|[:;])dbname=(beampoddy_test(?:_qa_[a-z0-9_]+)?)(?:;|$)/', $dsn)) {
    fwrite(STDERR,"Refusing non-disposable database\n"); exit(64);
}
$db=new PDO($dsn,(string)getenv('BEAMPODDY_DATABASE_USER'),(string)getenv('BEAMPODDY_DATABASE_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
]);
$op=$argv[1]??'';
$a=(array)json_decode($argv[2]??'{}',false,32,JSON_THROW_ON_ERROR);
$q=static function(string $sql,array $p=[]) use($db): PDOStatement { $s=$db->prepare($sql); $s->execute($p); return $s; };
try {
switch($op) {
 case 'reset':
    $db->exec(file_get_contents(__DIR__.'/../database/install.sql'));
    $db->exec(file_get_contents(__DIR__.'/controller-fixture.sql'));
    $v=['ok'=>true]; break;
 case 'offer':
    $account=$a['account']??null;
    if(!$account) $account=$q('INSERT INTO accounts DEFAULT VALUES RETURNING id')->fetchColumn();
    $q("INSERT INTO pairing_codes(code_digest,account_id,expires_at) VALUES (?,?,now()+ (?::int * interval '1 second'))",
       [hash('sha256',$a['code']),$account,$a['expiry']??300]);
    $v=['account'=>$account]; break;
 case 'enqueue':
    $db->beginTransaction();
    $d=$q('SELECT account_id,next_command_id FROM devices WHERE id=? FOR UPDATE',[$a['id']])->fetch();
    if(!$d) throw new RuntimeException('Missing device');
    $number=(int)($a['count']??1);
    if($number<1||$number>250) throw new RuntimeException('Unsafe synthetic batch');
    $args=json_encode($a['args']??new stdClass(),JSON_THROW_ON_ERROR);
    for($i=0;$i<$number;$i++) {
      $q('SELECT controller_enqueue(CAST(? AS uuid),CAST(? AS uuid),?,CAST(? AS jsonb))',
       [$d['account_id'],$a['id'],$a['action']??'state.request',$args]);
    }
    $db->commit(); $v=['from'=>(int)$d['next_command_id'],'through'=>(int)$d['next_command_id']+$number-1]; break;
 case 'credential':
    $hash=$q('SELECT token_digest FROM devices WHERE id=?',[$a['id']])->fetchColumn();
    $v=['digestMatches'=>is_string($hash) && hash_equals($hash,hash('sha256',$a['token'])),
        'rawStored'=>($hash===$a['token']), 'storedSize'=>strlen((string)$hash)]; break;
 case 'device':
    $v=$q('SELECT account_id,last_applied_id,next_command_id,revoked_at FROM devices WHERE id=?',[$a['id']])->fetch();
    $v['pending']=(int)$q('SELECT count(*) FROM device_commands WHERE device_id=?',[$a['id']])->fetchColumn();
    $v['state']=$q('SELECT state::text FROM device_states WHERE device_id=?',[$a['id']])->fetchColumn(); break;
 case 'document':
    $v=$q('SELECT revision,body::text AS body FROM sync_documents WHERE account_id=? AND document_key=?',
      [$a['account'],$a['key']])->fetch() ?: new stdClass(); break;
 case 'drop':
    $q('DELETE FROM device_commands WHERE device_id=? AND command_id=?',[$a['id'],$a['command']]);
    $v=['ok'=>true]; break;
 case 'revoke':
    $q('UPDATE devices SET revoked_at=now() WHERE id=?',[$a['id']]); $v=['ok'=>true]; break;
 default: throw new RuntimeException('Unsupported QA operation');
}
echo json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
} catch(Throwable $e) { if($db->inTransaction()) $db->rollBack(); fwrite(STDERR,get_class($e).': '.substr($e->getMessage(),0,200)."\n"); exit(1); }
