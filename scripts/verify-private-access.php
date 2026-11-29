<?php
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true );
require __DIR__ . '/verify-editorial.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
$base = json_decode( file_get_contents( $local . '/private-media-verification.json' ), true );
$run = gmdate( 'YmdHis' ) . '-' . bin2hex( random_bytes( 2 ) ); $marker = 'PRIVATE_CHANGE_CANARY_' . $run;
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array(), 'marker' => $marker );
function access_absent( $who, $url ) {
    global $marker;
    $r = wf_http( $who, $url );
    $leak = false; foreach ( array( ' TITLE', ' BODY', ' FINDINGS', ' CAPTION' ) as $suffix ) { $leak = $leak || str_contains( $r['body'], $marker . $suffix ); }
    wf_check( ! $leak, $who . ' no change content at ' . $url . ' (HTTP ' . $r['status'] . ')' );
    return $r;
}
try {
    $source = $base['source']; $change = wf_action_test( 'journalist', $source, 'start_change' )['id'];
    if ( get_post_status( $change ) !== 'draft' ) { if ( ! str_starts_with( get_post_field( 'post_title', $change ), 'PRIVATE_CHANGE_CANARY_' ) ) { throw new RuntimeException( 'Refusing to alter a non-canary editorial change.' ); } wf_action_test( 'editor', $change, 'return' ); }
    $image = offside_wf_internal( function () use ( $run, $marker, $change, $accounts ) {
        $uploads = wp_upload_dir(); wp_mkdir_p( $uploads['path'] ); $file = $uploads['path'] . '/access-canary-' . $run . '.png';
        $img = imagecreatetruecolor( 3000, 1800 ); imagefill( $img, 0, 0, imagecolorallocate( $img, 45, 120, 90 ) ); imagestring( $img, 5, 50, 100, $marker, imagecolorallocate( $img, 255, 255, 255 ) ); imagepng( $img, $file ); imagedestroy( $img );
        $id = wp_insert_attachment( array( 'post_author' => $accounts['journalist']['id'], 'post_title' => $marker . ' TITLE', 'post_excerpt' => $marker . ' CAPTION', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), $file, $change, true );
        wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) ); pll_set_post_language( $id, 'uk' );
        $backup = dirname( $file ) . '/access-canary-' . $run . '-backup.png'; copy( $file, $backup ); update_post_meta( $id, '_wp_attachment_backup_sizes', array( 'full-orig' => array( 'file' => basename( $backup ), 'width' => 3000, 'height' => 1800 ) ) );
        return $id;
    } );
    wf_check( wf_rest( 'journalist', $change, array( 'title' => $marker . ' TITLE', 'content' => '<!-- wp:paragraph --><p>' . $marker . ' BODY</p><!-- /wp:paragraph -->', 'featured_media' => $image, 'meta' => array( '_offside_key_findings' => $marker . ' FINDINGS' ) ), true )['status'] === 200, 'Private canary change and new media saved' );
    $report['source'] = $source; $report['change'] = $change; $report['media'] = $image;
    $topic = $fixture['topics']['old_uk'];
    $pretty = home_url( '/?post_type=offside_change&p=' . $change );
    foreach ( array( 'draft', 'pending', 'offside_approved' ) as $state ) {
        if ( $state === 'pending' ) { wf_action_test( 'journalist', $change, 'submit' ); }
        if ( $state === 'offside_approved' ) { wf_action_test( 'editor', $change, 'ready' ); wf_action_test( 'publisher', $change, 'approve' ); }
        foreach ( array( 'anon', 'journalist_other' ) as $who ) {
            foreach ( array( $pretty, '/?p=' . $change . '&preview=true', '/?preview_id=' . $change . '&preview_nonce=invalid', '/?post_type=offside_change&post_status=' . $state, '/?s=' . $marker . '&post_type=any', '/investigations/', '/en/investigations/', get_term_link( $topic, 'investigation_topic' ), '/?feed=rss2&post_type=offside_change', '/?feed=atom&post_type=investigation', '/wp-json/wp/v2/investigation-changes/' . $change, '/?rest_route=/wp/v2/investigation-changes/' . $change, '/wp-json/wp/v2/investigation-changes?status=' . $state, '/wp-json/wp/v2/investigations?status=' . $state . '&search=' . $marker, '/wp-json/wp/v2/search?subtype=attachment&search=' . $marker, '/wp-json/wp/v2/media?search=' . $marker, '/?attachment_id=' . $image, '/wp-json/wp/v2/media/' . $image, '/wp-json/oembed/1.0/embed?url=' . rawurlencode( $pretty ), '/wp-sitemap.xml', '/wp-sitemap-posts-investigation-1.xml' ) as $url ) { access_absent( $who, $url ); }
        }
    }
    $preview = wf_state_test( 'journalist', $change )['preview'];
    $authorized = wf_http( 'journalist', $preview );
    wf_check( str_contains( $authorized['body'], $marker . ' BODY' ) && str_contains( $authorized['headers']['cache-control'] ?? '', 'no-store' ), 'Authorized Preview contains canary with explicit no-store' );
    $replay = access_absent( 'anon', $preview ); wf_check( str_contains( $replay['headers']['cache-control'] ?? '', 'no-store' ), 'Anonymous replay of private Preview also forbids caching' );
    access_absent( 'journalist_other', $preview );
    $metadata = wp_get_attachment_metadata( $image ); wf_check( ! empty( $metadata['original_image'] ), 'WordPress actually generated a scaled image with a distinct original' );
    foreach ( offside_media_paths( $image ) as $path ) {
        $url = '/wp-content/uploads/' . $path; $clean = offside_clean_cached( wp_upload_dir()['basedir'] . '/' . $path ); if ( is_wp_error( $clean ) ) { throw new RuntimeException( 'Fixture cleaning missing: ' . basename( $path ) ); } $bytes = file_get_contents( $clean['output'] );
        $own = wf_http( 'journalist', $url ); wf_check( $own['status'] === 200 && hash( 'sha256', $own['body'] ) === hash( 'sha256', $bytes ), 'Owner exact bytes: ' . basename( $path ) );
        foreach ( array( 'anon', 'journalist_other' ) as $who ) { $r = wf_http( $who, $url ); wf_check( $r['status'] === 404 && $r['body'] === 'Not found.' && str_contains( $r['headers']['cache-control'] ?? '', 'no-store' ), $who . ' no bytes after owner read: ' . basename( $path ) ); }
    }
    foreach ( array( '/wp-content/uploads/%2e%2e/wp-config.php', '/wp-content/uploads/2026/11/%2e%2e/%2e%2e/wp-config.php', '/wp-content/uploads/%252e%252e/wp-config.php', '/wp-content/uploads/2026/11/no-such-file.png', '/wp-content/uploads/2026/11/access-canary-' . $run . '.png/extra', '/wp-content/uploads/2026/11/access-canary-' . $run . '.png%00.jpg' ) as $url ) { $r = wf_http( 'anon', $url ); wf_check( $r['status'] >= 400 && ! str_contains( $r['body'], 'DB_PASSWORD' ) && ! str_contains( $r['body'], "\x89PNG" ), 'Malformed/unknown file path is not served: ' . $url ); }
    $provider = new WP_Sitemaps_Posts(); $entries = $provider->get_url_list( 1, 'investigation' );
    wf_check( ! str_contains( wp_json_encode( $entries ), $marker ) && ! in_array( get_permalink( $change ), array_column( $entries, 'loc' ), true ), 'Core sitemap provider excludes the private change; noindex does not replace access control' );
    $report['status'] = 'passed';
} catch ( Throwable $error ) { $report['status'] = 'failed'; $report['error'] = $error->getMessage(); echo 'FAIL: ' . $error->getMessage() . "\n"; }
file_put_contents( $local . '/private-access-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
echo 'Private access checks: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n";
exit( $report['status'] === 'passed' ? 0 : 1 );
