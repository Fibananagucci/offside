<?php
/** CLI-only HTTP helpers. Never log HTML, cookies, OTPs, seeds or recovery codes. */
if(PHP_SAPI!=='cli'){exit(1);}
function mf_client(){ $c=curl_init();curl_setopt_array($c,array(CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>5,CURLOPT_TIMEOUT=>45,CURLOPT_COOKIEFILE=>''));return $c; }
function mf_http($c,$path,$data=null,$json=false,$headers=array()){
    $url=str_starts_with($path,'http')?$path:home_url($path);if(!str_starts_with($url,home_url('/'))){throw new RuntimeException('MFA test refuses a foreign origin.');}
    $response_headers=array();curl_setopt_array($c,array(CURLOPT_URL=>$url,CURLOPT_HTTPGET=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_HEADERFUNCTION=>function($c,$line)use(&$response_headers){$p=explode(':',$line,2);if(count($p)===2){$response_headers[strtolower(trim($p[0]))]=trim($p[1]);}return strlen($line);}));
    if($data!==null){curl_setopt($c,CURLOPT_POST,true);curl_setopt($c,CURLOPT_POSTFIELDS,$json?wp_json_encode($data):http_build_query($data));curl_setopt($c,CURLOPT_HTTPHEADER,array_merge($headers,array('Content-Type: '.($json?'application/json':'application/x-www-form-urlencoded'))));}
    $body=curl_exec($c);if($body===false){throw new RuntimeException('MFA test HTTP failure (cURL '.curl_errno($c).').');}return array('status'=>curl_getinfo($c,CURLINFO_HTTP_CODE),'url'=>curl_getinfo($c,CURLINFO_EFFECTIVE_URL),'body'=>$body,'json'=>json_decode($body,true),'headers'=>$response_headers);
}
function mf_password($c,$account){mf_http($c,'/wp-login.php');return mf_http($c,'/wp-login.php',array('log'=>$account['login'],'pwd'=>$account['password'],'testcookie'=>'1','redirect_to'=>admin_url()));}
function mf_hidden($body){$d=new DOMDocument();@$d->loadHTML('<?xml encoding="UTF-8">'.$body);$out=array();foreach($d->getElementsByTagName('input')as $el){if($el->getAttribute('type')==='hidden'){$out[$el->getAttribute('name')]=$el->getAttribute('value');}}return $out;}
function mf_wizard($body){preg_match_all('/var wp2faWizardData\s*=\s*(\{[^\r\n]*\});/',$body,$matches);foreach(array_reverse($matches[1]??array()) as $raw){$v=json_decode($raw,true);if(isset($v['totpData'])&&!empty($v['nonce'])){return $v;}}throw new RuntimeException('Native MFA wizard data missing.');}
function mf_enroll($c,$account){
    $page=mf_http($c,'/wp-admin/profile.php');$w=mf_wizard($page['body']);$key=$w['totpData']['totpKey']??'';if(!$key){throw new RuntimeException('Native setup key missing.');}
    $code=WP2FA\Authenticator\Authentication::calc_totp($key);$x=mf_http($c,'/wp-admin/admin-ajax.php',array('action'=>'validate_authcode_via_ajax','_wpnonce'=>$w['nonce'],'form'=>array('wp-2fa-totp-key'=>$key,'wp-2fa-totp-authcode'=>$code,'wp_2fa_enabled_methods'=>'totp')));
    if(empty($x['json']['success'])){throw new RuntimeException('Native AJAX MFA enrollment failed.');}return $key;
}
function mf_factor($c,$challenge,$code,$backup=false){$fields=mf_hidden($challenge['body']);$fields['provider']=$backup?'backup_codes':'totp';$fields[$backup?'wp-2fa-backup-code':'authcode']=$code;return mf_http($c,'/wp-login.php?action=validate_2fa',$fields);}
function offside_mfa_test_login($c,$account){
    if(empty($account['id'])||!get_user_meta($account['id'],'offside_mfa_fixture',true)){throw new RuntimeException('Only marked synthetic accounts may use automated MFA.');}
    $challenge=mf_password($c,$account);if(!str_contains($challenge['body'],'wp-auth-nonce')){throw new RuntimeException('MFA challenge missing.');}
    $codes=WP2FA\Methods\Backup_Codes::generate_codes(get_userdata($account['id']));$done=mf_factor($c,$challenge,$codes[0],true);if(!str_contains($done['body'],'wpadminbar')){throw new RuntimeException('Native backup-code MFA login failed.');}
    if(in_array('administrator',get_userdata($account['id'])->roles,true)){file_put_contents(dirname(__DIR__).'/.local/mfa/test-admin-recovery.json',wp_json_encode(array('id'=>$account['id'],'unused_test_codes'=>array_slice($codes,1)),JSON_PRETTY_PRINT));}
    return $done;
}
