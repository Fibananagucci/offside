<?php
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'WP_ADMIN', true ); require __DIR__ . '/load-local-wordpress.php'; require_once ABSPATH . 'wp-admin/includes/image.php';
$local = dirname( __DIR__ ) . '/.local'; $path = $local . '/editorial-crop-fixture.json';
if ( is_file( $path ) ) { echo "Existing large synthetic Crop fixture preserved.\n"; return; }
$mfa = ( $argv[1] ?? '' ) === '--mfa';
if ( $mfa && ! isset( $offside_restore ) ) { throw new RuntimeException( 'Seed MFA Crop fixtures only in an isolated restore.' ); }
$account_file = $mfa ? '/mfa/fixtures.json' : '/editorial-accounts.json';
$accounts = json_decode( file_get_contents( $local . $account_file ), true, 512, JSON_THROW_ON_ERROR );
$journalist = (int) ( $accounts['journalist']['id'] ?? 0 );
if ( ! $journalist || ( $mfa && ! get_user_meta( $journalist, 'offside_mfa_fixture', true ) ) ) {
    throw new RuntimeException( 'Expected a marked synthetic MFA journalist.' );
}
wp_set_current_user( $journalist );
$post = wp_insert_post( array( 'post_type' => 'investigation', 'post_status' => 'draft', 'post_author' => get_current_user_id(), 'post_title' => 'UI QA LARGE PRIVATE CROP', 'meta_input' => array( '_offside_fixture' => 'editorial-crop-v1' ) ), true );
if ( is_wp_error( $post ) ) { throw new RuntimeException( $post->get_error_message() ); } pll_set_post_language( $post, 'uk' );
$uploads = wp_upload_dir(); wp_mkdir_p( $uploads['path'] ); $file = $uploads['path'] . '/ui-qa-large-crop-' . $post . '.png';
$image = imagecreatetruecolor( 2560, 1396 ); mt_srand( 433 );
for ( $y = 0; $y < 1396; $y++ ) { for ( $x = 0; $x < 2560; $x++ ) { imagesetpixel( $image, $x, $y, mt_rand( 0, 0xffffff ) ); } }
imagestring( $image, 5, 50, 50, 'SYNTHETIC LARGE CROP FIXTURE', 0 ); imagepng( $image, $file, 6 ); imagedestroy( $image );
$id = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => 'UI QA large synthetic crop', 'post_author' => get_current_user_id() ), $file, $post, true );
if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) ); pll_set_post_language( $id, 'uk' );
wp_update_post( array( 'ID' => $post, 'post_content' => '<!-- wp:image {"id":' . $id . ',"sizeSlug":"full"} --><figure class="wp-block-image size-full"><img src="' . esc_url( wp_get_attachment_url( $id ) ) . '" alt="Synthetic crop fixture" class="wp-image-' . $id . '"/><figcaption class="wp-element-caption">PRIVATE CROP TEST</figcaption></figure><!-- /wp:image -->' ) );
file_put_contents( $path, wp_json_encode( array( 'post' => $post, 'media' => $id ), JSON_PRETTY_PRINT ) ); echo "Separate large PNG fixture created; no existing image changed.\n";
