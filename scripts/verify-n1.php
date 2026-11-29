<?php
/** Verify the installed N-1 policy only on a dedicated patched restore. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'OFFSIDE_EDITORIAL_MFA', true );
require __DIR__ . '/page-media-test-helpers.php';
if ( ( $offside_restore['name'] ?? '' ) !== 'n1-acceptance' || ! function_exists( 'offside_vimeo_id' )
    || ! defined( 'OFFSIDE_N1_TEST_TRANSPORT' ) ) { throw new RuntimeException( 'Use the dedicated patched restore and offline test observer.' ); }

function n1_embed( $url, $caption = '' ) {
    return '<!-- wp:embed ' . wp_json_encode( array( 'url' => $url, 'type' => 'video', 'providerNameSlug' => 'vimeo' ) ) . ' -->'
        . '<figure class="wp-block-embed"><div class="wp-block-embed__wrapper">' . "\n" . esc_html( $url ) . "\n"
        . '</div><figcaption>' . esc_html( $caption ) . '</figcaption></figure><!-- /wp:embed -->';
}
function n1_post( $title, $language ) {
    $created = wf_http( 'journalist', '/wp-json/wp/v2/investigations', 'POST', array( 'title' => $title, 'status' => 'draft' ) );
    wf_check( $created['status'] === 201, 'Created a synthetic ' . $language . ' draft' );
    $id = (int) $created['json']['id'];
    offside_wf_internal( function () use ( $id, $language ) {
        pll_set_post_language( $id, $language );
        update_post_meta( $id, '_offside_fixture', 'n1' );
    } );
    return $id;
}
function n1_proxy( $role, $url ) {
    return wf_http( $role, '/wp-json/oembed/1.0/proxy?' . http_build_query( array( 'url' => $url, 'discover' => 'true' ) ) );
}
function n1_player( $html, $id ) {
    $tags = new WP_HTML_Tag_Processor( $html );
    return $tags->next_tag( 'IFRAME' ) && $tags->get_attribute( 'src' ) === 'https://player.vimeo.com/video/' . $id . '?autoplay=0&dnt=1'
        && ! $tags->get_attribute( 'allow' ) && ! $tags->get_attribute( 'srcdoc' ) && ! $tags->next_tag( 'IFRAME' );
}

$run = bin2hex( random_bytes( 3 ) );
$uk = n1_post( 'N1 synthetic UK ' . $run, 'uk' );
$en = n1_post( 'N1 synthetic EN ' . $run, 'en' );
offside_wf_internal( fn() => pll_save_post_translations( array( 'uk' => $uk, 'en' => $en ) ) );
foreach ( array( 'admin', 'editor', 'publisher' ) as $role ) { wf_http( $role, '/wp-admin/' ); }
$transport = $local . '/n1-transport.log';
$mode = $local . '/n1-transport-mode';
file_put_contents( $transport, '' );
file_put_contents( $mode, 'redirect' );
$video = 'https://vimeo.com/1084537';
$foreign = 'https://example.invalid/n1-resource';
$rss = '<!-- wp:rss {"feedURL":"https://example.invalid/n1-feed"} /-->';
$cover = '<!-- wp:cover {"backgroundType":"embed-video","url":"https://vimeo.com/1084537"} -->'
    . '<div class="wp-block-cover"><div class="wp-block-cover__inner-container"><!-- wp:paragraph --><p>Cover text</p><!-- /wp:paragraph --></div></div><!-- /wp:cover -->';
foreach ( array( 'RSS' => $rss, 'nested RSS' => '<!-- wp:group -->' . $rss . '<!-- /wp:group -->',
    'foreign block' => n1_embed( $foreign ), 'foreign shortcode' => '[embed]' . $foreign . '[/embed]',
    'Cover background' => $cover, 'raw player' => '<iframe src="https://example.invalid/player"></iframe>' ) as $label => $body ) {
    $before = get_post_field( 'post_content', $uk );
    $reply = wf_rest( 'journalist', $uk, array( 'content' => $body ) );
    clean_post_cache( $uk );
    wf_check( $reply['status'] === 403 && str_contains( $reply['json']['message'] ?? '', 'regular link' )
        && get_post_field( 'post_content', $uk ) === $before, "$label refused with guidance and saved text preserved" );
}
$auto = wf_http( 'journalist', '/wp-json/wp/v2/investigations/' . $uk . '/autosaves', 'POST', array( 'content' => $rss ) );
wf_check( $auto['status'] === 403 && str_contains( $auto['body'], 'regular link' ), 'Autosave refuses RSS before rendering' );
$page = wf_http( 'admin', '/wp-json/wp/v2/pages', 'POST', array( 'title' => 'N1 synthetic Page ' . $run, 'content' => n1_embed( $foreign ) ) );
wf_check( $page['status'] === 403, 'Page creation honors the same embed policy' );
$import = wf_http( 'journalist', '/wp-json/wp/v2/media', 'POST', array( 'url' => 'https://example.invalid/photo.jpg' ) );
wf_check( $import['status'] === 403 && str_contains( $import['body'], 'local file' ), 'Media import by URL fails before core resolves the address' );

foreach ( array( $foreign, 'http://vimeo.com/1084537', 'https://vimeo.com.example.invalid/1084537',
    'https://vimeo.com:443/1084537', 'https://vimeo.com/1084537?autoplay=1',
    'https://player.vimeo.com/video/1084537', 'https://vimeo.com/channels/demo/1084537' ) as $url ) {
    $denial = n1_proxy( 'admin', $url );
    wf_check( $denial['status'] >= 400 && $denial['status'] < 500 && ! str_contains( $denial['body'], '<iframe' ),
        'Proxy refuses an address outside the canonical public video form' );
}
$proxy = n1_proxy( 'journalist', $video );
wf_check( $proxy['status'] === 200 && ( $proxy['json']['provider_name'] ?? '' ) === 'Vimeo'
    && ! isset( $proxy['json']['title'] ) && n1_player( $proxy['json']['html'] ?? '', '1084537' ), 'Gutenberg receives a deterministic Vimeo player without provider metadata' );
wf_check( n1_proxy( 'anon', $video )['status'] >= 400 && file_get_contents( $transport ) === '', 'Proxy stays private and no transport or redirect was invoked' );

$legacy = '<!-- wp:paragraph --><p>N1 retained text</p><!-- /wp:paragraph -->' . $rss . n1_embed( $foreign, 'N1 retained caption' )
    . $cover . '<!-- wp:shortcode -->[embed]' . $foreign . '[/embed]<!-- /wp:shortcode -->';
offside_wf_internal( fn() => wp_update_post( array( 'ID' => $uk, 'post_content' => wp_slash( $legacy ) ) ) );
$preview = wf_http( 'editor', wf_state_test( 'editor', $uk )['preview'] );
wf_check( $preview['status'] === 200 && str_contains( $preview['body'], 'regular link' )
    && str_contains( $preview['body'], 'N1 retained text' ) && str_contains( $preview['body'], 'N1 retained caption' )
    && str_contains( $preview['body'], 'Cover text' ) && ! str_contains( $preview['body'], '<iframe' ),
    'Legacy Preview shows the refusal and preserves editorial text and captions' );
wf_action_test( 'journalist', $uk, 'submit', 403 );
wf_check( wp_oembed_get( $foreign ) === false && file_get_contents( $transport ) === '', 'Fallback and discovery produce no outgoing HTTP' );

$anchor = '<!-- wp:paragraph --><p><a href="https://example.invalid/n1.pdf">N1 document</a></p><!-- /wp:paragraph -->';
$uk_source = n1_embed( $video, 'N1 UK caption' ) . $anchor;
$en_source = '<!-- wp:shortcode -->[embed]https://vimeo.com/76979871[/embed]<!-- /wp:shortcode -->';
foreach ( array( $uk => $uk_source, $en => $en_source ) as $id => $source ) {
    $saved = wf_rest( 'journalist', $id, array( 'content' => $source ) );
    $reopened = wf_http( 'journalist', '/wp-json/wp/v2/investigations/' . $id . '?context=edit' );
    wf_check( $saved['status'] === 200 && $reopened['status'] === 200
        && parse_blocks( $reopened['json']['content']['raw'] ?? '' ) === parse_blocks( $source ), 'Vimeo source survives save and reopen' );
}
file_put_contents( $mode, 'outage' );
$editor_preview = wf_http( 'editor', wf_state_test( 'editor', $uk )['preview'] );
wf_check( $editor_preview['status'] === 200 && n1_player( $editor_preview['body'], '1084537' )
    && str_contains( $editor_preview['body'], 'N1 UK caption' ) && str_contains( $editor_preview['body'], 'N1 document' )
    && str_contains( $editor_preview['body'], 'href="https://vimeo.com/1084537"' ), 'Provider outage leaves Preview, caption, document and direct video link available' );
wf_action_test( 'journalist', $uk, 'submit' );
wf_action_test( 'editor', $uk, 'ready' );
file_put_contents( $mode, 'changed' );
wf_action_test( 'publisher', $uk, 'approve' );
clean_post_cache( $uk );
$candidate = get_post_meta( $uk, '_offside_wf_candidate', true );
wf_check( ( $candidate['embed_policy'] ?? null ) === 1 && n1_player( $candidate['content_html'], '1084537' )
    && str_contains( $candidate['content_html'], 'N1 UK caption' ) && ! str_contains( $candidate['content_html'], 'N1 synthetic provider replacement' ),
    'Approved snapshot contains only locally constructed player and editorial caption' );
$old = $candidate;
unset( $old['embed_policy'] );
wf_check( ! offside_embed_snapshot_safe( $old ), 'Legacy Vimeo candidate requires reapproval' );
offside_wf_internal( fn() => update_post_meta( $uk, '_offside_wf_candidate', wp_slash( $old ) ) );
$refused = wf_http( 'publisher', '/wp-json/offside/v1/workflow/' . $uk, 'POST', array( 'operation' => 'publish' ) );
wf_check( $refused['status'] === 409 && str_contains( $refused['body'], 'review the embeds again' ), 'Server refuses old frozen video before publication' );
offside_wf_internal( fn() => update_post_meta( $uk, '_offside_wf_candidate', wp_slash( $candidate ) ) );
$live = wf_action_test( 'publisher', $uk, 'publish' );
$uk_rest = '/wp-json/wp/v2/investigations/' . $uk;
wf_check( ( wf_http( 'anon', $uk_rest )['json']['content']['rendered'] ?? '' ) === $candidate['content_html']
    && n1_player( wf_http( 'anon', $live['public_url'] )['body'], '1084537' ), 'Public HTML and REST use the approved player snapshot' );
wf_check( n1_proxy( 'admin', $live['public_url'] )['status'] === 200, 'Native local WordPress oEmbed response remains available for CMS users' );
wf_cycle( $en );
$en_live = wf_action_test( 'publisher', $en, 'publish' );
wf_check( n1_player( wf_http( 'anon', $en_live['public_url'] )['body'], '76979871' )
    && ( wf_http( 'anon', $uk_rest )['json']['content']['rendered'] ?? '' ) === $candidate['content_html'],
    'Separate English shortcode publication leaves the UK snapshot unchanged' );
wf_check( file_get_contents( $transport ) === '', 'Entire editorial flow made no server HTTP requests' );
require_once ABSPATH . WPINC . '/update.php';
wp_version_check( array(), true );
wf_check( str_contains( file_get_contents( $transport ), 'update' ), 'Native WordPress update still reaches the offline test transport' );
echo 'N-1 checks: ' . count( $report['checks'] ) . "; passed\n";
