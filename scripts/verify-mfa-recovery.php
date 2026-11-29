<?php
if(PHP_SAPI!=='cli'){exit(1);}define('WP_ADMIN',true);require __DIR__.'/load-local-wordpress.php';require __DIR__.'/mfa-test-lib.php';
$file=dirname(__DIR__).'/.local/mfa/fixtures.json';$all=json_decode(file_get_contents($file),true);$a=$all['admin'];if(!get_user_meta($a['id'],'offside_mfa_fixture',true)){throw new RuntimeException('Synthetic administrator required.');}
$c=mf_client();offside_mfa_test_login($c,$a);$policy=get_option('offside_mfa_policy');$roles=get_userdata($a['id'])->roles;$checks=array();
function mr_check($ok,$label){global $checks;if(!$ok){throw new RuntimeException($label);}$checks[]=$label;echo 'PASS: '.$label."\n";}
try{
    $pipes=array();$p=proc_open(array(PHP_BINARY,'-c',php_ini_loaded_file(),__DIR__.'/recover-mfa.php',dirname(__DIR__),(string)$a['id']),array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$pipes,null,null,array('bypass_shell'=>true));fclose($pipes[0]);$output=stream_get_contents($pipes[1]);fclose($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[2]);mr_check(proc_close($p)===0,'Trusted CLI single-administrator recovery completes');
    $old=mf_http($c,'/wp-admin/');mr_check(str_contains($old['url'],'wp-login.php'),'Recovery revokes old administrator session');
    wp_cache_delete($a['id'],'user_meta');mr_check(get_userdata($a['id'])->roles===$roles&&get_option('offside_mfa_policy')===$policy,'Recovery preserves roles and global enforcement');
    $fresh=mf_client();$start=mf_password($fresh,$a);$editor=mf_http($fresh,'/wp-admin/post-new.php?post_type=investigation');mr_check(!str_contains($editor['body'],'wp-block-editor'),'Recovered password alone cannot reach CMS');
    $all['admin']['seed']=mf_enroll($fresh,$a);file_put_contents($file,wp_json_encode($all,JSON_PRETTY_PRINT));$c=mf_client();$done=offside_mfa_test_login($c,$a);mr_check(str_contains($done['body'],'wpadminbar'),'Recovered administrator re-enrolls through native AJAX and completes MFA');
    $status='passed';
}catch(Throwable $e){$status='failed';$error=$e->getMessage();echo 'FAIL: '.$error."\n";}
file_put_contents(dirname($file).'/recovery-verification.json',wp_json_encode(array('status'=>$status,'checks'=>$checks,'browser_acceptance'=>false,'error'=>$status==='failed'?$error:null),JSON_PRETTY_PRINT));exit($status==='passed'?0:1);
