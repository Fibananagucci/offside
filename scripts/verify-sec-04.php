<?php
/** Check the gallery record policy on a patched isolated restore with synthetic MFA fixtures. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'OFFSIDE_EDITORIAL_MFA', true );
require __DIR__ . '/page-media-test-helpers.php';
if ( ! isset( $offside_restore ) || ! function_exists( 'offside_gallery_snapshot_safe' ) ) {
    throw new RuntimeException( 'A patched isolated restore is required.' );
}

function gallery_test_draft( $actor, $name, $lang = 'uk' ) {
    $response = wf_http( $actor, '/wp-json/wp/v2/investigations', 'POST', array( 'title' => $name, 'status' => 'draft' ) );
    wf_check( $response['status'] === 201, 'Created synthetic investigation' );
    $id = (int) $response['json']['id'];
    offside_wf_internal( function () use ( $id, $lang ) {
        pll_set_post_language( $id, $lang );
        update_post_meta( $id, '_offside_fixture', 'sec-04' );
    } );
    return $id;
}

function gallery_test_block( $shortcode ) {
    return "<!-- wp:shortcode -->\n$shortcode\n<!-- /wp:shortcode -->";
}

function gallery_test_omits( $text, $markers ) {
    foreach ( $markers as $marker ) { if ( str_contains( $text, $marker ) ) { return false; } }
    return true;
}

function gallery_test_attachment( $parent, $marker ) {
    $image = pm_upload( pm_inputs( $marker )['image'], $parent );
    offside_wf_internal( function () use ( $image, $marker ) {
        wp_update_post( array( 'ID' => $image['id'], 'post_title' => $marker . '-title', 'post_excerpt' => $marker . '-caption' ) );
        update_post_meta( $image['id'], '_wp_attachment_image_alt', $marker . '-alt' );
    } );
    return $image;
}

function gallery_test_surfaces( $id, $stage, $shown, $hidden, $change = false, $reader = 'journalist' ) {
    $type = $change ? 'investigation-changes' : 'investigations';
    $rest = wf_http( $reader, '/wp-json/wp/v2/' . $type . '/' . $id . '?context=edit' );
    $preview = wf_http( 'journalist', wf_state_test( 'journalist', $id )['preview'] );
    $rendered = $rest['json']['content']['rendered'] ?? '';
    foreach ( array( 'REST rendered' => $rendered, 'Preview' => $preview['body'] ) as $surface => $html ) {
        wf_check( $rest['status'] === 200 && $preview['status'] === 200 && str_contains( $preview['headers']['cache-control'] ?? '', 'no-store' )
            && count( array_filter( $shown, fn( $marker ) => str_contains( $html, $marker ) ) ) === count( $shown )
            && gallery_test_omits( $html, $hidden ), "$stage $surface preserves the attachment boundary" );
    }
}

try {
    $run = bin2hex( random_bytes( 4 ) );
    $live_marker = 'gallery-live-' . $run;
    $own_marker = 'gallery-own-' . $run;
    $closed_marker = 'gallery-private-' . $run;
    $alias_marker = 'gallery-alias-' . $run;
    $excluded_marker = 'gallery-excluded-' . $run;
    wf_check( offside_gallery_shortcodes( '[[gallery ids=2147483647]]' ) === array(), 'Escaped shortcode stays literal' );
    $live = gallery_test_draft( 'journalist_other', 'SEC-04 public control ' . $run, 'en' );
    $own = gallery_test_draft( 'journalist', 'SEC-04 own ' . $run );
    $other = gallery_test_draft( 'journalist_other', 'SEC-04 foreign ' . $run );
    $public_image = gallery_test_attachment( $live, $live_marker );
    wf_check( wf_rest( 'journalist_other', $live, array( 'content' => gallery_test_block( '[gallery]' ) ) )['status'] === 200, 'Save a bare gallery on its own parent' );
    wf_cycle( $live, 'journalist_other' );
    $public_url = wf_action_test( 'publisher', $live, 'publish' )['public_url'];
    $published_html = wf_http( 'anon', $public_url )['body'];
    wf_check( str_contains( $published_html, $live_marker . '-caption' ), 'Bare gallery is part of the independent published EN snapshot' );

    $image = gallery_test_attachment( $own, $own_marker );
    $excluded = gallery_test_attachment( $own, $excluded_marker );
    $closed = gallery_test_attachment( $other, $closed_marker );
    $alias = offside_wf_internal( function () use ( $public_image, $alias_marker, $other, $accounts ) {
        $id = wp_insert_attachment( array(
            'post_title' => $alias_marker . '-title', 'post_excerpt' => $alias_marker . '-caption',
            'post_author' => $accounts['journalist_other']['id'], 'post_status' => 'inherit', 'post_mime_type' => 'image/png',
        ), get_attached_file( $public_image['id'] ), $other );
        wp_update_attachment_metadata( $id, wp_get_attachment_metadata( $public_image['id'] ) );
        update_post_meta( $id, '_wp_attachment_image_alt', $alias_marker . '-alt' );
        return $id;
    } );
    $hidden = array( $closed_marker, $alias_marker, $closed['source_url'], $excluded_marker );
    $denied = array(
        '[gallery ids="' . $closed['id'] . '"]', "[gallery include=$alias]", "[gallery id=$other]", '[gallery ids=2147483647]',
    );
    foreach ( $denied as $index => $shortcode ) {
        $response = wf_rest( 'journalist', $own, array( 'content' => gallery_test_block( $shortcode ) ) );
        wf_check( $response['status'] === 403 && gallery_test_omits( $response['body'], $hidden ), 'Rejected unavailable gallery selection without metadata, variant ' . ( $index + 1 ) );
    }
    wf_check( wf_http( 'anon', $closed['source_url'] )['status'] === 404 && wf_http( 'journalist', $closed['source_url'] )['status'] === 404, 'Foreign bytes stay private' );
    wf_check( wf_http( 'anon', $public_image['source_url'] )['status'] === 200 && wf_http( 'anon', '/wp-json/wp/v2/media/' . $alias )['status'] === 404, 'Public shared bytes do not publish the alias record' );

    $shortcode = "[gallery id=$own exclude='{$excluded['id']}' link='file']\n"
        . "[gallery ids=\"{$public_image['id']}\" include=\"{$closed['id']}\" size=large]";
    $allowed = array( $own_marker . '-caption', $own_marker . '-alt', $live_marker . '-caption' );
    wf_check( wf_rest( 'journalist', $own, array( 'content' => gallery_test_block( $shortcode ) ) )['status'] === 200, 'Explicit ids take precedence over include; own parent and exclude save' );
    gallery_test_surfaces( $own, 'Draft', $allowed, $hidden );
    wf_action_test( 'journalist', $own, 'submit' );
    gallery_test_surfaces( $own, 'Review', $allowed, $hidden, false, 'editor' );
    wf_action_test( 'editor', $own, 'ready' );
    wf_action_test( 'publisher', $own, 'approve' );
    gallery_test_surfaces( $own, 'Approved', $allowed, $hidden, false, 'editor' );
    $candidate = get_post_meta( $own, '_offside_wf_candidate', true );
    wf_check( ( $candidate['gallery_policy'] ?? 0 ) === 2 && count( $candidate['media'] ) === 2
        && isset( $candidate['media'][ $image['id'] ], $candidate['media'][ $public_image['id'] ] )
        && gallery_test_omits( $candidate['content_html'], $hidden ), 'Approved snapshot contains exactly the selected records and safe HTML' );
    $old_candidate = $candidate;
    unset( $old_candidate['gallery_policy'] );
    wf_check( ! offside_gallery_snapshot_safe( $old_candidate ), 'An old classic gallery snapshot requires fresh approval' );
    wf_check( wf_http( 'anon', $image['source_url'] )['status'] === 404, 'Selected private bytes stay private in Approved' );
    $url = wf_action_test( 'publisher', $own, 'publish' )['public_url'];
    $rest_path = '/wp-json/wp/v2/investigations/' . $own;
    $html = wf_http( 'anon', $url );
    $rendered = wf_http( 'anon', $rest_path )['json']['content']['rendered'] ?? '';
    wf_check( $html['status'] === 200 && str_contains( $html['body'], $own_marker . '-caption' )
        && $rendered === $candidate['content_html'] && gallery_test_omits( $html['body'], $hidden ), 'Anonymous HTML and REST use the approved gallery snapshot' );
    wf_check( wf_http( 'anon', $image['source_url'] )['status'] === 200 && wf_http( 'anon', $excluded['source_url'] )['status'] === 404, 'Only selected image bytes gain public grants' );

    $change = (int) wf_action_test( 'journalist', $own, 'start_change' )['id'];
    $change_marker = 'gallery-change-' . $run;
    $new = gallery_test_attachment( $change, $change_marker );
    wf_check( wf_rest( 'journalist', $change, array( 'content' => gallery_test_block( '[gallery include=' . $new['id'] . ']' ) ), true )['status'] === 200, 'A change can save a legitimate include list' );
    gallery_test_surfaces( $change, 'New revision', array( $change_marker . '-caption' ), array_merge( $hidden, array( $own_marker ) ), true );
    wf_cycle( $change );
    wf_check( ( wf_http( 'anon', $rest_path )['json']['content']['rendered'] ?? '' ) === $rendered
        && wf_http( 'anon', $new['source_url'] )['status'] === 404, 'Revision approval leaves the live snapshot and file grants unchanged' );
    wf_action_test( 'publisher', $change, 'publish' );
    $after = wf_http( 'anon', $url );
    wf_check( $after['status'] === 200 && str_contains( $after['body'], $change_marker . '-caption' ) && gallery_test_omits( $after['body'], $hidden )
        && wf_http( 'anon', $new['source_url'] )['status'] === 200, 'Explicit apply releases the revised gallery only' );
    wf_check( str_contains( wf_http( 'anon', $public_url )['body'], $live_marker . '-caption' ), 'EN publication remains independent of UK edits' );

    $stale = gallery_test_draft( 'journalist', 'SEC-04 changed access ' . $run );
    $stale_marker = 'gallery-stale-' . $run;
    $old = gallery_test_attachment( $stale, $stale_marker );
    wf_check( wf_rest( 'journalist', $stale, array( 'content' => gallery_test_block( '[gallery ids=' . $old['id'] . ']' ) ) )['status'] === 200, 'Save while the attachment is legitimately available' );
    offside_wf_internal( function () use ( $old, $other ) {
        wp_update_post( array( 'ID' => $old['id'], 'post_parent' => $other ) );
        delete_post_meta( $old['id'], '_offside_media_bindings' );
    } );
    gallery_test_surfaces( $stale, 'Saved reference after access changed', array(), array( $stale_marker, $old['source_url'] ) );
    wf_action_test( 'journalist', $stale, 'submit', 403 );

    $page = wf_http( 'admin', '/wp-json/wp/v2/pages', 'POST', array( 'title' => 'SEC-04 Page ' . $run, 'status' => 'draft' ) );
    wf_check( $page['status'] === 201, 'Created synthetic native Page' );
    $page_id = (int) $page['json']['id'];
    offside_wf_internal( fn() => pll_set_post_language( $page_id, 'uk' ) );
    $page_marker = 'gallery-page-' . $run;
    $page_image = gallery_test_attachment( $page_id, $page_marker );
    $page_path = '/wp-json/wp/v2/pages/' . $page_id;
    $page = wf_http( 'admin', $page_path, 'POST', array( 'content' => gallery_test_block( '[gallery]' ), 'status' => 'publish' ) );
    wf_check( $page['status'] === 200 && wf_http( 'anon', $page_image['source_url'] )['status'] === 200, 'Native Page Save releases the gallery selection' );
    $late_marker = 'gallery-page-late-' . $run;
    $late = gallery_test_attachment( $page_id, $late_marker );
    $page_html = wf_http( 'anon', $page['json']['link'] );
    $page_rest = wf_http( 'admin', $page_path . '?context=edit' );
    wf_check( $page_html['status'] === 200 && $page_rest['status'] === 200
        && str_contains( $page_html['body'], $page_marker . '-caption' )
        && gallery_test_omits( $page_html['body'] . ( $page_rest['json']['content']['rendered'] ?? '' ), array( $late_marker ) )
        && wf_http( 'anon', $late['source_url'] )['status'] === 404, 'Live Page never renders an attachment uploaded after Save in HTML or rendered REST' );
} catch ( Throwable $error ) {
    fwrite( STDERR, 'FAIL: ' . $error->getMessage() . "\n" );
    exit( 1 );
}
echo 'SEC-04 checks: ' . count( $report['checks'] ) . "; passed\n";
