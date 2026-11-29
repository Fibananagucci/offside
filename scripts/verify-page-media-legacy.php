<?php
/** Real native legacy HTTP APIs, not a synthetic permission event. */
require __DIR__ . '/page-media-test-helpers.php'; require_once ABSPATH . WPINC . '/class-IXR.php';
$f = json_decode( file_get_contents( $local . '/page-media-verification.json' ), true );
$ownership = json_decode( file_get_contents( $local . '/media-ownership-verification.json' ), true );
$alias_fixture = json_decode( file_get_contents( $local . '/page-media-alias-verification.json' ), true );
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array(), 'browser_acceptance' => false );
function pm_rpc( $who, $method, $value ) {
    global $accounts;
    $request = new IXR_Request( $method, array( 1, $accounts[ $who ]['login'] ?? '', $accounts[ $who ]['password'] ?? '', $value ) );
    $c = curl_init( home_url( '/xmlrpc.php' ) ); curl_setopt_array( $c, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $request->getXml(), CURLOPT_HTTPHEADER => array( 'Content-Type: text/xml' ), CURLOPT_TIMEOUT => 25 ) );
    $body = curl_exec( $c ); if ( $body === false ) { throw new RuntimeException( curl_error( $c ) ); }
    $message = new IXR_Message( $body ); $message->parse();
    return array( 'status' => curl_getinfo( $c, CURLINFO_HTTP_CODE ), 'body' => $body, 'fault' => $message->messageType === 'fault', 'data' => $message->params[0] ?? array() );
}
try {
    $cases = array( 'page_private' => $f['media']['unreferenced'], 'page_draft_alias' => $alias_fixture['alias'], 'page_public' => $f['media']['initial'][0], 'investigation_private' => $ownership['media'] );
    foreach ( $cases as $label => $id ) {
        $caption = get_post_field( 'post_excerpt', $id ); $url = wp_get_attachment_url( $id ); $title = get_post_field( 'post_title', $id );
        foreach ( array( 'admin', 'anon', 'journalist', 'journalist_other', 'editor', 'publisher' ) as $who ) {
            $allowed = $who !== 'anon' && ( $label === 'page_public' || $who === 'admin' || $label === 'investigation_private' && $who !== 'journalist' );
            $a = wf_http( $who, '/wp-admin/admin-ajax.php', 'POST', array( 'action' => 'get-attachment', 'id' => $id ), true );
            wf_check( $allowed ? $a['status'] === 200 && (int) ( $a['json']['data']['id'] ?? 0 ) === (int) $id : empty( $a['json']['success'] ) && ! str_contains( $a['body'], $title ) && ! str_contains( $a['body'], str_replace( '/', '\\/', $url ) ), $label . ' AJAX get-attachment respects material access: ' . $who );
            $x = pm_rpc( $who, 'wp.getMediaItem', $id );
            wf_check( $allowed ? ! $x['fault'] && (int) ( $x['data']['attachment_id'] ?? 0 ) === (int) $id : $x['fault'] && ! str_contains( $x['body'], $title ) && ! str_contains( $x['body'], $url ), $label . ' XML-RPC getMediaItem excludes inaccessible data: ' . $who );
            $list = pm_rpc( $who, 'wp.getMediaLibrary', array( 'parent_id' => wp_get_post_parent_id( $id ), 'number' => 1000 ) );
            $ids = array_map( 'intval', array_column( is_array( $list['data'] ) ? $list['data'] : array(), 'attachment_id' ) );
            wf_check( $allowed ? in_array( (int) $id, $ids, true ) : ! in_array( (int) $id, $ids, true ) && ! str_contains( $list['body'], $title ), $label . ' XML-RPC library filters private records: ' . $who );
            if ( $who === 'anon' ) { continue; }
            $html = wf_http( $who, '/wp-admin/post-new.php?post_type=investigation' ); preg_match( '/"sendToEditor"\s*:\s*"([a-f0-9]+)"/', $html['body'], $m );
            wf_check( ! empty( $m[1] ), 'Valid native send-to-editor nonce obtained: ' . $who );
            $sent = wf_http( $who, '/wp-admin/admin-ajax.php', 'POST', array( 'action' => 'send-attachment-to-editor', 'nonce' => $m[1], 'attachment' => array( 'id' => $id, 'image-size' => 'medium' ), 'post_id' => 0 ), true );
            wf_check( $allowed ? ! empty( $sent['json']['success'] ) && str_contains( $sent['json']['data'], '/wp-content/uploads/' ) : $sent['status'] === 403 && empty( $sent['json']['success'] ) && ! str_contains( $sent['body'], '/uploads/' ), $label . ' Valid-nonce send-to-editor respects material access: ' . $who );
        }
    }
    $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
file_put_contents( $local . '/page-media-legacy-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) ); echo 'Page media legacy APIs: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n"; exit( $report['status'] === 'passed' ? 0 : 1 );
