<?php
defined( 'ABSPATH' ) || exit;
/** Immutable source -> verified publication copy. Source bytes/URLs/snapshots are never migrated in place. */
function offside_clean_types() { return array( 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'pdf' => 'application/pdf' ); }
add_filter( 'upload_mimes', 'offside_clean_types', 1000 );
function offside_clean_error( $detail = '' ) { return new WP_Error( 'offside_media_clean', 'Offside: файл не пройшов контроль типу/метаданих. Дозволені статичні JPEG, PNG, WebP та звичайний PDF. ' . $detail, array( 'status' => 422 ) ); }
function offside_clean_root() {
    $root = offside_media_root(); if ( ! $root ) { return false; } $path = $root . '/.offside-clean-v1';
    if ( is_dir( $path ) ) { $real = realpath( $path ); return $real && offside_media_within( $real, $root ) ? wp_normalize_path( $real ) : false; } return $path;
}
function offside_clean_paths( $file, $name = '' ) {
    $ext = strtolower( pathinfo( $name ?: $file, PATHINFO_EXTENSION ) );
    $mimes = array( 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'pdf' => 'application/pdf' );
    if ( ! is_file( $file ) || ! isset( $mimes[ $ext ] ) || filesize( $file ) > 32 * 1024 * 1024 || ( new finfo( FILEINFO_MIME_TYPE ) )->file( $file ) !== $mimes[ $ext ] ) { return offside_clean_error( 'Розширення має відповідати фактичному формату; ліміт 32 MiB.' ); }
    $root = offside_clean_root(); if ( ! $root ) { return offside_clean_error( 'Потрібне приватне сховище.' ); }
    $hash = hash_file( 'sha256', $file ); $stem = $root . '/' . $hash . '.' . $ext;
    return array( 'source_sha256' => $hash, 'output' => $stem, 'receipt' => $stem . '.json', 'extension' => '.' . $ext, 'mime' => $mimes[ $ext ] );
}
function offside_clean_cached( $file, $name = '' ) {
    $p = offside_clean_paths( $file, $name ); if ( is_wp_error( $p ) ) { return $p; }
    $receipt = is_file( $p['receipt'] ) ? json_decode( file_get_contents( $p['receipt'] ), true ) : null;
    if ( ! $receipt || ( $receipt['version'] ?? '' ) !== '1' || ( $receipt['source_sha256'] ?? '' ) !== $p['source_sha256'] || ! is_file( $p['output'] ) || ! offside_media_within( realpath( $p['output'] ), offside_clean_root() ) || ( $receipt['sha256'] ?? '' ) !== hash_file( 'sha256', $p['output'] ) ) { return offside_clean_error( 'Немає перевіреної публічної копії. Потрібна повторна обробка.' ); }
    return array_merge( $p, $receipt );
}
function offside_clean_prepare( $file, $name = '' ) {
    $cached = offside_clean_cached( $file, $name ); if ( ! is_wp_error( $cached ) ) { return $cached; }
    $p = offside_clean_paths( $file, $name ); if ( is_wp_error( $p ) ) { return $p; }
    if ( ! defined( 'OFFSIDE_MEDIA_PYTHON' ) || ! is_file( OFFSIDE_MEDIA_PYTHON ) || ! function_exists( 'proc_open' ) ) { return offside_clean_error( 'Адміністратор має налаштувати OFFSIDE_MEDIA_PYTHON і залежності очищення.' ); }
    if ( ! wp_mkdir_p( offside_clean_root() ) ) { return offside_clean_error( 'Не вдалося створити приватний каталог обробки.' ); }
    $tmp = $p['output'] . '.' . bin2hex( random_bytes( 8 ) ) . '.tmp'; $out = $tmp . '.stdout'; $err = $tmp . '.stderr';
    $pipes = array();
    $process = proc_open( array( OFFSIDE_MEDIA_PYTHON, dirname( __DIR__ ) . '/tools/media-clean.py', $file, $tmp, $p['extension'] ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'file', $out, 'w' ), 2 => array( 'file', $err, 'w' ) ), $pipes, null, null, array( 'bypass_shell' => true ) );
    if ( ! is_resource( $process ) ) { return offside_clean_error( 'Не вдалося запустити обробку.' ); }
    fclose( $pipes[0] ); $deadline = microtime( true ) + 45; $timed_out = false;
    do { $status = proc_get_status( $process ); if ( ! $status['running'] ) { break; } if ( microtime( true ) > $deadline ) { proc_terminate( $process ); $timed_out = true; break; } usleep( 20000 ); } while ( true );
    proc_close( $process ); $result = is_file( $out ) && filesize( $out ) < 16000 ? json_decode( file_get_contents( $out ), true ) : null;
    foreach ( array( $out, $err ) as $scratch ) { if ( is_file( $scratch ) ) { unlink( $scratch ); } }
    if ( $timed_out || empty( $result['ok'] ) || ! is_file( $tmp ) || ( $result['source_sha256'] ?? '' ) !== hash_file( 'sha256', $file ) || ( $result['sha256'] ?? '' ) !== hash_file( 'sha256', $tmp ) ) { if ( is_file( $tmp ) ) { unlink( $tmp ); } return offside_clean_error( $timed_out ? 'Перевищено час обробки.' : sanitize_text_field( $result['error'] ?? 'Збій декодера.' ) ); }
    if ( ! rename( $tmp, $p['output'] ) ) { unlink( $tmp ); return offside_clean_error( 'Не вдалося зберегти очищену копію.' ); }
    $json = $p['receipt'] . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp'; file_put_contents( $json, wp_json_encode( $result ), LOCK_EX );
    if ( ! rename( $json, $p['receipt'] ) ) { unlink( $json ); return offside_clean_error( 'Не вдалося підтвердити результат обробки.' ); }
    return offside_clean_cached( $file, $name );
}
// Normalize orientation/colour before WordPress reads image dimensions or makes sizes.
foreach ( array( 'wp_handle_upload_prefilter', 'wp_handle_sideload_prefilter' ) as $hook ) {
    add_filter( $hook, function ( $upload ) {
        if ( ! empty( $upload['error'] ) ) { return $upload; }
        $result = offside_clean_prepare( $upload['tmp_name'], $upload['name'] );
        if ( is_wp_error( $result ) || ! copy( $result['output'], $upload['tmp_name'] ) ) { $upload['error'] = is_wp_error( $result ) ? $result->get_error_message() : offside_clean_error()->get_error_message(); }
        return $upload;
    }, 1000 );
}
// wp_upload_bits/XML-RPC does not call the upload/sideload prefilters.
// Its filter is error-only: validate/cache a clean publication copy before raw bits are stored.
add_filter( 'wp_upload_bits', function ( $bits ) {
    if ( ! is_array( $bits ) ) { return $bits; }
    if ( ! is_string( $bits['bits'] ?? null ) || strlen( $bits['bits'] ) > 32 * 1024 * 1024 || ! offside_clean_root() || ! wp_mkdir_p( offside_clean_root() ) ) { return offside_clean_error()->get_error_message(); }
    $tmp = tempnam( offside_clean_root(), 'bits-' ); if ( ! $tmp ) { return offside_clean_error()->get_error_message(); }
    try { file_put_contents( $tmp, $bits['bits'] ); $r = offside_clean_prepare( $tmp, $bits['name'] ?? '' ); return is_wp_error( $r ) ? $r->get_error_message() : $bits; } finally { if ( is_file( $tmp ) ) { unlink( $tmp ); } }
}, 1000 );
add_filter( 'wp_read_image_metadata', function ( $metadata ) {
    // Preserve the native schema (REST reads title/caption/alt unconditionally), not source values.
    return array( 'aperture' => 0, 'credit' => '', 'camera' => '', 'caption' => '', 'created_timestamp' => 0, 'copyright' => '', 'focal_length' => 0, 'iso' => 0, 'shutter_speed' => 0, 'title' => '', 'orientation' => (int) ( $metadata['orientation'] ?? 1 ), 'keywords' => array(), 'alt' => '' );
}, 1000 );
add_filter( 'wp_get_attachment_metadata', function ( $metadata ) { if ( is_array( $metadata ) ) { unset( $metadata['image_meta'] ); } return $metadata; }, 1000 );
function offside_clean_attachment( $id ) {
    $root = offside_media_root();
    foreach ( offside_media_paths( $id ) as $relative ) {
        $real = $root ? realpath( $root . '/' . $relative ) : false;
        if ( ! $real || ! offside_media_within( $real, $root ) ) { return offside_clean_error( 'Відсутній original/derivative.' ); }
        $r = offside_clean_prepare( $real ); if ( is_wp_error( $r ) ) { return $r; }
    }
    return null;
}
// New uploads, scaled originals, generated sizes and native crop/backup sizes.
add_action( 'added_post_meta', 'offside_clean_metadata_changed', 1100, 3 );
add_action( 'updated_post_meta', 'offside_clean_metadata_changed', 1100, 3 );
function offside_clean_metadata_changed( $mid, $id, $key ) {
    if ( get_post_type( $id ) !== 'attachment' || ! in_array( $key, array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ), true ) ) { return; }
    $result = offside_clean_attachment( $id );
    update_post_meta( $id, '_offside_clean_error', is_wp_error( $result ) ? $result->get_error_message() : '' );
}
function offside_clean_material( $id ) {
    $ids = get_post_type( $id ) === 'page' ? offside_page_media_ids( $id ) : offside_wf_media_ids( $id );
    foreach ( $ids as $attachment ) { $r = offside_clean_attachment( $attachment ); if ( is_wp_error( $r ) ) { return $r; } }
    return null;
}
// REST writes must fail before a native Page publication/update can release anything.
add_filter( 'rest_pre_insert_page', function ( $prepared, $request ) {
    $id = (int) $request['id']; $status = $prepared->post_status ?? ( $id ? get_post_status( $id ) : 'draft' );
    if ( $status !== 'publish' ) { return $prepared; }
    $ids = array( absint( $request['featured_media'] ?? 0 ), absint( $request['meta']['_offside_seo_image'] ?? 0 ) );
    $content = $prepared->post_content ?? ( $id ? get_post_field( 'post_content', $id ) : '' );
    $error = offside_gallery_validate( $content, $id, get_current_user_id() );
    if ( $error ) { return $error; }
    $ids = array_merge( $ids, offside_gallery_content_ids( $content, $id ), offside_media_explicit_ids( $content ) );
    preg_match_all( '~https?://[^\s<>"\x27]+~u', $prepared->post_content ?? '', $urls ); foreach ( $urls[0] as $url ) { $ids = array_merge( $ids, offside_media_url_ids( html_entity_decode( $url ) ) ); }
    if ( $id && ! $request->has_param( 'content' ) ) { $ids = array_merge( $ids, offside_page_media_ids( $id ) ); }
    if ( $id && ! $request->has_param( 'featured_media' ) ) { $ids[] = get_post_thumbnail_id( $id ); }
    if ( $id && ! isset( $request['meta']['_offside_seo_image'] ) ) { $ids[] = get_post_meta( $id, '_offside_seo_image', true ); }
    foreach ( array_unique( array_filter( $ids ) ) as $attachment ) { $r = offside_clean_attachment( $attachment ); if ( is_wp_error( $r ) ) { return $r; } }
    return $prepared;
}, 30, 2 );
add_filter( 'rest_prepare_attachment', function ( $response ) {
    $data = $response->get_data();
    // WordPress returns an empty object when the attachment has no metadata.
    if ( is_array( $data['media_details'] ?? null ) && isset( $data['media_details']['image_meta'] ) ) {
        $data['media_details']['image_meta'] = new stdClass();
        $response->set_data( $data );
    }
    return $response;
}, 1000 );
add_action( 'admin_notices', function () {
    if ( ! current_user_can( 'upload_files' ) ) { return; }
    echo '<div class="notice notice-info"><p>Offside media: статичні JPEG/PNG/WebP та звичайні PDF, до 32 MiB / 24 MP. Файли й похідні видаються тільки після перевіреного очищення. Спеціальні PDF та анімація потребують окремого експорту; підписи й alt редагуються як раніше.</p></div>';
    if ( ! defined( 'OFFSIDE_MEDIA_PYTHON' ) || ! is_file( OFFSIDE_MEDIA_PYTHON ) ) { echo '<div class="notice notice-error"><p>Offside: нові завантаження тимчасово недоступні. Зверніться до адміністратора.</p></div>'; }

    $screen = get_current_screen();
    global $post;
    if ( ! $screen || $screen->base !== 'post' || $screen->post_type !== 'attachment'
        || ! $post instanceof WP_Post || $post->post_type !== 'attachment' || $post->post_status === 'trash'
        || ! current_user_can( 'edit_post', $post->ID ) ) {
        return;
    }

    // The stored diagnostic is internal. This edit screen only needs a recovery action.
    $error = get_post_meta( $post->ID, '_offside_clean_error', true );
    if ( is_string( $error ) && $error !== '' ) {
        echo '<div class="notice notice-error offside-media-clean-notice"><p>Offside: це вкладення не пройшло перевірку медіа. Підготуйте підтримувану копію та завантажте її окремо або зверніться до адміністратора.</p></div>';
    }
} );
