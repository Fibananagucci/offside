<?php
/** Initial acceptance of the fresh four-account demo; synthetic objects are removed. */
if(PHP_SAPI!=='cli'){exit(1);}
require __DIR__.'/load-local-wordpress.php';
require __DIR__.'/mfa-test-lib.php';
$root=dirname(__DIR__);$local=$root.'/.local';
set_exception_handler(function($e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);});
$checks=[];
function dt_ok($ok,$label){global $checks;if(!$ok){throw new RuntimeException('FAIL: '.$label);}$checks[]=$label;}
if(!is_file($local.'/demo-installed.json')){throw new RuntimeException('Installed demo marker required');}
$data=json_decode(str_replace('{{DEMO_ORIGIN}}',home_url(),file_get_contents($root.'/demo/data.json')),true,512,JSON_THROW_ON_ERROR);
$accounts=json_decode(file_get_contents($local.'/demo-accounts.json'),true,512,JSON_THROW_ON_ERROR);
dt_ok(count(get_users())===4&&count($accounts)===4,'Exactly four accounts');
dt_ok((get_option('offside_mfa_policy')['mode']??'')==='optional-demo','Voluntary MFA policy');
dt_ok(defined('OFFSIDE_MFA_KEY_MANAGED')&&get_option('wp_2fa_secret_key',null)===null,'New private key stays outside the database');
foreach($accounts as $role=>$a){dt_ok(get_userdata($a['id'])->roles===[$a['role']],$role.' role');dt_ok(!get_user_meta($a['id'],'wp_2fa_enabled_methods',true),$role.' initially has no factor');}
function dt_nonce($c,$id){
    wp_cache_delete($id,'user_meta');
    foreach(curl_getinfo($c,CURLINFO_COOKIELIST) as $line){$p=explode("\t",$line);if(count($p)!==7||$p[5]!==LOGGED_IN_COOKIE){continue;}$cookie=rawurldecode($p[6]);if((int)wp_validate_auth_cookie($cookie,'logged_in')!==$id){continue;}$_COOKIE[LOGGED_IN_COOKIE]=$cookie;wp_set_current_user($id);return wp_create_nonce('wp_rest');}
    throw new RuntimeException('Native session cookie missing');
}
function dt_api($role,$path,$method='GET',$data=null){
    global $clients,$nonces;
    return mf_http($clients[$role],$path,$data,$data!==null,['X-WP-Nonce: '.$nonces[$role]]);
}
$clients=[];$nonces=[];
foreach($accounts as $role=>$a){$c=mf_client();$r=mf_password($c,$a);dt_ok($r['status']===200&&str_contains($r['body'],'wpadminbar')&&!str_contains($r['body'],'wp-auth-nonce'),$role.' password-only login');$clients[$role]=$c;$nonces[$role]=dt_nonce($c,(int)$a['id']);$me=dt_api($role,'/wp-json/wp/v2/users/me');dt_ok($me['status']===200&&(int)($me['json']['id']??0)===(int)$a['id'],$role.' cookie and nonce REST');}
$anon=mf_client();$public=[];
foreach($data['investigations'] as $row){
    $id=$row['id'];$snapshot=offside_wf_publication($id);$public[$id]=hash('sha256',serialize($snapshot));
    dt_ok($snapshot&&get_post_status($id)==='publish'&&pll_get_post_language($id)===$row['language'],'Approved story '.$id);
    $http=mf_http($anon,get_permalink($id));dt_ok($http['status']===200&&str_contains($http['headers']['x-robots-tag']??'','noindex'),'Public noindex article '.$id);
    foreach($row['translations'] as $lang=>$other){dt_ok((int)pll_get_post($id,$lang)===$other,'Translation '.$id.' '.$lang);}
    foreach($snapshot['related']??[] as $related){dt_ok(get_post_status($related['id'])==='publish'&&pll_get_post_language($related['id'])===$row['language'],'Related story '.$id);}
}
foreach($data['pages'] as $row){dt_ok(mf_http($anon,get_permalink($row['id']))['status']===200,'Service Page '.$row['id']);}
foreach($data['media'] as $row){$r=mf_http($anon,wp_get_attachment_url($row['id']));$receipt=offside_clean_cached(get_attached_file($row['id']));dt_ok($r['status']===200&&!is_wp_error($receipt)&&hash('sha256',$r['body'])===$receipt['sha256'],'Clean media receipt '.$row['id']);}
foreach(['/','/en/','/investigations/','/en/investigations/','/investigations/page/2/','/en/investigations/page/2/'] as $path){dt_ok(mf_http($anon,$path)['status']===200,'Route '.$path);}
$video=dt_api('journalist','/wp-json/oembed/1.0/proxy?url='.rawurlencode('https://vimeo.com/1084537'));
dt_ok($video['status']===200&&str_contains($video['json']['html']??'','autoplay=0'),'Vimeo insertion without automatic playback');
$temps=[];$journalist=$accounts['journalist'];$enrolled=false;
try{
    $body=['title'=>'DEMO ACCEPTANCE disposable','content'=>'<!-- wp:paragraph --><p>Synthetic demo acceptance.</p><!-- /wp:paragraph -->','status'=>'draft','lang'=>'uk'];
    $draft=dt_api('publisher','/wp-json/wp/v2/investigations','POST',$body);dt_ok($draft['status']===201,'Publisher creates a private draft');$foreign=(int)$draft['json']['id'];$temps[]=$foreign;
    dt_ok(dt_api('journalist','/wp-json/wp/v2/investigations/'.$foreign)['status']===403,'Journalist cannot read another account draft');
    $hidden=mf_http($anon,'/wp-json/wp/v2/investigations/'.$foreign);dt_ok(in_array($hidden['status'],[401,403,404],true)&&!str_contains($hidden['body'],'DEMO ACCEPTANCE'),'Anonymous draft denied without content');
    $draft=dt_api('journalist','/wp-json/wp/v2/investigations','POST',$body);dt_ok($draft['status']===201,'Journalist creates a draft');$id=(int)$draft['json']['id'];$temps[]=$id;
    foreach([['journalist','submit'],['editor','ready'],['publisher','approve'],['publisher','publish']] as [$role,$operation]){$r=dt_api($role,'/wp-json/offside/v1/workflow/'.$id,'POST',['operation'=>$operation]);dt_ok($r['status']===200,$role.' '.$operation.' through HTTP');}
    $new=dt_api('publisher','/wp-json/wp/v2/investigations/'.$id);dt_ok($new['status']===200&&$new['json']['status']==='publish','HTTP workflow ends in a publication');
    $old=dt_api('journalist','/wp-json/wp/v2/investigations/'.$id,'POST',['title'=>'Must not replace publication']);dt_ok($old['status']>=400,'Published content cannot be overwritten directly');
    $seed=mf_enroll($clients['journalist'],$journalist);$enrolled=true;wp_cache_delete($journalist['id'],'user_meta');
    dt_ok(get_user_meta($journalist['id'],'wp_2fa_enabled_methods',true)==='totp','Native voluntary MFA enrollment');
    dt_ok(dt_api('journalist','/wp-json/wp/v2/users/me')['status']>=400,'Pre-enrollment session cannot bypass MFA');
    $fresh=mf_client();$challenge=mf_password($fresh,$journalist);dt_ok(str_contains($challenge['body'],'wp-auth-nonce'),'Voluntary account now requires a code');
    $done=mf_factor($fresh,$challenge,WP2FA\Authenticator\Authentication::calc_totp($seed));unset($seed);dt_ok(str_contains($done['body'],'wpadminbar'),'Native optional TOTP login');
    $accesshash=hash_file('sha256',$local.'/demo-accounts.json');$installedhash=hash_file('sha256',$local.'/demo-installed.json');
    $rerun=defined('OFFSIDE_CONTAINER_DEMO')&&OFFSIDE_CONTAINER_DEMO
        ? [PHP_BINARY,$root.'/container/bootstrap.php']
        : ['powershell','-NoProfile','-ExecutionPolicy','Bypass','-File',$root.'/scripts/setup-demo.ps1','-NoOpen'];
    $pipes=[];$process=proc_open($rerun,[0=>['pipe','r'],1=>['file',$local.'/demo-rerun.log','w'],2=>['file',$local.'/demo-rerun-errors.log','w']],$pipes,null,null,['bypass_shell'=>true]);
    if(!is_resource($process)){throw new RuntimeException('Cannot test repeated start');}fclose($pipes[0]);dt_ok(proc_close($process)===0,'Repeat starter succeeds');
    wp_cache_delete($journalist['id'],'user_meta');dt_ok(get_user_meta($journalist['id'],'wp_2fa_enabled_methods',true)==='totp','Repeat starter preserves voluntary factor');
    dt_ok(hash_file('sha256',$local.'/demo-accounts.json')===$accesshash&&hash_file('sha256',$local.'/demo-installed.json')===$installedhash,'Repeat starter preserves credentials and installation');
}finally{
    WP2FA\Admin\Helpers\User_Helper::remove_2fa_for_user(get_userdata($journalist['id']));WP2FA\Methods\TOTP::clear_pending_key(get_userdata($journalist['id']));WP2FA\Authenticator\Login::delete_login_nonce($journalist['id']);WP_Session_Tokens::get_instance($journalist['id'])->destroy_all();
    foreach($temps as $id){$p=get_post($id);if($p&&$p->post_type==='investigation'&&str_starts_with($p->post_title,'DEMO ACCEPTANCE')){offside_wf_internal(static fn()=>wp_delete_post($id,true));}}
}
foreach($public as $id=>$hash){dt_ok(hash('sha256',serialize(offside_wf_publication($id)))===$hash,'Original demo snapshot unchanged '.$id);}
foreach($accounts as $a){wp_cache_delete($a['id'],'user_meta');dt_ok(!get_user_meta($a['id'],'wp_2fa_enabled_methods',true),'Initial no-factor state restored '.$a['role']);}
dt_ok((int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}")===4,'Final account count four');
dt_ok((int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='investigation' AND post_status='publish'")===27,'Final published demo count 27');
$report=['status'=>'passed','checks'=>$checks,'accounts'=>4,'published_demo_versions'=>27,'initial_mfa_factors'=>0,'voluntary_enrollment_and_repeat_start_verified'=>true,'scope'=>defined('OFFSIDE_CONTAINER_DEMO')&&OFFSIDE_CONTAINER_DEMO ? 'Fresh Linux Docker installation; HTTP/CLI, not browser visual acceptance' : 'Fresh local Windows installation, existing verified runtimes reused; HTTP/CLI, not browser visual acceptance or fresh network download'];
file_put_contents($local.'/demo-verification.json',wp_json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
echo wp_json_encode(['status'=>'passed','checks'=>count($checks),'accounts'=>4,'demo_versions'=>27,'factors_after_test'=>0,'repeat_start_preserves_voluntary_mfa'=>true]).PHP_EOL;
