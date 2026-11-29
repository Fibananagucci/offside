<?php
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
$target = realpath( $argv[1] ?? '' );
if ( ! $target || ! is_file( $target . '/.local/RESTORED' ) ) { throw new RuntimeException( 'Use a completed isolated restore.' ); }
define( 'OFFSIDE_EDITORIAL_MFA', true );
require $target . '/scripts/page-media-test-helpers.php';
if ( ! isset( $offside_restore ) ) { throw new RuntimeException( 'An isolated restore is required.' ); }

$plan = json_decode( file_get_contents( $argv[2] ), true, 512, JSON_THROW_ON_ERROR );
$manifest = json_decode( file_get_contents( $offside_restore['backup'] . '/manifest.json' ), true, 512, JSON_THROW_ON_ERROR );
$media_hashes = array_column( $manifest['files'], 'sha256', 'path' );
$anon = mf_client();
$history = array();
foreach ( $plan['remove'] as $path ) {
    if ( ! str_starts_with( $path, $plan['root'] ) ) { throw new RuntimeException( 'Historical path escaped the source root.' ); }
    $relative = substr( $path, strlen( $plan['root'] ) );
    $local_path = offside_media_root() . '/' . $relative;
    $reply = mf_http( $anon, '/wp-content/uploads/' . $relative );
    $history[] = $relative;
    wf_check( ! offside_media_file_public( $local_path ) && is_file( $local_path )
        && hash_file( 'sha256', $local_path ) === ( $media_hashes['payload/private-media/' . $relative] ?? null )
        && $reply['status'] === 404 && $reply['body'] === 'Not found.'
        && str_contains( $reply['headers']['cache-control'] ?? '', 'no-store' ),
        'SEC-05 history remains intact and denies anonymous delivery' );
}
wf_check( count( $history ) === 15, 'Checked all 15 revoked history grants' );

$seen = array();
foreach ( array_keys( offside_media_grants()['files'] ) as $file ) {
    $file = wp_normalize_path( $file );
    $ext = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
    if ( isset( $seen[ $ext ] ) ) { continue; }
    $copy = offside_clean_cached( $file );
    if ( is_wp_error( $copy ) ) { continue; }
    $relative = substr( $file, strlen( offside_media_root() ) + 1 );
    $reply = mf_http( $anon, '/wp-content/uploads/' . $relative );
    wf_check( $reply['status'] === 200 && hash( 'sha256', $reply['body'] ) === $copy['sha256'],
        'Existing public file matches its restored receipt: ' . $ext );
    $seen[ $ext ] = true;
}
wf_check( isset( $seen['png'], $seen['pdf'], $seen['jpg'] ), 'Existing images and PDF are served from restored clean copies' );

foreach ( array( '/', '/en/', '/investigations/', '/en/investigations/', '/wp-sitemap.xml' ) as $path ) {
    $reply = mf_http( $anon, $path );
    wf_check( $reply['status'] === 200 && str_contains( $reply['headers']['x-robots-tag'] ?? '', 'noindex' ), 'Loopback route restores with noindex: ' . $path );
}
wf_check( str_contains( mf_http( $anon, '/robots.txt' )['body'], 'Disallow: /' ), 'Loopback robots blocks indexing' );
$published_languages = array();
foreach ( $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type='investigation' AND post_status='publish' ORDER BY ID" ) as $id ) {
    $language = pll_get_post_language( (int) $id );
    $snapshot = offside_wf_publication( (int) $id );
    if ( ! $snapshot || isset( $published_languages[ $language ] ) ) { continue; }
    $reply = mf_http( $anon, '/wp-json/wp/v2/investigations/' . $id );
    wf_check( $reply['status'] === 200 && $reply['json']['content']['rendered'] === $snapshot['content_html'],
        'Existing publication serves exact restored snapshot: ' . $language );
    $published_languages[ $language ] = true;
}
wf_check( isset( $published_languages['uk'], $published_languages['en'] ), 'Restored existing publications in both languages' );

$run = bin2hex( random_bytes( 5 ) );
$reply = wf_http( 'journalist', '/wp-json/wp/v2/investigations', 'POST', array( 'title' => 'O1 synthetic ' . $run, 'status' => 'draft' ) );
wf_check( $reply['status'] === 201, 'Synthetic draft created through MFA-protected CMS' );
$id = (int) $reply['json']['id'];
$private_post = mf_http( $anon, '/wp-json/wp/v2/investigations/' . $id );
wf_check( $private_post['status'] >= 400 && $private_post['status'] < 500 && ! str_contains( $private_post['body'], $run ),
    'Unpublished investigation is private on restored REST' );
offside_wf_internal( function () use ( $id ) {
    pll_set_post_language( $id, 'uk' );
    update_post_meta( $id, '_offside_fixture', 'o1-restore' );
} );
$file = pm_inputs( 'o1-' . $run )['image'];
$png = file_get_contents( $file );
$marker = 'O1SyntheticMetadata' . $run;
$data = 'tEXt' . "Comment\0" . $marker;
file_put_contents( $file, substr( $png, 0, 33 ) . pack( 'N', strlen( $data ) - 4 ) . $data
    . pack( 'N', crc32( $data ) ) . substr( $png, 33 ) );
$attachment = pm_upload( $file, $id );
$media_id = (int) $attachment['id'];
$original = get_attached_file( $media_id );
$certified = offside_clean_cached( $original );
wf_check( ! is_wp_error( $certified ) && ! str_contains( file_get_contents( $original ), $marker ),
    'Restored worker removes injected PNG metadata and issues a receipt' );
$media_route = '/wp-json/wp/v2/media/' . $media_id;
$private_file = mf_http( $anon, $attachment['source_url'] );
$private_record = mf_http( $anon, $media_route );
$unrelated = wf_http( 'journalist_other', $media_route );
$attachment_page = home_url( '/?attachment_id=' . $media_id );
$oembed = mf_http( $anon, '/wp-json/oembed/1.0/embed?url=' . rawurlencode( $attachment_page ) );
foreach ( array( $private_record, $unrelated, $oembed ) as $denial ) {
    wf_check( $denial['status'] >= 400 && $denial['status'] < 500 && ! str_contains( $denial['body'], $attachment['source_url'] )
        && ! str_contains( $denial['body'], $attachment['alt_text'] ), 'Private attachment metadata unavailable on anonymous or unrelated routes' );
}
$own = wf_http( 'journalist', $attachment['source_url'] );
wf_check( $private_file['status'] === 404 && $own['status'] === 200 && hash( 'sha256', $own['body'] ) === $certified['sha256']
    && str_contains( $own['headers']['cache-control'] ?? '', 'no-store' ), 'Private bytes require editorial permission and a valid receipt' );
wf_check( wf_rest( 'journalist', $id, array( 'featured_media' => $media_id ) )['status'] === 200, 'Select freshly sanitized file in the draft' );
wf_cycle( $id );
wf_check( mf_http( $anon, $attachment['source_url'] )['status'] === 404, 'Approved alone does not release sanitized media' );
wf_action_test( 'publisher', $id, 'publish' );
$public = mf_http( $anon, $attachment['source_url'] );
$record = mf_http( $anon, $media_route );
wf_check( $public['status'] === 200 && hash( 'sha256', $public['body'] ) === $certified['sha256'] && ! str_contains( $public['body'], $marker ),
    'Published bytes exactly match the new clean receipt' );
wf_check( $record['status'] === 200 && ! array_key_exists( 'description', $record['json'] )
    && $record['json']['alt_text'] === $attachment['alt_text'], 'Released record keeps public Alt and hides Description' );
echo 'O-1 file and publication checks: ' . count( $report['checks'] ) . "; passed\n";
