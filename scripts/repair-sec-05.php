<?php
/** Plan a byte-grant repair without changing posts, snapshots, records or media. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
$project = isset( $argv[3] ) ? realpath( $argv[3] ) : dirname( __DIR__ );
if ( ! $project || ( isset( $argv[3] ) && ! is_file( $project . '/.local/restore.json' ) ) ) {
    throw new RuntimeException( 'Explicit repair targets must be isolated restores.' );
}
require $project . '/scripts/load-local-wordpress.php';
if ( ! function_exists( 'offside_media_current_paths' ) ) {
    require_once dirname( __DIR__ ) . '/wp-content/plugins/offside-core/includes/media-paths.php';
}

require __DIR__ . '/sec-05-grant-plan.php';

try {
    $mode = $argv[1] ?? '';
    $parent = realpath( $project . '/.local/backups/sec-05' );
    $generation = realpath( $argv[2] ?? '' );
    if ( ! $generation || ! $parent || $generation === $parent || ! offside_media_within( $generation, $parent ) || ! offside_media_root() ) {
        throw new RuntimeException( 'Use a private SEC-05 generation prepared by the controller.' );
    }
    if ( ! is_file( $project . '/.local/run/recovery.pause' ) ) { throw new RuntimeException( 'Maintenance gate is required.' ); }
    offside_wf_lock();
    if ( $mode === 'plan' ) {
        $plan = sec05_grant_plan();
        $json = wp_json_encode( $plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
        $handle = fopen( $generation . '/plan.json', 'xb' );
        if ( ! $handle || fwrite( $handle, $json ) !== strlen( $json ) ) { throw new RuntimeException( 'Cannot save private recovery plan.' ); }
        fclose( $handle );
        if ( file_put_contents( $generation . '/plan.sha256', hash( 'sha256', $json ) ) !== 64 ) { throw new RuntimeException( 'Cannot save plan checksum.' ); }
        echo wp_json_encode( $plan['summary'] ) . "\n";
        exit;
    }
    if ( ! in_array( $mode, array( 'apply', 'rollback' ), true ) ) { throw new RuntimeException( 'Choose Plan, Apply, or Rollback.' ); }
    if ( ! function_exists( 'offside_media_can_read_private' ) ) { throw new RuntimeException( 'Install the SEC-05 policy before changing grants.' ); }
    $json = file_get_contents( $generation . '/plan.json' );
    if ( ! hash_equals( trim( file_get_contents( $generation . '/plan.sha256' ) ), hash( 'sha256', $json ) ) ) { throw new RuntimeException( 'Plan checksum mismatch.' ); }
    $plan = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
    if ( $plan['version'] !== 1 || $plan['site'] !== home_url() || $plan['root'] !== wp_normalize_path( wp_upload_dir()['basedir'] ) . '/' ) {
        throw new RuntimeException( 'Plan belongs to a different environment.' );
    }
    if ( $mode === 'apply' && ( $plan['conflicts'] || sec05_grant_plan() !== $plan ) ) {
        throw new RuntimeException( 'Live link conflicts or a changed plan require review before apply.' );
    }
    $from = $mode === 'apply' ? 'before' : 'after';
    $to = $mode === 'apply' ? 'after' : 'before';
    if ( offside_media_grants( true ) !== $plan[ $from ] ) { throw new RuntimeException( 'Current grants differ from this checkpoint.' ); }
    if ( $plan[ $from ] !== $plan[ $to ] && ! update_option( 'offside_wf_media_locks', $plan[ $to ], false ) ) {
        throw new RuntimeException( 'Cannot update the file grants.' );
    }
    if ( offside_media_grants( true ) !== $plan[ $to ] ) { throw new RuntimeException( 'The final grant state does not match the plan.' ); }
    echo strtoupper( $mode ) . ' PASSED ' . wp_json_encode( $plan['summary'] ) . "\n";
} catch ( Throwable $error ) {
    fwrite( STDERR, 'SEC-05 repair: ' . $error->getMessage() . "\n" );
    exit( 1 );
}
