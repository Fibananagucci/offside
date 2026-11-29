<?php
/** Verify the editorial-only attachment description policy on a patched isolated restore. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'OFFSIDE_EDITORIAL_MFA', true );
require __DIR__ . '/page-media-test-helpers.php';
if ( ! isset( $offside_restore ) || ! function_exists( 'offside_media_can_read_description' ) ) {
    throw new RuntimeException( 'A patched isolated restore is required.' );
}

function sec08_draft( $actor, $title, $lang ) {
    $reply = wf_http( $actor, '/wp-json/wp/v2/investigations', 'POST', array( 'title' => $title, 'status' => 'draft' ) );
    wf_check( $reply['status'] === 201, 'Create a synthetic ' . $lang . ' draft' );
    $id = (int) $reply['json']['id'];
    offside_wf_internal( function () use ( $id, $lang ) {
        pll_set_post_language( $id, $lang );
        update_post_meta( $id, '_offside_fixture', 'sec-08' );
    } );
    return $id;
}

function sec08_select( $actor, $post, $image ) {
    $content = "<!-- wp:shortcode -->\n[gallery ids=$image size=large]\n<!-- /wp:shortcode -->";
    wf_check( wf_rest( $actor, $post, array( 'content' => $content, 'featured_media' => $image ) )['status'] === 200, 'Save featured and classic gallery selection' );
}

function sec08_update( $actor, $image, $data ) {
    $reply = wf_http( $actor, '/wp-json/wp/v2/media/' . $image, 'POST', $data );
    clean_post_cache( $image );
    return $reply;
}

function sec08_internal_rest( $actor, $image, $description, $label ) {
    $reply = wf_http( $actor, '/wp-json/wp/v2/media/' . $image . '?context=edit' );
    wf_check( $reply['status'] === 200 && str_contains( $reply['json']['description']['rendered'] ?? '', $description )
        && str_contains( $reply['headers']['cache-control'] ?? '', 'no-store' ), $label );
}

function sec08_library( $actor, $image ) {
    $reply = wf_http( $actor, '/wp-admin/admin-ajax.php', 'POST', array( 'action' => 'get-attachment', 'id' => $image ), true );
    wf_check( $reply['status'] === 200 && ( $reply['json']['success'] ?? false ), "$actor opens the attachment in the Media Library" );
    return $reply['json']['data'];
}

function sec08_library_save( $actor, $id, $nonce, $changes ) {
    $reply = wf_http( $actor, '/wp-admin/admin-ajax.php', 'POST', array( 'action' => 'save-attachment', 'id' => $id, 'nonce' => $nonce, 'changes' => $changes ), true );
    clean_post_cache( $id );
    return $reply;
}

function sec08_omits( $body, $markers ) {
    foreach ( $markers as $marker ) { if ( str_contains( $body, $marker ) ) { return false; } }
    return true;
}

function sec08_public_rest( $actor, $image, $caption, $alt, $markers, $route, $is_list = false ) {
    $reply = wf_http( $actor, $route );
    $item = $is_list ? ( $reply['json'][0] ?? array() ) : $reply['json'];
    wf_check( $reply['status'] === 200 && ( $item['id'] ?? 0 ) === $image && ! array_key_exists( 'description', $item )
        && str_contains( $item['caption']['rendered'] ?? '', $caption ) && $item['alt_text'] === $alt
        && sec08_omits( $reply['body'], $markers ), 'Media REST keeps caption and alt and omits the editorial description' );
}

try {
    $run = bin2hex( random_bytes( 4 ) );
    $uk = sec08_draft( 'journalist', 'SEC-08 UK ' . $run, 'uk' );
    $en = sec08_draft( 'journalist_other', 'SEC-08 EN ' . $run, 'en' );
    offside_wf_internal( fn() => pll_save_post_translations( array( 'uk' => $uk, 'en' => $en ) ) );
    $image = (int) pm_upload( pm_inputs( 'sec08-' . $run )['image'], $uk )['id'];
    offside_wf_internal( fn() => wp_update_post( array( 'ID' => $image, 'post_author' => $accounts['journalist']['id'] ) ) );
    $before = 'SEC08BeforeReview' . $run;
    $review = 'SEC08AfterReview' . $run;
    $approved = 'SEC08AfterApproval' . $run;
    $after_publish = 'SEC08AfterPublication' . $run;
    $caption = 'SEC08Caption' . $run;
    $alt = 'SEC08Alt' . $run;
    $markers = array( $before, $review, $approved, $after_publish );

    $saved = sec08_update( 'journalist', $image, array( 'description' => $before, 'caption' => $caption, 'alt_text' => $alt ) );
    wf_check( $saved['status'] === 200 && ( $saved['json']['description']['raw'] ?? '' ) === $before, 'Author saves independent description, caption and alt before review' );
    sec08_select( 'journalist', $uk, $image );
    sec08_internal_rest( 'editor', $image, $before, 'Editor can read the draft description after MFA' );
    $edit = wf_http( 'editor', '/wp-json/wp/v2/media/' . $image . '?context=edit' );
    wf_check( $edit['status'] === 200 && ( $edit['json']['description']['raw'] ?? '' ) === $before, 'Authorized edit context keeps the raw description' );
    $private = wf_http( 'journalist_other', '/wp-json/wp/v2/media/' . $image );
    wf_check( $private['status'] === 403 && sec08_omits( $private['body'], $markers ), 'Unrelated Journalist cannot read the private attachment' );

    wf_action_test( 'journalist', $uk, 'submit' );
    wf_action_test( 'editor', $uk, 'ready' );
    clean_post_cache( $uk );
    $review_hash = get_post_meta( $uk, '_offside_wf_reviewed', true );
    wf_check( $review_hash && sec08_update( 'journalist', $image, array( 'description' => $review ) )['status'] === 200, 'Update the editorial description after Editor review' );
    clean_post_cache( $uk );
    wf_check( get_post_meta( $uk, '_offside_wf_reviewed', true ) === $review_hash, 'An editorial-only description preserves the reviewed public hash' );
    sec08_internal_rest( 'publisher', $image, $review, 'Publisher can read the updated editorial description after MFA' );
    wf_action_test( 'publisher', $uk, 'approve' );
    clean_post_cache( $uk );
    $snapshot = get_post_meta( $uk, '_offside_wf_candidate', true );
    $approval = get_post_meta( $uk, '_offside_wf_approval', true );
    wf_check( $approval && sec08_update( 'journalist', $image, array( 'description' => $approved ) )['status'] === 200, 'Update the editorial description after Approved' );
    clean_post_cache( $uk );
    wf_check( get_post_status( $uk ) === 'offside_approved' && get_post_meta( $uk, '_offside_wf_approval', true ) === $approval, 'Description updates preserve Approved' );
    wf_check( $snapshot && get_post_meta( $uk, '_offside_wf_candidate', true ) === $snapshot, 'Description updates leave the candidate unchanged' );
    wf_check( sec08_omits( serialize( $snapshot ), $markers ), 'Frozen candidate excludes the editorial description' );
    $closed = wf_http( 'anon', '/wp-json/wp/v2/media/' . $image );
    wf_check( $closed['status'] === 404 && sec08_omits( $closed['body'], $markers ), 'Approved alone keeps the attachment private' );

    $caption .= 'final';
    $alt .= 'final';
    wf_check( sec08_update( 'journalist', $image, array( 'caption' => $caption, 'alt_text' => $alt ) )['status'] === 200, 'Edit the public caption and alt on the prepublication record' );
    clean_post_cache( $uk );
    wf_check( get_post_status( $uk ) === 'draft' && ! get_post_meta( $uk, '_offside_wf_reviewed', true ) && ! get_post_meta( $uk, '_offside_wf_approval', true ), 'Caption and alt still invalidate Approved' );
    wf_cycle( $uk );
    $uk_url = wf_action_test( 'publisher', $uk, 'publish' )['public_url'];
    offside_media_grants( true );
    $media_route = '/wp-json/wp/v2/media/' . $image;
    $public_article = wf_http( 'anon', $uk_url );
    wf_check( $public_article['status'] === 200 && str_contains( $public_article['body'], $caption ) && str_contains( $public_article['body'], 'alt="' . $alt . '"' )
        && str_contains( $public_article['body'], 'gallery-item' ) && sec08_omits( $public_article['body'], $markers ), 'Published featured image and gallery retain approved caption and alt' );

    foreach ( array( $media_route, '/index.php?rest_route=%2Fwp%2Fv2%2Fmedia%2F' . $image . '&_fields=id,description.raw,description.rendered,caption,alt_text' ) as $route ) {
        sec08_public_rest( 'anon', $image, $caption, $alt, $markers, $route );
    }
    sec08_public_rest( 'anon', $image, $caption, $alt, $markers, '/wp-json/wp/v2/media?include=' . $image, true );
    sec08_public_rest( 'journalist', $image, $caption, $alt, $markers, $media_route );
    sec08_public_rest( 'journalist_other', $image, $caption, $alt, $markers, $media_route );
    sec08_select( 'journalist_other', $en, $image );
    sec08_public_rest( 'journalist_other', $image, $caption, $alt, $markers, $media_route );
    foreach ( array( 'journalist', 'editor', 'publisher', 'admin' ) as $actor ) {
        $details = sec08_library( $actor, $image );
        wf_check( ( $details['description'] ?? null ) === $approved && ! empty( $details['offsideDescriptionOnly'] )
            && ! empty( $details['nonces']['update'] ) && empty( $details['nonces']['edit'] ) && empty( $details['nonces']['delete'] ),
            "$actor gets the description-only control for the released record" );
    }
    $owner_details = sec08_library( 'journalist', $image );
    $other_details = sec08_library( 'journalist_other', $image );
    wf_check( ! isset( $other_details['description'] ) && ! isset( $other_details['offsideDescriptionOnly'] )
        && ( $other_details['caption'] ?? '' ) === $caption && ( $other_details['alt'] ?? '' ) === $alt, 'Reusing released bytes does not grant the description in Media Library AJAX' );
    $nonce = $owner_details['nonces']['update'];
    $grid = wf_http( 'admin', '/wp-admin/upload.php?mode=grid' );
    wf_check( $grid['status'] === 200 && str_contains( $grid['body'], 'attachment-description.js' ) && str_contains( $grid['body'], 'id="tmpl-attachment-details-two-column"' ),
        'Media Library grid serves the existing Description control and its scoped script' );
    $timestamp = get_post_field( 'post_modified_gmt', $image );
    clean_post_cache( $uk );
    $old_publication = offside_wf_publication( $uk );
    $blocked = sec08_library_save( 'journalist', $image, $nonce, array( 'description' => $after_publish, 'caption' => 'Invalid change' ) );
    wf_check( $blocked['status'] === 403 && get_post_field( 'post_content', $image ) === $approved, 'A mixed save cannot change the public caption or the description' );
    $blocked = sec08_library_save( 'journalist_other', $image, $nonce, array( 'description' => $after_publish ) );
    wf_check( $blocked['status'] === 403 && get_post_field( 'post_content', $image ) === $approved, 'A different Journalist cannot update the description' );
    $blocked = sec08_update( 'admin', $image, array( 'caption' => 'Invalid public REST update' ) );
    wf_check( $blocked['status'] === 403, 'The native published REST write guard still blocks public fields' );
    $changed = sec08_library_save( 'journalist', $image, $nonce, array( 'description' => $after_publish ) );
    wf_check( $changed['status'] === 200 && ( $changed['json']['success'] ?? false ) && get_post_field( 'post_content', $image ) === $after_publish
        && get_post_field( 'post_modified_gmt', $image ) === $timestamp, 'The authorized Media Library saves only the description after publication' );
    wf_check( ( sec08_library( 'journalist', $image )['description'] ?? null ) === $after_publish, 'Reopening Media Library reads the changed description' );
    sec08_public_rest( 'anon', $image, $caption, $alt, $markers, $media_route );
    clean_post_cache( $uk );
    wf_check( offside_wf_publication( $uk ) === $old_publication && wf_http( 'anon', $uk_url )['body'] === $public_article['body'],
        'The published snapshot and full public article stay unchanged after the description save' );
    $matched = wf_http( 'anon', '/wp-json/wp/v2/media?include=' . $image . '&search=' . $caption );
    wf_check( ( $matched['json'][0]['id'] ?? 0 ) === $image, 'Public media search still matches the approved caption' );
    foreach ( array( 'anon', 'journalist_other' ) as $actor ) {
        $search = '/wp-json/wp/v2/media?' . http_build_query( array( 'include' => $image, 'search' => $after_publish, 'search_columns' => array( 'post_content' ) ) );
        $result = wf_http( $actor, $search );
        wf_check( $result['status'] === 200 && $result['json'] === array() && ( $result['headers']['x-wp-total'] ?? '' ) === '0', 'Media search and count do not reveal a description match' );
    }
    $item_embed = wf_http( 'anon', '/wp-json/wp/v2/investigations/' . $uk . '?_embed=1' );
    wf_check( $item_embed['status'] === 200 && sec08_omits( $item_embed['body'], $markers ), 'Embedded REST resource omits private descriptions' );

    $attachment_url = home_url( '/?attachment_id=' . $image );
    $attachment_pages = get_option( 'wp_attachment_pages_enabled', null );
    try {
        update_option( 'wp_attachment_pages_enabled', 1 );
        foreach ( array( $attachment_url, $attachment_url . '&embed=1' ) as $path ) {
            $page = wf_http( 'anon', $path );
            wf_check( $page['status'] === 200 && str_contains( $page['body'], '<img' ) && sec08_omits( $page['body'], $markers ), 'Public attachment page and embed viewer show media without the description' );
        }
        foreach ( array( 'json', 'xml' ) as $format ) {
            $provider = wf_http( 'anon', '/wp-json/oembed/1.0/embed?' . http_build_query( array( 'url' => $attachment_url, 'format' => $format ) ) );
            wf_check( $provider['status'] === 200 && str_contains( $provider['body'], 'thumbnail_url' ) && sec08_omits( $provider['body'], $markers ), 'Native public oEmbed returns the thumbnail without the description' );
        }
    } finally {
        if ( $attachment_pages === null ) { delete_option( 'wp_attachment_pages_enabled' ); }
        else { update_option( 'wp_attachment_pages_enabled', $attachment_pages ); }
    }

    $alias_description = 'SEC08AliasDescription' . $run;
    $en_alt = 'SEC08EnglishAlt' . $run;
    $alias = offside_wf_internal( function () use ( $image, $en, $alias_description, $en_alt, $accounts ) {
        $id = wp_insert_attachment( array( 'post_title' => 'SEC-08 English media', 'post_content' => $alias_description, 'post_status' => 'inherit',
            'post_mime_type' => 'image/png', 'post_author' => $accounts['journalist_other']['id'] ), get_attached_file( $image ), $en );
        wp_update_attachment_metadata( $id, wp_get_attachment_metadata( $image ) );
        update_post_meta( $id, '_wp_attachment_image_alt', $en_alt );
        return (int) $id;
    } );
    wf_check( wp_get_attachment_url( $alias ) === wp_get_attachment_url( $image ) && wf_http( 'anon', '/wp-json/wp/v2/media/' . $alias )['status'] === 404,
        'Sharing released bytes does not release the English alias record' );
    sec08_select( 'journalist_other', $en, $alias );
    wf_cycle( $en, 'journalist_other' );
    $en_url = wf_action_test( 'publisher', $en, 'publish' )['public_url'];
    $en_article = wf_http( 'anon', $en_url );
    $empty = wf_http( 'anon', '/wp-json/wp/v2/media/' . $alias )['json'];
    wf_check( $en_article['status'] === 200 && str_contains( $en_article['body'], 'alt="' . $en_alt . '"' ) && ! str_contains( $en_article['body'], $caption )
        && sec08_omits( $en_article['body'], array( $alias_description ) ) && ! isset( $empty['description'] ) && ( $empty['caption']['rendered'] ?? null ) === '',
        'English alt is independent and an empty caption never substitutes the description' );
    $authorized_empty = sec08_library( 'journalist_other', $alias );
    wf_check( str_contains( $authorized_empty['description'] ?? '', $alias_description ) && ( $authorized_empty['caption'] ?? null ) === '',
        'Editor sees the English description separately from an empty caption' );
    $current_article = wf_http( 'anon', '/wp-json/wp/v2/investigations/' . $uk )['json']['content']['rendered'] ?? '';
    clean_post_cache( $uk );
    $live = offside_wf_publication( $uk );
    wf_check( $current_article === $live['content_html'] && str_contains( $current_article, $caption ) && sec08_omits( $current_article, array_merge( $markers, array( $alias_description ) ) ),
        'EN publication and the attempted media edit leave the UK frozen article intact' );
    wf_check( get_post_field( 'post_content', $image ) === $after_publish && get_post_field( 'post_content', $alias ) === $alias_description,
        'Both descriptions remain stored on their original records' );
} catch ( Throwable $error ) {
    fwrite( STDERR, 'FAIL: ' . $error->getMessage() . "\n" );
    exit( 1 );
}
echo 'SEC-08 checks: ' . count( $report['checks'] ) . "; passed\n";
