<?php
/** Explicit MFA adapter for selected fresh-fixture regression suites only. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
$suites = array(
    'seo' => 'verify-seo.php',
    'pages' => 'verify-page-media.php',
    'routes' => 'verify-seo-routes.php',
    'sitemap' => 'verify-seo-sitemap.php',
    'cleaning' => 'verify-media-cleaning.php',
    'cleaning-failures' => 'verify-media-clean-failures.php',
    'crop' => 'verify-editorial-crop.php',
);
$suite = $argv[1] ?? '';
if ( ! isset( $suites[ $suite ] ) ) { throw new RuntimeException( 'Choose ' . implode( ', ', array_keys( $suites ) ) . '; historical fixtures are not enrolled automatically.' ); }
define( 'OFFSIDE_EDITORIAL_MFA', true );
require __DIR__ . '/' . $suites[ $suite ];
