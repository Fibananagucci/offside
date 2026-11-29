<?php
/** Exercise WordPress Edit Image and the file policy on a patched isolated restore. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'OFFSIDE_EDITORIAL_MFA', true );
require __DIR__ . '/page-media-test-helpers.php';
if ( ! isset( $offside_restore ) || ! function_exists( 'offside_media_can_read_private' ) ) {
    throw new RuntimeException( 'A patched isolated restore is required.' );
}

function sec05_url( $path ) { return wp_upload_dir()['baseurl'] . '/' . $path; }
function sec05_source( $path ) { return wp_normalize_path( wp_upload_dir()['basedir'] . '/' . $path ); }

function sec05_upload( $parent, $marker ) {
    global $local;
    $dir = $local . '/browser-fixtures'; wp_mkdir_p( $dir );
    $file = $dir . '/sec05-' . $marker . '.jpg';
    $image = imagecreatetruecolor( 3000, 1800 );
    $edge = imagecolorallocate( $image, 230, 20, 25 );
    $center = imagecolorallocate( $image, 20, 180, 30 );
    imagefill( $image, 0, 0, $edge );
    imagefilledrectangle( $image, 625, 375, 2375, 1425, $center );
    imagejpeg( $image, $file, 95 );
    $upload = pm_upload( $file, $parent );
    return (int) $upload['id'];
}

function sec05_draft( $type, $role, $title ) {
    $draft = wf_http( $role, '/wp-json/wp/v2/' . $type, 'POST', array( 'title' => $title, 'status' => 'draft' ) );
    wf_check( $draft['status'] === 201, 'Created a synthetic ' . $type . ' draft' );
    $id = (int) $draft['json']['id'];
    offside_wf_internal( function () use ( $id ) {
        pll_set_post_language( $id, 'uk' );
        update_post_meta( $id, '_offside_fixture', 'sec-05' );
    } );
    return $id;
}

function sec05_image_block( $id, $path ) {
    return '<!-- wp:image {"id":' . $id . ',"sizeSlug":"full"} --><figure class="wp-block-image size-full"><img src="'
        . esc_url( sec05_url( $path ) ) . '" alt="Synthetic Crop" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->';
}

function sec05_edit_image( $id ) {
    $screen = wf_http( 'admin', '/wp-admin/post.php?post=' . $id . '&action=edit' );
    preg_match( '/imageEdit\.open\(\s*' . $id . ',\s*"([a-f0-9]+)"\s*\)/', $screen['body'], $nonce );
    wf_check( $screen['status'] === 200 && ! empty( $nonce[1] ), 'Media Library Edit Image supplies the matching attachment nonce' );
    clean_post_cache( $id );
    $before = wp_get_attachment_metadata( $id );
    $before_path = offside_media_current_attachment_paths( $id )[0];
    $width = (int) floor( $before['width'] / 2 );
    $height = (int) floor( $before['height'] / 2 );
    $change = array( 'x' => (int) floor( $before['width'] / 4 ), 'y' => (int) floor( $before['height'] / 4 ), 'w' => $width, 'h' => $height, 'r' => 1 );
    $reply = wf_http( 'admin', '/wp-admin/admin-ajax.php', 'POST', array(
        'action' => 'image-editor', 'postid' => $id, '_ajax_nonce' => $nonce[1], 'do' => 'save', 'target' => 'all',
        'history' => wp_json_encode( array( array( 'c' => $change ) ) ),
    ), true );
    clean_post_cache( $id );
    $after = wp_get_attachment_metadata( $id );
    $paths = offside_media_current_attachment_paths( $id );
    wf_check( $reply['status'] === 200 && ( $reply['json']['success'] ?? false ) && $after['width'] === $width && $after['height'] === $height
        && $paths[0] !== $before_path && wp_get_attachment_url( $id ) === sec05_url( $paths[0] ), 'Native Edit Image changes file and dimensions in the same attachment' );
    return $paths;
}

function sec05_receipt( $path, $role = 'anon' ) {
    $clean = offside_clean_cached( sec05_source( $path ) );
    $response = wf_http( $role, sec05_url( $path ) );
    wf_check( ! is_wp_error( $clean ) && $response['status'] === 200 && $clean['sha256'] === hash( 'sha256', $response['body'] ), 'Public or authorized image bytes match the cleaning receipt' );
    return $response['body'];
}

function sec05_no_history( $html, $history, $message ) {
    wf_check( ! array_intersect( $history, offside_media_link_paths( $html ) ), $message );
}

try {
    $statefile = $local . '/sec-05-fixtures.json';
    if ( ( $argv[1] ?? '' ) === 'verify-migration' ) {
        $fixture = json_decode( file_get_contents( $statefile ), true, 512, JSON_THROW_ON_ERROR );
        foreach ( $fixture['revoked'] as $path => $hash ) {
            wf_check( ! offside_media_file_public( sec05_source( $path ) ) && wf_http( 'anon', sec05_url( $path ) )['status'] === 404
                && hash_file( 'sha256', sec05_source( $path ) ) === $hash, 'Migration revokes the grant and keeps the historical file byte-for-byte' );
        }
        foreach ( $fixture['retained'] as $path ) { sec05_receipt( $path ); }
        wf_check( hash( 'sha256', serialize( get_post_meta( $fixture['live'], '_offside_wf_public', true ) ) ) === $fixture['snapshot'], 'Migration preserves active snapshot bytes' );
        echo 'SEC-05 migration assertions: ' . count( $report['checks'] ) . "; passed\n";
        exit;
    }

    $run = bin2hex( random_bytes( 4 ) );
    $id = sec05_draft( 'investigations', 'journalist', 'SEC-05 investigation ' . $run );
    $image = sec05_upload( $id, $run . '-first' );
    $original_meta = wp_get_attachment_metadata( $image );
    $original_path = offside_media_current_attachment_paths( $image )[0];
    wf_check( ! empty( $original_meta['original_image'] ), 'Large upload has a distinct unscaled original_image' );
    $original = offside_media_sibling_path( $original_path, $original_meta['original_image'] );
    wf_check( wf_rest( 'journalist', $id, array( 'content' => sec05_image_block( $image, $original_path ), 'featured_media' => $image ) )['status'] === 200, 'Save featured and inline image before editorial crop' );
    $first = sec05_edit_image( $image );
    $first_meta = wp_get_attachment_metadata( $image );
    $current = sec05_edit_image( $image );
    $history = array_values( array_diff( offside_media_paths( $image ), $current ) );
    wf_check( in_array( $original, $history, true ) && in_array( $original_path, $history, true ) && in_array( $first[0], $history, true )
        && count( $history ) > 3 && get_post_meta( $image, '_wp_attachment_backup_sizes', true ), 'Original, earlier full image and backup derivatives remain registered' );

    wf_action_test( 'journalist', $id, 'submit' );
    $stale = wf_http( 'editor', '/wp-json/offside/v1/workflow/' . $id, 'POST', array( 'operation' => 'ready' ) );
    wf_check( $stale['status'] === 409 && ! str_contains( $stale['body'], basename( $original_path ) ), 'Review requires replacing the stale inline image URL and reveals no history path' );
    wf_action_test( 'editor', $id, 'return' );
    wf_check( wf_rest( 'journalist', $id, array( 'content' => sec05_image_block( $image, $current[0] ) ) )['status'] === 200, 'Save the current image URL for the same attachment ID' );
    wf_cycle( $id );
    wf_check( wf_http( 'anon', sec05_url( $current[0] ) )['status'] === 404, 'Approved leaves the current crop private until publish' );
    $url = wf_action_test( 'publisher', $id, 'publish' )['public_url'];
    $body = sec05_receipt( $current[0] );
    $crop = imagecreatefromstring( $body );
    $raw = imagecreatefromstring( sec05_receipt( $original, 'journalist' ) );
    $center_pixel = imagecolorsforindex( $crop, imagecolorat( $crop, 0, 0 ) );
    $edge_pixel = imagecolorsforindex( $raw, imagecolorat( $raw, 0, 0 ) );
    wf_check( $center_pixel['green'] > $center_pixel['red'] + 80 && $edge_pixel['red'] > $edge_pixel['green'] + 80, 'Anonymous crop shows the center marker and authorized original retains the edge marker' );
    foreach ( array_slice( $current, 1 ) as $path ) { sec05_receipt( $path ); }
    foreach ( $history as $path ) {
        wf_check( wf_http( 'anon', sec05_url( $path ) )['status'] === 404 && ! offside_media_file_public( sec05_source( $path ) ), 'Published record grants no anonymous access to a recovery path' );
    }
    wf_check( wf_http( 'journalist_other', sec05_url( $original ) )['status'] === 404, 'A different Journalist does not inherit the published record history' );
    $public = wf_http( 'anon', $url );
    $media = wf_http( 'anon', '/wp-json/wp/v2/media/' . $image );
    wf_check( $public['status'] === 200 && $media['status'] === 200 && ! isset( $media['json']['media_details']['original_image'] )
        && offside_media_url_relative( $media['json']['source_url'] ) === $current[0], 'Public media REST points to the active crop without original_image' );
    foreach ( $media['json']['media_details']['sizes'] ?? array() as $size ) {
        wf_check( in_array( offside_media_url_relative( $size['source_url'] ), $current, true ), 'Public media REST advertises only current sizes' );
    }
    sec05_no_history( $public['body'], $history, 'Featured and inline src/srcset exclude historical paths' );

    $reuse = sec05_draft( 'investigations', 'journalist_other', 'SEC-05 separate reuse ' . $run );
    $alias = offside_wf_internal( function () use ( $first, $first_meta, $reuse, $accounts ) {
        $id = wp_insert_attachment( array( 'post_title' => 'SEC-05 synthetic independent image', 'post_author' => $accounts['journalist_other']['id'], 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ), sec05_source( $first[0] ), $reuse );
        unset( $first_meta['original_image'] );
        wp_update_attachment_metadata( $id, $first_meta );
        return $id;
    } );
    wf_check( wf_rest( 'journalist_other', $reuse, array( 'content' => sec05_image_block( $alias, $first[0] ) ) )['status'] === 200, 'Select an independent record using bytes shared with another attachment history' );
    wf_cycle( $reuse, 'journalist_other' );
    wf_action_test( 'publisher', $reuse, 'publish' );
    sec05_receipt( $first[0] );
    wf_check( wf_http( 'anon', sec05_url( $original ) )['status'] === 404, 'Independent publication releases only its selected current files' );

    $page = sec05_draft( 'pages', 'admin', 'SEC-05 Page ' . $run );
    $page_image = sec05_upload( $page, $run . '-page' );
    $page_current = sec05_edit_image( $page_image );
    $page_history = array_values( array_diff( offside_media_paths( $page_image ), $page_current ) );
    $saved = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $page, 'POST', array( 'content' => sec05_image_block( $page_image, $page_current[0] ), 'featured_media' => $page_image, 'status' => 'publish' ) );
    wf_check( $saved['status'] === 200 && $page_history, 'Native Page Save publishes a separately cropped attachment' );
    sec05_receipt( $page_current[0] );
    foreach ( $page_history as $path ) { wf_check( wf_http( 'anon', sec05_url( $path ) )['status'] === 404, 'Page output keeps a recovery path private' ); }
    sec05_no_history( wf_http( 'anon', $saved['json']['link'] )['body'], $page_history, 'Page src/srcset exclude historical paths' );

    $revision = (int) wf_action_test( 'journalist', $id, 'start_change' )['id'];
    $new = sec05_upload( $revision, $run . '-gutenberg' );
    $new_url = wp_get_attachment_url( $new );
    $edit = wf_http( 'admin', '/wp-json/wp/v2/media/' . $new . '/edit', 'POST', array( 'src' => $new_url, 'modifiers' => array(
        array( 'type' => 'crop', 'args' => array( 'left' => 20, 'top' => 20, 'width' => 60, 'height' => 60 ) ),
    ) ) );
    $block_image = (int) ( $edit['json']['id'] ?? 0 );
    wf_check( $edit['status'] === 201 && $block_image && $block_image !== $new, 'Gutenberg crop creates a separate attachment through its native REST endpoint' );
    $block_path = offside_media_url_relative( $edit['json']['source_url'] );
    wf_check( wf_rest( 'editor', $revision, array( 'content' => sec05_image_block( $block_image, $block_path ), 'featured_media' => $block_image ), true )['status'] === 200, 'Save the Gutenberg crop in a non-public editorial revision' );
    wf_cycle( $revision );
    $public_before = wf_http( 'anon', '/wp-json/wp/v2/investigations/' . $id )['json']['content']['rendered'];
    wf_check( in_array( $current[0], offside_media_link_paths( $public_before ), true ) && wf_http( 'anon', sec05_url( $block_path ) )['status'] === 404, 'Approved revision leaves prior content and new bytes private until apply' );
    wf_action_test( 'publisher', $revision, 'publish' );
    sec05_receipt( $block_path );
    sec05_receipt( $current[0] );
    wf_check( wf_http( 'anon', $new_url )['status'] === 404, 'Applying Gutenberg crop keeps the source attachment bytes private' );

    $revoked = array( $original => hash_file( 'sha256', sec05_source( $original ) ) );
    // Model the legacy option in this synthetic restore. HTTP checks run after repair.
    offside_wf_lock();
    $grants = offside_media_grants( true );
    $grants['files'][ sec05_source( $original ) ] = true;
    update_option( 'offside_wf_media_locks', $grants, false );
    clean_post_cache( $id );
    $snapshot = hash( 'sha256', serialize( get_post_meta( $id, '_offside_wf_public', true ) ) );
    file_put_contents( $statefile, wp_json_encode( array( 'revoked' => $revoked, 'retained' => $first, 'live' => $id, 'snapshot' => $snapshot ) ) );
} catch ( Throwable $error ) {
    fwrite( STDERR, 'FAIL: ' . $error->getMessage() . "\n" );
    exit( 1 );
}
echo 'SEC-05 checks: ' . count( $report['checks'] ) . "; passed\n";
