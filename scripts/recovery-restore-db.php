<?php
if(PHP_SAPI!=='cli'){exit(1);} require __DIR__.'/recovery-db.php';
$target=realpath($argv[1]??''); if(!$target){throw new RuntimeException('Restore target missing.');}
$local=$target.'/.local'; if(is_file($local.'/RESTORED')){throw new RuntimeException('Refusing to re-import a completed restore. Choose a new restore name.');} $r=json_decode(file_get_contents($local.'/restore.json'),true,512,JSON_THROW_ON_ERROR); $c=json_decode(file_get_contents($local.'/credentials.json'),true,512,JSON_THROW_ON_ERROR);
if((int)$r['db_port']===3307 || (int)$r['web_port']===8080){throw new RuntimeException('Refusing source endpoints.');}
$root=new mysqli('127.0.0.1','root',$c['db_root_password'],'',(int)$r['db_port']); $identity=$root->query('SELECT @@port AS port,@@datadir AS dir')->fetch_assoc();
if((int)$identity['port']!==(int)$r['db_port'] || realpath($identity['dir'])!==realpath($local.'/data')){throw new RuntimeException('Isolated DB identity mismatch.');}
$payload=$r['backup'].'/payload'; $pipes=array();
$proc=proc_open(array($local.'/mariadb/bin/mariadb.exe','--defaults-file='.$local.'/db-admin.ini','--binary-mode=1','--database='.$c['db_name']),array(0=>array('file',$payload.'/database.sql','r'),1=>array('file',$local.'/logs/import.stdout','w'),2=>array('file',$local.'/logs/import.stderr','w')),$pipes,null,null,array('bypass_shell'=>true));
if(!is_resource($proc)||proc_close($proc)!==0){throw new RuntimeException('SQL import failed in the isolated database.');}
$db=recovery_db($local.'/credentials.json',(int)$r['db_port']); $snapshot=json_decode(file_get_contents($payload.'/snapshot.json'),true);
if(recovery_fingerprint($db)!==$snapshot['database']){throw new RuntimeException('Imported database differs from backup before migration.');}
$map=array(); foreach(array($r['source_media']=>$local.'/private-media',$r['source_project']=>$target,$r['source_origin']=>$r['origin']) as $old=>$new){
    foreach(array(array($old,$new),array(str_replace('\\','/',$old),str_replace('\\','/',$new)),array(str_replace('/','\\',$old),str_replace('/','\\',$new))) as $pair){$map[$pair[0]]=$pair[1];$map[substr(json_encode($pair[0]),1,-1)]=substr(json_encode($pair[1]),1,-1);}
}
function recovery_walk($v){global $map;if(is_string($v)){return strtr($v,$map);}if(is_array($v)){$out=array();foreach($v as $k=>$x){$out[is_string($k)?strtr($k,$map):$k]=recovery_walk($x);}return $out;}if(is_object($v)){if(get_class($v)!=='stdClass'){throw new RuntimeException('Unsupported serialized object requires reviewed migration.');}foreach($v as $k=>$x){$v->$k=recovery_walk($x);}return $v;}return $v;}
function recovery_cell($value){global $map;if(!is_string($value)||strtr($value,$map)===$value){return $value;}
    if(preg_match('/^(a|s|O|C|b|i|d):|^N;$/s',$value)){$parsed=@unserialize($value,array('allowed_classes'=>array('stdClass')));if($parsed!==false||$value==='b:0;'){return serialize(recovery_walk($parsed));}}
    return strtr($value,$map);
}
$changed=0;
foreach(array_keys($snapshot['database']) as $table){
    $keys=$db->query("SHOW KEYS FROM `$table` WHERE Key_name='PRIMARY'")->fetch_all(MYSQLI_ASSOC);usort($keys,fn($a,$b)=>$a['Seq_in_index']<=>$b['Seq_in_index']);
    foreach($db->query("SELECT * FROM `$table`")->fetch_all(MYSQLI_ASSOC) as $row){$sets=array();$values=array();foreach($row as $column=>$value){$new=recovery_cell($value);if($new!==$value){$sets[]="`$column`=?";$values[]=$new;}}
        if(!$sets){continue;}$where=array();foreach($keys as $key){$where[]='`'.$key['Column_name'].'`=?';$values[]=$row[$key['Column_name']];}$q=$db->prepare("UPDATE `$table` SET ".implode(',',$sets).' WHERE '.implode(' AND ',$where));$q->execute($values);++$changed;
    }
}
$prefix=$snapshot['table_prefix']; if(!preg_match('/^[a-zA-Z0-9_]+$/',$prefix)){throw new RuntimeException('Invalid table prefix.');}
$db->query("UPDATE {$prefix}options SET option_value='0' WHERE option_name='blog_public'");
define('WP_ADMIN',true); $_SERVER['HTTP_HOST']=parse_url($r['origin'],PHP_URL_HOST).':'.$r['web_port'];$_SERVER['SERVER_NAME']='127.0.0.1';$_SERVER['SERVER_PORT']=(string)$r['web_port'];$_SERVER['REQUEST_URI']='/';$_SERVER['REQUEST_METHOD']='GET';require $local.'/wordpress/wp-load.php';
if ( ($snapshot['mfa_key_storage'] ?? null) === 'private-config-v1' ) {
    require_once __DIR__.'/mfa-key-readonly.php';
    if ( ! defined( 'OFFSIDE_MFA_KEY_MANAGED' ) || get_option( 'wp_2fa_secret_key', null ) !== null ) {
        throw new RuntimeException( 'Restored MFA key storage differs from the managed backup.' );
    }
    $factor_count = offside_mfa_check_existing_factors();
    echo 'Restored private MFA key decrypts existing TOTP factors: '.(string) $factor_count."\n";
}
if(get_option('home')!==$r['origin'] || realpath(OFFSIDE_MEDIA_ROOT)!==realpath($local.'/private-media') || !str_starts_with(realpath(OFFSIDE_MEDIA_PYTHON),$target)){throw new RuntimeException('Restored runtime configuration points outside target.');}
// Recompute environment-dependent hashes, preserving both valid and stale approval states.
function recovery_snapshot_hash($s){$payload=array_intersect_key($s,array_flip(array('core','meta','terms','language','media','caption','author_name')));return hash('sha256',wp_json_encode($payload));}
$current_hashes=array();foreach($snapshot['state']['posts'] as $id=>$old){if(isset($old['current_hash'])){$current_hashes[$id]=offside_wf_hash($id);}}
$snapshots=array();$public_hashes=array();
foreach($snapshot['state']['posts'] as $id=>$old){foreach(array('_offside_wf_public','_offside_wf_candidate') as $key){$s=get_post_meta($id,$key,true);if(is_array($s)&&!empty($s['hash'])){$s['hash']=recovery_snapshot_hash($s);$snapshots[$id][$key]=$s;if($key==='_offside_wf_public'){$public_hashes[$id]=$s['hash'];}if($key==='_offside_wf_candidate'&&!empty($old['approval_valid'])&&$s['hash']!==$current_hashes[$id]){throw new RuntimeException('A valid source approval has divergent candidate payload: #'.$id);}}}}
offside_wf_internal(function()use($snapshots,$snapshot,$current_hashes,$public_hashes){foreach($snapshots as $id=>$fields){foreach($fields as $key=>$s){update_post_meta($id,$key,$s);}}foreach($snapshot['state']['posts'] as $id=>$old){
    if(!empty($old['reviewed_valid'])){update_post_meta($id,'_offside_wf_reviewed',$current_hashes[$id]);}
    if(!empty($old['approval_valid'])){update_post_meta($id,'_offside_wf_approval',$current_hashes[$id]);}
    if(!empty($old['base_valid'])){update_post_meta($id,'_offside_wf_base',$public_hashes[$old['origin']]);}
}});
$now=recovery_wp_state();
foreach($snapshot['state']['posts'] as $id=>$old){foreach(array('type','status','lang','translations','origin','applied','reviewed_valid','approval_valid','base_valid') as $key){if(array_key_exists($key,$old)&&$now['posts'][$id][$key]!==$old[$key]){throw new RuntimeException('Restored editorial invariant differs: #'.$id.' '.$key);}}}
if($now['roles']!==$snapshot['state']['roles']||$now['languages']!==$snapshot['state']['languages']){throw new RuntimeException('Restored roles or taxonomy translations differ.');}
if(function_exists('offside_mfa_after_restore')){offside_mfa_after_restore($local);}
file_put_contents($local.'/restore-migration.json',wp_json_encode(array('status'=>'passed','import_exact'=>true,'changed_environment_rows'=>$changed,'hash_mappings'=>count($current_hashes),'editorial_objects'=>count($now['posts']),'roles_preserved'=>true,'translations_preserved'=>true,'noindex'=>get_option('blog_public')==='0'),JSON_PRETTY_PRINT));
echo 'SQL import exact; environment URLs/paths and hashes migrated; roles/statuses/approval validity/Polylang preserved.'."\n";
