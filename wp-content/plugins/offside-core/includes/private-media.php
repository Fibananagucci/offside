<?php
defined( 'ABSPATH' ) || exit;

/** Files live outside the document root; URLs remain stable across publication. */
function offside_media_within( $path, $root ) {
    $path = trailingslashit( wp_normalize_path( $path ) ); $root = trailingslashit( wp_normalize_path( $root ) );
    if ( DIRECTORY_SEPARATOR === '\\' ) { $path = strtolower( $path ); $root = strtolower( $root ); }
    return str_starts_with( $path, $root );
}
function offside_media_root() {
    $root = defined( 'OFFSIDE_MEDIA_ROOT' ) ? realpath( OFFSIDE_MEDIA_ROOT ) : false;
    $web = realpath( ! empty( $_SERVER['DOCUMENT_ROOT'] ) ? $_SERVER['DOCUMENT_ROOT'] : ABSPATH );
    if ( ! $root || ! $web || offside_media_within( $root, $web ) ) { return false; }
    return wp_normalize_path( $root );
}
add_filter( 'upload_dir', function ( $upload ) {
    $root = offside_media_root();
    if ( ! $root || parse_url( $upload['baseurl'], PHP_URL_PATH ) !== '/wp-content/uploads' ) { $upload['error'] = 'Offside: configure OFFSIDE_MEDIA_ROOT outside the document root and use the standard root-level uploads URL.'; return $upload; }
    $upload['basedir'] = $root; $upload['path'] = $root . $upload['subdir'];
    return $upload;
} );
function offside_media_relative( $path ) {
    $path = str_replace( '\\', '/', $path );
    if ( $path === '' || str_contains( $path, "\0" ) || preg_match( '~(^|/)(\.{1,2}|[^/]*:)(/|$)~', $path ) ) { return ''; }
    return ltrim( $path, '/' );
}
function offside_media_paths( $id ) {
    $paths = offside_media_current_attachment_paths( $id );
    if ( ! $paths ) { return array(); }
    $data = get_post_meta( $id, '_wp_attachment_metadata', true );
    if ( ! empty( $data['original_image'] ) ) { $paths[] = offside_media_sibling_path( $paths[0], $data['original_image'] ); }
    foreach ( (array) get_post_meta( $id, '_wp_attachment_backup_sizes', true ) as $size ) {
        if ( ! empty( $size['file'] ) ) { $paths[] = offside_media_sibling_path( $paths[0], $size['file'] ); }
    }
    return array_values( array_unique( array_filter( $paths ) ) );
}
function offside_media_catalog( $reset = false ) {
    global $wpdb;
    static $catalog = null;
    if ( $reset ) { $catalog = null; }
    if ( $catalog !== null ) { return $catalog; }
    $catalog = array();
    foreach ( $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type='attachment' AND post_status<>'trash'" ) as $id ) {
        foreach ( offside_media_paths( $id ) as $path ) { $catalog[ $path ][] = (int) $id; }
    }
    return $catalog;
}
foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
    add_action( $hook, function ( $mid, $id, $key ) { if ( in_array( $key, array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ), true ) ) { offside_media_catalog( true ); } }, 100, 3 );
}
function offside_media_url_ids( $url ) {
    $relative = offside_media_url_relative( $url );
    return offside_media_catalog()[ $relative ] ?? array();
}
function offside_media_validate_live_links( $html, $selected ) {
    $catalog = offside_media_catalog();
    foreach ( offside_media_link_paths( $html ) as $path ) {
        if ( offside_media_file_public( wp_upload_dir()['basedir'] . '/' . $path ) ) { continue; }
        $history = false;
        $current = false;
        foreach ( $catalog[ $path ] ?? array() as $id ) {
            if ( in_array( $path, offside_media_current_attachment_paths( $id ), true ) ) {
                $current = $current || in_array( $id, $selected, true );
            } else { $history = true; }
        }
        if ( $history && ! $current ) { return offside_wf_error( 'Replace links to prior image edits with the current image before publishing.', 409 ); }
    }
    return null;
}
function offside_media_grants( $reset = false ) {
    global $wpdb;
    static $locks = null;
    if ( $reset ) { $locks = null; }
    // Read committed grants, bypassing a persistent option cache during publication.
    if ( $locks === null ) { $locks = maybe_unserialize( $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name='offside_wf_media_locks'" ) ) ?: array(); }
    return $locks;
}
add_action( 'updated_option', function ( $name ) { if ( $name === 'offside_wf_media_locks' ) { offside_media_grants( true ); } } );
function offside_media_public( $id ) {
    $locks = offside_media_grants();
    // Metadata belongs to this record. A public file must not expose a new
    // private translation/alias caption; file delivery checks all matching IDs.
    return ! empty( $locks['ids'][ $id ] );
}
/** File grants never imply permission to read another attachment record. */
function offside_media_file_public( $path ) {
    return ! empty( offside_media_grants()['files'][ wp_normalize_path( $path ) ] );
}
function offside_media_url_public( $url ) {
    $relative = offside_media_url_relative( $url );
    return $relative && offside_media_file_public( wp_upload_dir()['basedir'] . '/' . $relative );
}
/** Resolve a URL to one selected record, never all aliases of its bytes. */
function offside_media_select_urls( $content, $ids, $parent ) {
    $ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
    preg_match_all( '~https?://[^\s<>"\x27]+~u', $content, $urls );
    foreach ( $urls[0] as $url ) {
        $url = html_entity_decode( $url ); $matches = offside_media_url_ids( $url );
        if ( array_intersect( $ids, $matches ) || offside_media_url_public( $url ) ) { continue; }
        $own = array_values( array_filter( $matches, function ( $id ) use ( $parent ) { return $parent && (int) wp_get_post_parent_id( $id ) === (int) $parent; } ) );
        $selected = count( $own ) === 1 ? $own : $matches;
        if ( count( $selected ) === 1 ) { $ids[] = (int) reset( $selected ); }
        // Ambiguous private links need an explicit Gutenberg attachment ID.
    }
    return array_values( array_unique( $ids ) );
}
function offside_media_can_read( $id, $user_id = 0 ) {
    return get_post_type( $id ) === 'attachment' && ( offside_media_public( $id ) || offside_media_can_read_private( $id, $user_id ) );
}
function offside_media_can_read_description( $id ) {
    $user_id = get_current_user_id();
    // Anyone with draft access may reuse a released image. That association cannot grant its description.
    return $user_id && offside_mfa_access_allowed( $user_id ) && offside_media_can_read_private( $id, $user_id, ! offside_media_public( $id ) );
}
function offside_media_can_edit_locked_description( $id ) {
    return offside_wf_enabled() && offside_media_can_read_description( $id ) && current_user_can( 'upload_files' )
        && get_post_status( $id ) !== 'trash' && offside_wf_media_locked( $id );
}
function offside_media_store_description( $id, $description ) {
    global $wpdb;
    $saved = $wpdb->update( $wpdb->posts, array( 'post_content' => wp_kses_post( $description ) ),
        array( 'ID' => $id, 'post_type' => 'attachment' ), array( '%s' ), array( '%d', '%s' ) );
    if ( $saved === false ) { return false; }
    clean_post_cache( $id );
    return true;
}
function offside_media_can_read_private( $id, $user_id = 0, $include_bindings = true ) {
    if ( get_post_type( $id ) !== 'attachment' ) { return false; }
    $user_id = $user_id ?: get_current_user_id(); $user = get_userdata( $user_id );
    if ( ! $user ) { return false; }
    if ( ! empty( $user->allcaps['manage_options'] ) ) { return true; }
    $bindings = $include_bindings ? (array) get_post_meta( $id, '_offside_media_bindings', true ) : array();
    $parents = array_filter( array_unique( array_merge( $bindings, array( (int) wp_get_post_parent_id( $id ) ) ) ) );
    foreach ( $parents as $parent ) {
        if ( offside_wf_type( $parent ) && offside_wf_can_work( $parent, $user_id ) ) { return true; }
        if ( get_post_type( $parent ) === 'page' && user_can( $user_id, 'edit_post', $parent ) ) { return true; }
    }
    return ! $parents && ( ( (int) get_post_field( 'post_author', $id ) === $user_id && ! empty( $user->allcaps['edit_investigations'] ) ) || ! empty( $user->allcaps['edit_others_investigations'] ) );
}
function offside_media_bind( $post_id ) {
    if ( get_post_type( $post_id ) !== 'page' && ( ! offside_wf_enabled() || ! offside_wf_type( $post_id ) ) ) { return; }
    $gallery_ids = offside_gallery_content_ids( get_post_field( 'post_content', $post_id ), $post_id );
    foreach ( get_post_type( $post_id ) === 'page' ? offside_page_media_ids( $post_id ) : offside_wf_media_ids( $post_id ) as $id ) {
        if ( in_array( $id, $gallery_ids, true ) && ! offside_media_can_read( $id ) ) { continue; }
        $bindings = array_map( 'intval', (array) get_post_meta( $id, '_offside_media_bindings', true ) );
        if ( ! in_array( (int) $post_id, $bindings, true ) ) { $bindings[] = (int) $post_id; offside_wf_internal( function () use ( $id, $bindings ) { update_post_meta( $id, '_offside_media_bindings', $bindings ); } ); }
    }
}
add_action( 'save_post', 'offside_media_bind', 1000 );
add_action( 'updated_post_meta', function ( $mid, $id, $key ) { if ( $key === '_thumbnail_id' ) { offside_media_bind( $id ); } }, 100, 3 );
add_action( 'added_post_meta', function ( $mid, $id, $key ) { if ( $key === '_thumbnail_id' ) { offside_media_bind( $id ); } }, 100, 3 );
function offside_media_validate_ids( $ids ) {
    foreach ( array_filter( $ids ) as $id ) { if ( ! offside_media_can_read( $id ) ) { return offside_wf_error( 'This private attachment belongs to an inaccessible material.' ); } }
    return null;
}
add_filter( 'wp_insert_post_data', function ( $data, $postarr ) {
    if ( offside_wf_trusted() || ! in_array( $data['post_type'], array( 'investigation', 'offside_change', 'page' ), true ) || ( $data['post_type'] !== 'page' && ! offside_wf_enabled() ) ) { return $data; }
    $content = wp_unslash( $data['post_content'] );
    $material = (int) ( $postarr['ID'] ?? 0 );
    $error = offside_gallery_validate( $content, $material, get_current_user_id() );
    if ( $error ) { offside_wf_deny( $error->get_error_message() ); }
    $ids = array_merge( offside_media_explicit_ids( $content ), offside_gallery_content_ids( $content, $material ) );
    $ids = offside_media_select_urls( $content, $ids, $material );
    $error = offside_media_validate_ids( $ids ); if ( $error ) { offside_wf_deny( $error->get_error_message() ); }
    if ( $data['post_type'] === 'page' && $data['post_status'] === 'publish' && empty( $data['post_password'] ) ) {
        $error = offside_media_validate_live_links( $content, $ids );
        if ( $error ) { offside_wf_deny( $error->get_error_message() ); }
    }
    preg_match_all( '~https?://[^\s<>"\x27]+~u', $content, $urls );
    foreach ( $urls[0] as $url ) {
        $url = html_entity_decode( $url ); $matches = offside_media_url_ids( $url );
        if ( $matches && ! array_intersect( $ids, $matches ) && ! offside_media_url_public( $url ) ) { offside_wf_deny( 'Ambiguous private media URL. Select the attachment in a Gutenberg block.' ); }
    }
    return $data;
}, 40, 2 );
foreach ( array( 'add_post_metadata', 'update_post_metadata', 'delete_post_metadata' ) as $hook ) {
    add_filter( $hook, function ( $check, $id, $key, $value = null ) {
        if ( offside_wf_trusted() ) { return $check; }
        if ( $key === '_offside_media_bindings' ) { return false; }
        if ( ( offside_wf_type( $id ) || get_post_type( $id ) === 'page' ) && in_array( $key, array( '_thumbnail_id', '_offside_seo_image' ), true ) && $value && ( ! offside_media_can_read( (int) $value ) || ( $key === '_offside_seo_image' && ! wp_attachment_is_image( (int) $value ) ) ) ) { offside_wf_deny( 'Private or invalid featured/social media is not available to this user.' ); }
        return $check;
    }, 30, 4 );
}
add_filter( 'map_meta_cap', function ( $caps, $cap, $user, $args ) {
    if ( ! empty( $args[0] ) && is_numeric( $args[0] ) && get_post_type( $args[0] ) === 'attachment' && ! offside_wf_trusted() ) {
        if ( $cap === 'read_post' ) { return array( offside_media_can_read( (int) $args[0], $user ) ? 'read' : 'do_not_allow' ); }
        if ( in_array( $cap, array( 'edit_post', 'delete_post' ), true ) && ! offside_media_can_read( (int) $args[0], $user ) ) { return array( 'do_not_allow' ); }
    }
    return $caps;
}, 50, 4 );
function offside_media_query( $args ) {
    global $wpdb;
    $ids = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type='attachment' AND post_status<>'trash'" ) );
    $allowed = array_values( array_filter( $ids, 'offside_media_can_read' ) );
    $args['post__in'] = ! empty( $args['post__in'] ) ? array_values( array_intersect( $args['post__in'], $allowed ) ) : $allowed;
    if ( ! $args['post__in'] ) { $args['post__in'] = array( 0 ); }
    return $args;
}
add_filter( 'rest_attachment_query', 'offside_media_query', 100 );
add_filter( 'wp_prepare_attachment_for_js', function ( $data, $post ) {
    if ( ! offside_media_can_read( $post->ID ) ) { return false; }
    if ( ! offside_media_can_read_private( $post->ID, 0, false ) ) { unset( $data['originalImageURL'], $data['originalImageName'] ); }
    if ( ! is_admin() || ! offside_media_can_read_description( $post->ID ) ) { unset( $data['description'] ); }
    elseif ( offside_media_can_edit_locked_description( $post->ID ) ) {
        $data['offsideDescriptionOnly'] = true;
        $data['nonces']['update'] = wp_create_nonce( 'offside_attachment_description_' . $post->ID );
    }
    return $data;
}, 100, 2 );
add_filter( 'rest_prepare_attachment', function ( $response, $post, $request ) {
    $data = $response->get_data();
    if ( is_array( $data['media_details'] ?? null ) && ! offside_media_can_read_private( $post->ID, 0, false ) ) {
        unset( $data['media_details']['original_image'] );
    }
    if ( $request['context'] !== 'edit' || ! offside_media_can_read_description( $post->ID ) ) {
        unset( $data['description'] );
    } elseif ( isset( $data['description'] ) ) {
        $data['description']['rendered'] = wpautop( wp_kses_post( $post->post_content ) );
    }
    $response->set_data( $data );
    return $response;
}, 1010, 3 );
// Public attachment pages, feeds and embeds use the native description as post content.
add_filter( 'the_content', function ( $content ) {
    $post = get_post();
    return $post && $post->post_type === 'attachment' ? '' : $content;
}, 0 );
// WordPress derives an excerpt from the description when Caption is empty.
add_filter( 'get_the_excerpt', function ( $excerpt, $post ) {
    return $post->post_type === 'attachment' && trim( $post->post_excerpt ) === '' ? '' : $excerpt;
}, 100, 2 );
add_filter( 'post_search_columns', function ( $columns, $search, $query ) {
    if ( ! in_array( 'attachment', (array) $query->get( 'post_type' ), true ) ) { return $columns; }
    // A match or result count must not expose the editor-only description.
    $public_columns = array( 'post_title', 'post_excerpt' );
    return array_intersect( $columns, $public_columns ) ?: $public_columns;
}, 100, 3 );

add_action( 'wp_enqueue_media', function () {
    if ( ! is_admin() ) { return; }
    $dependency = get_current_screen()?->id === 'upload' ? 'media-grid' : 'media-views';
    wp_enqueue_script( 'offside-attachment-description', plugins_url( '../assets/attachment-description.js', __FILE__ ), array( $dependency ), '1.0.0', true );
} );

// Use the native Media Library save request, with a separate nonce and no edit_post grant.
add_action( 'wp_ajax_save-attachment', function () {
    $id = isset( $_POST['id'] ) && is_scalar( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
    if ( ! $id || ! offside_wf_enabled() || get_post_type( $id ) !== 'attachment' ) { return; }
    $changes = $_POST['changes'] ?? null;
    $description_only = is_array( $changes ) && array_keys( $changes ) === array( 'description' ) && is_string( $changes['description'] );
    $locked = offside_wf_media_locked( $id );
    if ( ! $locked && ! $description_only ) { return; }
    offside_private_headers();
    $action = ( $locked ? 'offside_attachment_description_' : 'update-post_' ) . $id;
    if ( ! $description_only || ! check_ajax_referer( $action, 'nonce', false ) ) { wp_send_json_error( null, 403 ); }

    offside_wf_lock();
    clean_post_cache( $id );
    offside_media_grants( true );
    $allowed = $locked ? offside_media_can_edit_locked_description( $id ) : offside_media_can_read_description( $id ) && current_user_can( 'edit_post', $id );
    if ( ! $allowed || offside_wf_media_locked( $id ) !== $locked ) { wp_send_json_error( null, 403 ); }
    // A private description does not advance the public timestamp or change a snapshot.
    if ( ! offside_media_store_description( $id, wp_unslash( $changes['description'] ) ) ) { wp_send_json_error( null, 500 ); }
    wp_send_json_success();
}, 0 );

// Native REST permission checks run before dispatch. Keep a description-only edit
// of an unlocked attachment separate from changes to its public payload.
add_filter( 'rest_dispatch_request', function ( $result, $request, $route, $handler ) {
    $callback = $handler['callback'] ?? null;
    if ( $result !== null || ! offside_wf_enabled() || ! is_array( $callback ) || ! ( ( $callback[0] ?? null ) instanceof WP_REST_Attachments_Controller )
        || ( $callback[1] ?? null ) !== 'update_item' || ! preg_match( '~^/wp/v2/media/(\d+)$~i', $request->get_route(), $match ) ) { return $result; }
    $description = $request['description'];
    if ( is_array( $description ) ) { $description = $description['raw'] ?? null; }
    $fields = array_diff( array_keys( $request->get_params() ), array( 'description', 'id', 'context', 'rest_route', '_fields', '_locale', '_wpnonce' ) );
    if ( ! is_string( $description ) || $fields ) { return $result; }

    $id = (int) $match[1];
    offside_wf_lock();
    clean_post_cache( $id );
    offside_media_grants( true );
    if ( (int) $request['id'] !== $id || ! offside_media_can_read_description( $id ) || ! current_user_can( 'edit_post', $id ) || offside_wf_media_locked( $id ) ) {
        return offside_wf_error( 'Attachment description edit denied.' );
    }
    if ( ! offside_media_store_description( $id, $description ) ) { return offside_wf_error( 'Unable to save the attachment description.', 500 ); }
    return $callback[0]->prepare_item_for_response( get_post( $id ), $request );
}, 10, 4 );

foreach ( array( 'get-attachment', 'send-attachment-to-editor' ) as $action ) {
    add_action( 'wp_ajax_' . $action, function () use ( $action ) {
        $id = $action === 'get-attachment' ? absint( $_REQUEST['id'] ?? 0 ) : absint( $_POST['attachment']['id'] ?? 0 );
        if ( ! offside_media_can_read( $id ) ) { offside_private_headers(); wp_send_json_error( null, 403 ); }
    }, 0 );
}
add_action( 'xmlrpc_call', function ( $method, $args, $server ) {
    if ( ! in_array( $method, array( 'wp.getMediaItem', 'wp.getMediaLibrary' ), true ) ) { return; }
    offside_private_headers();
    if ( $method === 'wp.getMediaItem' && ! offside_media_can_read( absint( $args[3] ?? 0 ) ) ) { $server->error( new IXR_Error( 403, 'Not found.' ) ); }
}, 5, 3 );
add_action( 'pre_get_posts', function ( $query ) {
    // XML-RPC get_posts() suppresses SQL filters; a native query constraint still applies.
    if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST && $query->get( 'post_type' ) === 'attachment' ) {
        $args = offside_media_query( array( 'post__in' => (array) $query->get( 'post__in' ) ) ); $query->set( 'post__in', $args['post__in'] );
    }
}, 5 );
add_filter( 'rest_pre_dispatch', function ( $result, $server, $request ) {
    // Native attachment REST reads may inherit a public parent's status without
    // checking read_post on the attachment. A new upload is not yet released.
    if ( preg_match( '~^/wp/v2/media/(\d+)(?:/|$)~i', $request->get_route(), $match ) && ! offside_media_can_read( (int) $match[1] ) ) {
        return new WP_Error( 'offside_private_media', 'Not found.', array( 'status' => is_user_logged_in() ? 403 : 404 ) );
    }
    return $result;
}, 5, 3 );
add_filter( 'ajax_query_attachments_args', function ( $args ) {
    // WordPress's uploader-only default would hide files assigned by an Editor.
    if ( empty( $_REQUEST['query']['author'] ) ) { unset( $args['author'] ); }
    return offside_media_query( $args );
}, 100 );
add_filter( 'posts_where', function ( $where, $query ) {
    global $wpdb;
    if ( offside_wf_trusted() ) { return $where; }
    $hidden = array();
    foreach ( array_unique( array_merge( ...array_values( offside_media_catalog() ?: array( array() ) ) ) ) as $id ) { if ( ! offside_media_can_read( $id ) ) { $hidden[] = (int) $id; } }
    return $hidden ? $where . " AND ({$wpdb->posts}.post_type <> 'attachment' OR {$wpdb->posts}.ID NOT IN (" . implode( ',', $hidden ) . '))' : $where;
}, 100, 2 );
function offside_private_headers() {
    if ( ! defined( 'DONOTCACHEPAGE' ) ) { define( 'DONOTCACHEPAGE', true ); }
    nocache_headers();
    header( 'Cache-Control: private, no-store, no-cache, max-age=0, must-revalidate', true );
    header( 'Vary: Cookie, Authorization', true );
    header( 'X-Robots-Tag: noindex, nofollow', true );
    header( 'X-Content-Type-Options: nosniff', true );
}
add_action( 'parse_request', function () {
    $path = rawurldecode( parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) ?: '/' );
    if ( ! preg_match( '~^/wp-content/uploads(?:/|$)~i', str_replace( '\\', '/', $path ) ) ) { return; }
    offside_private_headers();
    $relative = offside_media_relative( substr( str_replace( '\\', '/', $path ), strlen( '/wp-content/uploads/' ) ) );
    $root = offside_media_root(); $file = $root && $relative ? realpath( $root . '/' . $relative ) : false;
    $ids = offside_media_catalog()[ $relative ] ?? array();
    $can_read = static function ( $id ) use ( $relative ) {
        return offside_media_can_read_private( $id, 0, in_array( $relative, offside_media_current_attachment_paths( $id ), true ) );
    };
    if ( ! $file || ! is_file( $file ) || ! offside_media_within( $file, $root ) || ! $ids || ( ! offside_media_file_public( $file ) && ! array_filter( $ids, $can_read ) ) ) { status_header( 404 ); header( 'Content-Type: text/plain; charset=utf-8' ); if ( $_SERVER['REQUEST_METHOD'] !== 'HEAD' ) { echo 'Not found.'; } exit; }
    if ( ! in_array( $_SERVER['REQUEST_METHOD'], array( 'GET', 'HEAD' ), true ) ) { status_header( 405 ); header( 'Allow: GET, HEAD' ); exit; }
    $clean = offside_clean_cached( $file );
    if ( is_wp_error( $clean ) ) { status_header( 404 ); header( 'Content-Type: text/plain; charset=utf-8' ); if ( $_SERVER['REQUEST_METHOD'] !== 'HEAD' ) { echo 'Not found.'; } exit; }
    $display_filename = basename( $file );
    $file = $clean['output']; // No raw source fallback, including HEAD/Range/authenticated reads.
    $mime = ( new finfo( FILEINFO_MIME_TYPE ) )->file( $file ) ?: 'application/octet-stream';
    $inline = preg_match( '~^image/(jpeg|png|gif|webp|avif)$~', $mime ) || $mime === 'application/pdf';
    header( 'Content-Type: ' . $mime ); header( 'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment' ) . '; filename="' . sanitize_file_name( $display_filename ) . '"' );
    header( "Content-Security-Policy: sandbox; default-src 'none'" ); header( 'Accept-Ranges: bytes' );
    $size = filesize( $file ); $start = 0; $end = $size - 1;
    if ( isset( $_SERVER['HTTP_RANGE'] ) ) {
        if ( ! preg_match( '/^bytes=(\d*)-(\d*)$/', $_SERVER['HTTP_RANGE'], $range ) || ( $range[1] === '' && $range[2] === '' ) ) { status_header( 416 ); header( 'Content-Range: bytes */' . $size ); exit; }
        if ( $range[1] === '' ) { $start = max( 0, $size - (int) $range[2] ); } else { $start = (int) $range[1]; if ( $range[2] !== '' ) { $end = min( $end, (int) $range[2] ); } }
        if ( $start > $end || $start >= $size ) { status_header( 416 ); header( 'Content-Range: bytes */' . $size ); exit; }
        status_header( 206 ); header( "Content-Range: bytes $start-$end/$size" );
    }
    header( 'Content-Length: ' . ( $end - $start + 1 ) );
    if ( $_SERVER['REQUEST_METHOD'] !== 'HEAD' ) { $stream = fopen( $file, 'rb' ); fseek( $stream, $start ); $remaining = $end - $start + 1; while ( $remaining > 0 && ! feof( $stream ) ) { $chunk = fread( $stream, min( 65536, $remaining ) ); echo $chunk; $remaining -= strlen( $chunk ); } fclose( $stream ); }
    exit;
}, 0 );
add_action( 'template_redirect', function () {
    $id = get_queried_object_id();
    if ( is_singular( 'attachment' ) && offside_oembed_private_attachment( $id ) ) { offside_private_headers(); if ( is_embed() || ! offside_media_can_read( $id ) ) { status_header( 404 ); echo 'Not found.'; exit; } }
    if ( is_singular() && $id && offside_wf_type( $id ) && get_post_status( $id ) !== 'publish' ) { offside_private_headers(); if ( ! offside_wf_can_work( $id ) ) { status_header( 404 ); echo 'Not found.'; exit; } }
}, 0 );
add_filter( 'rest_post_dispatch', function ( $response, $server, $request ) {
    if ( is_user_logged_in() || preg_match( '~^/(wp/v2/(media|investigation)|offside/v1/|oembed/1\.0/)~i', $request->get_route() ) ) { $response->header( 'Cache-Control', 'private, no-store, no-cache, max-age=0, must-revalidate' ); $response->header( 'Vary', 'Cookie, Authorization' ); }
    return $response;
}, 100, 3 );
add_action( 'admin_init', function () { if ( ( $_REQUEST['action'] ?? '' ) === 'offside_preview' ) { offside_private_headers(); } }, -1 );
add_action( 'admin_post_nopriv_offside_preview', function () { offside_private_headers(); status_header( 404 ); echo 'Not found.'; exit; } );
