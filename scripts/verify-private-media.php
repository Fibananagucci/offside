<?php
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true );
require __DIR__ . '/verify-editorial.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
$run = gmdate( 'YmdHis' ) . '-' . bin2hex( random_bytes( 2 ) );
$token = 'SEC_PRIVATE_' . $run;
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'run' => $run, 'checks' => array(), 'direct_files' => array() );
function sec_file( $parent, $name, $document = false ) {
    global $accounts, $token;
    return offside_wf_internal( function () use ( $parent, $name, $document, $accounts, $token ) {
    $upload = wp_upload_dir(); wp_mkdir_p( $upload['path'] );
    $file = $upload['path'] . '/' . $name . ( $document ? '.pdf' : '.png' );
    if ( $document ) {
        $text = 'BT /F1 14 Tf 50 730 Td (' . $token . ' ' . $name . ') Tj ET';
        $objects = array( '<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>', '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>', '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>', '<< /Length ' . strlen( $text ) . ">>\nstream\n" . $text . "\nendstream" );
        $pdf = "%PDF-1.4\n"; $offsets = array( 0 ); foreach ( $objects as $n => $object ) { $offsets[] = strlen( $pdf ); $pdf .= ( $n + 1 ) . " 0 obj\n" . $object . "\nendobj\n"; }
        $xref = strlen( $pdf ); $pdf .= "xref\n0 6\n0000000000 65535 f \n"; foreach ( array_slice( $offsets, 1 ) as $offset ) { $pdf .= sprintf( "%010d 00000 n \n", $offset ); } $pdf .= "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n"; file_put_contents( $file, $pdf );
    }
    else { $img = imagecreatetruecolor( 1200, 700 ); imagefill( $img, 0, 0, imagecolorallocate( $img, random_int( 20, 150 ), 60, 140 ) ); imagestring( $img, 5, 50, 100, $name . ' SYNTHETIC', imagecolorallocate( $img, 255, 255, 255 ) ); imagepng( $img, $file ); imagedestroy( $img ); }
    $id = wp_insert_attachment( array( 'post_title' => $token . ' ' . $name, 'post_excerpt' => $token . ' CAPTION', 'post_mime_type' => $document ? 'application/pdf' : 'image/png', 'post_status' => 'inherit', 'post_author' => $accounts['journalist']['id'] ), $file, $parent, true );
    if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
    wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
    pll_set_post_language( $id, 'uk' );
    return $id;
    } );
}
function sec_no_content( $who, $url, $label ) {
    global $token;
    $response = wf_http( $who, $url );
    $leaked = false;
    foreach ( array( ' TITLE', ' BODY', ' FINDINGS', ' DOCUMENT', ' CAPTION', ' SEC' ) as $suffix ) { $leaked = $leaked || str_contains( $response['body'], $token . $suffix ); }
    wf_check( ! $leaked, $label . ' contains no private content (HTTP ' . $response['status'] . ')' );
    return $response;
}
function sec_files( $ids, $public = false ) {
    global $report, $token;
    foreach ( $ids as $id ) {
        foreach ( offside_media_paths( $id ) as $path ) {
            $url = '/wp-content/uploads/' . $path; $clean = offside_clean_cached( wp_upload_dir()['basedir'] . '/' . $path ); if ( is_wp_error( $clean ) ) { throw new RuntimeException( 'Fixture cleaning missing: ' . basename( $path ) ); } $bytes = file_get_contents( $clean['output'] );
            foreach ( $public ? array( 'anon' ) : array( 'anon', 'journalist_other', 'journalist', 'editor', 'publisher' ) as $who ) {
                $r = wf_http( $who, $url ); $allowed = $public || ! in_array( $who, array( 'anon', 'journalist_other' ), true );
                wf_check( $allowed ? ( $r['status'] === 200 && hash( 'sha256', $r['body'] ) === hash( 'sha256', $bytes ) ) : ( $r['status'] === 404 && ! str_contains( $r['body'], $token ) && ! str_contains( $r['body'], substr( $bytes, 0, 16 ) ) ), $who . ' ' . ( $allowed ? 'reads exact bytes' : 'cannot read any file bytes' ) . ' ' . basename( $path ) );
                wf_check( str_contains( $r['headers']['cache-control'] ?? '', 'no-store' ) && ! isset( $r['headers']['etag'] ), 'File response is not cacheable: ' . $who . ' ' . basename( $path ) );
                $report['direct_files'][] = array( 'url' => $url, 'who' => $who, 'status' => $r['status'], 'expected_access' => $allowed );
            }
        }
    }
}
try {
    wf_check( offside_media_root() && ! str_starts_with( offside_media_root(), wp_normalize_path( ABSPATH ) ), 'Storage is outside the WordPress webroot' );
    $source = offside_wf_internal( function () use ( $accounts, $token ) { $id = wp_insert_post( array( 'post_type' => 'investigation', 'post_status' => 'draft', 'post_author' => $accounts['journalist']['id'], 'post_title' => $token . ' TITLE', 'post_content' => '<!-- wp:paragraph --><p>' . $token . ' BODY</p><!-- /wp:paragraph -->', 'meta_input' => array( '_offside_fixture' => 'media-security-v1' ) ), true ); pll_set_post_language( $id, 'uk' ); return $id; } );
    $image = sec_file( $source, 'SEC-OLD-' . $run ); $pdf = sec_file( $source, 'SEC-DOCUMENT-' . $run, true );
    $body = get_post_field( 'post_content', $source ) . '<!-- wp:file {"id":' . $pdf . '} --><div class="wp-block-file"><a href="' . wp_get_attachment_url( $pdf ) . '">' . $token . ' DOCUMENT</a></div><!-- /wp:file -->';
    wf_check( wf_rest( 'journalist', $source, array( 'content' => $body, 'featured_media' => $image, 'meta' => array( '_offside_key_findings' => $token . ' FINDINGS' ) ) )['status'] === 200, 'Gutenberg REST saves protected featured image and document' );
    $report['source'] = $source; $report['private_marker'] = $token; $report['media'] = array( $image, $pdf );
    foreach ( array( 'draft', 'pending', 'offside_approved' ) as $state ) {
        if ( $state === 'pending' ) { wf_action_test( 'journalist', $source, 'submit' ); }
        if ( $state === 'offside_approved' ) { wf_action_test( 'editor', $source, 'ready' ); wf_action_test( 'publisher', $source, 'approve' ); }
        foreach ( array( 'anon', 'journalist_other' ) as $who ) {
            foreach ( array( '/?post_type=investigation&p=' . $source, '/?p=' . $source . '&preview=true', '/?post_type=investigation&p=' . $source . '&post_status=' . $state, '/wp-json/wp/v2/investigations/' . $source, '/wp-json/wp/v2/investigations/' . $source . '?context=edit', '/?attachment_id=' . $image, '/wp-json/wp/v2/media/' . $image, '/wp-json/wp/v2/media?search=' . $token, '/?s=' . $token, '/investigations/', '/?feed=rss2&post_type=investigation', '/wp-json/wp/v2/search?search=' . $token, '/wp-sitemap.xml', '/wp-sitemap-posts-investigation-1.xml', '/wp-json/oembed/1.0/embed?url=' . rawurlencode( home_url( '/?post_type=investigation&p=' . $source ) ) ) as $url ) { sec_no_content( $who, $url, $state . ' ' . $who . ' ' . $url ); }
        }
        sec_files( array( $image, $pdf ) );
    }
    $preview = wf_state_test( 'journalist', $source )['preview'];
    wf_check( str_contains( wf_http( 'journalist', $preview )['body'], $token ), 'Authorized saved Preview renders the private text' );
    sec_no_content( 'anon', $preview, 'Anonymous cannot reuse the authorized Preview URL' ); sec_no_content( 'journalist_other', $preview, 'Other Journalist cannot reuse the authorized Preview URL' );
    $url = wp_get_attachment_url( $image );
    wf_check( wf_http( 'journalist', $url, 'GET', null, false, array( 'Range: bytes=0-15' ) )['status'] === 206, 'Authorized byte range works after permission check' );
    $denied = wf_http( 'anon', $url, 'GET', null, false, array( 'Range: bytes=0-15', 'If-None-Match: anything', 'Referer: ' . $preview ) );
    wf_check( $denied['status'] === 404 && $denied['body'] === 'Not found.', 'Range, conditional request and private Referer cannot bypass access or replay cache' );
    wf_check( wf_http( 'anon', $url, 'HEAD' )['status'] === 404, 'Anonymous HEAD does not disclose a private file' );
    $foreign = wf_http( 'journalist_other', '/wp-json/wp/v2/investigations', 'POST', array( 'title' => 'SEC FOREIGN DRAFT ' . $run, 'status' => 'draft' ) ); $foreign_id = $foreign['json']['id'];
    wf_check( wf_rest( 'journalist_other', $foreign_id, array( 'featured_media' => $image ) )['status'] === 403, 'Knowing private attachment ID cannot bind it to a foreign draft as featured image' );
    wf_check( wf_rest( 'journalist_other', $foreign_id, array( 'content' => '<!-- wp:image {"id":' . $image . '} --><figure><img class="wp-image-' . $image . '" src="' . $url . '"></figure><!-- /wp:image -->' ) )['status'] === 403, 'Knowing private URL cannot gain access by embedding it in a foreign draft' );
    $published = wf_action_test( 'publisher', $source, 'publish' ); $report['public_url'] = $published['public_url'];
    sec_files( array( $image, $pdf ), true );
    $live = wf_http( 'anon', $published['public_url'] ); preg_match( '~<article\b.*?</article>~s', $live['body'], $article );
    $change = wf_action_test( 'journalist', $source, 'start_change' )['id']; $new_image = sec_file( $change, 'SEC-NEW-' . $run );
    wf_check( wf_rest( 'journalist', $change, array( 'title' => 'SEC NEW TITLE ' . $run, 'content' => '<!-- wp:paragraph --><p>SEC_NEW_BODY_' . $run . '</p><!-- /wp:paragraph -->', 'featured_media' => $new_image ), true )['status'] === 200, 'A pending change saves new private media independently' );
    $report['change'] = $change; $report['new_media'] = $new_image;
    sec_files( array( $new_image ) ); wf_live_equal( $published['public_url'], $article[0], 'Preparing new protected media leaves the complete old article unchanged' );
    sec_no_content( 'anon', '/wp-json/wp/v2/investigation-changes/' . $change, 'Anonymous cannot read a pending change' );
    wf_cycle( $change );
    sec_files( array( $new_image ) ); wf_live_equal( $published['public_url'], $article[0], 'Approved private media does not replace or expose itself before apply' );
    wf_action_test( 'publisher', $change, 'publish' ); sec_files( array( $new_image ), true );
    wf_check( str_contains( wf_http( 'anon', $published['public_url'] )['body'], 'SEC_NEW_BODY_' . $run ), 'Approved apply releases the new article and its media' );
    wf_check( wf_http( 'anon', wp_get_attachment_url( $image ) )['status'] === 200 && wf_http( 'anon', wp_get_attachment_url( $pdf ) )['status'] === 200, 'Previously published media stays public after replacement or reuse' );
    $report['status'] = 'passed';
} catch ( Throwable $error ) { $report['status'] = 'failed'; $report['error'] = $error->getMessage(); echo 'FAIL: ' . $error->getMessage() . "\n"; }
file_put_contents( $local . '/private-media-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
echo 'Private media checks: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n";
exit( $report['status'] === 'passed' ? 0 : 1 );
