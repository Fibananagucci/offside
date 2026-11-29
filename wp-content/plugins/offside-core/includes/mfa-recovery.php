<?php
/** Restore hygiene, not a factor implementation. Only called by trusted restore CLI. */
defined('ABSPATH') || exit;
function offside_mfa_after_restore($local){
    if(!get_option('offside_mfa_policy')){return;}
    if(PHP_SAPI!=='cli'||!is_file($local.'/restore.json')||realpath(OFFSIDE_MEDIA_ROOT)!==realpath($local.'/private-media')){throw new RuntimeException('MFA restore hygiene requires an isolated local restore.');}
    if(!class_exists('WP2FA\\Methods\\TOTP')){throw new RuntimeException('Restored MFA provider missing; refusing to finish restore.');}
    $enrolled=0;
    foreach(get_users() as $u){
        if(get_user_meta($u->ID,'wp_2fa_enabled_methods',true)==='totp'){
            $key=WP2FA\Methods\TOTP::get_totp_decrypted($u);
            if(!$key||!WP2FA\Authenticator\Authentication::is_valid_key($key)){throw new RuntimeException('Restored MFA key cannot decrypt an enrollment; recover the original WP2FA_ENCRYPT_KEY.');}
            ++$enrolled;
        }
        WP2FA\Methods\TOTP::clear_pending_key($u);
        // Upstream remove_backup_methods_for_user only removes codes when the
        // provider is disabled. Restore must revoke them even while enabled.
        delete_user_meta($u->ID,WP2FA\Methods\Backup_Codes::BACKUP_CODES_META_KEY);
        if(get_user_meta($u->ID,WP2FA\Methods\Backup_Codes::BACKUP_CODES_META_KEY,true)){
            throw new RuntimeException('Restored MFA backup codes could not be revoked.');
        }
    }
    offside_mfa_revoke_sessions();
    $fixture=$local.'/mfa/fixtures.json';if(is_file($fixture)){$data=json_decode(file_get_contents($fixture),true);foreach($data as &$account){unset($account['backup_codes']);}unset($account);file_put_contents($fixture,wp_json_encode($data,JSON_PRETTY_PRINT));}
    update_option('offside_mfa_restored',gmdate(DATE_ATOM),false);
    file_put_contents($local.'/mfa-after-restore.json',wp_json_encode(array('status'=>'passed','decrypted_enrollments'=>$enrolled,'old_sessions_revoked'=>true,'pending_challenges_revoked'=>true,'old_backup_codes_revoked'=>true,'new_codes_required'=>true),JSON_PRETTY_PRINT));
}
add_action('admin_notices',function(){if(get_option('offside_mfa_restored')&&offside_mfa_verified(get_current_user_id())){echo '<div class="notice notice-warning"><p>Offside: після відновлення старі резервні MFA-коди анульовані. Згенеруйте нові в профілі. / After restore, old MFA backup codes are invalid. Generate new codes in your profile.</p></div>';}});
