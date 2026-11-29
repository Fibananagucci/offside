<?php
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true ); require __DIR__ . '/verify-editorial.php';
$crop = json_decode( file_get_contents( $local . '/editorial-crop-fixture.json' ), true );
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'checks' => array(), 'status' => 'running', 'browser_acceptance' => false );
try {
    wf_check( get_post_meta( $crop['post'], '_offside_fixture', true ) === 'editorial-crop-v1', 'Only isolated synthetic Crop fixture used' );
    $media = wf_http( 'journalist', '/wp-json/wp/v2/media/' . $crop['media'] . '?context=edit' ); $url = $media['json']['source_url']; $hash = hash_file( 'sha256', get_attached_file( $crop['media'] ) );
    $start = microtime( true ); $image = wf_http( 'journalist', $url ); $report['read_seconds'] = round( microtime( true ) - $start, 3 ); $report['source_bytes'] = strlen( $image['body'] );
    wf_check( $image['status'] === 200 && (bool) @getimagesizefromstring( $image['body'] ), 'Authenticated original large PNG is valid and readable' );
    foreach ( array( 'anon', 'journalist_other' ) as $role ) { wf_check( wf_http( $role, $url )['status'] === 404, $role . ' cannot read original private PNG' ); }
    foreach ( array( 'journalist', 'editor' ) as $role ) {
        $start = microtime( true );
        // Match native Image block/core-data payload: src + modifiers, no parent override.
        $edit = wf_http( $role, '/wp-json/wp/v2/media/' . $crop['media'] . '/edit', 'POST', array( 'src' => $url, 'modifiers' => array( array( 'type' => 'crop', 'args' => array( 'left' => 10, 'top' => 10, 'width' => 50, 'height' => 50 ) ) ) ) );
        $report['crop_seconds'][ $role ] = round( microtime( true ) - $start, 3 );
        wf_check( $edit['status'] === 201, $role . ' native Gutenberg media edit endpoint creates independent crop (HTTP ' . $edit['status'] . ')' );
        $new = $edit['json']; $report['cropped_media'][ $role ] = $new['id'];
        wf_check( $new['id'] !== $crop['media'] && $new['media_details']['width'] === 1280 && $new['media_details']['height'] === 698, $role . ' native crop has expected dimensions' );
        foreach ( array_merge( array( array( 'source_url' => $new['source_url'] ) ), array_values( $new['media_details']['sizes'] ?? array() ) ) as $size ) {
            $read = wf_http( $role, $size['source_url'] ); $deny = wf_http( 'anon', $size['source_url'] );
            wf_check( $read['status'] === 200 && (bool) @getimagesizefromstring( $read['body'] ) && $deny['status'] === 404 && ! @getimagesizefromstring( $deny['body'] ), 'Crop original/derivative authorized only: ' . basename( $size['source_url'] ) );
        }
    }
    $save = wf_rest( 'editor', $crop['post'], array( 'content' => '<!-- wp:image {"id":' . $new['id'] . ',"sizeSlug":"full"} --><figure class="wp-block-image size-full"><img src="' . esc_url( $new['source_url'] ) . '" alt="Synthetic cropped test" class="wp-image-' . $new['id'] . '"/><figcaption class="wp-element-caption">PRIVATE CROPPED CAPTION</figcaption></figure><!-- /wp:image -->' ) );
    wf_check( $save['status'] === 200, 'Editor saves native cropped Image block into Journalist draft' );
    wf_check( wf_http( 'journalist', $new['source_url'] )['status'] === 200 && wf_http( 'journalist_other', $new['source_url'] )['status'] === 404, 'Saved Editor crop is readable by material owner, denied to unrelated Journalist' );
    wf_check( hash_file( 'sha256', get_attached_file( $crop['media'] ) ) === $hash, 'Original remains unchanged after both roles create crops' ); $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
file_put_contents( $local . '/editorial-crop-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
echo 'Crop HTTP: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n"; exit( $report['status'] === 'passed' ? 0 : 1 );
