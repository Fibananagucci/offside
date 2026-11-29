<?php
/** Trusted filesystem/CLI recovery only; never exposes an HTTP recovery route. */
if(PHP_SAPI!=='cli'){exit(1);}
$root=realpath($argv[1]??'');$controller=realpath(dirname(__DIR__));$id=(int)($argv[2]??0);
if(!$root||$id<1||($root!==$controller&&!str_starts_with(strtolower($root),strtolower($controller.DIRECTORY_SEPARATOR.'.local'.DIRECTORY_SEPARATOR.'restores'.DIRECTORY_SEPARATOR)))){throw new RuntimeException('Explicit local target and user ID required.');}
$local=$root.'/.local';$r=is_file($local.'/restore.json')?json_decode(file_get_contents($local.'/restore.json'),true):array('origin'=>'http://127.0.0.1:8080');
define('WP_ADMIN',true);$_SERVER['HTTP_HOST']=parse_url($r['origin'],PHP_URL_HOST).':'.parse_url($r['origin'],PHP_URL_PORT);$_SERVER['REQUEST_URI']='/';$_SERVER['REQUEST_METHOD']='GET';require $local.'/wordpress/wp-load.php';
global $wpdb;if(realpath($wpdb->get_var('SELECT @@datadir'))!==realpath($local.'/data')||get_option('home')!==$r['origin']){throw new RuntimeException('Recovery database identity mismatch.');}
$u=get_userdata($id);if(!$u||!in_array('administrator',$u->roles,true)||!class_exists('WP2FA\\Admin\\Helpers\\User_Helper')){throw new RuntimeException('A valid administrator and installed WP 2FA are required.');}
WP2FA\Admin\Helpers\User_Helper::remove_2fa_for_user($u);WP2FA\Authenticator\Login::delete_login_nonce($id);WP_Session_Tokens::get_instance($id)->destroy_all();
file_put_contents($local.'/mfa-recovery-audit.json',wp_json_encode(array('at'=>gmdate(DATE_ATOM),'user_id'=>$id,'action'=>'single_admin_reenrollment','global_mfa_disabled'=>false,'password_or_role_changed'=>false),JSON_PRETTY_PRINT));
echo 'Administrator MFA reset; old sessions/nonces revoked. Password still required; only enrollment allowed until a new MFA login. Global enforcement unchanged.'."\n";
