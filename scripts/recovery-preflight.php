<?php
/** Keep an isolated restore offline until the installed media policy and its data agree. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
$target = realpath( $argv[1] ?? '' );
try {
    if ( ! $target || ! is_file( $target . '/.local/restore.json' ) ) {
        throw new RuntimeException( 'An isolated restore is required.' );
    }
    require $target . '/scripts/load-local-wordpress.php';
    if ( ! isset( $offside_restore ) || get_option( 'home' ) !== $offside_restore['origin']
        || realpath( $wpdb->get_var( 'SELECT @@datadir' ) ) !== realpath( $target . '/.local/data' )
        || realpath( OFFSIDE_MEDIA_ROOT ) !== realpath( $target . '/.local/private-media' )
        || (int) get_option( 'blog_public' ) !== 0 ) {
        throw new RuntimeException( 'The restored site must use its own data, media and loopback origin with indexing disabled.' );
    }
    if ( ! function_exists( 'offside_media_snapshot_paths' ) || ! function_exists( 'offside_query_loop_snapshot_safe' )
        || ! function_exists( 'offside_gallery_has_dynamic_block' ) || ! function_exists( 'offside_oembed_private_attachment' )
        || ! function_exists( 'offside_editorial_list_restricted' ) || ! function_exists( 'offside_media_can_read_description' ) ) {
        throw new RuntimeException( 'Legacy Offside code. Prepare the restore offline and install the verified SEC fixes before starting it.' );
    }
    require __DIR__ . '/sec-05-grant-plan.php';
    $grants = sec05_grant_plan()['summary'];
    if ( $grants['to_remove'] || $grants['live_link_conflicts'] ) {
        throw new RuntimeException( sprintf( 'SEC-05 requires offline Plan/Apply before serving this restore (%d extra grants, %d live-link conflicts).',
            $grants['to_remove'], $grants['live_link_conflicts'] ) );
    }
    foreach ( $wpdb->get_col( "SELECT m.meta_value FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON p.ID=m.post_id
        WHERE p.post_type='investigation' AND p.post_status='publish' AND p.post_password='' AND m.meta_key='_offside_wf_public'" ) as $value ) {
        $snapshot = maybe_unserialize( $value );
        if ( ! is_array( $snapshot ) || ! offside_gallery_snapshot_safe( $snapshot ) || ! offside_query_loop_snapshot_safe( $snapshot ) ) {
            throw new RuntimeException( 'A public snapshot requires offline SEC-03/04 inventory and editorial review before serving this restore.' );
        }
    }
    echo 'Restore preflight passed: current media policy, no extra historical grants, public snapshots and noindex.' . PHP_EOL;
} catch ( Throwable $error ) {
    fwrite( STDERR, 'Restore startup blocked: ' . $error->getMessage() . PHP_EOL );
    exit( 1 );
}
