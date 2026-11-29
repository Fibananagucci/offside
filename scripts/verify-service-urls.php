<?php
/** Local migration/HTTP/CMS regression; not visual browser acceptance. */
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true ); require __DIR__ . '/verify-editorial.php';
$migration = json_decode( file_get_contents( $local . '/service-url-migration.json' ), true );
$before = json_decode( file_get_contents( $migration['backup'] ), true );
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array(), 'browser_acceptance' => false );
$restore = array();
function service_http( $url, $follow = false, $head = false ) {
    $headers = array(); $c = curl_init( $url );
    curl_setopt_array( $c, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => $follow, CURLOPT_MAXREDIRS => 4, CURLOPT_TIMEOUT => 20, CURLOPT_NOBODY => $head, CURLOPT_HEADERFUNCTION => function ( $c, $line ) use ( &$headers ) { $v = explode( ':', $line, 2 ); if ( count( $v ) === 2 ) { $headers[ strtolower( trim( $v[0] ) ) ] = trim( $v[1] ); } return strlen( $line ); } ) );
    $body = curl_exec( $c ); if ( $body === false ) { throw new RuntimeException( curl_error( $c ) ); }
    return array( 'status' => curl_getinfo( $c, CURLINFO_HTTP_CODE ), 'redirects' => curl_getinfo( $c, CURLINFO_REDIRECT_COUNT ), 'url' => curl_getinfo( $c, CURLINFO_EFFECTIVE_URL ), 'headers' => $headers, 'body' => $body );
}
function service_no_old_links( $body ) {
    return ! preg_match( '~(?:href|src)=["\x27][^"\x27]*demo-(?:about|contact|editorial|corrections|privacy)-(?:uk|en)(?:/|[?"\x27])~i', $body );
}
try {
    wf_check( count( offside_service_routes() ) === 10, 'Exactly ten fixed service routes installed' );
    foreach ( offside_service_routes() as $row ) {
        $id = $row['id']; $url = offside_service_url( $row ); $label = $row['lang'] . ' ' . $row['slug'];
        $r = service_http( $url );
        wf_check( $r['status'] === 200 && ! isset( $r['headers']['location'] ), "$label canonical URL serves directly without redirect" );
        wf_check( str_contains( $r['body'], esc_html( get_the_title( $id ) ) ) && str_contains( $r['body'], 'offside-placeholder-notice' ) && preg_match( '~<html[^>]*lang="' . $row['lang'] . '(?:-[^"]*)?"~', $r['body'] ), "$label correct page, language and temporary-copy notice" );
        wf_check( get_permalink( $id ) === $url && str_contains( $r['body'], 'rel="canonical" href="' . esc_url( $url ) . '"' ), "$label native permalink and canonical link use final URL" );
        $other = pll_get_post( $id, $row['lang'] === 'uk' ? 'en' : 'uk' );
        wf_check( str_contains( $r['body'], 'hreflang="' . ( $row['lang'] === 'uk' ? 'en' : 'uk' ) . '"' ) && str_contains( $r['body'], esc_url( get_permalink( $other ) ) ), "$label exact published language switch" );
        wf_check( service_no_old_links( $r['body'] ), "$label no legacy URL in internal HTML links" );
        $old = home_url( '/' . $row['legacy'] . '/' );
        foreach ( array( $old, untrailingslashit( $old ), $old . '?utm_source=synthetic-url-check' ) as $old_url ) {
            $redirect = service_http( $old_url ); wf_check( $redirect['status'] === 301 && ( $redirect['headers']['location'] ?? '' ) === $url, "$label old URL variant returns direct 301 to final language URL" );
        }
        $chain = service_http( $old, true ); wf_check( $chain['status'] === 200 && $chain['redirects'] === 1 && $chain['url'] === $url, "$label redirect chain has exactly one hop" );
        $head = service_http( $old, false, true ); wf_check( $head['status'] === 301 && ( $head['headers']['location'] ?? '' ) === $url, "$label HEAD legacy redirect agrees with GET" );
        $cms = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $id . '?context=edit' );
        wf_check( $cms['status'] === 200 && $cms['json']['id'] === $id && $cms['json']['link'] === $url, "$label CMS REST retains same Page ID and final permalink" );
        $report['urls'][] = $url;
    }
    foreach ( $migration['relocated'] as $id => $data ) { $r = service_http( $data['url'] ); wf_check( $r['status'] === 200 && str_contains( $r['body'], esc_html( $before['pages'][ $id ]['post']['post_title'] ) ), 'Conflicting legacy test content remains accessible #' . $id ); }
    foreach ( array( '', 'en/' ) as $prefix ) { foreach ( array( '', 'investigations/', 'offside-url-unknown/' ) as $path ) {
        $r = service_http( home_url( '/' . $prefix . $path ) );
        wf_check( $r['status'] === ( $path === 'offside-url-unknown/' ? 404 : 200 ) && service_no_old_links( $r['body'] ), 'Home/archive/404 navigation has no stale service href: ' . $prefix . $path );
    } }
    // Save real English service content through the native CMS; restore the original in finally.
    $id = (int) $before['presentation']['en']['about_page']; $original = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $id . '?context=edit' );
    $restore[ $id ] = array( 'content' => $original['json']['content']['raw'] );
    $save = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $id, 'POST', array( 'content' => $restore[ $id ]['content'] . '<!-- wp:paragraph --><p>SYNTHETIC_URL_CMS_SAVE</p><!-- /wp:paragraph -->' ) );
    wf_check( $save['status'] === 200 && str_contains( service_http( get_permalink( $id ) )['body'], 'SYNTHETIC_URL_CMS_SAVE' ), 'CMS native save persists content on final EN service URL' );
    wf_check( ! str_contains( service_http( get_permalink( pll_get_post( $id, 'uk' ) ) )['body'], 'SYNTHETIC_URL_CMS_SAVE' ), 'CMS save of EN service page does not change UK' );
    $private = (int) $before['presentation']['en']['privacy_page']; $p = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $private . '?context=edit' );
    $restore[ $private ] = array( 'status' => $p['json']['status'], 'date' => $p['json']['date'], 'date_gmt' => $p['json']['date_gmt'] );
    wf_check( wf_http( 'admin', '/wp-json/wp/v2/pages/' . $private, 'POST', array( 'status' => 'draft' ) )['status'] === 200, 'Synthetic service privacy page temporarily set Draft for closed-target regression' );
    foreach ( array( '/en/privacy/', '/en/demo-privacy-en/' ) as $path ) {
        $r = service_http( home_url( $path ) ); wf_check( $r['status'] === 404 && ! isset( $r['headers']['location'] ) && ! str_contains( $r['body'], 'class="page-content"' ), 'Unavailable service target returns 404 without fallback/content: ' . $path );
    }
    $uk_privacy = service_http( home_url( '/privacy/' ) ); preg_match( '~<nav class="language-switcher".*?</nav>~s', $uk_privacy['body'], $switch );
    wf_check( ! str_contains( $switch[0] ?? '', 'hreflang="en"' ), 'Draft service translation is absent from language switch' );
    $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
finally {
    foreach ( $restore as $id => $fields ) { $r = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $id, 'POST', $fields ); if ( $r['status'] !== 200 ) { $report['status'] = 'failed'; $report['error'] = 'Restore failed #' . $id; } }
}
// Bypass CLI object caches when checking that original content/state survived all tests.
foreach ( $before['pages'] as $id => $data ) {
    $p = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID=%d", $id ), ARRAY_A );
    foreach ( array( 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_author', 'post_parent', 'post_password', 'post_date', 'post_date_gmt' ) as $field ) {
        if ( (string) $p[ $field ] !== (string) $data['post'][ $field ] ) { $report['status'] = 'failed'; $report['error'] = 'Original field not preserved #' . $id . ' ' . $field; }
    }
    if ( pll_get_post_translations( $id ) !== $data['translations'] ) { $report['status'] = 'failed'; $report['error'] = 'Translation changed #' . $id; }
}
$report['page_ids_preserved'] = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type='page' ORDER BY ID" ) ) === $before['page_ids'];
if ( ! $report['page_ids_preserved'] ) { $report['status'] = 'failed'; $report['error'] = 'Page IDs differ from pre-migration snapshot'; }
file_put_contents( $local . '/service-url-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
echo 'Service URL checks: ' . count( $report['checks'] ) . '; ' . $report['status'] . '; original Page IDs preserved=' . ( $report['page_ids_preserved'] ? 'yes' : 'NO' ) . "\n";
if ( ! empty( $report['error'] ) ) { echo 'Diagnostic: ' . $report['error'] . "\n"; } exit( $report['status'] === 'passed' ? 0 : 1 );
