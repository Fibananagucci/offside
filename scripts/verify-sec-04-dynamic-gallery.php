<?php
/** Verify the disabled dynamic gallery mode and supported static galleries on a patched restore. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'OFFSIDE_EDITORIAL_MFA', true );
require __DIR__ . '/page-media-test-helpers.php';
if ( ! isset( $offside_restore ) || ! function_exists( 'offside_gallery_has_dynamic_block' ) ) {
    throw new RuntimeException( 'Run only in the patched SEC-04 isolated restore.' );
}

function sec04d_draft( $actor, $title, $language = 'uk' ) {
    $response = wf_http( $actor, '/wp-json/wp/v2/investigations', 'POST', array( 'title' => $title, 'status' => 'draft' ) );
    wf_check( $response['status'] === 201, 'Created a synthetic investigation' );
    $id = (int) $response['json']['id'];
    offside_wf_internal( function () use ( $id, $language ) {
        pll_set_post_language( $id, $language );
        update_post_meta( $id, '_offside_fixture', 'sec-04-dynamic-gallery' );
    } );
    return $id;
}

function sec04d_gallery( $selected ) {
    $html = '<!-- wp:gallery {"linkTo":"none"} --><figure class="wp-block-gallery has-nested-images columns-default is-cropped">';
    foreach ( $selected as $image ) {
        $id = $image['id'];
        $html .= '<!-- wp:image {"id":' . $id . ',"sizeSlug":"full","linkDestination":"none"} -->'
            . '<figure class="wp-block-image size-full"><img src="' . esc_url( $image['source_url'] ) . '" alt="'
            . esc_attr( $image['alt_text'] ) . '" class="wp-image-' . $id . '" /><figcaption class="wp-element-caption">'
            . $image['caption']['rendered'] . '</figcaption></figure><!-- /wp:image -->';
    }
    return $html . '</figure><!-- /wp:gallery -->';
}

function sec04d_query( $title, $blocks ) {
    $attributes = wp_json_encode( array( 'query' => array( 'postType' => 'investigation', 'inherit' => false, 'perPage' => 1, 'search' => $title ) ) );
    return '<!-- wp:query ' . $attributes . ' --><div class="wp-block-query">'
        . '<!-- wp:post-template -->' . $blocks . '<!-- /wp:post-template --></div><!-- /wp:query -->';
}

function sec04d_no_private( $html, $hidden ) {
    foreach ( $hidden as $marker ) {
        if ( str_contains( $html, $marker ) ) { return false; }
    }
    return true;
}

function sec04d_preview( $id, $actor, $controls, $hidden ) {
    $preview = wf_http( $actor, wf_state_test( $actor, $id )['preview'] );
    $rest = wf_http( $actor, '/wp-json/wp/v2/investigations/' . $id . '?context=edit' );
    foreach ( array( 'Preview' => $preview['body'], 'REST' => $rest['json']['content']['rendered'] ?? '' ) as $surface => $html ) {
        $missing = array_filter( $controls, fn( $text ) => ! str_contains( $html, $text ) );
        wf_check( $preview['status'] === 200 && $rest['status'] === 200 && ! $missing && sec04d_no_private( $html, $hidden ),
            "$actor $surface preserves public controls and omits private media" );
    }
}

function sec04d_transition_refused( $id, $actor, $operation, $status, $message ) {
    $reply = wf_http( $actor, '/wp-json/offside/v1/workflow/' . $id, 'POST', array( 'operation' => $operation ) );
    wf_check( $reply['status'] === $status && str_contains( $reply['json']['message'] ?? '', $message ),
        "$actor $operation refused by the gallery policy (HTTP " . $reply['status'] . ')' );
}

try {
    $run = bin2hex( random_bytes( 4 ) );
    $other_title = 'Gallery public control ' . $run;
    $other = sec04d_draft( 'journalist_other', $other_title );
    $own = sec04d_draft( 'journalist', 'Gallery authored control ' . $run );
    $published_image = pm_upload( pm_inputs( 'sec04-dynamic-public-' . $run )['image'], $other );
    $private_image = pm_upload( pm_inputs( 'sec04-dynamic-private-' . $run )['image'], $other );
    $own_image = pm_upload( pm_inputs( 'sec04-dynamic-own-' . $run )['image'], $own );
    $alias_caption = 'Private alias caption ' . $run;
    $alias_alt = 'Private alias alt ' . $run;
    $alias = offside_wf_internal( function () use ( $other, $published_image, $alias_caption, $alias_alt ) {
        $id = wp_insert_attachment( array( 'post_title' => 'Synthetic alias', 'post_excerpt' => $alias_caption,
            'post_status' => 'inherit', 'post_mime_type' => 'image/png' ), get_attached_file( $published_image['id'] ), $other );
        wp_update_attachment_metadata( $id, wp_get_attachment_metadata( $published_image['id'] ) );
        update_post_meta( $id, '_wp_attachment_image_alt', $alias_alt );
        return $id;
    } );
    $hidden = array( $private_image['caption']['raw'], $private_image['alt_text'], wp_basename( $private_image['source_url'] ), $alias_caption, $alias_alt );
    $public_controls = array( $other_title, $published_image['alt_text'] );
    wf_check( wf_rest( 'journalist_other', $other, array( 'content' => sec04d_gallery( array( $published_image ) ) ) )['status'] === 200,
        'B saves a static gallery with only the chosen image' );
    wf_cycle( $other, 'journalist_other' );
    wf_action_test( 'publisher', $other, 'publish' );
    $editor_media = wf_http( 'editor', '/wp-json/wp/v2/media/' . $private_image['id'] );
    wf_check( $editor_media['status'] === 200 && str_contains( $editor_media['body'], $private_image['alt_text'] ),
        'Editor can read the unused attachment via an authorized endpoint' );
    wf_check( wf_http( 'anon', $private_image['source_url'] )['status'] === 404
        && wf_http( 'anon', '/wp-json/wp/v2/media/' . $alias )['status'] === 404
        && wf_http( 'anon', $published_image['source_url'] )['status'] === 200, 'Record and file grants remain independent' );

    $dynamic = '<!-- wp:gallery {"dynamicContent":{"source":"core/attached-media"}} /-->';
    $query = sec04d_query( $other_title, '<!-- wp:post-title /--><!-- wp:post-content /-->' );
    $nested = sec04d_query( $other_title, '<!-- wp:post-title /-->' . $query );
    $block_id = offside_wf_internal( fn() => wp_insert_post( array( 'post_type' => 'wp_block', 'post_status' => 'publish',
        'post_title' => 'Synthetic synced gallery pattern ' . $run, 'post_content' => wp_slash( $dynamic ) ) ) );
    $reference = '<!-- wp:block {"ref":' . $block_id . '} /-->';
    $original = get_post_field( 'post_content', $own );
    $reference_number = '<!-- wp:block {"ref":' . $block_id . '.0} /-->';
    foreach ( array( $dynamic, sec04d_query( $other_title, sec04d_query( $other_title, $dynamic ) ), $reference, $reference_number ) as $body ) {
        $save = wf_rest( 'journalist', $own, array( 'content' => $body ) );
        clean_post_cache( $own );
        wf_check( $save['status'] === 403 && str_contains( $save['json']['message'] ?? '', 'static Gallery' )
            && sec04d_no_private( $save['body'], $hidden ) && get_post_field( 'post_content', $own ) === $original,
            'Save refuses dynamic mode, explains the correction and leaves the saved text unchanged' );
    }
    $autosave = wf_http( 'journalist', '/wp-json/wp/v2/investigations/' . $own . '/autosaves', 'POST', array( 'content' => $dynamic ) );
    clean_post_cache( $own );
    wf_check( $autosave['status'] === 403 && str_contains( $autosave['json']['message'] ?? '', 'static Gallery' )
        && get_post_field( 'post_content', $own ) === $original,
        'Gutenberg autosave follows the same refusal without replacing the saved text (HTTP ' . $autosave['status'] . ')' );
    $block = new WP_Block( parse_blocks( $dynamic )[0], array( 'postId' => $other, 'postType' => 'investigation' ) );
    $blocked_html = $block->render();
    wf_check( str_contains( $blocked_html, 'static Gallery' ) && ! str_contains( $blocked_html, '<img' )
        && sec04d_no_private( $blocked_html, $hidden ), 'Gallery callback explains the blocked mode with explicit post context' );
    $legacy_body = sec04d_query( $other_title, '<!-- wp:post-title /-->' . $query . $reference );
    offside_wf_internal( fn() => wp_update_post( array( 'ID' => $own, 'post_content' => wp_slash( $legacy_body ) ) ) );
    sec04d_preview( $own, 'journalist', array_merge( $public_controls, array( 'static Gallery' ) ), $hidden );
    sec04d_preview( $own, 'editor', array_merge( $public_controls, array( 'static Gallery' ) ), $hidden );
    sec04d_transition_refused( $own, 'journalist', 'submit', 403, 'static Gallery' );
    offside_wf_internal( fn() => wp_update_post( array( 'ID' => $own, 'post_status' => 'pending' ) ) );
    sec04d_transition_refused( $own, 'editor', 'ready', 403, 'static Gallery' );
    clean_post_cache( $own );
    offside_wf_internal( fn() => update_post_meta( $own, '_offside_wf_reviewed', offside_wf_hash( $own ) ) );
    sec04d_transition_refused( $own, 'publisher', 'approve', 403, 'static Gallery' );
    wf_action_test( 'editor', $own, 'return' );

    $allowed = $nested . sec04d_gallery( array( $own_image, $published_image ) );
    $controls = array_merge( $public_controls, array( $own_image['alt_text'], $own_image['caption']['raw'] ) );
    wf_check( wf_rest( 'journalist', $own, array( 'content' => $allowed ) )['status'] === 200,
        'Existing article can be corrected with an explicit static selection' );
    sec04d_preview( $own, 'journalist', $controls, $hidden );
    sec04d_preview( $own, 'editor', $controls, $hidden );
    wf_cycle( $own );
    clean_post_cache( $own );
    $snapshot = get_post_meta( $own, '_offside_wf_candidate', true );
    wf_check( offside_gallery_snapshot_safe( $snapshot ) && sec04d_no_private( $snapshot['content_html'], $hidden )
        && array_keys( $snapshot['media'] ) === array( $published_image['id'], $own_image['id'] ),
        'Approved snapshot names only the two explicitly selected attachment records' );
    wf_check( wf_http( 'anon', $own_image['source_url'] )['status'] === 404, 'Approved alone keeps the selected draft bytes private' );

    $old_policy = $snapshot;
    $old_policy['gallery_policy'] = 1;
    wf_check( ! offside_gallery_snapshot_safe( $old_policy ), 'Older frozen gallery HTML requires review even with static-looking source' );
    offside_wf_internal( fn() => update_post_meta( $own, '_offside_wf_candidate', wp_slash( $old_policy ) ) );
    sec04d_transition_refused( $own, 'publisher', 'publish', 409, 'current media policy' );
    offside_wf_internal( fn() => update_post_meta( $own, '_offside_wf_candidate', wp_slash( $snapshot ) ) );
    $publication = wf_action_test( 'publisher', $own, 'publish' );
    $html = wf_http( 'anon', $publication['public_url'] );
    $rest = wf_http( 'anon', '/wp-json/wp/v2/investigations/' . $own );
    wf_check( $html['status'] === 200 && sec04d_no_private( $html['body'], $hidden )
        && str_contains( $html['body'], $own_image['alt_text'] ) && str_contains( $html['body'], $published_image['alt_text'] )
        && $rest['status'] === 200 && ( $rest['json']['content']['rendered'] ?? '' ) === $snapshot['content_html'],
        'Anonymous HTML and REST deliver the approved snapshot with only permitted metadata' );
    wf_check( wf_http( 'anon', $own_image['source_url'] )['status'] === 200 && wf_http( 'anon', $private_image['source_url'] )['status'] === 404
        && wf_http( 'anon', '/wp-json/wp/v2/media/' . $alias )['status'] === 404, 'Apply releases only the selected draft bytes' );
    $change = (int) wf_action_test( 'journalist', $own, 'start_change' )['id'];
    wf_check( wf_rest( 'journalist', $change, array( 'content' => $dynamic ), true )['status'] === 403,
        'A private revision cannot reintroduce dynamic mode' );
    $english_title = 'Gallery English control ' . $run;
    $english = sec04d_draft( 'journalist', $english_title, 'en' );
    offside_wf_internal( fn() => pll_save_post_translations( array( 'uk' => $own, 'en' => $english ) ) );
    $english_save = wf_rest( 'journalist', $english, array( 'content' => $reference ) );
    wf_check( $english_save['status'] === 403 && str_contains( $english_save['json']['message'] ?? '', 'static Gallery' ),
        'English draft rejects the same dynamic mode (HTTP ' . $english_save['status'] . ')' );
    $english_private = wf_http( 'anon', '/wp-json/wp/v2/investigations/' . $english );
    wf_check( in_array( $english_private['status'], array( 401, 403, 404 ), true )
        && ! str_contains( $english_private['body'], $english_title ),
        'English draft stays private (HTTP ' . $english_private['status'] . ')' );
    wf_check( wf_rest( 'journalist', $english, array( 'content' => sec04d_gallery( array( $published_image ) ) ) )['status'] === 200,
        'English translation accepts its own static selection' );
    wf_cycle( $english );
    $english_live = wf_action_test( 'publisher', $english, 'publish' );
    $english_html = wf_http( 'anon', $english_live['public_url'] );
    wf_check( $english_html['status'] === 200 && str_contains( $english_html['body'], $published_image['alt_text'] )
        && ! str_contains( $english_html['body'], $own_image['alt_text'] ) && sec04d_no_private( $english_html['body'], $hidden )
        && pll_get_post_language( $english ) === 'en' && pll_get_post_language( $own ) === 'uk'
        && ( wf_http( 'anon', '/wp-json/wp/v2/investigations/' . $own )['json']['content']['rendered'] ?? '' ) === $snapshot['content_html'],
        'UK and EN keep independent snapshots and static selections' );
    $page = wf_http( 'admin', '/wp-json/wp/v2/pages', 'POST', array( 'title' => 'Synthetic gallery Page ' . $run, 'content' => $dynamic, 'status' => 'draft' ) );
    wf_check( $page['status'] === 403 && str_contains( $page['body'], 'static Gallery' ), 'Native Page Save also rejects dynamic mode' );
} catch ( Throwable $error ) {
    fwrite( STDERR, 'FAIL: ' . $error->getMessage() . "\n" );
    exit( 1 );
}
echo 'SEC-04 dynamic gallery checks: ' . count( $report['checks'] ) . "; passed\n";
