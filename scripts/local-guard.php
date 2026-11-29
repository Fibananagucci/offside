<?php
/** Local-only must-use plugin. Never deploy this file to hosting. */
defined( 'ABSPATH' ) || exit;
if ( wp_get_environment_type() !== 'local' ) { return; }
// Local development must never send mail to external recipients.
add_filter( 'pre_wp_mail', '__return_true' );
add_action( 'wp_head', function () { echo '<meta name="offside-local" content="development">' . "\n"; } );
add_action( 'send_headers', function () { header( 'X-Robots-Tag: noindex, nofollow, noarchive' ); } );
