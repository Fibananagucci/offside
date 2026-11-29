<?php
/** Crawl native sitemap XML and verify every advertised URL against public CMS objects. */
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true ); require __DIR__ . '/verify-editorial.php';
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array(), 'browser_acceptance' => false );
function seo_xml( $url, $type ) {
    $r = wf_http( 'anon', $url ); $xml = simplexml_load_string( $r['body'] );
    wf_check( $r['status'] === 200 && $xml && $xml->getName() === $type, 'Valid native XML ' . $type . ': ' . $url );
    wf_check( str_contains( $r['headers']['content-type'] ?? '', 'xml' ) && str_contains( $r['headers']['x-robots-tag'] ?? '', 'noindex' ), 'Local sitemap has XML type and noindex: ' . $url ); return $xml;
}
try {
    $expected = array(); foreach ( array( 'uk', 'en' ) as $lang ) { $expected[ offside_seo_home( $lang ) ] = 'home'; $expected[ offside_seo_archive( $lang ) ] = 'archive'; }
    foreach ( get_posts( array( 'post_type' => array( 'page', 'investigation' ), 'post_status' => 'publish', 'numberposts' => -1, 'suppress_filters' => true, 'has_password' => false ) ) as $p ) { if ( offside_seo_public( $p->ID ) ) { $expected[ get_permalink( $p->ID ) ] = $p->post_type . ':' . $p->ID; } }
    foreach ( get_terms( array( 'taxonomy' => 'investigation_topic', 'hide_empty' => false, 'lang' => '' ) ) as $term ) { if ( offside_seo_term_public( $term->term_id ) ) { $expected[ get_term_link( $term ) ] = 'topic:' . $term->term_id; } }
    $index = seo_xml( home_url( '/wp-sitemap.xml' ), 'sitemapindex' ); $seen = array(); $maps = array();
    foreach ( $index->sitemap as $entry ) {
        $url = (string) $entry->loc; $maps[] = $url;
        wf_check( wp_parse_url( $url, PHP_URL_HOST ) === wp_parse_url( get_option( 'home' ), PHP_URL_HOST ) && ! preg_match( '/(users|attachment|offside_change|investigation-changes)/', $url ), 'Index advertises only permitted same-origin providers: ' . $url );
        $child = seo_xml( $url, 'urlset' );
        foreach ( $child->url as $record ) {
            $loc = (string) $record->loc;
            wf_check( isset( $expected[ $loc ] ) && ! isset( $seen[ $loc ] ) && ! str_contains( $loc, '?' ) && ! str_contains( $loc, '/uploads/' ), 'Unique canonical public URL, no private/media/Preview/filter route: ' . $loc ); $seen[ $loc ] = true;
        }
    }
    foreach ( $expected as $url => $object ) { wf_check( isset( $seen[ $url ] ), 'Public CMS object present: ' . $object ); }
    wf_check( count( $seen ) === count( $expected ), 'Sitemap set exactly matches permitted public CMS objects and language landings' );
    $r = wf_http( 'anon', '/robots.txt' ); wf_check( $r['status'] === 200 && trim( $r['body'] ) === "User-agent: *\nDisallow: /" && ! str_contains( $r['body'], 'Sitemap:' ), 'Local robots blocks all and does not advertise sitemap' );
    foreach ( array( '/wp-sitemap-posts-attachment-1.xml', '/wp-sitemap-users-1.xml', '/wp-sitemap-posts-offside_change-1.xml' ) as $url ) { $r = wf_http( 'anon', $url ); wf_check( $r['status'] === 404 && ! str_contains( $r['body'], '<urlset' ), 'Excluded provider cannot be requested directly: ' . $url ); }
    // Polylang uses a single root index with both language child sitemaps.
    $alias = wf_http( 'anon', '/en/wp-sitemap.xml' ); wf_check( $alias['status'] === 404 && ! str_contains( $alias['body'], '<sitemapindex' ), 'No parallel language index; the root index advertises both languages' );
    $report['sitemaps'] = $maps; $report['urls'] = count( $seen ); $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
file_put_contents( $local . '/seo-sitemap-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); echo 'SEO sitemap checks: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n"; exit( $report['status'] === 'passed' ? 0 : 1 );
