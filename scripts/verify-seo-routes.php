<?php
/** Read-only live URL, redirect and private metadata regression. */
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true ); require __DIR__ . '/verify-editorial.php';
$seo = json_decode( file_get_contents( $local . '/seo-verification.json' ), true );
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array(), 'browser_acceptance' => false );
function seo_route_get( $url, $follow = false ) {
    $headers = array(); $c = curl_init( $url ); curl_setopt_array( $c, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => $follow, CURLOPT_MAXREDIRS => 4, CURLOPT_TIMEOUT => 25, CURLOPT_HEADERFUNCTION => function ( $c, $line ) use ( &$headers ) { $v = explode( ':', $line, 2 ); if ( count( $v ) === 2 ) { $headers[ strtolower( trim( $v[0] ) ) ] = trim( $v[1] ); } return strlen( $line ); } ) );
    $body = curl_exec( $c ); if ( $body === false ) { throw new RuntimeException( curl_error( $c ) ); } return array( 'status' => curl_getinfo( $c, CURLINFO_HTTP_CODE ), 'redirects' => curl_getinfo( $c, CURLINFO_REDIRECT_COUNT ), 'url' => curl_getinfo( $c, CURLINFO_EFFECTIVE_URL ), 'headers' => $headers, 'body' => $body );
}
try {
    wf_check( count( offside_service_routes() ) === 10, 'Ten original service routes remain installed' );
    foreach ( offside_service_routes() as $row ) {
        $target = offside_service_url( $row ); $old = home_url( '/' . $row['legacy'] . '/' );
        foreach ( array( $old, untrailingslashit( $old ), $old . '?utm_source=synthetic-seo' ) as $url ) { $r = seo_route_get( $url ); wf_check( $r['status'] === 301 && ( $r['headers']['location'] ?? '' ) === $target, 'Direct same-language legacy 301: ' . $url ); }
        $r = seo_route_get( $old, true ); wf_check( $r['status'] === 200 && $r['redirects'] === 1 && $r['url'] === $target, 'Exactly one redirect hop: ' . $row['lang'] . ' ' . $row['slug'] );
        $dom = new DOMDocument(); @$dom->loadHTML( $r['body'] ); $x = new DOMXPath( $dom ); wf_check( $x->query( '//link[@rel="canonical"]' )->length === 1 && $x->evaluate( 'string(//link[@rel="canonical"]/@href)' ) === $target, 'One final canonical after redirect: ' . $target );
    }
    $id = $seo['posts']['ui'];
    $state = wf_state_test( 'journalist', $id );
    $private = array( home_url( '/?post_type=investigation&p=' . $id ), home_url( '/?p=' . $id . '&preview=true' ), home_url( '/?post_type=offside_change&p=' . $seo['change'] ), $state['preview'], home_url( '/synthetic-seo-not-found/' ) );
    foreach ( $private as $url ) {
        $r = seo_route_get( $url ); $dom = new DOMDocument(); @$dom->loadHTML( $r['body'] ); $x = new DOMXPath( $dom );
        wf_check( $r['status'] === 404 && ! isset( $r['headers']['location'] ), 'Closed/missing URL returns true 404 without revealing redirect: ' . preg_replace( '/&_wpnonce=.*/', '', $url ) );
        wf_check( $x->query( '//link[@rel="canonical" or @rel="alternate"] | //meta[@property="og:title" or @property="og:image" or @property="og:description"] | //meta[@name="description"]' )->length === 0 && ! str_contains( $r['body'], 'SYNTHETIC BROWSER SEO UK' ) && ! str_contains( $r['body'], 'SYNTHETIC BROWSER DESCRIPTION' ) && ! str_contains( $r['body'], 'SYNTHETIC LEAD ui' ), 'Closed response has no private text, SEO or alternatives' );
    }
    $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
file_put_contents( $local . '/seo-routes-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); echo 'SEO route checks: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n"; exit( $report['status'] === 'passed' ? 0 : 1 );
