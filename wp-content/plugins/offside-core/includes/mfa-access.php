<?php
/** Access policy integration; factor verification belongs exclusively to WP 2FA. */
defined('ABSPATH') || exit;
function offside_mfa_scope($user){
    if (!$user instanceof WP_User || !$user->ID) { return false; }
    $p=get_option('offside_mfa_policy',array());
    // Voluntary enrollment still requires a genuine factor-authenticated session.
    return !empty($p['all']) || in_array((int)$user->ID,array_map('intval',$p['users']??array()),true)
        || get_user_meta($user->ID,'wp_2fa_enabled_methods',true)==='totp';
}
function offside_mfa_access_allowed($id){
    $user=get_userdata($id);
    return $user instanceof WP_User && $user->ID && (!offside_mfa_scope($user) || offside_mfa_verified($id));
}
function offside_mfa_verified($id,$token=''){$token=$token?:wp_get_session_token();if(!$token||!class_exists('WP2FA\\WP2FA')||get_user_meta($id,'wp_2fa_enabled_methods',true)!=='totp'){return false;}$s=WP_Session_Tokens::get_instance($id)->get($token);return isset($s['offside_mfa_epoch'])&&(int)$s['offside_mfa_epoch']===(int)get_option('offside_mfa_epoch',1);}
function offside_mfa_setup_request($id){
 if(!class_exists('WP2FA\\Admin\\Helpers\\User_Helper') || get_user_meta($id,'wp_2fa_enabled_methods',true)){return false;}
 $path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);$method=$_SERVER['REQUEST_METHOD']??'GET';
 $base=parse_url(rtrim(get_option('siteurl'),'/').'/wp-admin/',PHP_URL_PATH);
 if($path===$base.'profile.php'&&$method==='GET'){return true;}
 if($path===$base.'admin.php'&&($_GET['page']??'')==='wp-2fa-setup'&&$method==='GET'){return true;}
 if($path===$base.'admin-ajax.php'){
  if(($_REQUEST['action']??'')==='heartbeat'){
   // Keep the enrollment page's auth-check alive; no editor/lock payloads.
   $data=$_POST['data']??array();
   return ($_POST['screen_id']??'')==='profile'&&is_array($data)&&!array_diff(array_keys($data),array('wp-auth-check','wp-refresh-nonces'));
  }
  return in_array($_REQUEST['action']??'',array('validate_authcode_via_ajax','regenerate_authentication_key','wp2fa_dismiss_required_intro','wp2fa_run_ajax_generate_json','custom_ajax_logout'),true);
 }
 return false;
}
add_action('set_logged_in_cookie',function($cookie,$expire,$expiration,$id,$scheme,$token){$GLOBALS['offside_mfa_new_token']=array((int)$id,$token);},10,6);
add_action('wp_2fa_user_authenticated',function($user){$captured=$GLOBALS['offside_mfa_new_token']??array();if(!$user instanceof WP_User||($captured[0]??0)!==(int)$user->ID){return;}$manager=WP_Session_Tokens::get_instance($user->ID);$s=$manager->get($captured[1]);if($s){$s['offside_mfa_epoch']=(int)get_option('offside_mfa_epoch',1);$manager->update($captured[1],$s);}});
add_filter('determine_current_user',function($id){if(PHP_SAPI==='cli'||!$id){return $id;}$user=get_userdata($id);if(!offside_mfa_scope($user)||offside_mfa_verified($id)||offside_mfa_setup_request($id)){return $id;}return 0;},PHP_INT_MAX);
// Also cover native forms which explicitly restore a user after cookie checks.
add_filter('map_meta_cap',function($caps,$cap,$id,$args){
    $actor=$GLOBALS['current_user']??null;
    if(PHP_SAPI==='cli'||!$actor instanceof WP_User||(int)$actor->ID!==(int)$id||!offside_mfa_scope($actor)||offside_mfa_verified($id)){return $caps;}
    // Enrollment can read its own profile and edit its own MFA only.
    if(offside_mfa_setup_request($id)&&($cap==='read'||($cap==='edit_user'&&(int)($args[0]??0)===(int)$id))){return $caps;}
    return array('do_not_allow');
},PHP_INT_MAX,4);
add_filter('wp_is_application_passwords_available','__return_false');
add_filter('wp_is_application_passwords_available_for_user','__return_false');
add_filter('xmlrpc_enabled','__return_false');
add_filter('xmlrpc_methods','__return_empty_array');
// Only the native wp-login/AJAX enrollment flow is supported. Keep wp/v2 intact.
add_filter('rest_endpoints',function($routes){foreach(array_keys($routes) as $route){if(str_starts_with($route,'/wp-2fa')){unset($routes[$route]);}}return $routes;});
function offside_mfa_revoke_sessions(){foreach(get_users(array('fields'=>'ID')) as $id){if(!offside_mfa_scope(get_userdata($id))){continue;}WP_Session_Tokens::get_instance($id)->destroy_all();if(class_exists('WP2FA\\Authenticator\\Login')){WP2FA\Authenticator\Login::delete_login_nonce($id);}}update_option('offside_mfa_epoch',(int)get_option('offside_mfa_epoch',1)+1,false);}
add_action('update_option_wp_2fa_policy',function($old,$new){if($old!==$new&&get_option('offside_mfa_policy')){offside_mfa_revoke_sessions();}},10,2);
add_action('update_option_offside_mfa_policy',function(){offside_mfa_revoke_sessions();},10,0);
add_filter('authenticate',function($user){if($user instanceof WP_User&&offside_mfa_scope($user)&&!class_exists('WP2FA\\WP2FA')){return new WP_Error('offside_mfa_unavailable','MFA service unavailable. Contact the technical administrator.');}return $user;},PHP_INT_MAX);
add_action('wp_2fa_before_method_been_set',function($old,$user){if($old&&offside_mfa_scope($user)){WP_Session_Tokens::get_instance($user->ID)->destroy_all();}},10,2);
add_action('wp_2fa_after_method_is_removed',function($user){if(offside_mfa_scope($user)){WP_Session_Tokens::get_instance($user->ID)->destroy_all();}});
add_action('admin_notices',function(){if(offside_mfa_scope(wp_get_current_user())&&!offside_mfa_verified(get_current_user_id())){echo '<div class="notice notice-warning"><p>Offside: налаштуйте автентифікатор, потім увійдіть повторно з другим фактором. Після входу згенеруйте резервні коди. / Set up your authenticator, sign in again with MFA, then generate backup codes.</p></div>';}});
add_action('admin_enqueue_scripts',function(){if(offside_mfa_scope(wp_get_current_user())&&!offside_mfa_verified(get_current_user_id())){wp_enqueue_script('offside-mfa-onboarding',plugins_url('../assets/mfa-onboarding.js',__FILE__),array('wp-hooks'),filemtime(__DIR__.'/../assets/mfa-onboarding.js'),true);wp_add_inline_script('offside-mfa-onboarding','window.offsideMfaLogin='.wp_json_encode(wp_login_url(admin_url('profile.php'),true)).';','before');}});
