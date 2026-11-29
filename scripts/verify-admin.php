<?php
/** Real HTTP login, with cookies kept only in process memory. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
$c = json_decode( file_get_contents( dirname( __DIR__ ) . '/.local/credentials.json' ), true, 512, JSON_THROW_ON_ERROR );
$base = 'http://127.0.0.1:8080';
$mfaEnabled=false;
$fixturePath=dirname(__DIR__).'/.local/mfa/fixtures.json';
$http = curl_init();
curl_setopt_array( $http, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEFILE => '', CURLOPT_USERAGENT => 'OffsideLocalVerification/1.0' ) );
if(is_file($fixturePath)){define('WP_ADMIN',true);require __DIR__.'/load-local-wordpress.php';if(get_option('offside_mfa_policy')){require __DIR__.'/mfa-test-lib.php';$all=json_decode(file_get_contents($fixturePath),true);offside_mfa_test_login($http,$all['admin']);$mfaEnabled=true;}}
if(!$mfaEnabled){curl_setopt( $http, CURLOPT_URL, $base . '/wp-login.php' );
curl_exec( $http );
curl_setopt_array( $http, array( CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query( array( 'log' => $c['admin_user'], 'pwd' => $c['admin_password'], 'wp-submit' => 'Log In', 'redirect_to' => $base . '/wp-admin/', 'testcookie' => '1' ) ) ) );
$dashboard = curl_exec( $http );
}else{curl_setopt_array($http,array(CURLOPT_HTTPGET=>true,CURLOPT_URL=>$base.'/wp-admin/'));$dashboard=curl_exec($http);}
if ( curl_getinfo( $http, CURLINFO_HTTP_CODE ) !== 200 || ! str_contains( $dashboard ?: '', 'id="wpadminbar"' ) || ! str_contains( $dashboard, 'Dashboard' ) ) { throw new RuntimeException( 'Authenticated Dashboard check failed.' ); }
echo "PASS: Administrator HTTP login reaches Dashboard (synthetic MFA fixture when policy is active)\n";
curl_setopt_array( $http, array( CURLOPT_HTTPGET => true, CURLOPT_URL => $base . '/wp-admin/post-new.php' ) );
$editor = curl_exec( $http );
if ( curl_getinfo( $http, CURLINFO_HTTP_CODE ) !== 200 || ! str_contains( $editor ?: '', 'wp-block-editor' ) || ! str_contains( $editor, 'wp-edit-post' ) ) { throw new RuntimeException( 'Gutenberg page check failed.' ); }
echo "PASS: Native Gutenberg editor page and assets load\n";
curl_close( $http );
