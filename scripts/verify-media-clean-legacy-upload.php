<?php
require __DIR__ . '/page-media-test-helpers.php'; require_once ABSPATH . WPINC . '/class-IXR.php';
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array(), 'browser_acceptance' => false );
function clean_rpc_upload( $name, $file ) {
    global $accounts;
    $request = new IXR_Request( 'wp.uploadFile', array( 1, $accounts['admin']['login'], $accounts['admin']['password'], array( 'name' => $name, 'type' => 'image/png', 'bits' => new IXR_Base64( file_get_contents( $file ) ) ) ) );
    $c = curl_init( home_url( '/xmlrpc.php' ) ); curl_setopt_array( $c, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $request->getXml(), CURLOPT_HTTPHEADER => array( 'Content-Type: text/xml' ), CURLOPT_TIMEOUT => 50 ) ); $body = curl_exec( $c ); $m = new IXR_Message( $body ); $m->parse(); return array( 'fault' => $m->messageType === 'fault', 'data' => $m->params[0] ?? array(), 'body' => $body );
}
try {
    $run = gmdate( 'YmdHis' );
    $bad = clean_rpc_upload( 'synthetic-mismatch-' . $run . '.jpg', $local . '/clean-fixtures/metadata.png' ); wf_check( $bad['fault'] && str_contains( $bad['body'], 'Offside' ), 'Real XML-RPC rejects an extension/actual-type mismatch' );
    $broken = clean_rpc_upload( 'synthetic-broken-' . $run . '.pdf', $local . '/clean-fixtures/broken.pdf' ); wf_check( $broken['fault'] && str_contains( $broken['body'], 'Offside' ), 'Real XML-RPC rejects a damaged PDF before storing an attachment' );
    $ok = clean_rpc_upload( 'synthetic-metadata-rpc-' . $run . '.png', $local . '/clean-fixtures/metadata.png' ); wf_check( ! $ok['fault'] && ! empty( $ok['data']['id'] ), 'Real XML-RPC accepts supported metadata-bearing source' );
    $id = (int) $ok['data']['id']; $url = wp_get_attachment_url( $id ); $owner = wf_http( 'admin', $url ); $clean = offside_clean_cached( get_attached_file( $id ) );
    wf_check( ! is_wp_error( $clean ) && $owner['status'] === 200 && hash( 'sha256', $owner['body'] ) === $clean['sha256'] && ! str_contains( $owner['body'], 'OFFSIDE_PRIVATE_METADATA_CANARY_20261112' ), 'XML-RPC source is served only as verified clean bytes' );
    $anon = wf_http( 'anon', $url ); wf_check( $anon['status'] === 404 && $anon['body'] === 'Not found.', 'XML-RPC upload grants no anonymous access' );
    $meta = wp_get_attachment_metadata( $id ); wf_check( ! isset( $meta['image_meta'] ), 'Legacy attachment metadata getter does not expose imported camera/author/time fields' );
    $record = wf_http( 'admin', '/wp-json/wp/v2/media/' . $id . '?context=edit' ); wf_check( ! str_contains( wp_json_encode( $record['json']['media_details'] ), 'OFFSIDE_PRIVATE_METADATA_CANARY_20261112' ), 'Native REST also excludes imported legacy source metadata' );
    $report['media'] = $id; $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
file_put_contents( $local . '/media-clean-legacy-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) ); echo 'Legacy clean upload: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n"; exit( $report['status'] === 'passed' ? 0 : 1 );
