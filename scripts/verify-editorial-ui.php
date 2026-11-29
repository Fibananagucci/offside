<?php
/** Isolated local HTTP regression. Never counts as visual Gutenberg acceptance. */
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true ); require __DIR__ . '/verify-editorial.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
$ui = json_decode( file_get_contents( $local . '/editorial-ui-fixtures.json' ), true );
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array(), 'browser_acceptance' => false );
function ui_stage_check( $id, $stage ) {
    $s = wf_state_test( 'editor', $id ); wf_check( ( $s['stage']['code'] ?? '' ) === $stage, 'Queue stage #' . $id . ': ' . $stage );
    if ( get_post_type( $id ) === 'offside_change' ) {
        foreach ( array( 'editor', 'publisher' ) as $role ) {
            $list = wf_http( $role, '/wp-admin/edit.php?post_type=offside_change&orderby=ID&order=desc' );
            wf_check( $list['status'] === 200 && str_contains( $list['body'], 'data-stage="' . $stage . '"' ), $role . ' queue renders ' . $stage );
        }
    }
}
try {
    $uk = $ui['posts']['uk']; $en = $ui['posts']['en']; $media = $ui['media'];
    foreach ( array( $uk, $en ) as $id ) { wf_check( get_post_meta( $id, '_offside_fixture', true ) === 'editorial-ui-v1' && get_post_status( $id ) === 'draft', 'Fresh isolated UI fixture #' . $id ); }
    // Pure filter check; CLI mutations would retain the global workflow mutex across HTTP requests.
    $before = wp_get_attachment_metadata( $media );
    $probe = $before; $probe['sizes']['stale-test'] = array( 'file' => 'old-large.png', 'width' => $before['width'] + 100, 'height' => $before['height'] + 100 );
    wf_check( ! isset( offside_media_edited_metadata( $probe, $media )['sizes']['stale-test'] ), 'Metadata filter excludes stale oversized crop derivative' );
    $after = wp_get_attachment_metadata( $media );
    foreach ( $after['sizes'] ?? array() as $size ) { wf_check( $size['width'] <= $after['width'] && $size['height'] <= $after['height'], 'Crop derivative fits current full image: ' . $size['file'] ); }
    wf_check( is_file( get_attached_file( $media ) ), 'Native cropped full image preserved on private storage' );
    foreach ( array( 'uk' => $uk, 'en' => $en ) as $lang => $id ) {
        $s = wf_state_test( 'editor', $id ); $p = wf_http( 'editor', $s['preview'] );
        wf_check( $p['status'] === 200 && str_contains( $p['body'], 'class="investigation-content"' ) && str_contains( $p['body'], 'content-typography.css' ), $lang . ' private Preview uses theme article and typography' );
        wf_check( str_contains( $p['body'], '<html lang="' . $lang . '"' ) && str_contains( $p['body'], $lang === 'uk' ? 'Ключові висновки' : 'Key findings' ) && str_contains( $p['body'], $lang === 'uk' ? 'Виправлення' : 'Corrections' ), $lang . ' private Preview language and headings' );
        foreach ( array( 'anon', 'journalist_other' ) as $role ) { $deny = wf_http( $role, $s['preview'] ); wf_check( $deny['status'] >= 400 && ! str_contains( $deny['body'], 'UI_QA_OLD_BODY' ), $role . ' cannot read ' . $lang . ' private Preview' ); }
        wf_check( str_contains( $p['headers']['cache-control'] ?? '', 'no-store' ), 'Authorized Preview is never cacheable: ' . $lang );
        wf_cycle( $id ); $public = wf_action_test( 'publisher', $id, 'publish' ); $urls[ $lang ] = $public['public_url'];
    }
    foreach ( $urls as $lang => $url ) { $r = wf_http( 'anon', $url ); preg_match( '~<article\b.*?</article>~s', $r['body'], $a ); $articles[ $lang ] = $a[0] ?? ''; wf_check( $r['status'] === 200 && str_contains( $articles[ $lang ], 'UI_QA_OLD_BODY_' . $lang ), 'Published OLD article: ' . $lang ); }
    $copy = wf_action_test( 'journalist', $uk, 'start_change' ); $change = $copy['id']; $report['change'] = $change; $report['urls'] = $urls;
    wf_check( wf_action_test( 'publisher', $uk, 'start_change' )['id'] === $change, 'Repeated prepare changes reuses same copy' );
    $r = wf_rest( 'editor', $change, array( 'title' => 'UI QA NEW ' . $ui['run'], 'content' => '<!-- wp:paragraph --><p>UI_QA_NEW_BODY</p><!-- /wp:paragraph -->', 'meta' => array( '_offside_key_findings' => 'UI_QA_NEW_FINDINGS', '_offside_corrections' => 'UI_QA_NEW_CORRECTIONS', '_offside_caption_override' => true, '_offside_image_caption' => 'UI_QA_NEW_CAPTION' ) ), true );
    wf_check( $r['status'] === 200, 'Editor saves NEW fields in separate change' );
    $clone = wf_action_test( 'editor', $change, 'clone_media' );
    wf_check( wf_http( 'editor', '/wp-json/wp/v2/media/' . $media, 'POST', array( 'caption' => 'FORBIDDEN_SHARED' ) )['status'] === 403, 'Published shared media caption remains immutable' );
    $new_media = wf_http( 'editor', '/wp-json/wp/v2/media/' . $clone['media_id'] . '?context=edit' ); $new_url = $new_media['json']['source_url'];
    wf_check( wf_http( 'anon', $new_url )['status'] === 404, 'New editorial media is private before apply' );
    foreach ( array( 'journalist', 'editor', 'publisher' ) as $role ) { $list = wf_http( $role, '/wp-admin/edit.php?post_type=investigation&orderby=ID&order=desc' ); wf_check( str_contains( $list['body'], 'Правки #' . $change ) && str_contains( $list['body'], 'Відкрити редакцію #' . $change ), $role . ' sees active change indicator and direct link beside live publication' ); }
    wf_live_equal( $urls['uk'], $articles['uk'], 'Draft change leaves OLD public HTML unchanged' );
    wf_action_test( 'journalist', $change, 'submit' ); ui_stage_check( $change, 'editor' );
    wf_action_test( 'editor', $change, 'ready' ); ui_stage_check( $change, 'publisher' );
    wf_action_test( 'publisher', $change, 'approve' ); ui_stage_check( $change, 'approved' );
    wf_live_equal( $urls['uk'], $articles['uk'], 'Approved still leaves OLD public HTML unchanged' );
    $r = wf_rest( 'publisher', $change, array( 'meta' => array( '_offside_corrections' => 'UI_QA_NEW_FINAL' ) ), true );
    wf_check( $r['status'] === 200 && wf_state_test( 'publisher', $change )['status'] === 'draft', 'Editing Approved resets state and queue to Draft' );
    wf_action_test( 'publisher', $change, 'publish', 403 ); wf_cycle( $change ); wf_action_test( 'publisher', $change, 'publish' );
    ui_stage_check( $change, 'applied' );
    $new = wf_http( 'anon', $urls['uk'] ); foreach ( array( 'UI_QA_NEW_BODY', 'UI_QA_NEW_FINDINGS', 'UI_QA_NEW_FINAL', 'UI_QA_NEW_CAPTION' ) as $text ) { wf_check( str_contains( $new['body'], $text ), 'Apply exposes saved field: ' . $text ); }
    preg_match( '~<article\b.*?</article>~s', $new['body'], $a ); wf_action_test( 'publisher', $change, 'publish', 403 ); wf_live_equal( $urls['uk'], $a[0], 'Repeated Apply cannot apply twice or change public HTML' );
    wf_check( wf_http( 'anon', $new_url )['status'] === 200 && wf_http( 'anon', wp_get_attachment_url( $media ) )['status'] === 200, 'New approved and previously published media both remain readable' );
    wf_live_equal( $urls['en'], $articles['en'], 'Published EN remains byte-for-byte unchanged after UK apply' );
    $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
file_put_contents( $local . '/editorial-ui-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
echo 'Editorial UI HTTP: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n"; exit( $report['status'] === 'passed' ? 0 : 1 );
