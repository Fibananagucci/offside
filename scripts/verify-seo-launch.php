<?php
/** Read-only preflight. Optional first argument is the future WordPress directory. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'WP_ADMIN', true ); $_SERVER['REQUEST_URI'] = '/'; $_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['HTTP_HOST'] = 'localhost';
$path = isset( $argv[1] ) && ! str_starts_with( $argv[1], '--' ) ? rtrim( $argv[1], '/\\' ) : dirname( __DIR__ ) . '/.local/wordpress'; require $path . '/wp-load.php';
if ( ! function_exists( 'offside_seo_launch_ready' ) ) { fwrite( STDERR, "Offside SEO module required.\n" ); exit( 1 ); }
$ready = offside_seo_launch_ready();
echo 'Configured origin: ' . get_option( 'home' ) . "\nEnvironment: " . wp_get_environment_type() . "\nIndexing gate: " . ( $ready ? 'ready' : 'BLOCKED' ) . "\n";
if ( in_array( '--inspect', $argv, true ) ) { echo "Inspection only; configuration unchanged. This does not verify a future host or search-engine indexing.\n"; exit; }
if ( ! $ready ) { fwrite( STDERR, "Require production + real HTTPS domain + OFFSIDE_PUBLIC_LAUNCH=true + blog_public=1. Local/staging must stay blocked.\n" ); exit( 1 ); }
function launch_get( $url ) { $headers = array(); $c = curl_init( $url ); curl_setopt_array( $c, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 25, CURLOPT_HEADERFUNCTION => function ( $c, $line ) use ( &$headers ) { $p = explode( ':', $line, 2 ); if ( count( $p ) === 2 ) { $headers[ strtolower( trim( $p[0] ) ) ] = trim( $p[1] ); } return strlen( $line ); } ) ); $body = curl_exec( $c ); if ( $body === false ) { throw new RuntimeException( curl_error( $c ) ); } return array( 'status' => curl_getinfo( $c, CURLINFO_HTTP_CODE ), 'body' => $body, 'headers' => $headers ); }
try {
    foreach ( array( 'uk', 'en' ) as $lang ) {
        $url = offside_seo_home( $lang ); $r = launch_get( $url ); $dom = new DOMDocument(); @$dom->loadHTML( $r['body'] ); $x = new DOMXPath( $dom );
        if ( $r['status'] !== 200 || str_contains( $r['headers']['x-robots-tag'] ?? '', 'noindex' ) || str_contains( $x->evaluate( 'string(//meta[@name="robots"]/@content)' ), 'noindex' ) || $x->evaluate( 'string(//link[@rel="canonical"]/@href)' ) !== $url ) { throw new RuntimeException( 'Public HTML/header/canonical preflight failed: ' . $url ); }
    }
    $robots = launch_get( trailingslashit( get_option( 'home' ) ) . 'robots.txt' );
    if ( $robots['status'] !== 200 || preg_match( '/^Disallow:\s*\/\s*$/m', $robots['body'] ) || ! str_contains( $robots['body'], 'Sitemap:' ) ) { throw new RuntimeException( 'Public robots remains blocked or lacks sitemap.' ); }
    $xml = launch_get( trailingslashit( get_option( 'home' ) ) . 'wp-sitemap.xml' ); if ( $xml['status'] !== 200 || ! str_contains( $xml['body'], '<sitemapindex' ) ) { throw new RuntimeException( 'Public sitemap unavailable.' ); }
    echo "PASS: current-origin HTTP preflight. Repeat complete privacy/SEO staging acceptance; search-engine indexing is not verified.\n";
} catch ( Throwable $e ) { fwrite( STDERR, $e->getMessage() . "\n" ); exit( 1 ); }
