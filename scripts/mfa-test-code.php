<?php
/** Synthetic client helper, not a server MFA provider. Never prints codes. */
if(PHP_SAPI!=='cli'){exit(1);}define('WP_ADMIN',true);require __DIR__.'/load-local-wordpress.php';
$path=dirname(__DIR__).'/.local/mfa/fixtures.json';$all=json_decode(file_get_contents($path),true);$name=$argv[1]??'browser';
if(!isset($all[$name])||!get_user_meta($all[$name]['id'],'offside_mfa_fixture',true)||empty($all[$name]['seed'])){throw new RuntimeException('A marked synthetic fixture with its seed is required.');}
file_put_contents(dirname($path).'/current-code.txt',WP2FA\Authenticator\Authentication::calc_totp($all[$name]['seed']));
echo 'Synthetic client code prepared in private storage; not printed.'."\n";
