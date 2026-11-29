<?php
/** Audit or prepare verified publication copies. Never overwrites a source or updates CMS records. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'WP_ADMIN', true ); require __DIR__ . '/load-local-wordpress.php';
$apply = in_array( '--prepare', $argv, true ); $root = offside_media_root();
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'mode' => $apply ? 'prepare-copies' : 'inventory', 'sources_untouched' => true, 'records' => array(), 'summary' => array() );
function clean_inventory_cms_hash() {
    global $wpdb; $data = array();
    foreach ( array( $wpdb->posts => 'ID', $wpdb->postmeta => 'meta_id', $wpdb->terms => 'term_id', $wpdb->term_taxonomy => 'term_taxonomy_id', $wpdb->term_relationships => 'object_id,term_taxonomy_id' ) as $table => $order ) { $data[] = $wpdb->get_results( "SELECT * FROM $table ORDER BY $order", ARRAY_A ); }
    $data[] = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name='offside_wf_media_locks'" ); return hash( 'sha256', serialize( $data ) );
}
$before = clean_inventory_cms_hash();
$files = array(); foreach ( offside_media_catalog() as $relative => $ids ) { $files[ $relative ] = $ids; }
foreach ( $files as $relative => $ids ) {
    $file = $root . '/' . $relative; $hash = is_file( $file ) ? hash_file( 'sha256', $file ) : null;
    $r = $apply ? offside_clean_prepare( $file ) : offside_clean_cached( $file );
    $row = array( 'path' => $relative, 'ids' => $ids, 'source_sha256' => $hash, 'public_record' => (bool) array_filter( $ids, 'offside_media_public' ), 'state' => is_wp_error( $r ) ? 'needs-processing-or-review' : ( $hash === $r['sha256'] ? 'clean-identical' : 'clean-copy' ) );
    if ( is_wp_error( $r ) ) { $row['reason'] = $r->get_error_message(); } else { $row['output_sha256'] = $r['sha256']; $row['format'] = $r['format']; }
    if ( $hash !== ( is_file( $file ) ? hash_file( 'sha256', $file ) : null ) ) { $report['sources_untouched'] = false; }
    $report['summary'][ $row['state'] ] = ( $report['summary'][ $row['state'] ] ?? 0 ) + 1; $report['records'][] = $row;
}
$after = clean_inventory_cms_hash();
$report['cms_and_snapshots_unchanged'] = $before === $after;
$report['unregistered_files'] = array();
$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
foreach ( $iterator as $file ) { $relative = ltrim( substr( wp_normalize_path( $file->getPathname() ), strlen( $root ) ), '/' ); if ( $file->isFile() && ! str_starts_with( $relative, '.offside-clean-' ) && ! isset( $files[ $relative ] ) ) { $report['unregistered_files'][] = $relative; } }
file_put_contents( dirname( __DIR__ ) . '/.local/media-clean-' . ( $apply ? 'prepared' : 'inventory' ) . '.json', wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
echo wp_json_encode( array( 'registered_files' => count( $files ), 'summary' => $report['summary'], 'unregistered' => count( $report['unregistered_files'] ), 'sources_untouched' => $report['sources_untouched'], 'cms_and_snapshots_unchanged' => $report['cms_and_snapshots_unchanged'] ) ) . "\n";
exit( $report['sources_untouched'] && $report['cms_and_snapshots_unchanged'] ? 0 : 1 );
