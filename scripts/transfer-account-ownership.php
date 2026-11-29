<?php
/** Inspect or transfer operational ownership before deleting a local WordPress account. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
require __DIR__ . '/load-local-wordpress.php';

$raw_source = $argv[1] ?? '';
$raw_recipient = $argv[2] ?? '';
$mode = $argv[3] ?? '--plan';
$expected = $argv[4] ?? '';
if ( ! ctype_digit( $raw_source ) || ! ctype_digit( $raw_recipient )
    || ( $mode === '--plan' ? $argc > 4 : ( $mode !== '--apply' || $argc !== 5 || ! preg_match( '/^[0-9a-f]{64}$/D', $expected ) ) ) ) {
    fwrite( STDERR, "Usage: transfer-account-ownership.php <source ID> <recipient ID> [--plan|--apply <plan token>]\n" );
    exit( 1 );
}
$source = (int) $raw_source;
$recipient = (int) $raw_recipient;
try {
    if ( ! offside_wf_enabled() || $source === $recipient || ! get_userdata( $source ) || ! get_userdata( $recipient ) ) {
        throw new RuntimeException( 'Two distinct existing accounts and an active Offside workflow are required.' );
    }
    if ( $mode === '--apply' ) {
        $plan = offside_account_transfer( $source, $recipient, $expected );
    } else {
        $plan = offside_account_dependencies( $source );
    }
    echo wp_json_encode( array( 'source' => $source, 'recipient' => $recipient, 'mode' => $mode, 'dependencies' => $plan,
        'plan_token' => $mode === '--plan' ? offside_account_plan_token( $source, $recipient, $plan ) : null ),
        JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR ) . PHP_EOL;
} catch ( Throwable $error ) {
    fwrite( STDERR, $error->getMessage() . PHP_EOL );
    exit( 1 );
}
