<?php
defined( 'ABSPATH' ) || exit;
/** Native crop can leave an old large size when the new full image is smaller.
 * Keep originals/backups on disk and authorized; never serve stale sizes as the new crop. */
function offside_media_edited_metadata( $data, $id ) {
    if ( ! is_array( $data ) || empty( $data['width'] ) || empty( $data['height'] ) || offside_wf_media_locked( $id ) ) { return $data; }
    $old = get_post_meta( $id, '_wp_attachment_metadata', true );
    $full_changed = ! empty( $old['file'] ) && ! empty( $data['file'] ) && $old['file'] !== $data['file'];
    $stem = pathinfo( $data['file'] ?? '', PATHINFO_FILENAME );
    foreach ( (array) ( $data['sizes'] ?? array() ) as $name => $size ) {
        $oversized = (int) ( $size['width'] ?? 0 ) > (int) $data['width'] || (int) ( $size['height'] ?? 0 ) > (int) $data['height'];
        $stale = $full_changed && isset( $old['sizes'][ $name ] ) && $old['sizes'][ $name ] === $size && ! str_starts_with( $size['file'] ?? '', $stem );
        if ( $oversized || $stale ) { unset( $data['sizes'][ $name ] ); }
    }
    return $data;
}
add_filter( 'wp_update_attachment_metadata', 'offside_media_edited_metadata', 30, 2 );
