<?php
/** Fresh CMS uploads + delivered bytes. Separate from visual browser acceptance. */
require __DIR__ . '/page-media-test-helpers.php';
$run = gmdate( 'YmdHis' ) . '-' . bin2hex( random_bytes( 2 ) ); $canary = 'OFFSIDE_PRIVATE_METADATA_CANARY_20261112';
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array(), 'browser_acceptance' => false, 'run' => $run, 'served' => array() );
$fixtures = $local . '/clean-fixtures'; wp_mkdir_p( $local . '/clean-served' );
function mc_create( $type, $lang, $author ) {
    global $run;
    return offside_wf_internal( function () use ( $type, $lang, $author, $run ) { $id = wp_insert_post( array( 'post_type' => $type, 'post_status' => 'draft', 'post_title' => 'SYNTHETIC CLEAN OLD ' . strtoupper( $lang ) . ' ' . $run, 'post_author' => $author, 'post_content' => '<!-- wp:paragraph --><p>SYNTHETIC CLEAN OLD BODY ' . $lang . '</p><!-- /wp:paragraph -->', 'meta_input' => array( '_offside_fixture' => 'media-clean-v1' ) ), true ); pll_set_post_language( $id, $lang ); return $id; } );
}
function mc_files( $who, $id, $allowed, $stage ) {
    global $report, $local, $canary;
    foreach ( offside_media_paths( $id ) as $path ) {
        $r = wf_http( $who, '/wp-content/uploads/' . $path );
        if ( ! $allowed ) { wf_check( $r['status'] === 404 && $r['body'] === 'Not found.', $stage . ': no bytes for ' . $who . ' ' . basename( $path ) ); continue; }
        $raw = offside_media_root() . '/' . $path; $clean = offside_clean_cached( $raw );
        wf_check( ! is_wp_error( $clean ) && $r['status'] === 200 && hash( 'sha256', $r['body'] ) === $clean['sha256'] && ! str_contains( $r['body'], $canary ), $stage . ': exact verified metadata-free bytes ' . basename( $path ) );
        wf_check( str_contains( $r['headers']['cache-control'] ?? '', 'no-store' ) && ( $r['headers']['x-content-type-options'] ?? '' ) === 'nosniff', $stage . ': no-store/nosniff' );
        $saved = $local . '/clean-served/' . $id . '-' . basename( $path ); file_put_contents( $saved, $r['body'] ); $report['served'][ $saved ] = array( 'id' => $id, 'url' => '/wp-content/uploads/' . $path );
    }
}
function mc_bad_upload( $file ) {
    global $accounts;
    if ( defined( 'OFFSIDE_EDITORIAL_MFA' ) && OFFSIDE_EDITORIAL_MFA ) {
        $c = mf_client();
        offside_mfa_test_login( $c, $accounts['admin'] );
    } else {
        $c = curl_init(); curl_setopt_array( $c, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 50, CURLOPT_URL => home_url( '/wp-login.php' ) ) ); curl_exec( $c );
        curl_setopt_array( $c, array( CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query( array( 'log' => $accounts['admin']['login'], 'pwd' => $accounts['admin']['password'], 'testcookie' => '1', 'redirect_to' => home_url( '/wp-admin/' ) ) ) ) ); curl_exec( $c );
    }
    curl_setopt_array( $c, array( CURLOPT_HTTPGET => true, CURLOPT_URL => home_url( '/wp-admin/post-new.php?post_type=page' ) ) ); $html = curl_exec( $c ); preg_match( '/createNonceMiddleware\(\s*["\x27]([a-f0-9]+)["\x27]/', $html, $n );
    curl_setopt_array( $c, array( CURLOPT_URL => home_url( '/wp-json/wp/v2/media' ), CURLOPT_POST => true, CURLOPT_HTTPHEADER => array( 'X-WP-Nonce: ' . $n[1] ), CURLOPT_POSTFIELDS => array( 'file' => new CURLFile( $file ) ) ) ); $body = curl_exec( $c ); $status = curl_getinfo( $c, CURLINFO_HTTP_CODE );
    wf_check( $status >= 400 && str_contains( $body, 'Offside' ) && ! str_contains( $body, 'source_url' ), 'CMS upload rejects unsupported/broken type with meaningful error: ' . basename( $file ) );
}
try {
    wf_check( array_values( get_allowed_mime_types() ) === array( 'image/jpeg', 'image/png', 'image/webp', 'application/pdf' ), 'Only four publication formats allowed' );
    $admin_id = get_user_by( 'login', $accounts['admin']['login'] )->ID;
    $page = mc_create( 'page', 'uk', $admin_id ); $report['page'] = $page;
    $image = pm_upload( $fixtures . '/metadata-large.png', $page ); $pdf = pm_upload( $fixtures . '/metadata.pdf', $page );
    $content = pm_content( 'SYNTHETIC CLEAN PAGE BODY', $image, $pdf, 'EDITORIAL BLOCK CAPTION RETAINED' );
    wf_check( wf_http( 'admin', '/wp-json/wp/v2/pages/' . $page, 'POST', array( 'content' => $content, 'featured_media' => $image['id'], 'meta' => array( '_offside_seo_image' => $image['id'] ) ) )['status'] === 200, 'Native Page Draft saves image/PDF/SEO-image and editorial block caption' );
    foreach ( array( $image, $pdf ) as $item ) { mc_files( 'admin', $item['id'], true, 'Draft authorized' ); mc_files( 'anon', $item['id'], false, 'Draft anonymous' ); mc_files( 'journalist', $item['id'], false, 'Page rights' ); }
    $detail = wf_http( 'admin', '/wp-json/wp/v2/media/' . $image['id'] . '?context=edit' );
    wf_check( $detail['json']['caption']['raw'] === $image['caption']['raw'] && $detail['json']['alt_text'] === $image['alt_text'] && empty( $detail['json']['media_details']['image_meta'] ), 'Editorial attachment caption/alt retained, imported image metadata not exposed' );
    $published = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $page, 'POST', array( 'status' => 'publish' ) ); wf_check( $published['status'] === 200, 'Native Page publication succeeds after cleaning' ); $page_url = $published['json']['link'];
    foreach ( array( $image, $pdf ) as $item ) { mc_files( 'anon', $item['id'], true, 'Published Page' ); }
    wf_check( str_contains( wf_http( 'anon', $page_url )['body'], 'EDITORIAL BLOCK CAPTION RETAINED' ), 'Public Page retains editorial block caption' );
    $new = pm_upload( $fixtures . '/rotated.jpg', $page ); mc_files( 'anon', $new['id'], false, 'New upload to public parent' );
    $saved = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $page, 'POST', array( 'meta' => array( '_offside_seo_image' => $new['id'] ) ) ); wf_check( $saved['status'] === 200, 'Native Page Update releases cleaned social-only JPEG' ); mc_files( 'anon', $new['id'], true, 'Public Page Update' );
    $reuse = mc_create( 'page', 'en', $admin_id );
    wf_check( wf_http( 'admin', '/wp-json/wp/v2/pages/' . $reuse, 'POST', array( 'featured_media' => $image['id'] ) )['status'] === 200, 'Public media can be reused in another Draft' ); mc_files( 'anon', $image['id'], true, 'Public file remains public' );
    $uk = mc_create( 'investigation', 'uk', $accounts['journalist']['id'] ); $en = mc_create( 'investigation', 'en', $accounts['journalist']['id'] ); offside_wf_internal( function () use ( $uk, $en ) { pll_save_post_translations( array( 'uk' => $uk, 'en' => $en ) ); } ); $report['uk'] = $uk; $report['en'] = $en;
    foreach ( array( $uk, $en ) as $id ) { wf_check( wf_rest( 'journalist', $id, array( 'featured_media' => $image['id'], 'meta' => array( '_offside_seo_image' => $image['id'] ) ) )['status'] === 200, 'Investigation selects public media without revoking its grant' ); wf_cycle( $id ); wf_action_test( 'publisher', $id, 'publish' ); }
    $uk_url = get_permalink( $uk ); $en_url = get_permalink( $en ); $old = wf_http( 'anon', $uk_url )['body']; $english = wf_http( 'anon', $en_url )['body'];
    $change = wf_action_test( 'journalist', $uk, 'start_change' )['id']; $report['change'] = $change; $fresh = pm_upload( $fixtures . '/metadata.webp', $change );
    wf_check( wf_rest( 'journalist', $change, array( 'title' => 'SYNTHETIC CLEAN NEW ' . $run, 'content' => '<!-- wp:paragraph --><p>SYNTHETIC CLEAN NEW BODY</p><!-- /wp:paragraph -->', 'featured_media' => $fresh['id'], 'meta' => array( '_offside_seo_image' => $fresh['id'], '_offside_caption_override' => true, '_offside_image_caption' => 'SYNTHETIC CLEAN NEW EDITORIAL CAPTION' ) ), true )['status'] === 200, 'Separate revision saves NEW image/title/body/SEO/editorial caption' );
    mc_files( 'journalist', $fresh['id'], true, 'Revision authorized' ); mc_files( 'anon', $fresh['id'], false, 'Revision anonymous' ); wf_live_equal( $uk_url, ( preg_match( '~<article\b.*?</article>~s', $old, $m ) ? $m[0] : '' ), 'Public OLD article unchanged during revision' );
    wf_cycle( $change ); wf_check( wf_http( 'anon', $uk_url )['body'] === $old, 'Full public HTML including SEO unchanged at Approved' ); mc_files( 'anon', $fresh['id'], false, 'Approved not applied' );
    wf_check( wf_rest( 'publisher', $change, array( 'meta' => array( '_offside_seo_description' => 'SYNTHETIC CLEAN NEW DESCRIPTION' ) ), true )['status'] === 200 && wf_state_test( 'publisher', $change )['status'] === 'draft', 'Approved SEO edit still resets approval' );
    wf_cycle( $change ); wf_action_test( 'publisher', $change, 'publish' ); mc_files( 'anon', $fresh['id'], true, 'Explicit approved apply' );
    wf_check( str_contains( wf_http( 'anon', $uk_url )['body'], 'SYNTHETIC CLEAN NEW BODY' ) && wf_http( 'anon', $en_url )['body'] === $english, 'Applied UK content changes independently of complete public EN HTML' );
    // Tamper only with this fresh private-test artifact, restore in finally.
    $isolated = pm_upload( $fixtures . '/profile.png', $reuse ); $raw = get_attached_file( $isolated['id'] ); $clean = offside_clean_cached( $raw ); $bytes = file_get_contents( $clean['output'] );
    try { file_put_contents( $clean['output'], $bytes . 'SYNTHETIC TAMPER' ); $deny = wf_http( 'admin', wp_get_attachment_url( $isolated['id'] ) ); wf_check( $deny['status'] === 404 && $deny['body'] === 'Not found.', 'Corrupted publication copy fails closed even for Administrator' ); } finally { file_put_contents( $clean['output'], $bytes ); }
    mc_files( 'admin', $isolated['id'], true, 'Restored verified original and independently certified derivative' );
    mc_bad_upload( $fixtures . '/broken.pdf' ); mc_bad_upload( $fixtures . '/signed.pdf' ); mc_bad_upload( $fixtures . '/form.pdf' ); mc_bad_upload( $fixtures . '/animated.png' ); mc_bad_upload( $fixtures . '/vector.svg' );
    $audit = json_decode( file_get_contents( $local . '/media-clean-prepared.json' ), true );
    foreach ( $audit['records'] as $row ) { if ( $row['state'] === 'needs-processing-or-review' ) { $r = wf_http( 'anon', '/wp-content/uploads/' . $row['path'] ); wf_check( $r['status'] === 404 && $r['body'] === 'Not found.', 'Legacy rejected synthetic PDF fails closed: ' . basename( $row['path'] ) ); } }
    $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
file_put_contents( $local . '/media-clean-integration.json', wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); echo 'Media cleaning integration: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n"; exit( $report['status'] === 'passed' ? 0 : 1 );
