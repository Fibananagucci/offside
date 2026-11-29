<?php
/** Fresh synthetic objects only; native CMS REST, HTTP bodies and exact file bytes. */
require __DIR__ . '/page-media-test-helpers.php';
$run = gmdate( 'YmdHis' ) . '-' . bin2hex( random_bytes( 2 ) ); $marker = 'PAGE_MEDIA_PRIVATE_' . $run; $inputs = pm_inputs( $run );
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'run' => $run, 'checks' => array(), 'browser_acceptance' => false, 'pages' => array(), 'media' => array(), 'direct_files' => array() );
$before_locks = offside_media_grants();
wp_set_current_user( get_user_by( 'login', $accounts['admin']['login'] )->ID );
function pm_page( $label, $lang = 'uk' ) {
    global $run, $report;
    $r = wf_http( 'admin', '/wp-json/wp/v2/pages', 'POST', array( 'title' => 'SYNTHETIC PAGE MEDIA ' . $label . ' ' . $run, 'slug' => 'page-media-qa-' . $label . '-' . $run, 'status' => 'draft' ) );
    wf_check( $r['status'] === 201, 'Administrator creates native Draft Page: ' . $label ); $id = $r['json']['id'];
    update_post_meta( $id, '_offside_fixture', 'page-media-v1' ); pll_set_post_language( $id, $lang ); $report['pages'][ $label ] = $id; return $id;
}
function pm_save( $id, $fields ) {
    wf_check( get_post_meta( $id, '_offside_fixture', true ) === 'page-media-v1', 'Only fresh marked Page is changed #' . $id );
    $r = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $id, 'POST', $fields ); wf_check( $r['status'] === 200, 'Native Page save succeeds #' . $id ); return $r['json'];
}
function pm_files( $items, $public, $stage ) {
    global $report;
    foreach ( $items as $item ) { foreach ( offside_media_paths( $item['id'] ) as $relative ) {
        $url = '/wp-content/uploads/' . $relative; $clean = offside_clean_cached( wp_upload_dir()['basedir'] . '/' . $relative ); if ( is_wp_error( $clean ) ) { throw new RuntimeException( 'Fixture cleaning missing: ' . basename( $relative ) ); } $bytes = file_get_contents( $clean['output'] );
        foreach ( $public ? array( 'anon' ) : array( 'admin', 'anon', 'journalist', 'editor', 'publisher' ) as $who ) {
            $r = wf_http( $who, $url ); $allowed = $public || $who === 'admin';
            wf_check( $allowed ? $r['status'] === 200 && hash( 'sha256', $r['body'] ) === hash( 'sha256', $bytes ) : $r['status'] === 404 && $r['body'] === 'Not found.', $stage . ' ' . $who . ' exact bytes/access: ' . basename( $relative ) );
            wf_check( str_contains( $r['headers']['cache-control'] ?? '', 'no-store' ) && ! isset( $r['headers']['etag'] ), $stage . ' no-store/no ETag: ' . $who . ' ' . basename( $relative ) );
            $report['direct_files'][] = array( 'stage' => $stage, 'url' => $url, 'role' => $who, 'status' => $r['status'], 'expected_access' => $allowed );
        }
    } }
}
function pm_hidden( $who, $url, $secrets, $label ) {
    $r = wf_http( $who, $url ); foreach ( $secrets as $secret ) { wf_check( ! str_contains( $r['body'], $secret ), $label . ' excludes private value for ' . $who . ': ' . $secret ); } return $r;
}
function pm_records( $items, $public, $stage ) {
    foreach ( $items as $item ) { foreach ( $public ? array( 'anon' ) : array( 'admin', 'anon', 'journalist', 'editor', 'publisher' ) as $who ) {
        foreach ( array( '', '?context=embed' ) as $query ) {
            $r = wf_http( $who, '/wp-json/wp/v2/media/' . $item['id'] . $query ); $allowed = $public || $who === 'admin';
            wf_check( $allowed ? $r['status'] === 200 && str_contains( $r['body'], 'SYNTHETIC_PRIVATE_CAPTION_' ) : $r['status'] >= 400 && ! str_contains( $r['body'], 'SYNTHETIC_PRIVATE_' ) && ! str_contains( $r['body'], 'source_url' ), $stage . ' REST media metadata access: ' . $who . ' #' . $item['id'] . $query );
            wf_check( str_contains( $r['headers']['cache-control'] ?? '', 'no-store' ), $stage . ' REST metadata response has no-store: ' . $who );
        }
        if ( ! $public && $who !== 'admin' ) { $r = wf_http( $who, '/?attachment_id=' . $item['id'] ); wf_check( ! str_contains( $r['body'], 'SYNTHETIC_PRIVATE_' ) && ! str_contains( $r['body'], $item['source_url'] ), $stage . ' attachment page excludes closed metadata/file URL: ' . $who ); }
    } }
}
try {
    $uk = pm_page( 'uk' ); $image = pm_upload( $inputs['image'], $uk ); $pdf = pm_upload( $inputs['pdf'], $uk ); $report['media']['initial'] = array( $image['id'], $pdf['id'] );
    $content = pm_content( $marker, $image, $pdf ); pm_save( $uk, array( 'content' => $content, 'featured_media' => $image['id'] ) );
    $opened = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $uk . '?context=edit' );
    wf_check( $opened['json']['content']['raw'] === $content && $opened['json']['featured_media'] === $image['id'], 'Reopen preserves Gutenberg image/file blocks, caption, links and featured media' );
    pm_files( array( $image, $pdf ), false, 'Draft' ); pm_records( array( $image, $pdf ), false, 'Draft' );
    $preview = '/?page_id=' . $uk . '&preview=true'; $p = wf_http( 'admin', $preview );
    wf_check( $p['status'] === 200 && str_contains( $p['body'], $marker ) && str_contains( $p['headers']['cache-control'] ?? '', 'no-store' ), 'Administrator reads native saved Page Preview with no-store' );
    $closed_values = array( $marker, 'SYNTHETIC_PRIVATE_MEDIA_' . basename( $inputs['image'] ), 'SYNTHETIC_PRIVATE_CAPTION_' . basename( $inputs['image'] ), 'SYNTHETIC_PRIVATE_ALT_' . basename( $inputs['image'] ), 'SYNTHETIC_PRIVATE_MEDIA_' . basename( $inputs['pdf'] ), 'SYNTHETIC_PRIVATE_CAPTION_' . basename( $inputs['pdf'] ) );
    foreach ( array( 'anon', 'journalist', 'editor', 'publisher' ) as $who ) {
        foreach ( array( '/?page_id=' . $uk, $preview, '/?page_id=' . $uk . '&post_status=draft', '/wp-json/wp/v2/pages/' . $uk . '?_embed', '/wp-json/wp/v2/pages/' . $uk . '?context=edit', '/wp-json/wp/v2/pages/' . $uk . '/autosaves', '/?attachment_id=' . $image['id'], '/?attachment_id=' . $pdf['id'], '/wp-json/wp/v2/media/' . $image['id'], '/wp-json/wp/v2/media/' . $pdf['id'] . '?context=embed', '/wp-json/wp/v2/media?parent=' . $uk, '/wp-json/wp/v2/media?search=' . $run, '/?s=' . $run, '/?feed=rss2', '/wp-json/wp/v2/search?search=' . $run, '/wp-sitemap-posts-page-1.xml', '/wp-json/oembed/1.0/embed?url=' . rawurlencode( home_url( '/?page_id=' . $uk ) ) ) as $url ) { pm_hidden( $who, $url, $closed_values, 'Draft public surface ' . $url ); }
        $denied = wf_http( $who, '/wp-json/wp/v2/pages/' . $uk, 'POST', array( 'content' => 'FORBIDDEN_PAGE_WRITE' ) ); wf_check( in_array( $denied['status'], array( 401, 403 ), true ), 'Page editing rights unchanged: ' . $who );
    }
    // Authorized first, then the exact same URL without cookies, including ranges/conditions.
    wf_http( 'admin', $image['source_url'] ); $r = wf_http( 'anon', $image['source_url'], 'GET', null, false, array( 'Range: bytes=0-31', 'If-None-Match: synthetic', 'Referer: ' . home_url( $preview ) ) );
    wf_check( $r['status'] === 404 && $r['body'] === 'Not found.' && str_contains( $r['headers']['cache-control'] ?? '', 'no-store' ), 'Authorized file request cannot prime anonymous range/conditional cache response' );
    $head = wf_http( 'anon', $image['source_url'], 'HEAD' ); wf_check( $head['status'] === 404 && ! str_contains( $head['headers']['content-type'] ?? '', 'image/' ), 'Anonymous private HEAD reveals no image response' );
    $published = pm_save( $uk, array( 'status' => 'publish' ) ); $report['public_url'] = $published['link'];
    wf_check( str_contains( wf_http( 'anon', $published['link'] )['body'], $marker ), 'Native Page publication exposes intended saved content' ); pm_files( array( $image, $pdf ), true, 'Published' );
    wf_check( wf_http( 'anon', '/wp-json/wp/v2/media/' . $image['id'] )['status'] === 200, 'Published Page attachment metadata is readable' );
    $new_inputs = pm_inputs( $run . '-new' ); $new_image = pm_upload( $new_inputs['image'], $uk ); $new_pdf = pm_upload( $new_inputs['pdf'], $uk ); $report['media']['update'] = array( $new_image['id'], $new_pdf['id'] );
    pm_files( array( $new_image, $new_pdf ), false, 'Uploaded before Page update' ); pm_records( array( $new_image, $new_pdf ), false, 'Uploaded before Page update' );
    $new_content = pm_content( 'PAGE_MEDIA_NEW_' . $run, $new_image, $new_pdf, 'SYNTHETIC_BLOCK_CAPTION_NEW' );
    $autosave = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $uk . '/autosaves', 'POST', array( 'content' => $new_content, 'title' => 'SYNTHETIC AUTOSAVE PRIVATE ' . $run ) );
    wf_check( in_array( $autosave['status'], array( 200, 201 ), true ), 'Native Gutenberg Page autosave accepted' ); pm_files( array( $new_image, $new_pdf ), false, 'Autosave before explicit update' );
    pm_records( array( $new_image, $new_pdf ), false, 'Autosave before explicit update' );
    $live = wf_http( 'anon', $published['link'] ); wf_check( str_contains( $live['body'], $marker ) && ! str_contains( $live['body'], 'PAGE_MEDIA_NEW_' . $run ), 'Upload and autosave leave the saved public Page unchanged' );
    pm_hidden( 'anon', '/wp-json/wp/v2/pages/' . $uk . '?_embed', array( 'PAGE_MEDIA_NEW_' . $run, 'SYNTHETIC_PRIVATE_CAPTION_' . basename( $new_inputs['image'] ) ), 'Published Page embed excludes unsaved new media metadata' );
    pm_save( $uk, array( 'content' => $new_content, 'featured_media' => $new_image['id'] ) ); pm_files( array( $new_image, $new_pdf ), true, 'Explicit public update' ); pm_records( array( $new_image, $new_pdf ), true, 'Explicit public update' );
    wf_check( str_contains( wf_http( 'anon', $published['link'] )['body'], 'PAGE_MEDIA_NEW_' . $run ), 'Explicit update publishes the intended new content' );
    $reuse = pm_page( 'reuse' ); pm_save( $reuse, array( 'content' => pm_content( 'PAGE_MEDIA_REUSE_PRIVATE_' . $run, $image, $pdf, 'SYNTHETIC_REUSE_CAPTION' ) ) ); pm_files( array( $image, $pdf ), true, 'Public file reused in Draft' );
    wf_check( ! str_contains( wf_http( 'anon', '/?page_id=' . $reuse . '&preview=true' )['body'], 'PAGE_MEDIA_REUSE_PRIVATE_' . $run ), 'Reusing public media does not expose Draft Page text' );
    $en = pm_page( 'en', 'en' ); offside_wf_internal( function () use ( $uk, $en ) { pll_save_post_translations( array( 'uk' => $uk, 'en' => $en ) ); } );
    $en_content = pm_content( 'PAGE_MEDIA_EN_INDEPENDENT_' . $run, $image, $pdf, 'SYNTHETIC_BLOCK_CAPTION_EN' ); $en_saved = pm_save( $en, array( 'content' => $en_content, 'status' => 'publish' ) ); $report['english_url'] = $en_saved['link'];
    $global_caption = wf_http( 'anon', '/wp-json/wp/v2/media/' . $image['id'] )['json']['caption'];
    pm_save( $uk, array( 'content' => str_replace( 'SYNTHETIC_BLOCK_CAPTION_NEW', 'SYNTHETIC_BLOCK_CAPTION_UK_EDITED', $new_content ) ) );
    $en_opened = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $en . '?context=edit' );
    wf_check( $en_opened['json']['content']['raw'] === $en_content && str_contains( wf_http( 'anon', $en_saved['link'] )['body'], 'SYNTHETIC_BLOCK_CAPTION_EN' ), 'Published EN content and block caption remain unchanged after UK save' );
    wf_check( wf_http( 'anon', '/wp-json/wp/v2/media/' . $image['id'] )['json']['caption'] === $global_caption, 'Block caption edit does not modify shared attachment caption' );
    wf_check( pll_get_post_translations( $uk ) === array( 'uk' => $uk, 'en' => $en ) && str_contains( wf_http( 'anon', $published['link'] )['body'], esc_url( $en_saved['link'] ) ), 'Reciprocal Polylang pair and exact public language switch preserved' );
    $password_page = pm_page( 'password' ); $locked_image = pm_upload( $inputs['image'], $password_page ); $locked_pdf = pm_upload( $inputs['pdf'], $password_page );
    pm_save( $password_page, array( 'content' => pm_content( 'PASSWORD_PAGE_PRIVATE_' . $run, $locked_image, $locked_pdf ), 'password' => 'synthetic-test-only', 'status' => 'publish' ) ); pm_files( array( $locked_image, $locked_pdf ), false, 'Password Page is not a public release' );
    pm_records( array( $locked_image, $locked_pdf ), false, 'Password Page is not a public release' );
    $unused = pm_upload( pm_inputs( $run . '-unused' )['image'], $uk ); $report['media']['unreferenced'] = $unused['id']; pm_save( $uk, array( 'title' => $published['title']['raw'] ?? 'SYNTHETIC PAGE MEDIA UK ' . $run ) ); pm_files( array( $unused ), false, 'Unreferenced upload remains private after save' );
    pm_records( array( $unused ), false, 'Unreferenced upload remains private after save' );
    $after = offside_media_grants( true ); foreach ( $before_locks as $kind => $entries ) { foreach ( $entries as $key => $value ) { wf_check( ( $after[ $kind ][ $key ] ?? null ) === $value, 'Existing publication grant retained: ' . $kind . ' ' . $key ); } }
    $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
file_put_contents( $local . '/page-media-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
echo 'Page media: ' . count( $report['checks'] ) . '; ' . $report['status'] . '; direct file cases: ' . count( $report['direct_files'] ) . "\n"; exit( $report['status'] === 'passed' ? 0 : 1 );
