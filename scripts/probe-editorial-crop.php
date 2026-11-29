<?php
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true ); require __DIR__ . '/verify-editorial.php';
$ui = json_decode( file_get_contents( $local . '/editorial-ui-fixtures.json' ), true ); $media = $ui['media'];
$page = wf_http( 'journalist', '/wp-admin/post.php?post=' . $media . '&action=edit' );
preg_match( '/imageEdit\.open\(\s*' . $media . ',\s*["\x27]([a-f0-9]+)["\x27]/', $page['body'], $nonce );
if ( empty( $nonce[1] ) ) { throw new RuntimeException( 'Native image editor nonce missing.' ); }
$start = wf_http( 'journalist', '/wp-admin/admin-ajax.php', 'POST', array( 'action' => 'image-editor', 'postid' => $media, 'do' => 'open', '_ajax_nonce' => $nonce[1] ), true );
$image = wf_http( 'journalist', '/wp-admin/admin-ajax.php?action=imgedit-preview&postid=' . $media . '&_ajax_nonce=' . $nonce[1] );
echo wp_json_encode( array( 'attachment' => $media, 'editor_status' => $start['status'], 'editor_success' => $start['json']['success'] ?? false, 'image_status' => $image['status'], 'image_mime' => $image['headers']['content-type'] ?? '', 'image_bytes' => strlen( $image['body'] ), 'valid_image' => (bool) @getimagesizefromstring( $image['body'] ) ), JSON_PRETTY_PRINT ) . "\n";
