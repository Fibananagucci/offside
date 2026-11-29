<?php
/** Explicit operator CLI: voluntary demo MFA or required MFA. Never an HTTP endpoint. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'WP_ADMIN', true );
require __DIR__ . '/load-local-wordpress.php';
$mode = $argv[1] ?? '';
$reset = 0;
if ( ! in_array( $mode, array( 'optional', 'required' ), true ) ) {
    throw new RuntimeException( 'Usage: configure-mfa-policy.php optional|required [--reset-user <ID>]' );
}
if ( $argc > 2 ) {
    if ( $mode !== 'optional' || $argc !== 4 || $argv[2] !== '--reset-user' || ! ctype_digit( $argv[3] ?? '' ) ) {
        throw new RuntimeException( 'Only an explicit numeric reset user is supported.' );
    }
    $reset = (int) $argv[3];
    if ( ! get_userdata( $reset ) ) { throw new RuntimeException( 'Reset user not found.' ); }
}
if ( ! class_exists( 'WP2FA\WP2FA' ) || ! function_exists( 'offside_mfa_access_allowed' ) ) {
    throw new RuntimeException( 'Active WP 2FA and the current Offside Core are required.' );
}
$ids = array_map( 'intval', get_users( array( 'fields' => 'ID' ) ) );
$identity = $wpdb->get_results( "SELECT ID,user_login,user_pass FROM {$wpdb->users} ORDER BY ID", ARRAY_A );
$before = hash( 'sha256', serialize( $identity ) );
offside_wf_lock();
if ( $wpdb->query( 'START TRANSACTION' ) === false ) { throw new RuntimeException( 'Cannot start policy transaction.' ); }
try {
update_option( 'offside_mfa_policy', array( 'all' => $mode === 'required', 'users' => array(), 'mode' => $mode === 'optional' ? 'optional-demo' : 'required' ), false );
$policy = WP2FA\WP2FA::get_policy_settings();
$policy = array_merge( $policy, array(
    'enable_totp' => 'enable_totp', 'enable_email' => '', 'enable_passkeys' => '',
    'enforcement-policy' => $mode === 'optional' ? 'do-not-enforce' : 'all-users',
    'enforced_users' => array(), 'enforced_roles' => array(), 'excluded_users' => array(), 'excluded_roles' => array(),
    'limit_access' => $mode === 'required',
) );
WP2FA\WP2FA::update_plugin_settings( $policy );
if ( $reset ) {
    WP2FA\Admin\Helpers\User_Helper::remove_2fa_for_user( get_userdata( $reset ) );
    WP2FA\Methods\TOTP::clear_pending_key( get_userdata( $reset ) );
    delete_user_meta( $reset, WP2FA\Methods\Backup_Codes::BACKUP_CODES_META_KEY );
    if ( get_user_meta( $reset, 'wp_2fa_enabled_methods', true ) ) { throw new RuntimeException( 'Requested factor reset failed.' ); }
}
foreach ( $ids as $id ) {
    WP_Session_Tokens::get_instance( $id )->destroy_all();
    WP2FA\Authenticator\Login::delete_login_nonce( $id );
}
update_option( 'offside_mfa_rollout', $mode === 'optional' ? 'optional-demo' : 'enforce', false );
if ( hash( 'sha256', serialize( $wpdb->get_results( "SELECT ID,user_login,user_pass FROM {$wpdb->users} ORDER BY ID", ARRAY_A ) ) ) !== $before ) {
    throw new RuntimeException( 'Account identity or password changed unexpectedly.' );
}
if ( $wpdb->query( 'COMMIT' ) === false ) { throw new RuntimeException( 'Cannot commit policy change.' ); }
} catch ( Throwable $error ) { $wpdb->query( 'ROLLBACK' ); throw $error; }
echo wp_json_encode( array( 'mode' => $mode, 'native_enforcement' => WP2FA\WP2FA::get_wp2fa_setting( 'enforcement-policy' ),
    'accounts' => count( $ids ), 'reset_user_id' => $reset ?: null, 'passwords_unchanged' => true,
    'voluntary_setup_available' => true, 'sessions_revoked' => true ), JSON_THROW_ON_ERROR ) . PHP_EOL;
