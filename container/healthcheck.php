<?php
require __DIR__ . '/context.php';
$origin = offside_container_origin();
if ( ! is_file( dirname( __DIR__ ) . '/.local/demo-installed.json' ) ) { exit( 1 ); }
$context = stream_context_create( array( 'http' => array( 'timeout' => 3, 'follow_location' => 0 ) ) );
$body = @file_get_contents( $origin . '/wp-login.php', false, $context );
exit( $body !== false && str_contains( $http_response_header[0] ?? '', ' 200 ' ) && str_contains( $body, 'wp-submit' ) ? 0 : 1 );
