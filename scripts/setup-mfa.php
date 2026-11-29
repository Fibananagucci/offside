<?php
/** CLI rollout; never enrolls existing users with an agent-controlled secret. */
if(PHP_SAPI!=='cli'){exit(1);} define('WP_ADMIN',true);require __DIR__.'/load-local-wordpress.php';require_once ABSPATH.'wp-admin/includes/plugin.php';
$mode=$argv[1]??'pilot';if(!in_array($mode,array('pilot','enforce'),true)){throw new RuntimeException('Invalid MFA setup mode.');}
if($mode==='pilot'&&get_option('offside_mfa_rollout')==='enforce'){throw new RuntimeException('Refusing to downgrade an enforced site to pilot.');}
if(!is_plugin_active('wp-2fa/wp-2fa.php')){$result=activate_plugin('wp-2fa/wp-2fa.php');if(is_wp_error($result)){throw new RuntimeException('WP 2FA activation failed.');}}
if(!class_exists('WP2FA\\WP2FA')||WP_2FA_VERSION!=='4.3.0'){throw new RuntimeException('Pinned WP 2FA required.');}
$path=dirname(__DIR__).'/.local/mfa/fixtures.json';$fixtures=is_file($path)?json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR):array();
foreach(array('admin'=>'administrator','journalist'=>'offside_journalist','journalist_other'=>'offside_journalist','editor'=>'offside_editor','publisher'=>'offside_publisher','browser'=>'offside_journalist','unenrolled'=>'offside_journalist') as $key=>$role){
    if(isset($fixtures[$key])){if(!get_user_meta($fixtures[$key]['id'],'offside_mfa_fixture',true)){throw new RuntimeException('Existing fixture is not marked synthetic; refusing to alter it.');}continue;}$login='offside_mfa_'.$key;if(username_exists($login)){throw new RuntimeException('Fixture login exists without its credentials; refusing overwrite.');}
    $password=bin2hex(random_bytes(24));$id=wp_insert_user(array('user_login'=>$login,'user_pass'=>$password,'user_email'=>$login.'@offside.invalid','display_name'=>'SYNTHETIC MFA '.$key,'role'=>$role));if(is_wp_error($id)){throw new RuntimeException('Fixture creation failed.');}
    update_user_meta($id,'offside_mfa_fixture',true);$fixtures[$key]=array('id'=>$id,'login'=>$login,'password'=>$password,'role'=>$role);
}
file_put_contents($path,wp_json_encode($fixtures,JSON_PRETTY_PRINT));
if($mode==='enforce'){
    $proof=dirname(__DIR__).'/.local/mfa/verification.json';if(!is_file($proof)||json_decode(file_get_contents($proof),true)['status']!=='passed'){throw new RuntimeException('Pilot acceptance must pass before enforcing existing users.');}
    if(!WP2FA\Admin\Helpers\User_Helper::is_user_using_two_factor($fixtures['admin']['id'])){throw new RuntimeException('A tested enrolled administrator is required before rollout.');}
}
$policy=WP2FA\WP2FA::get_default_settings();
$policy=array_merge($policy,array('enable_totp'=>'enable_totp','enable_email'=>'','enable_passkeys'=>'','backup_codes_enabled'=>'yes','enforcement-policy'=>$mode==='enforce'?'all-users':'certain-roles-only','enforced_users'=>$mode==='pilot'?array_column($fixtures,'login'):array(),'enforced_roles'=>array(),'excluded_roles'=>array(),'excluded_users'=>array(),'grace-policy'=>'no-grace-period','limit_access'=>true,'re-login-2fa-show'=>'re-login-2fa','skip_2fa_for_passkeys'=>0,'trust_managewp_login'=>''));
WP2FA\WP2FA::update_plugin_settings($policy);
// This upstream switch disables ONLY wp-2fa-methods/v1 headless login endpoints.
// class-wp2fa.php gates Endpoints::init(); it does not disable native wp/v2 REST.
// Gutenberg's nonce/cookie REST and the Offside workflow API remain enabled.
$general=get_option(WP_2FA_SETTINGS_NAME,array());$general=is_array($general)?$general:array();$general['disable_rest']=true;WP2FA\WP2FA::update_plugin_settings($general,false,WP_2FA_SETTINGS_NAME);
if(function_exists('offside_mfa_revoke_sessions')){update_option('offside_mfa_policy',array('all'=>$mode==='enforce','users'=>array_column($fixtures,'id')),false);offside_mfa_revoke_sessions();}
update_option('offside_mfa_rollout',$mode,false);
echo 'WP 2FA 4.3.0 configured: '.$mode.'. Existing passwords/roles/content unchanged; fixture access is private, not printed.'."\n";
