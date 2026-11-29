<?php
/** HTTP checks of the provider, proxy and embedding policy on a patched isolated restore. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'OFFSIDE_EDITORIAL_MFA', true );
require __DIR__ . '/page-media-test-helpers.php';
if ( ! isset( $offside_restore ) || ! function_exists( 'offside_oembed_private_attachment' ) ) {
    throw new RuntimeException( 'A patched isolated restore is required.' );
}

function sec06_draft( $actor, $title, $lang ) {
    $draft = wf_http( $actor, '/wp-json/wp/v2/investigations', 'POST', array( 'title' => $title, 'status' => 'draft', 'content' => '<p>SEC-06 synthetic content</p>' ) );
    wf_check( $draft['status'] === 201, 'Create marked ' . $lang . ' investigation' );
    $id = (int) $draft['json']['id'];
    offside_wf_internal( function () use ( $id, $lang ) {
        pll_set_post_language( $id, $lang );
        update_post_meta( $id, '_offside_fixture', 'sec-06' );
    } );
    return $id;
}

function sec06_mark( $id, $marker, $actor = 'journalist_other' ) {
    global $accounts;
    offside_wf_internal( fn() => wp_update_post( array( 'ID' => $id, 'post_author' => $accounts[ $actor ]['id'], 'post_title' => $marker ) ) );
    return (int) $id;
}

function sec06_upload( $parent, $marker ) {
    $item = pm_upload( pm_inputs( $marker )['image'], $parent );
    return sec06_mark( $item['id'], $marker );
}

function sec06_route( $target, $params = array(), $route = '/wp-json/oembed/1.0/embed' ) {
    return $route . ( str_contains( $route, '?' ) ? '&' : '?' ) . http_build_query( array( 'url' => $target ) + $params );
}

function sec06_omits( $body, $markers ) {
    $body = html_entity_decode( str_replace( '\\/', '/', $body ), ENT_QUOTES | ENT_XML1 );
    foreach ( array_filter( $markers ) as $marker ) {
        if ( str_contains( $body, $marker ) ) { return false; }
    }
    return true;
}

function sec06_denied( $role, $route, $markers, $label ) {
    $reply = wf_http( $role, $route );
    wf_check( $reply['status'] === 404 && sec06_omits( $reply['body'], $markers )
        && ! preg_match( '/<(?:iframe|blockquote)\b/i', $reply['body'] )
        && str_contains( $reply['headers']['cache-control'] ?? '', 'no-store' ), $label . ' returns an uncached generic 404' );
}

function sec06_markers( $id ) {
    return array( get_the_title( $id ), get_the_author_meta( 'display_name', get_post_field( 'post_author', $id ) ), wp_get_attachment_url( $id ), basename( (string) get_attached_file( $id ) ) );
}

function sec06_public( $role, $id, $label ) {
    offside_media_grants( true );
    clean_post_cache( $id );
    $url = home_url( '/?attachment_id=' . $id );
    $reply = wf_http( $role, sec06_route( $url, array( 'maxwidth' => 333 ) ) );
    $item = $reply['json'];
    wf_check( $reply['status'] === 200 && $item['type'] === 'rich' && $item['width'] === 333 && $item['title'] === get_the_title( $id )
        && $item['author_name'] === get_the_author_meta( 'display_name', get_post_field( 'post_author', $id ) )
        && str_contains( $item['html'], '<iframe' ) && offside_media_url_public( $item['thumbnail_url'] ), $label . ' returns the published metadata and an approved thumbnail' );
}

function sec06_video_iframe( $html ) {
    $tags = new WP_HTML_Tag_Processor( $html );
    while ( $tags->next_tag( 'IFRAME' ) ) {
        $parts = wp_parse_url( (string) $tags->get_attribute( 'src' ) );
        if ( ( $parts['host'] ?? '' ) !== 'player.vimeo.com' || ( $parts['path'] ?? '' ) !== '/video/1084537' ) { continue; }
        parse_str( $parts['query'] ?? '', $query );
        return $tags->get_attribute( 'autoplay' ) === null && in_array( $query['autoplay'] ?? '0', array( '0', 'false' ), true );
    }
    return false;
}

try {
    $run = bin2hex( random_bytes( 4 ) );
    $uk = sec06_draft( 'journalist', 'SEC-06 public UK ' . $run, 'uk' );
    $en = sec06_draft( 'journalist_other', 'SEC-06 public EN ' . $run, 'en' );
    $draft = sec06_draft( 'journalist_other', 'SEC-06 separate draft ' . $run, 'uk' );
    offside_wf_internal( fn() => pll_save_post_translations( array( 'uk' => $uk, 'en' => $en ) ) );
    $orphan = sec06_upload( 0, 'sec06-orphan-' . $run );
    $draft_media = sec06_upload( $draft, 'sec06-draft-' . $run );
    $unused = sec06_upload( $uk, 'sec06-unselected-' . $run );
    $selected = sec06_upload( $uk, 'sec06-selected-' . $run );
    wf_check( wf_rest( 'journalist', $uk, array( 'featured_media' => $selected ) )['status'] === 200, 'Select only the public-control image' );
    wf_cycle( $uk );
    $uk_url = wf_action_test( 'publisher', $uk, 'publish' )['public_url'];
    wf_cycle( $en, 'journalist_other' );
    $en_url = wf_action_test( 'publisher', $en, 'publish' )['public_url'];
    $revision = (int) wf_action_test( 'journalist', $uk, 'start_change' )['id'];
    $copy = (int) ( wf_action_test( 'journalist', $revision, 'clone_media' )['media_id'] ?? 0 );
    wf_check( $copy && $copy !== $selected && wp_get_attachment_url( $copy ) !== wp_get_attachment_url( $selected ), 'Native clone_media produces an independent record and file' );
    sec06_mark( $copy, 'sec06-cloned-' . $run, 'journalist' );
    $alias = offside_wf_internal( function () use ( $selected, $draft, $accounts, $run ) {
        $id = wp_insert_attachment( array( 'post_title' => 'sec06-alias-' . $run, 'post_author' => $accounts['journalist_other']['id'],
            'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), get_attached_file( $selected ), $draft );
        wp_update_attachment_metadata( $id, wp_get_attachment_metadata( $selected ) );
        return (int) $id;
    } );
    wf_check( wp_get_attachment_url( $alias ) === wp_get_attachment_url( $selected ) && ! offside_media_public( $alias ), 'Private alias shares the published file and has its own record' );
    wf_check( ! wp_get_post_parent_id( $orphan ) && (int) wp_get_post_parent_id( $unused ) === $uk, 'Fixtures cover no parent and an unused attachment of a published parent' );

    foreach ( array( 'unattached' => $orphan, 'draft child' => $draft_media, 'unused published child' => $unused, 'clone_media copy' => $copy, 'private alias' => $alias ) as $label => $id ) {
        $markers = sec06_markers( $id );
        $target = home_url( '/?attachment_id=' . $id );
        sec06_denied( 'anon', sec06_route( $target ), $markers, "$label JSON provider" );
        sec06_denied( 'anon', sec06_route( home_url( '/?p=' . $id . '&embed=1' ), array( 'format' => 'xml', 'maxwidth' => 777 ) ), $markers, "$label XML provider" );
        sec06_denied( 'anon', sec06_route( home_url( '/?page_id=' . $id ), array( '_embed' => '1' ), '/index.php?rest_route=%2Foembed%2F1.0%2Fembed' ), $markers, "$label query REST route" );
        sec06_denied( 'anon', '/?attachment_id=' . $id . '&embed=1', $markers, "$label direct iframe" );
        sec06_denied( 'anon', '/wp-json/wp/v2/media/' . $id, $markers, "$label direct media REST" );
    }
    $private_target = home_url( '/?attachment_id=' . $draft_media );
    $markers = sec06_markers( $draft_media );
    sec06_denied( 'journalist_other', sec06_route( $private_target, array( 'maxwidth' => 245 ), '/wp-json/OEMBED/1.0/EMBED' ), $markers, 'Owner mixed-case public provider' );
    sec06_denied( 'journalist_other', '/?p=' . $draft_media . '&embed=true', $markers, 'Owner direct embed viewer' );
    wf_check( wf_http( 'journalist_other', '/wp-json/wp/v2/media/' . $draft_media )['json']['id'] === $draft_media, 'Normal media REST remains available to the authorized owner' );
    sec06_denied( 'admin', sec06_route( $private_target, array( 'discover' => 'false' ), '/wp-json/oembed/1.0/proxy' ), $markers, 'Authenticated proxy rejects the private record' );
    $guest_proxy = wf_http( 'anon', sec06_route( $private_target, array(), '/wp-json/oembed/1.0/proxy' ) );
    wf_check( $guest_proxy['status'] === 401 && sec06_omits( $guest_proxy['body'], $markers ), 'Anonymous proxy retains the normal permission check' );

    sec06_public( 'anon', $selected, 'Public attachment JSON' );
    $absolute = home_url( '/?p=' . $selected );
    $xml = wf_http( 'anon', sec06_route( $absolute, array( 'format' => 'xml' ) ) );
    $data = simplexml_load_string( $xml['body'] );
    wf_check( $xml['status'] === 200 && str_contains( $xml['headers']['content-type'] ?? '', 'text/xml' ) && (string) $data->title === get_the_title( $selected ), 'Public attachment XML contains the released title' );
    $public_one = wf_http( 'admin', sec06_route( $absolute, array( 'discover' => 'false' ), '/wp-json/oembed/1.0/proxy' ) );
    wf_check( $public_one['status'] === 200 && $public_one['json']['title'] === get_the_title( $selected ), 'Authenticated proxy keeps local public embeds' );
    foreach ( array( $uk => $uk_url, $en => $en_url ) as $id => $url ) {
        $provider = wf_http( 'anon', sec06_route( $url, array( 'format' => 'rss' ) ) );
        wf_check( $provider['status'] === 200 && $provider['json']['title'] === get_the_title( $id ) && str_contains( $provider['json']['html'], '<iframe' ), 'Public investigation retains native JSON fallback and its own language title' );
    }

    // A harmless synthetic old cache marker verifies the read-time guard without exposing a prior private payload.
    $params = array( 'url' => $private_target, 'maxwidth' => 479 );
    $request = new WP_REST_Request( 'GET', '/oembed/1.0/proxy' );
    $request->set_query_params( $params );
    $request->set_default_params( array( 'format' => 'json', 'maxwidth' => 600, 'discover' => true ) );
    $cache_key = 'oembed_' . md5( serialize( $request->get_params() ) );
    $marker = 'SEC06 cached canary ' . $run;
    set_transient( $cache_key, (object) array( 'title' => $marker ), 300 );
    $params['url'] = $absolute;
    $request->set_query_params( $params );
    $control_key = 'oembed_' . md5( serialize( $request->get_params() ) );
    set_transient( $control_key, (object) array( 'title' => $marker ), 300 );
    $cache_suffix = md5( $private_target . serialize( wp_embed_defaults( $private_target ) ) );
    $postcache = '_oembed_' . $cache_suffix;
    offside_wf_internal( fn() => update_post_meta( $uk, $postcache, '<blockquote>' . $marker . '</blockquote>' ) );
    $cache_hit = false;
    $observe_cache = static function ( $html ) use ( &$cache_hit, $marker ) {
        $cache_hit = str_contains( $html, $marker );
        return $html;
    };
    add_filter( 'embed_oembed_html', $observe_cache, 1 );
    try {
        $control = wf_http( 'admin', sec06_route( $absolute, array( 'maxwidth' => 479 ), '/wp-json/oembed/1.0/proxy' ) );
        wf_check( $control['status'] === 200 && ( $control['json']['title'] ?? '' ) === get_the_title( $selected )
            && ! str_contains( $control['body'], $marker ), 'Local public proxy uses the provider and ignores old proxy transients' );
        sec06_denied( 'admin', sec06_route( $private_target, array( 'maxwidth' => 479 ), '/wp-json/oembed/1.0/proxy' ), array_merge( $markers, array( $marker ) ), 'Proxy with prior cached value' );
        $GLOBALS['wp_embed']->post_ID = $uk;
        wf_check( $GLOBALS['wp_embed']->shortcode( array(), $private_target ) === '' && $cache_hit, 'Warm content cache suppresses the embed and fallback link' );
    } finally {
        $GLOBALS['wp_embed']->post_ID = 0;
        remove_filter( 'embed_oembed_html', $observe_cache, 1 );
        offside_wf_internal( fn() => delete_post_meta( $uk, $postcache ) );
        delete_transient( $cache_key );
        delete_transient( $control_key );
    }

    $video_url = 'https://vimeo.com/1084537';
    $video = wf_http( 'journalist', sec06_route( $video_url, array( 'maxwidth' => 487 ), '/wp-json/oembed/1.0/proxy' ) );
    wf_check( $video['status'] === 200 && ( $video['json']['provider_name'] ?? '' ) === 'Vimeo'
        && ! isset( $video['json']['title'] ) && sec06_video_iframe( $video['json']['html'] ?? '' ), 'Journalist MFA proxy uses the local Vimeo player' );
    $caption = 'SEC-06 Video caption ' . $run;
    $embed = '<!-- wp:embed {"url":"' . $video_url . '","type":"video","providerNameSlug":"vimeo","responsive":true} -->'
        . '<figure class="wp-block-embed is-type-video is-provider-vimeo wp-block-embed-vimeo"><div class="wp-block-embed__wrapper">' . "\n" . $video_url . "\n"
        . '</div><figcaption class="wp-element-caption">' . $caption . '</figcaption></figure><!-- /wp:embed -->';
    wf_check( wf_rest( 'journalist', $revision, array( 'content' => $embed ), true )['status'] === 200, 'Save the native Gutenberg Vimeo block in the revision' );
    $reopened = wf_http( 'journalist', '/wp-json/wp/v2/investigation-changes/' . $revision . '?context=edit' );
    wf_check( $reopened['status'] === 200 && str_contains( $reopened['json']['content']['raw'], $caption )
        && str_contains( $reopened['json']['content']['raw'], $video_url ), 'Reopen preserves Vimeo block and caption' );
    $preview = wf_http( 'journalist', wf_state_test( 'journalist', $revision )['preview'] );
    wf_check( $preview['status'] === 200 && sec06_video_iframe( $preview['body'] ) && str_contains( $preview['body'], $caption )
        && str_contains( $preview['headers']['cache-control'] ?? '', 'no-store' ), 'Protected Preview emits the Vimeo player without autoplay' );
    wf_cycle( $revision );
    clean_post_cache( $copy );
    sec06_denied( 'publisher', sec06_route( home_url( '/?attachment_id=' . $copy ) ), sec06_markers( $copy ), 'Approved copy remains private before apply' );
    wf_check( ! str_contains( wf_http( 'anon', $uk_url )['body'], $caption ), 'Approved leaves the public article unchanged' );
    wf_action_test( 'publisher', $revision, 'publish' );
    sec06_public( 'anon', $copy, 'Applied copy' );
    $published = wf_http( 'anon', $uk_url );
    wf_check( $published['status'] === 200 && sec06_video_iframe( $published['body'] ) && str_contains( $published['body'], $caption )
        && ! str_contains( wf_http( 'anon', $en_url )['body'], $caption ), 'Applied UK video uses the same player and EN remains independent' );
    file_put_contents( $local . '/sec-06-video-browser.json', wp_json_encode( array( 'url' => $uk_url, 'caption' => $caption ) ) );
} catch ( Throwable $error ) {
    fwrite( STDERR, 'FAIL: ' . $error->getMessage() . "\n" );
    exit( 1 );
}
echo 'SEC-06 checks: ' . count( $report['checks'] ) . "; passed\n";
