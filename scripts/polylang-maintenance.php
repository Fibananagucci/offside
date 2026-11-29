<?php
/** Local technical operator; native WordPress upgrader and vendor admin_init migrations. */
if(PHP_SAPI!=='cli'){exit(1);} set_time_limit(0);
$mode=$argv[1]??'';$root=realpath($argv[2]??'');$controller=realpath($argv[3]??'');
if(!$root||!$controller||!is_file($controller.'/AGENTS.md')||($root!==$controller&&!str_starts_with(str_replace('\\','/',$root),str_replace('\\','/',$controller).'/.local/restores/'))){throw new RuntimeException('Explicit source or isolated restore root required.');}
$local=$root.'/.local';$restore=is_file($local.'/restore.json')?json_decode(file_get_contents($local.'/restore.json'),true):null;$origin=$restore['origin']??'http://127.0.0.1:8080';
define('WP_ADMIN',true);$_SERVER['HTTP_HOST']=parse_url($origin,PHP_URL_HOST).':'.parse_url($origin,PHP_URL_PORT);$_SERVER['SERVER_PORT']=(string)parse_url($origin,PHP_URL_PORT);$_SERVER['REQUEST_URI']='/wp-admin/plugins.php';$_SERVER['REQUEST_METHOD']='GET';$GLOBALS['pagenow']='plugins.php';require $local.'/wordpress/wp-load.php';
if(wp_get_environment_type()!=='local'||home_url()!==$origin||realpath(OFFSIDE_MEDIA_ROOT)!==realpath($local.'/private-media')
  ||(int)$wpdb->get_var('SELECT @@port')!==(int)($restore['db_port']??3307)
  ||realpath($wpdb->get_var('SELECT @@datadir'))!==realpath($local.'/data')){throw new RuntimeException('Target identity mismatch.');}
require_once ABSPATH.'wp-admin/includes/admin.php';
$dir=$local.'/dep-01';wp_mkdir_p($dir);
function pu_state(){
 global $wpdb;$state=array('tables'=>array(),'schema'=>array(),'polylang'=>get_option('polylang'),'active'=>get_option('active_plugins'),'key_hash'=>defined('WP2FA_ENCRYPT_KEY')?hash('sha256',WP2FA_ENCRYPT_KEY):null,'media'=>array());
 foreach($wpdb->get_col('SHOW TABLES') as $table){
  if(!preg_match('/^[A-Za-z0-9_]+$/',$table)){throw new RuntimeException('Unexpected table name.');}
  $schema=$wpdb->get_row("SHOW CREATE TABLE `$table`",ARRAY_N);$state['schema'][$table]=hash('sha256',preg_replace('/AUTO_INCREMENT=\d+\s*/','',$schema[1]));
  $keys=$wpdb->get_results("SHOW KEYS FROM `$table` WHERE Key_name='PRIMARY'",ARRAY_A);usort($keys,fn($a,$b)=>(int)$a['Seq_in_index']<=>(int)$b['Seq_in_index']);if(!$keys){throw new RuntimeException('A table lacks a primary key.');}
  $order=implode(',',array_map(fn($k)=>'`'.$k['Column_name'].'`',$keys));
  foreach($wpdb->get_results("SELECT * FROM `$table` ORDER BY $order",ARRAY_A) as $row){$id=implode(':',array_map(fn($k)=>$row[$k['Column_name']],$keys));$columns=array_map(fn($v)=>hash('sha256',(string)$v),$row);$state['tables'][$table][$id]=array('hash'=>hash('sha256',serialize($row)),'columns'=>$columns,'name'=>$row['option_name']??$row['meta_key']??'','user'=>$row['user_id']??null);}
 }
 $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(OFFSIDE_MEDIA_ROOT,FilesystemIterator::SKIP_DOTS));foreach($it as $file){if($file->isFile()){$path=str_replace('\\','/',$file->getPathname());$state['media'][substr($path,strlen(str_replace('\\','/',OFFSIDE_MEDIA_ROOT))+1)]=hash_file('sha256',$path);}}ksort($state['media']);return $state;
}
try{
 if($mode==='before'){
  if(POLYLANG_VERSION!=='3.9.1'){throw new RuntimeException('Expected pre-update 3.9.1.');}
  if(is_file($dir.'/before.json')){throw new RuntimeException('Existing baseline preserved; choose a fresh target/generation.');}
  $state=pu_state();file_put_contents($dir.'/before.json',wp_json_encode($state,JSON_PRETTY_PRINT));echo "Pre-update row/schema/media fingerprints captured privately.\n";
 }elseif($mode==='apply'){
  $lock=json_decode(file_get_contents($controller.'/config/polylang-package.json'),true,512,JSON_THROW_ON_ERROR);$zip=$controller.'/.local/downloads/polylang.'.$lock['version'].'.zip';
  if(POLYLANG_VERSION!==$lock['previous_version']||!is_plugin_active('polylang/polylang.php')||!hash_equals($lock['sha256'],hash_file('sha256',$zip))){throw new RuntimeException('Version/active/package guard failed.');}
  $work=$dir.'/verified-package-'.bin2hex(random_bytes(4)).'.zip';
  if(!copy($zip,$work)||!hash_equals($lock['sha256'],hash_file('sha256',$work))){throw new RuntimeException('Cannot stage verified archive.');}
  $response=(object)array('response'=>array('polylang/polylang.php'=>(object)array('slug'=>'polylang','plugin'=>'polylang/polylang.php','new_version'=>$lock['version'],'package'=>$work)));
  add_filter('pre_site_transient_update_plugins',fn()=>$response,100);
  require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php';$skin=new Automatic_Upgrader_Skin();$upgrader=new Plugin_Upgrader($skin);
  ob_start();$result=$upgrader->bulk_upgrade(array('polylang/polylang.php'),array('clear_update_cache'=>false));$feedback=ob_get_clean();file_put_contents($dir.'/native-upgrader.log',$feedback);
  if(empty($result['polylang/polylang.php'])||is_wp_error($result['polylang/polylang.php'])){throw new RuntimeException('Native Plugin_Upgrader failed; inspect private logs before reopening.');}
  echo "Native Plugin_Upgrader completed; re-bootstrap required.\n";
 }elseif($mode==='migrate'){
  // Technical CLI runs the normal hook on a separate bootstrap with new code.
  // No session, receipt, enrollment or user credential is manufactured.
  if(POLYLANG_VERSION!=='3.9.2'){throw new RuntimeException('New package is not loaded.');}
  do_action('admin_init');
  // Polylang persists its in-memory options on WordPress shutdown.
  if((PLL()->options['version']??'')!==POLYLANG_VERSION){throw new RuntimeException('Native Polylang option migration incomplete.');}
  echo "Native admin_init migration completed; the next process will verify persisted options.\n";
 }elseif($mode==='verify'){
  $before=json_decode(file_get_contents($dir.'/before.json'),true,512,JSON_THROW_ON_ERROR);$after=pu_state();$changes=array();$violations=array();
  foreach(array_unique(array_merge(array_keys($before['tables']),array_keys($after['tables']))) as $table){foreach(array_unique(array_merge(array_keys($before['tables'][$table]??array()),array_keys($after['tables'][$table]??array()))) as $id){$a=$before['tables'][$table][$id]??null;$b=$after['tables'][$table][$id]??null;if(($a['hash']??null)!==($b['hash']??null)){$columns=array();foreach(array_unique(array_merge(array_keys($a['columns']??array()),array_keys($b['columns']??array()))) as $c){if(($a['columns'][$c]??null)!==($b['columns'][$c]??null)){$columns[]=$c;}}$changes[]=array('table'=>$table,'id'=>$id,'name'=>$b['name']??$a['name']??'','columns'=>$columns);if($table!==$GLOBALS['wpdb']->options){$violations[]='Non-option row changed: '.$table.' #'.$id;}}}}
  $old=$before['polylang'];$new=$after['polylang'];unset($old['version'],$old['previous_version'],$new['version'],$new['previous_version']);
  if(POLYLANG_VERSION!=='3.9.2'||($after['polylang']['version']??'')!==POLYLANG_VERSION||($after['polylang']['previous_version']??'')!=='3.9.1'){$violations[]='Native Polylang migration was not persisted.';}
  if($old!==$new){$violations[]='Language/URL/sync/menu settings changed.';}
  if($before['schema']!==$after['schema']){$violations[]='Database schema changed.';}
  if($before['active']!==$after['active']){$violations[]='Active plugins/order changed.';}
  if($before['media']!==$after['media']){$violations[]='Raw/clean/receipt files changed.';}
  if($before['key_hash']!==$after['key_hash']){$violations[]='Effective MFA key changed.';}
  foreach ($changes as $row) {
      if ($row['table'] === $GLOBALS['wpdb']->options && $row['name'] !== 'polylang'
          && ! str_starts_with($row['name'], '_transient_') && ! str_starts_with($row['name'], '_site_transient_')) {
          $violations[] = 'Unexpected option changed: ' . $row['name'];
      }
  }
  $report=array('status'=>$violations?'failed':'passed','version'=>POLYLANG_VERSION,'database_option_version'=>$after['polylang']['version']??null,'changed_rows'=>$changes,'violations'=>$violations,'schema_unchanged'=>$before['schema']===$after['schema'],'media_files'=>count($after['media']),'media_unchanged'=>$before['media']===$after['media'],'all_non_option_rows_unchanged'=>!array_filter($changes,fn($r)=>$r['table']!==$GLOBALS['wpdb']->options),'owner_and_all_user_rows_unchanged'=>!array_filter($changes,fn($r)=>in_array($r['table'],array($GLOBALS['wpdb']->users,$GLOBALS['wpdb']->usermeta),true)),'effective_mfa_key_unchanged'=>$before['key_hash']===$after['key_hash']);
  file_put_contents($dir.'/update-verification.json',wp_json_encode($report,JSON_PRETTY_PRINT));echo wp_json_encode($report,JSON_PRETTY_PRINT)."\n";if($violations){exit(1);}
 }else{throw new RuntimeException('Choose before, apply, migrate or verify.');}
}catch(Throwable $e){fwrite(STDERR,'Polylang maintenance failed: '.$e->getMessage()."\n");exit(1);}
