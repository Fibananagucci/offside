<?php
if(PHP_SAPI!=='cli'){exit(1);}define('WP_ADMIN',true);require __DIR__.'/load-local-wordpress.php';require __DIR__.'/mfa-test-lib.php';
$file=dirname(__DIR__).'/.local/mfa/fixtures.json';$accounts=json_decode(file_get_contents($file),true);$report=array('status'=>'running','checked_at'=>gmdate(DATE_ATOM),'checks'=>array(),'browser_acceptance'=>false);
function mf_check($condition,$label){global $report;if(!$condition){throw new RuntimeException($label);}$report['checks'][]=$label;echo 'PASS: '.$label."\n";}
if(($argv[1]??'')==='baseline'){
    $a=$accounts['journalist'];$c=mf_client();mf_password($c,$a);$accounts['journalist']['seed']=mf_enroll($c,$a);file_put_contents($file,wp_json_encode($accounts,JSON_PRETTY_PRINT));
    $x=mf_http($c,'/wp-admin/post-new.php?post_type=investigation');$gap=$x['status']===200&&str_contains($x['body'],'wp-block-editor');file_put_contents(dirname($file).'/baseline.json',wp_json_encode(array('native_enrollment'=>true,'old_password_only_session_can_load_editor'=>$gap,'browser_acceptance'=>false),JSON_PRETTY_PRINT));echo $gap?'REPRODUCED: pre-enrollment password session can still load editor; session enforcement required.'."\n":'Native session rejected after enrollment.'."\n";exit;
}
try{
    foreach(array('admin','journalist','journalist_other','editor','publisher')as $who){
        $a=$accounts[$who];$c=mf_client();$challenge=mf_password($c,$a);
        if(!WP2FA\Admin\Helpers\User_Helper::is_user_using_two_factor($a['id'])){$accounts[$who]['seed']=mf_enroll($c,$a);file_put_contents($file,wp_json_encode($accounts,JSON_PRETTY_PRINT));$c=mf_client();$challenge=mf_password($c,$a);}
        mf_check(str_contains($challenge['body'],'wp-auth-nonce'),$who.' requires second factor after password');
        $seed=$accounts[$who]['seed'];$last=(int)get_user_meta($a['id'],'wp_2fa_last_totp_step',true);while((int)floor(time()/30)<=$last){usleep(200000);}
        $totp=WP2FA\Authenticator\Authentication::calc_totp($seed);$totp_client=mf_client();$totp_challenge=mf_password($totp_client,$a);$totp_done=mf_factor($totp_client,$totp_challenge,$totp);mf_check(str_contains($totp_done['body'],'wpadminbar'),$who.' native password + TOTP login succeeds');
        $blocked=mf_http($c,'/wp-admin/edit.php?post_type=investigation');mf_check(str_contains($blocked['url'],'wp-login.php')&&!str_contains($blocked['body'],'wp-list-table'),$who.' incomplete MFA cannot reach CMS');
        $bad=mf_factor($c,$challenge,'invalid');mf_check(str_contains($bad['body'],'wp-auth-nonce')&&!str_contains($bad['body'],'wpadminbar'),$who.' invalid factor refused');
        // Use a fresh transaction after wrong code; separate one-time recovery login.
        $c=mf_client();$done=offside_mfa_test_login($c,$a);mf_check(str_contains($done['body'],'wpadminbar'),$who.' full MFA login succeeds');
        $editor=mf_http($c,'/wp-admin/post-new.php?post_type=investigation');mf_check($editor['status']===200&&str_contains($editor['body'],'wp-block-editor'),$who.' Gutenberg document available after MFA');
        $clients[$who]=$c;preg_match('/createNonceMiddleware\(\s*["\x27]([a-f0-9]+)["\x27]/',$editor['body'],$nonce);$nonces[$who]=$nonce[1]??'';
    }
    // One-time backup code consumption, including a fresh login transaction.
    $a=$accounts['journalist'];$codes=WP2FA\Methods\Backup_Codes::generate_codes(get_userdata($a['id']));$one=mf_client();$first=mf_factor($one,mf_password($one,$a),$codes[0],true);mf_check(str_contains($first['body'],'wpadminbar'),'Unused backup code grants full MFA session');$two=mf_client();$reuse=mf_factor($two,mf_password($two,$a),$codes[0],true);mf_check(str_contains($reuse['body'],'Invalid backup code')&&!str_contains($reuse['body'],'wpadminbar'),'Used backup code rejected in a fresh transaction');
    $blank=mf_client();$empty=mf_factor($blank,mf_password($blank,$a),'');mf_check(!str_contains($empty['body'],'wpadminbar'),'Missing second factor does not authenticate');
    mf_check(!wp_is_application_passwords_available()&&!wp_is_application_passwords_available_for_user(get_userdata($a['id'])),'Application passwords unavailable');
    $basic=mf_client();$basic_result=mf_http($basic,'/wp-json/wp/v2/users/me',null,false,array('Authorization: Basic '.base64_encode($a['login'].':'.$a['password'])));mf_check($basic_result['status']>=400&&!isset($basic_result['json']['id']),'REST regular-password Basic cannot bypass MFA');
    require_once ABSPATH.WPINC.'/class-IXR.php';$request=new IXR_Request('wp.getUsersBlogs',array($a['login'],$a['password']));$rpc_client=mf_client();curl_setopt_array($rpc_client,array(CURLOPT_URL=>home_url('/xmlrpc.php'),CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$request->getXml(),CURLOPT_HTTPHEADER=>array('Content-Type: text/xml')));$rpc_body=curl_exec($rpc_client);mf_check(str_contains($rpc_body,'<fault>')&&!str_contains($rpc_body,'<name>blogid</name>'),'Real credentialed XML-RPC request refused');
    $temporary=WP_Application_Passwords::create_new_application_password($a['id'],array('name'=>'SYNTHETIC MFA DENIAL TEST'));if(is_wp_error($temporary)){throw new RuntimeException('Cannot prepare historical application-password denial fixture.');}
    $historical=mf_http(mf_client(),'/wp-json/wp/v2/users/me',null,false,array('Authorization: Basic '.base64_encode($a['login'].':'.$temporary[0])));WP_Application_Passwords::delete_application_password($a['id'],$temporary[1]['uuid']);mf_check($historical['status']>=400&&!isset($historical['json']['id']),'Existing application password also cannot bypass MFA; synthetic credential revoked');
    $routes=rest_get_server()->get_routes();mf_check(!array_filter(array_keys($routes),fn($route)=>str_starts_with($route,'/wp-2fa-methods/')),'Unused plugin headless MFA REST disabled');
    mf_check(isset($routes['/wp/v2/investigations'])&&isset($routes['/offside/v1/workflow/(?P<id>\d+)']),'Native Gutenberg and Offside REST remain registered');
    $un=mf_client();mf_password($un,$accounts['unenrolled']);$un_rest=mf_http($un,'/wp-json/wp/v2/users/me');mf_check($un_rest['status']>=400&&!isset($un_rest['json']['id']),'Unenrolled password session cannot use authenticated REST');$profile=mf_http($un,'/wp-admin/profile.php');$fields=mf_hidden($profile['body']);$fields['action']='update';$fields['user_id']=$accounts['unenrolled']['id'];$fields['nickname']='SYNTHETIC MUST NOT SAVE';$fields['email']=get_userdata($accounts['unenrolled']['id'])->user_email;$un_post=mf_http($un,'/wp-admin/profile.php',$fields);wp_cache_delete($accounts['unenrolled']['id'],'user_meta');mf_check(get_user_meta($accounts['unenrolled']['id'],'nickname',true)!=='SYNTHETIC MUST NOT SAVE','Unenrolled normal profile POST with a real form nonce cannot change data');
    offside_mfa_revoke_sessions();foreach($clients as $who=>$client){$old=mf_http($client,'/wp-admin/edit.php?post_type=investigation');mf_check(str_contains($old['url'],'wp-login.php')&&!str_contains($old['body'],'wp-list-table'),$who.' previously open MFA session revoked on policy epoch change');}
    $report['status']='passed';
}catch(Throwable $e){$report['status']='failed';$report['error']=$e->getMessage();echo 'FAIL: '.$e->getMessage()."\n";}
file_put_contents(dirname($file).'/verification.json',wp_json_encode($report,JSON_PRETTY_PRINT));echo 'MFA checks: '.count($report['checks']).'; '.$report['status']."\n";exit($report['status']==='passed'?0:1);
