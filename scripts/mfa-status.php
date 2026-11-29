<?php
if(PHP_SAPI!=='cli'){exit(1);}define('WP_ADMIN',true);require __DIR__.'/load-local-wordpress.php';
$key_from_db=get_option('wp_2fa_secret_key', null);
$key_storage='unconfirmed';
if ( defined( 'OFFSIDE_MFA_KEY_MANAGED' ) ) {
    $key_storage='private-config-v1';
} elseif ( is_string($key_from_db) && defined('WP2FA_ENCRYPT_KEY') && hash_equals($key_from_db, WP2FA_ENCRYPT_KEY) ) {
    $key_storage='matching-database-option-present';
}
$report=array('checked_at'=>gmdate(DATE_ATOM),'scope'=>'all CMS accounts','rollout'=>get_option('offside_mfa_rollout'),'native_enforcement'=>WP2FA\WP2FA::get_wp2fa_setting('enforcement-policy'),'original'=>array('users'=>0,'enrolled'=>0,'pending'=>0),'synthetic'=>array('users'=>0,'enrolled'=>0,'pending'=>0),'enrolled_administrators'=>0,'application_passwords_available'=>wp_is_application_passwords_available(),'mfa_key_available'=>defined('WP2FA_ENCRYPT_KEY'),'mfa_key_storage'=>$key_storage,'real_device_acceptance'=>null,'device_acceptance_note'=>'Not assessed by this script; see documented user acceptance.');
$report['database_option_present'] = $key_from_db !== null;
foreach(get_users()as $u){$group=get_user_meta($u->ID,'offside_mfa_fixture',true)?'synthetic':'original';$enrolled=get_user_meta($u->ID,'wp_2fa_enabled_methods',true)==='totp';++$report[$group]['users'];++$report[$group][$enrolled?'enrolled':'pending'];if($enrolled&&in_array('administrator',$u->roles,true)){++$report['enrolled_administrators'];}}
file_put_contents(dirname(__DIR__).'/.local/mfa/status.json',wp_json_encode($report,JSON_PRETTY_PRINT));echo wp_json_encode($report,JSON_PRETTY_PRINT)."\n";
