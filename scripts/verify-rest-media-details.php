<?php
/** Check empty and partial native REST media details in an isolated restore. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'OFFSIDE_EDITORIAL_MFA', true );
require __DIR__ . '/page-media-test-helpers.php';

if ( ! isset( $offside_restore ) ) { throw new RuntimeException( 'Media details fixtures require an isolated restore.' ); }

function md_get( $role, $id, $query = '' ) {
    return wf_http( $role, '/wp-json/wp/v2/media/' . $id . $query );
}

function md_details( $result, $id, $label ) {
    $item = json_decode( $result['body'] );
    wf_check( $result['status'] === 200 && ( $item->id ?? 0 ) === $id && is_object( $item->media_details ?? null ), $label );
    wf_check( ! str_contains( $result['body'], '_offside_clean_error' ) && ! str_contains( $result['body'], 'SYNTHETIC_METADATA_DIAGNOSTIC' ),
        "$label keeps processing diagnostics private" );
    return $item;
}

function md_certified( $id, $url, $label, $relative = '' ) {
    $file = get_attached_file( $id );
    $file = $relative ? dirname( $file ) . '/' . $relative : $file;
    $receipt = offside_clean_cached( $file );
    $authorized = wf_http( 'journalist', $url );
    wf_check( ! is_wp_error( $receipt ) && $authorized['status'] === 200
        && hash( 'sha256', $authorized['body'] ) === $receipt['sha256']
        && str_contains( $authorized['headers']['cache-control'] ?? '', 'no-store' ), "$label serves certified private bytes" );
    wf_check( wf_http( 'journalist_other', $url )['status'] === 404 && wf_http( 'anon', $url )['status'] === 404,
        "$label stays private to unrelated and anonymous sessions" );
}

try {
    // Optional recheck of a known synthetic fixture retained by the original SEC-02 test.
    if ( isset( $argv[1] ) ) {
        $original = get_post( (int) $argv[1] );
        wf_check( $original && $original->post_type === 'attachment'
            && str_starts_with( $original->post_title, 'Synthetic assigned attachment ' )
            && get_post_meta( $original->post_parent, '_offside_fixture', true ) === 'sec-02'
            && ! wp_get_attachment_metadata( $original->ID, true ), 'Original SEC-02 fixture still has no metadata' );
        $rechecked = md_details( md_get( 'journalist', $original->ID ), $original->ID, 'Original fixture returns a valid JSON media record' );
        wf_check( get_object_vars( $rechecked->media_details ) === array()
            && ! str_contains( wp_json_encode( $rechecked ), 'SYNTHETIC SEC02' ), 'Original fixture keeps the empty object and its diagnostic private' );
    }

    $run = 'rest-media-details-' . bin2hex( random_bytes( 4 ) );
    $draft = wf_http( 'journalist', '/wp-json/wp/v2/investigations', 'POST',
        array( 'title' => 'SYNTHETIC ' . $run, 'status' => 'draft' ) );
    wf_check( $draft['status'] === 201, 'Native MFA session creates a synthetic Draft' );
    $parent = (int) $draft['json']['id'];
    offside_wf_internal( function () use ( $parent ) {
        pll_set_post_language( $parent, 'uk' );
        update_post_meta( $parent, '_offside_fixture', 'rest-media-details' );
    } );

    $files = pm_inputs( $run );
    $image = (int) pm_upload( $files['image'], $parent )['id'];
    $pdf = (int) pm_upload( $files['pdf'], $parent )['id'];
    $missing = offside_wf_internal( function () use ( $image, $parent, $run, $accounts ) {
        $id = wp_insert_attachment( array(
            'post_title' => 'Synthetic incomplete attachment ' . $run,
            'post_mime_type' => 'image/png',
            'post_author' => (int) $accounts['editor']['id'],
            'post_status' => 'inherit',
        ), get_attached_file( $image ), $parent, true );
        if ( is_wp_error( $id ) || ! $id ) { throw new RuntimeException( 'Could not create the synthetic image record.' ); }
        pll_set_post_language( $id, 'uk' );
        update_post_meta( $id, '_offside_clean_error', 'SYNTHETIC_METADATA_DIAGNOSTIC' );
        return $id;
    } );
    wf_check( ! metadata_exists( 'post', $missing, '_wp_attachment_metadata' ), 'Synthetic incomplete record has no generated metadata row' );
    $empty = md_details( md_get( 'journalist', $missing ), $missing, 'Authorized request with missing metadata returns HTTP 200' );
    wf_check( get_object_vars( $empty->media_details ) === array(), 'WordPress empty media_details is preserved as a JSON object' );
    $subset = md_get( 'journalist', $missing, '?_fields=id' );
    wf_check( $subset['status'] === 200 && $subset['json'] === array( 'id' => $missing ), 'Requested fields can omit media_details completely' );
    $denied = md_get( 'journalist_other', $missing );
    wf_check( $denied['status'] === 403 && ! str_contains( $denied['body'], 'SYNTHETIC_METADATA_DIAGNOSTIC' )
        && ! str_contains( $denied['body'], 'media_details' ), 'Unrelated Journalist receives no private record or diagnostic' );
    wf_check( md_get( 'anon', $missing )['status'] === 404, 'Anonymous request cannot read the incomplete private attachment' );

    offside_wf_internal( function () use ( $missing ) {
        wp_update_attachment_metadata( $missing, array( 'width' => 1800, 'height' => 1000 ) );
        update_post_meta( $missing, '_offside_clean_error', 'SYNTHETIC_METADATA_DIAGNOSTIC' );
    } );
    $partial = md_details( md_get( 'journalist', $missing ), $missing, 'Partial image metadata returns HTTP 200' );
    wf_check( $partial->media_details->width === 1800 && $partial->media_details->height === 1000
        && empty( (array) ( $partial->media_details->image_meta ?? array() ) ), 'Partial dimensions survive without exposing source image metadata' );

    $normal = md_details( md_get( 'journalist', $image ), $image, 'Normal uploaded image returns media details' );
    $thumbnail = $normal->media_details->sizes->thumbnail ?? null;
    wf_check( $normal->media_details->width === 1800 && ! empty( $thumbnail->source_url )
        && empty( (array) ( $normal->media_details->image_meta ?? array() ) ), 'Image dimensions and derivative URLs survive without source image metadata' );
    md_certified( $image, $normal->source_url, 'Image original' );
    md_certified( $image, $thumbnail->source_url, 'Image thumbnail', $thumbnail->file );

    $document = md_details( md_get( 'journalist', $pdf ), $pdf, 'Normal uploaded PDF returns media details' );
    wf_check( $document->mime_type === 'application/pdf' && $document->media_type === 'file', 'PDF retains its native MIME and kind' );
    md_certified( $pdf, $document->source_url, 'PDF' );
} catch ( Throwable $error ) {
    fwrite( STDERR, 'FAIL: ' . $error->getMessage() . "\n" );
    exit( 1 );
}
echo 'REST media details checks: ' . count( $report['checks'] ) . "; passed\n";
