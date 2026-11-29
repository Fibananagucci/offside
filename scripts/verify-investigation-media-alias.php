<?php
/** LOCAL-01: real native-MFA HTTP clients and fresh, synthetic shared-file records. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'OFFSIDE_EDITORIAL_MFA', true );
require __DIR__ . '/page-media-test-helpers.php';
$run = gmdate( 'YmdHis' ) . '-' . bin2hex( random_bytes( 2 ) );
$report = array( 'status' => 'running', 'run' => $run, 'checks' => array(), 'browser_acceptance' => false );
function ia_draft( $lang, $marker, $who = 'journalist' ) {
    $r = wf_http( $who, '/wp-json/wp/v2/investigations', 'POST', array( 'title' => 'SYNTHETIC ALIAS ' . $marker, 'content' => '<!-- wp:paragraph --><p>' . $marker . '</p><!-- /wp:paragraph -->', 'status' => 'draft' ) );
    wf_check( $r['status'] === 201, 'Fresh synthetic ' . $lang . ' Draft created' ); $id = $r['json']['id'];
    offside_wf_internal( function () use ( $id, $lang ) { pll_set_post_language( $id, $lang ); } ); return $id;
}
function ia_alias( $image, $marker, $parent = 0, $owner = 'journalist' ) {
    global $accounts;
    return offside_wf_internal( function () use ( $image, $marker, $parent, $owner, $accounts ) {
        $id = wp_insert_attachment( array( 'post_title' => $marker . '_TITLE', 'post_excerpt' => $marker . '_CAPTION', 'post_content' => $marker . '_DESCRIPTION', 'post_author' => $accounts[$owner]['id'], 'post_status' => 'inherit', 'post_mime_type' => 'image/png' ), get_attached_file( $image['id'] ), $parent );
        wp_update_attachment_metadata( $id, wp_get_attachment_metadata( $image['id'] ) ); update_post_meta( $id, '_wp_attachment_image_alt', $marker . '_ALT' ); return $id;
    } );
}
function ia_content( $marker, $image ) {
    return '<!-- wp:paragraph --><p>' . $marker . '</p><!-- /wp:paragraph --><!-- wp:image {"id":' . $image['id'] . '} --><figure class="wp-block-image"><img class="wp-image-' . $image['id'] . '" src="' . esc_url( $image['source_url'] ) . '" alt="SYNTHETIC"/><figcaption>' . $marker . '_BLOCK_CAPTION</figcaption></figure><!-- /wp:image -->';
}
function ia_closed( $alias, $marker, $stage ) {
    offside_media_grants( true ); clean_post_cache( $alias );
    foreach ( array( 'anon', 'journalist_other' ) as $who ) {
        foreach ( array( '/wp-json/wp/v2/media/' . $alias, '/?rest_route=/wp/v2/media/' . $alias, '/?attachment_id=' . $alias, '/?p=' . $alias . '&preview=true' ) as $path ) {
            $r = wf_http( $who, $path ); wf_check( $r['status'] >= 400 && ! str_contains( $r['body'], $marker ), $stage . ': ' . $who . ' private alias hidden ' . $path );
        }
        $r = wf_http( $who, '/wp-json/wp/v2/media?include=' . $alias ); wf_check( ! str_contains( $r['body'], $marker ), $stage . ': ' . $who . ' media collection excludes private alias' );
    }
    wf_check( ! offside_media_public( $alias ), $stage . ': no metadata record grant' );
}
function ia_bytes( $image, $stage, $public = true ) {
    $id = $image['id'];
    foreach ( offside_media_paths( $id ) as $path ) {
        $r = wf_http( 'anon', wp_upload_dir()['baseurl'] . '/' . $path );
        $clean = offside_clean_cached( wp_upload_dir()['basedir'] . '/' . $path );
        wf_check( $public ? ( $r['status'] === 200 && ! is_wp_error( $clean ) && hash( 'sha256', $r['body'] ) === $clean['sha256'] ) : ( $r['status'] === 404 && $r['body'] === 'Not found.' ), $stage . ': certified original/derivative ' . $path );
    }
}
try {
    $id = ia_draft( 'uk', 'ALIAS_OLD_' . $run ); $inputs = pm_inputs( 'investigation-alias-' . $run ); $image = pm_upload( $inputs['image'], $id );
    $marker = 'UNSELECTED_PRIVATE_' . $run; $alias = ia_alias( $image, $marker );
    $report['fixtures'] = array( 'uk' => $id, 'original' => $image['id'], 'alias' => $alias );
    ia_closed( $alias, $marker, 'Draft' ); ia_bytes( $image, 'Draft', false );
    wf_check( wf_rest( 'journalist', $id, array( 'content' => ia_content( 'ALIAS_OLD_' . $run, $image ), 'featured_media' => $image['id'] ) )['status'] === 200, 'Explicit original saves despite shared-file alias' );
    clean_post_cache( $id ); $report['resolved_media_ids'] = offside_wf_media_ids( $id );
    wf_cycle( $id ); ia_closed( $alias, $marker, 'First Approved' );
    wf_action_test( 'publisher', $id, 'publish' );
    $after = wf_http( 'anon', '/wp-json/wp/v2/media/' . $alias );
    $report['first_publication'] = array( 'alias_http' => $after['status'], 'private_caption_leaked' => str_contains( $after['body'], $marker ) );
    wf_check( $after['status'] === 404 && ! str_contains( $after['body'], $marker ), 'LOCAL-01 regression: publication never releases unselected alias metadata' );
    ia_closed( $alias, $marker, 'Published' ); ia_bytes( $image, 'Published' );
    wf_check( offside_media_public( $image['id'] ) && wf_http( 'anon', '/wp-json/wp/v2/media/' . $image['id'] )['status'] === 200, 'Selected record remains public' );
    clean_post_cache( $id ); $public = get_post_meta( $id, '_offside_wf_public', true );
    wf_check( array_keys( $public['media'] ) === array( $image['id'] ), 'Public snapshot includes only selected record' );
    $url = get_permalink( $id ); $old = wf_http( 'anon', $url )['body'];
    $en = wf_action_test( 'journalist', $id, 'create_translation' )['id'];
    wf_check( wf_rest( 'journalist', $en, array( 'title' => 'SYNTHETIC ALIAS EN ' . $run, 'content' => ia_content( 'ALIAS_EN_' . $run, $image ) ) )['status'] === 200, 'Independent translation reuses selected public file' );
    wf_cycle( $en ); wf_action_test( 'publisher', $en, 'publish' );
    clean_post_cache( $en ); $en_url = get_permalink( $en ); $en_html = wf_http( 'anon', $en_url )['body'];
    $old = wf_http( 'anon', $url )['body']; // Translation publication legitimately adds its language link.
    $foreign = ia_draft( 'uk', 'ALIAS_FOREIGN_' . $run, 'journalist_other' );
    $foreign_alias = ia_alias( $image, 'FOREIGN_ALIAS_' . $run, $foreign, 'journalist_other' );
    $change = wf_action_test( 'journalist', $id, 'start_change' )['id'];
    wf_check( wf_rest( 'journalist', $change, array( 'content' => ia_content( 'ALIAS_OLD_' . $run, $image ) ), true )['status'] === 200, 'Unrelated inaccessible alias cannot block saving an explicit public record' );
    $new = pm_upload( pm_inputs( 'investigation-new-alias-' . $run )['image'], $change );
    $new_marker = 'NEW_UNSELECTED_PRIVATE_' . $run; $new_alias = ia_alias( $new, $new_marker );
    $report['fixtures'] += array( 'en' => $en, 'change' => $change, 'new_original' => $new['id'], 'new_alias' => $new_alias, 'foreign_alias' => $foreign_alias );
    wf_check( wf_rest( 'journalist', $change, array( 'title' => 'SYNTHETIC ALIAS NEW ' . $run, 'content' => ia_content( 'ALIAS_NEW_' . $run, $new ), 'featured_media' => $new['id'], 'meta' => array( '_offside_key_findings' => 'ALIAS_NEW_FINDINGS_' . $run, '_offside_seo_image' => $new['id'] ) ), true )['status'] === 200, 'NEW content/featured/social image saves only in editorial copy' );
    foreach ( array( 'Draft', 'Review', 'Ready', 'Approved' ) as $stage ) {
        if ( $stage === 'Review' ) { wf_action_test( 'journalist', $change, 'submit' ); }
        if ( $stage === 'Ready' ) { wf_action_test( 'editor', $change, 'ready' ); }
        if ( $stage === 'Approved' ) { wf_action_test( 'publisher', $change, 'approve' ); }
        ia_closed( $new_alias, $new_marker, 'Change ' . $stage ); ia_bytes( $new, 'Change ' . $stage, false );
        wf_check( wf_http( 'anon', $url )['body'] === $old, 'Full public OLD HTML/SEO unchanged during change ' . $stage );
        wf_check( wf_http( 'anon', '/wp-json/wp/v2/media/' . $foreign_alias )['status'] === 404, 'Foreign alias not opened during ' . $stage );
    }
    $preview = wf_state_test( 'publisher', $change )['preview']; $authorized = wf_http( 'publisher', $preview );
    wf_check( str_contains( $authorized['body'], 'ALIAS_NEW_' . $run ) && ! str_contains( $authorized['body'], $new_marker ) && str_contains( $authorized['headers']['cache-control'] ?? '', 'no-store' ), 'Protected Preview renders selected NEW content without alias fields and is no-store' );
    foreach ( array( 'anon', 'journalist_other' ) as $who ) {
        $r = wf_http( $who, $preview ); wf_check( $r['status'] >= 400 && ! str_contains( $r['body'], 'ALIAS_NEW_' . $run ) && ! str_contains( $r['body'], $new_marker ), $who . ' cannot reuse Preview after authorized read' );
    }
    wf_check( wf_rest( 'publisher', $change, array( 'excerpt' => 'ALIAS_RESET_' . $run ), true )['status'] === 200 && wf_state_test( 'publisher', $change )['status'] === 'draft', 'Editing Approved resets it to Draft' );
    wf_cycle( $change ); wf_action_test( 'publisher', $change, 'publish' );
    $applied = wf_http( 'anon', $url ); wf_check( str_contains( $applied['body'], 'ALIAS_NEW_' . $run ) && str_contains( $applied['body'], 'ALIAS_NEW_FINDINGS_' . $run ) && ! str_contains( $applied['body'], 'ALIAS_OLD_' . $run ), 'Explicit apply publishes NEW together' );
    $en_after = wf_http( 'anon', $en_url )['body']; wp_cache_flush();
    $report['en_comparison'] = array( 'html_identical' => $en_after === $en_html, 'translation_id' => pll_get_post( $id, 'en' ), 'expected_id' => $en );
    wf_check( $report['en_comparison']['html_identical'] && (int)$report['en_comparison']['translation_id'] === (int)$en, 'UK apply preserves independent published EN and translation link' );
    ia_closed( $alias, $marker, 'After apply OLD alias' ); ia_closed( $new_alias, $new_marker, 'After apply NEW alias' ); ia_bytes( $image, 'Retained OLD file' ); ia_bytes( $new, 'Applied NEW file' );
    $repeat = wf_http( 'publisher', '/wp-json/offside/v1/workflow/' . $change, 'POST', array( 'operation' => 'publish' ) ); wf_check( $repeat['status'] >= 400 && wf_http( 'anon', $url )['body'] === $applied['body'], 'Repeated apply cannot change publication' );
    $page = wf_http( 'admin', '/wp-json/wp/v2/pages', 'POST', array( 'title' => 'SYNTHETIC ALIAS PAGE ' . $run, 'status' => 'draft' ) )['json']['id'];
    $page_image = pm_upload( pm_inputs( 'page-alias-' . $run )['image'], $page ); $page_marker = 'PAGE_UNSELECTED_PRIVATE_' . $run; $page_alias = ia_alias( $page_image, $page_marker, $page, 'admin' );
    $page_content = ia_content( 'ALIAS_PAGE_' . $run, $page_image ) . '<!-- wp:paragraph --><p><a href="' . $new['source_url'] . '">Reused public file URL</a></p><!-- /wp:paragraph -->';
    wf_check( wf_http( 'admin', '/wp-json/wp/v2/pages/' . $page, 'POST', array( 'content' => $page_content, 'status' => 'publish' ) )['status'] === 200, 'Page public save selects explicit ID and reuses public URL' );
    ia_closed( $page_alias, $page_marker, 'Page published' ); ia_closed( $new_alias, $new_marker, 'Page public reuse' ); ia_bytes( $page_image, 'Page public image' );
    $reuse = ia_draft( 'uk', 'ALIAS_REUSE_' . $run );
    wf_check( wf_rest( 'journalist', $reuse, array( 'content' => '<!-- wp:paragraph --><p><a href="' . $image['source_url'] . '">Public URL-only reuse</a></p><!-- /wp:paragraph -->' ) )['status'] === 200, 'Investigation Draft supports URL-only public byte reuse' );
    wf_cycle( $reuse ); wf_action_test( 'publisher', $reuse, 'publish' ); ia_closed( $alias, $marker, 'URL-only reuse published' ); ia_bytes( $image, 'Reused original and sizes' );
    // An ambiguous new private URL must ask for an explicit record rather than release aliases.
    $ambiguous = ia_draft( 'uk', 'ALIAS_AMBIGUOUS_' . $run ); $amb_image = pm_upload( pm_inputs( 'ambiguous-alias-' . $run )['image'], $ambiguous ); $amb_alias = ia_alias( $amb_image, 'AMBIGUOUS_PRIVATE_' . $run, $ambiguous );
    $bad = wf_rest( 'journalist', $ambiguous, array( 'content' => '<!-- wp:paragraph --><p><a href="' . $amb_image['source_url'] . '">Ambiguous private URL</a></p><!-- /wp:paragraph -->' ) );
    wf_check( $bad['status'] === 403 && str_contains( $bad['body'], 'Ambiguous private media URL' ), 'Ambiguous private URL fails explicitly without opening either alias' ); ia_bytes( $amb_image, 'Rejected ambiguous URL', false );
    $unique = pm_upload( pm_inputs( 'unique-url-' . $run )['pdf'], $ambiguous );
    wf_check( wf_rest( 'journalist', $ambiguous, array( 'content' => '<!-- wp:paragraph --><p><a href="' . $unique['source_url'] . '">Unique private PDF URL</a></p><!-- /wp:paragraph -->' ) )['status'] === 200, 'Unique private PDF URL remains supported' );
    wf_cycle( $ambiguous ); wf_action_test( 'publisher', $ambiguous, 'publish' ); ia_bytes( $unique, 'Unique URL-only PDF published' ); ia_bytes( $amb_image, 'Unused shared image remains private', false );
    $report['fixtures'] += array( 'page' => $page, 'page_alias' => $page_alias, 'reuse' => $reuse, 'ambiguous' => $ambiguous );
    $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
wp_mkdir_p( $local . '/audit' );
file_put_contents( $local . '/audit/investigation-alias-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) );
echo 'Investigation aliases: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n";
exit( $report['status'] === 'passed' ? 0 : 1 );
