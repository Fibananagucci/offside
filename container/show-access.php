<?php
/** Explicit local operator command; never served by the HTTP document root. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
require __DIR__ . '/context.php';
$origin = offside_container_origin();
$local = dirname( __DIR__ ) . '/.local';
if ( ! is_file( $local . '/demo-installed.json' ) ) { throw new RuntimeException( 'Demo installation is incomplete.' ); }
$accounts = json_decode( file_get_contents( $local . '/demo-accounts.json' ), true, 512, JSON_THROW_ON_ERROR );
if ( count( $accounts ) !== 4 ) { throw new RuntimeException( 'Unexpected demo account inventory.' ); }
echo "Local demo access: " . $origin . "/wp-admin/\nThese are initial generated passwords; passwords changed in WordPress are not updated here.\n\n";
foreach ( $accounts as $role => $account ) { echo $role . "\t" . $account['login'] . "\t" . $account['password'] . PHP_EOL; }
echo "\nMFA initially optional. Account owners may configure their own authenticator. Keep this output private.\n";
