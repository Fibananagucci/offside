<?php
/** Local additive migration: stable Page IDs/content; ten fixed public routes. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'WP_ADMIN', true ); require __DIR__ . '/load-local-wordpress.php';
$local = dirname( __DIR__ ) . '/.local'; $manifest_path = $local . '/service-url-migration.json';
if ( ! function_exists( 'offside_service_routes' ) ) { throw new RuntimeException( 'Synchronize Offside Core first.' ); }
if ( count( offside_service_routes() ) === 10 ) { offside_service_register_rewrites(); flush_rewrite_rules( false ); echo "Existing service-route migration preserved; rewrite rules refreshed.\n"; return; }
global $wpdb;
$settings = get_option( 'offside_presentation' ); $previous = get_option( 'offside_service_routes', false );
$fixture = json_decode( file_get_contents( $local . '/content-fixtures.json' ), true );
$allowed_conflicts = array_values( $fixture['pages'] ); $rows = array(); $conflicts = array();
$before = array( 'created_at' => gmdate( DATE_ATOM ), 'routes' => $previous, 'presentation' => $settings, 'pages' => array(), 'page_ids' => array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type='page' ORDER BY ID" ) ) );
foreach ( array( 'uk', 'en' ) as $lang ) { foreach ( offside_service_definitions() as $key => $slug ) {
    $id = (int) ( $settings[ $lang ][ $key ] ?? 0 ); $p = get_post( $id );
    if ( ! $p || $p->post_type !== 'page' || $p->post_status !== 'publish' || $p->post_parent || pll_get_post_language( $id ) !== $lang ) { throw new RuntimeException( 'Expected published top-level service page: ' . $lang . ' ' . $key ); }
    $base = trailingslashit( wp_parse_url( get_option( 'home' ), PHP_URL_PATH ) ?: '/' );
    $path = trim( substr( wp_parse_url( get_permalink( $id ), PHP_URL_PATH ), strlen( $base ) ), '/' );
    $rows[] = array( 'id' => $id, 'lang' => $lang, 'key' => $key, 'slug' => $slug, 'legacy' => $path );
    $before['pages'][ $id ] = array( 'post' => (array) $p, 'translations' => pll_get_post_translations( $id ), 'language' => $lang );
    // Check both page/post names before taking a reserved root address.
    foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name=%s AND post_parent=0 AND post_type IN ('page','post') AND post_status<>'trash'", $slug ) ) as $occupied ) {
        $occupied = (int) $occupied;
        if ( $occupied === $id ) { continue; }
        if ( ! in_array( $occupied, $allowed_conflicts, true ) ) { throw new RuntimeException( 'Unexpected occupied route ' . $slug . '; preserved without modification.' ); }
        $conflicts[ $occupied ] = 'test-' . $slug . '-legacy-' . $occupied;
        $p2 = get_post( $occupied ); $before['pages'][ $occupied ] = array( 'post' => (array) $p2, 'translations' => pll_get_post_translations( $occupied ), 'language' => pll_get_post_language( $occupied ) );
    }
} }
foreach ( $before['pages'] as $data ) { foreach ( $data['translations'] as $id ) { if ( ! isset( $before['pages'][ $id ] ) ) { $before['pages'][ $id ] = array( 'post' => (array) get_post( $id ), 'translations' => pll_get_post_translations( $id ), 'language' => pll_get_post_language( $id ) ); } } }
wp_mkdir_p( $local . '/backups' ); $backup = $local . '/backups/service-urls-before-' . gmdate( 'YmdHis' ) . '.json';
if ( file_put_contents( $backup, wp_json_encode( $before, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) ) === false ) { throw new RuntimeException( 'Backup failed; nothing changed.' ); }
$admins = get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ) ); wp_set_current_user( $admins[0] );
try {
    foreach ( $conflicts as $id => $name ) {
        $result = wp_update_post( array( 'ID' => $id, 'post_name' => $name ), true );
        if ( is_wp_error( $result ) ) { throw new RuntimeException( $result->get_error_message() ); }
    }
    update_option( 'offside_service_routes', array( 'version' => 1, 'pages' => $rows ), false );
    offside_service_register_rewrites(); flush_rewrite_rules( false );
    foreach ( $before['pages'] as $id => $data ) {
        clean_post_cache( $id ); $p = get_post( $id );
        foreach ( array( 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_author', 'post_parent', 'post_password', 'post_date', 'post_date_gmt' ) as $field ) { if ( $p->$field !== $data['post'][ $field ] ) { throw new RuntimeException( 'Unexpected field change: #' . $id . ' ' . $field ); } }
        if ( pll_get_post_translations( $id ) !== $data['translations'] || pll_get_post_language( $id ) !== $data['language'] ) { throw new RuntimeException( 'Language relationship changed #' . $id ); }
    }
    if ( array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type='page' ORDER BY ID" ) ) !== $before['page_ids'] ) { throw new RuntimeException( 'Page IDs changed unexpectedly.' ); }
    $report = array( 'completed_at' => gmdate( DATE_ATOM ), 'backup' => $backup, 'routes' => $rows, 'relocated' => array(), 'pages_unchanged' => true );
    foreach ( $conflicts as $id => $name ) { $report['relocated'][ $id ] = array( 'slug' => get_post_field( 'post_name', $id ), 'url' => get_permalink( $id ) ); }
    file_put_contents( $manifest_path, wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
    echo 'Ten service routes configured. Existing Page IDs/content/languages retained; relocated test IDs: ' . implode( ', ', array_keys( $conflicts ) ) . ". No duplicate Pages created.\n";
} catch ( Throwable $e ) {
    foreach ( $conflicts as $id => $name ) { wp_update_post( array( 'ID' => $id, 'post_name' => $before['pages'][ $id ]['post']['post_name'] ) ); }
    if ( $previous === false ) { delete_option( 'offside_service_routes' ); } else { update_option( 'offside_service_routes', $previous, false ); }
    flush_rewrite_rules( false ); throw $e;
}
