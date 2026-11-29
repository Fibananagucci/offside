<?php
if(PHP_SAPI!=='cli'){exit(1);}require __DIR__.'/recovery-db.php';
$project=dirname(__DIR__);$backup=realpath($argv[1]??'');$expected=json_decode(file_get_contents($backup.'/payload/snapshot.json'),true,512,JSON_THROW_ON_ERROR);
$db=recovery_db($project.'/.local/credentials.json',3307);$identity=$db->query('SELECT @@datadir AS dir')->fetch_assoc();
if(realpath($identity['dir'])!==realpath($project.'/.local/data')){throw new RuntimeException('Wrong source instance.');}
$database_same=recovery_fingerprint($db)===$expected['database'];
$m=json_decode(file_get_contents($backup.'/manifest.json'),true,512,JSON_THROW_ON_ERROR);$media=0;$media_same=true;
foreach($m['files'] as $f){if(str_starts_with($f['path'],'payload/private-media/')){$source=$project.'/.local/private-media/'.substr($f['path'],strlen('payload/private-media/'));++$media;if(!is_file($source)||filesize($source)!==$f['bytes']||hash_file('sha256',$source)!==$f['sha256']){$media_same=false;}}}
$same=$database_same&&$media_same;
file_put_contents($project.'/.local/recovery-source-verification.json',json_encode(array('checked_at'=>gmdate(DATE_ATOM),'source_database_unchanged'=>$database_same,'tables'=>count($expected['database']),'source_media_unchanged'=>$media_same,'media_files'=>$media),JSON_PRETTY_PRINT));
echo $same?'PASS: source database exactly matches backed-up saved state; no restore/test writes to source.'."\n":'FAIL: source database changed; inspect private fingerprints.'."\n";exit($same?0:1);
