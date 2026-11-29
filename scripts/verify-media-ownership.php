<?php
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true );
require __DIR__ . '/verify-editorial.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array() );
try {
    $run = gmdate( 'YmdHis' ) . '-' . bin2hex( random_bytes( 2 ) );
    list( $post, $media ) = offside_wf_internal( function () use ( $run, $accounts ) {
        $post = wp_insert_post( array( 'post_type' => 'investigation', 'post_status' => 'draft', 'post_author' => $accounts['journalist']['id'], 'post_title' => 'SEC OWNERSHIP TEST ' . $run, 'meta_input' => array( '_offside_fixture' => 'media-security-v1' ) ), true ); pll_set_post_language( $post, 'uk' );
        $upload = wp_upload_dir(); wp_mkdir_p( $upload['path'] ); $file = $upload['path'] . '/ownership-' . $run . '.png'; copy( dirname( __DIR__ ) . '/.local/browser-fixtures/ui-old-0711.png', $file );
        $media = wp_insert_attachment( array( 'post_author' => $accounts['journalist']['id'], 'post_title' => 'PRIVATE OWNERSHIP ' . $run, 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), $file, $post, true ); wp_update_attachment_metadata( $media, wp_generate_attachment_metadata( $media, $file ) ); pll_set_post_language( $media, 'uk' ); set_post_thumbnail( $post, $media );
        return array( $post, $media );
    } );
    $url = wp_get_attachment_url( $media ); $clean = offside_clean_cached( get_attached_file( $media ) ); if ( is_wp_error( $clean ) ) { throw new RuntimeException( 'Fixture is not certified.' ); } $bytes = file_get_contents( $clean['output'] );
    wf_check( wf_http( 'journalist', $url )['body'] === $bytes, 'Original owner initially reads its private attachment' );
    wf_check( wf_rest( 'editor', $post, array( 'author' => $accounts['journalist_other']['id'] ) )['status'] === 200, 'Editor assigns a private draft to another Journalist' );
    $former = wf_http( 'journalist', $url ); wf_check( $former['status'] === 404 && $former['body'] === 'Not found.', 'Former owner/uploader loses direct file access after material reassignment' );
    wf_check( wf_http( 'journalist', '/wp-json/wp/v2/media/' . $media )['status'] === 403, 'Former owner cannot read attachment metadata through REST' );
    wf_check( wf_http( 'journalist', '/wp-json/wp/v2/media/' . $media, 'POST', array( 'caption' => 'FORBIDDEN FORMER OWNER' ) )['status'] === 403, 'Original uploader cannot edit inaccessible media to retrieve it through a write response' );
    wf_check( wf_http( 'journalist_other', $url )['body'] === $bytes, 'New material owner reads exact verified clean file bytes' );
    wf_check( wf_http( 'journalist_other', '/wp-json/wp/v2/media/' . $media )['status'] === 200, 'New owner can load featured image metadata for Gutenberg' );
    wf_check( str_contains( wf_http( 'journalist_other', '/wp-json/wp/v2/media?include=' . $media )['body'], 'PRIVATE OWNERSHIP ' . $run ), 'Authorized media collection includes a file uploaded by another user' );
    $published = json_decode( file_get_contents( $local . '/private-media-verification.json' ), true ); $public_media = get_post_thumbnail_id( $published['source'] );
    $alias = offside_wf_internal( function () use ( $public_media, $post, $run, $accounts ) {
        $id = wp_insert_attachment( array( 'post_title' => 'PRIVATE ALIAS ' . $run, 'post_excerpt' => 'PRIVATE ALIAS CAPTION ' . $run, 'post_mime_type' => 'image/png', 'post_status' => 'inherit', 'post_author' => $accounts['journalist']['id'] ), get_attached_file( $public_media ), $post, true );
        wp_update_attachment_metadata( $id, wp_get_attachment_metadata( $public_media ) ); return $id;
    } );
    $private_alias = wf_http( 'anon', '/wp-json/wp/v2/media/' . $alias );
    wf_check( $private_alias['status'] >= 400 && ! str_contains( $private_alias['body'], 'PRIVATE ALIAS' ), 'A public shared file does not expose an unapproved alias caption or metadata' );
    wf_check( ! str_contains( wf_http( 'anon', '/wp-json/wp/v2/media?search=' . rawurlencode( 'PRIVATE ALIAS ' . $run ) )['body'], 'PRIVATE ALIAS CAPTION' ), 'Anonymous media discovery excludes the private alias record' );
    wf_check( str_contains( wf_http( 'journalist_other', '/wp-json/wp/v2/media/' . $alias )['body'], 'PRIVATE ALIAS CAPTION ' . $run ), 'Authorized material owner can read the private alias caption' );
    $clean_public = offside_clean_cached( get_attached_file( $public_media ) ); wf_check( ! is_wp_error( $clean_public ) && wf_http( 'anon', wp_get_attachment_url( $alias ) )['body'] === file_get_contents( $clean_public['output'] ), 'The previously public shared clean file remains readable despite a new private alias' );
    $report['status'] = 'passed'; $report['post'] = $post; $report['media'] = $media;
} catch ( Throwable $error ) { $report['status'] = 'failed'; $report['error'] = $error->getMessage(); echo 'FAIL: ' . $error->getMessage() . "\n"; }
file_put_contents( $local . '/media-ownership-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) );
echo 'Media ownership checks: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n";
exit( $report['status'] === 'passed' ? 0 : 1 );
