<?php
defined( 'ABSPATH' ) || exit;

function offside_wf_error( $message, $status = 403 ) { return new WP_Error( 'offside_workflow', $message, array( 'status' => $status ) ); }
function offside_wf_deny( $message ) { wp_die( esc_html( $message ), 'Offside workflow', array( 'response' => 403 ) ); }

function offside_wf_rendering_media_library() {
    if ( wp_doing_ajax() ) {
        return doing_action( 'wp_ajax_query-attachments' ) || doing_action( 'wp_ajax_get-attachment' );
    }
    // upload.php processes and exits from bulk actions before reaching its admin header.
    return is_admin() && did_action( 'admin_head-upload.php' )
        && in_array( $_SERVER['REQUEST_METHOD'] ?? '', array( 'GET', 'HEAD' ), true );
}

// Limit the read-only capability path to the native single-attachment endpoint.
// Core also checks the write permissions while building the Allow header of a GET.
function offside_wf_rest_media_read( $id, $callback = null ) {
    static $attachment = 0;
    if ( $callback === null ) { return $attachment === $id; }
    $previous = $attachment;
    $attachment = $id;
    try { return $callback(); }
    finally { $attachment = $previous; }
}

add_filter( 'rest_endpoints', function ( $routes ) {
    foreach ( $routes as $route => &$handlers ) {
        if ( ! str_starts_with( $route, '/wp/v2/media/' ) ) { continue; }
        foreach ( $handlers as &$handler ) {
            $callback = $handler['callback'] ?? null;
            if ( ! is_array( $callback ) || ! ( ( $callback[0] ?? null ) instanceof WP_REST_Attachments_Controller )
                || ! in_array( $callback[1] ?? null, array( 'get_item', 'update_item', 'delete_item' ), true ) ) { continue; }
            $keys = $callback[1] === 'get_item' ? array( 'permission_callback', 'callback' ) : array( 'permission_callback' );
            foreach ( $keys as $key ) {
                $read = $handler[ $key ];
                $handler[ $key ] = static function ( $request ) use ( $read ) {
                    if ( ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ) { return $read( $request ); }
                    $id = (int) ( $request->get_url_params()['id'] ?? 0 );
                    if ( ! $id || $id !== (int) $request['id'] ) { return $read( $request ); }
                    return offside_wf_rest_media_read( $id, static fn () => $read( $request ) );
                };
            }
        }
        unset( $handler );
    }
    unset( $handlers );
    return $routes;
}, 20 );

add_filter( 'map_meta_cap', function ( $caps, $cap, $user_id, $args ) {
    if ( ! offside_wf_enabled() || offside_wf_trusted() || empty( $args[0] ) || ! is_numeric( $args[0] ) ) { return $caps; }
    $id = (int) $args[0]; $post = get_post( $id );
    if ( ! $post ) { return $caps; }
    if ( $post->post_type === 'attachment' && in_array( $cap, array( 'edit_post', 'delete_post' ), true ) ) {
        $grants = null;
        if ( offside_wf_rendering_media_library() || offside_wf_rest_media_read( $id ) ) {
            // These checks render UI controls. Write handlers still lock and revalidate.
            $grants = offside_media_grants();
        } else {
            offside_wf_lock();
        }
        if ( offside_wf_media_locked( $id, $grants ) ) { return array( 'do_not_allow' ); }
        $user = get_userdata( $user_id );
        if ( $cap === 'edit_post' && ! empty( $user->allcaps['edit_investigations'] ) && ( ! empty( $user->allcaps['edit_others_investigations'] ) || (int) $post->post_author === $user_id ) ) { return array( 'read' ); }
    }
    if ( $post->post_type === 'revision' ) { $id = $post->post_parent; $post = get_post( $id ); }
    if ( ! offside_wf_type( $id ) ) { return $caps; }
    if ( $cap === 'edit_post' ) { return array( offside_wf_can_edit( $id, $user_id ) ? 'read' : 'do_not_allow' ); }
    if ( $cap === 'read_post' && ( $post->post_type === 'offside_change' || $post->post_status !== 'publish' ) ) { return array( offside_wf_can_work( $id, $user_id ) ? 'read' : 'do_not_allow' ); }
    if ( $cap === 'delete_post' ) { return array( 'do_not_allow' ); }
    return $caps;
}, 30, 4 );

function offside_wf_validate_write( $id, $status, $type = 'investigation' ) {
    if ( ! offside_wf_enabled() || offside_wf_trusted() ) { return null; }
    offside_wf_lock();
    if ( $id ) { clean_post_cache( $id ); }
    if ( $id && ! offside_wf_can_edit( $id ) ) { return offside_wf_error( 'Опубліковану версію не можна змінювати напряму. Створіть окрему редакцію; чужі матеріали журналісту недоступні.' ); }
    if ( ! $id && ( $type === 'offside_change' || ! current_user_can( 'edit_investigations' ) ) ) { return offside_wf_error( 'Створення редакції виконується тільки через workflow.' ); }
    if ( ! in_array( $status, array( 'draft', 'auto-draft', 'pending' ), true ) && !( $id && get_post_status( $id ) === 'offside_approved' && $status === 'offside_approved' ) ) {
        return offside_wf_error( 'Approved і Published встановлюються тільки явними діями Publisher у workflow.' );
    }
    return null;
}
foreach ( array( 'investigation', 'offside_change' ) as $type ) {
    add_filter( 'rest_pre_insert_' . $type, function ( $prepared, $request ) use ( $type ) {
        $id = (int) ( $request['id'] ?? 0 );
        return offside_wf_validate_write( $id, $prepared->post_status ?? ( $id ? get_post_status( $id ) : 'draft' ), $type ) ?: $prepared;
    }, 10, 2 );
}
add_filter( 'rest_pre_insert_attachment', function ( $prepared, $request ) {
    return offside_wf_enabled() && ! offside_wf_trusted() && ! empty( $request['id'] ) && offside_wf_media_locked( $request['id'] ) ? offside_wf_error( 'Це медіа вже використане в публікації й незмінне. Створіть незалежну копію.' ) : $prepared;
}, 10, 2 );

add_filter( 'wp_insert_post_data', function ( $data, $postarr ) {
    if ( ! offside_wf_enabled() || offside_wf_trusted() ) { return $data; }
    $id = (int) ( $postarr['ID'] ?? 0 );
    $old = $id ? get_post( $id ) : null;
    if ( $old && $old->post_type === 'attachment' ) { offside_wf_lock(); }
    if ( $old && $old->post_type === 'attachment' && offside_wf_media_locked( $id ) ) { offside_wf_deny( 'Published media is immutable. Create a separate media copy.' ); }
    $type = $old->post_type ?? $data['post_type'];
    if ( ! in_array( $type, array( 'investigation', 'offside_change' ), true ) ) { return $data; }
    if ( $old && $data['post_type'] !== $type ) { offside_wf_deny( 'Changing the editorial post type is forbidden.' ); }
    $error = offside_wf_validate_write( $id, $data['post_status'], $type );
    if ( $error ) { offside_wf_deny( $error->get_error_message() ); }
    return $data;
}, 30, 2 );

// Covers classic post forms and Quick Edit before WordPress can downgrade a status.
function offside_wf_form_guard() {
    if ( ! offside_wf_enabled() || offside_wf_trusted() || $_SERVER['REQUEST_METHOD'] !== 'POST' ) { return; }
    $id = absint( $_POST['post_ID'] ?? $_POST['post_IDs'] ?? 0 );
    $type = $id ? get_post_type( $id ) : sanitize_key( $_POST['post_type'] ?? '' );
    if ( ! in_array( $type, array( 'investigation', 'offside_change' ), true ) ) { return; }
    $status = sanitize_key( $_POST['post_status'] ?? $_POST['_status'] ?? ( $id ? get_post_status( $id ) : 'draft' ) );
    $error = offside_wf_validate_write( $id, $status, $type );
    if ( $error ) { offside_wf_deny( $error->get_error_message() ); }
    $existing_translations = $id && function_exists( 'pll_get_post_translations' ) ? pll_get_post_translations( $id ) : array();
    foreach ( (array) ( $_POST['post_tr_lang'] ?? array() ) as $lang => $translation ) {
        if ( (int) $translation === (int) ( $existing_translations[ $lang ] ?? 0 ) ) { continue; }
        if ( $translation && ! offside_wf_can_work( absint( $translation ) ) ) { offside_wf_deny( 'You cannot change translation links of another journalist.' ); }
    }
}
add_action( 'admin_init', 'offside_wf_form_guard', 0 );
add_action( 'wp_ajax_inline-save', 'offside_wf_form_guard', 0 );

function offside_wf_meta_guard( $check, $id, $key ) {
    if ( ! offside_wf_enabled() || offside_wf_trusted() ) { return $check; }
    if ( offside_wf_type( $id ) || get_post_type( $id ) === 'attachment' ) { if ( ! in_array( $key, array( '_edit_lock', '_edit_last' ), true ) ) { offside_wf_lock(); clean_post_cache( $id ); } }
    if ( get_post_type( $id ) === 'attachment' && offside_wf_media_locked( $id ) ) { return false; }
    if ( offside_wf_type( $id ) && ( str_starts_with( $key, '_offside_wf_' ) || ( ! in_array( $key, array( '_edit_lock', '_edit_last' ), true ) && ( get_post_status( $id ) === 'publish' || get_post_meta( $id, '_offside_wf_applied', true ) ) ) ) ) { return false; }
    return $check;
}
foreach ( array( 'add_post_metadata', 'update_post_metadata', 'delete_post_metadata' ) as $hook ) { add_filter( $hook, 'offside_wf_meta_guard', 20, 3 ); }
foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
    add_action( $hook, function ( $meta_id, $id, $key ) {
        if ( str_starts_with( $key, '_offside_wf_' ) || in_array( $key, array( '_edit_lock', '_edit_last' ), true ) ) { return; }
        offside_wf_touch( $id );
        offside_wf_media_touch( $id );
    }, 50, 3 );
}
function offside_wf_media_touch( $id ) {
    if ( ! offside_wf_enabled() || offside_wf_trusted() || get_post_type( $id ) !== 'attachment' ) { return; }
    foreach ( get_posts( array( 'post_type' => array( 'investigation', 'offside_change' ), 'post_status' => array( 'pending', 'offside_approved' ), 'numberposts' => -1, 'suppress_filters' => true ) ) as $post ) {
        if ( in_array( (int) $id, offside_wf_media_ids( $post->ID ), true ) ) { offside_wf_touch( $post->ID ); }
    }
}
add_action( 'save_post', function ( $id ) { offside_wf_touch( $id ); offside_wf_media_touch( $id ); }, 999 );
// WordPress attachment updates return before the general save_post action.
add_action( 'attachment_updated', 'offside_wf_media_touch', 999, 1 );
add_action( 'rest_after_insert_attachment', function ( $post ) { offside_wf_media_touch( $post->ID ); }, 999 );
add_action( 'set_object_terms', function ( $id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
    if ( ! offside_wf_enabled() || offside_wf_trusted() || ! offside_wf_type( $id ) ) { return; }
    $new = $tt_ids; $old = $old_tt_ids; sort( $new ); sort( $old );
    if ( $new === $old ) { return; }
    $origin = (int) get_post_meta( $id, '_offside_wf_origin', true );
    $locked = ( get_post_status( $id ) === 'publish' && $taxonomy !== 'post_translations' ) || get_post_meta( $id, '_offside_wf_applied', true ) || ( $origin && in_array( $taxonomy, array( 'language', 'post_translations' ), true ) );
    if ( $locked ) {
        $ids = array();
        foreach ( $old_tt_ids as $tt ) { $term = get_term_by( 'term_taxonomy_id', $tt ); if ( $term ) { $ids[] = $term->term_id; } }
        offside_wf_internal( function () use ( $id, $ids, $taxonomy ) { wp_set_object_terms( $id, $ids, $taxonomy, false ); } );
        offside_wf_deny( 'Published assignments and the language of a change cannot be modified directly.' );
    }
    offside_wf_touch( $id );
}, 99, 6 );
add_filter( 'pre_delete_attachment', function ( $value, $post ) {
    if ( offside_wf_enabled() && ! offside_wf_trusted() && offside_wf_media_locked( $post->ID ) ) { return false; }
    return $value;
}, 20, 2 );
add_filter( 'pre_trash_post', function ( $value, $post ) {
    return offside_wf_enabled() && ! offside_wf_trusted() && ( offside_wf_type( $post->ID ) || ( $post->post_type === 'attachment' && offside_wf_media_locked( $post->ID ) ) ) ? false : $value;
}, 20, 2 );
add_filter( 'pre_delete_post', function ( $value, $post ) {
    return offside_wf_enabled() && ! offside_wf_trusted() && offside_wf_type( $post->ID ) ? false : $value;
}, 20, 2 );

add_filter( 'rest_pre_dispatch', function ( $result, $server, $request ) {
    if ( offside_wf_enabled() && ! in_array( $request->get_method(), array( 'GET', 'HEAD', 'OPTIONS' ), true ) && preg_match( '~^/wp/v2/(templates|template-parts|global-styles)(/|$)~', $request->get_route() ) && ! current_user_can( 'manage_options' ) ) { return offside_wf_error( 'Global styles and templates are reserved for technical administrators.' ); }
    if ( ! offside_wf_enabled() || ! str_starts_with( $request->get_route(), '/wp/v2/investigation-changes' ) ) { return $result; }
    if ( ! current_user_can( 'edit_investigations' ) ) { return offside_wf_error( 'Private editorial queue.', 401 ); }
    return $result;
}, 10, 3 );
add_action( 'add_meta_boxes_offside_change', function () { remove_meta_box( 'ml_box', 'offside_change', 'side' ); }, 100 );

function offside_wf_translation_guard( $new, $old = array() ) {
    if ( ! offside_wf_enabled() || offside_wf_trusted() ) { return; }
    offside_wf_lock();
    $new = (array) maybe_unserialize( wp_unslash( $new ) ); $old = (array) maybe_unserialize( $old );
    foreach ( $old as $lang => $id ) {
        if ( offside_wf_type( $id ) && get_post_status( $id ) === 'publish' && (int) ( $new[ $lang ] ?? 0 ) !== (int) $id ) { offside_wf_deny( 'Published translation associations cannot be removed or replaced.' ); }
    }
    foreach ( $new as $lang => $id ) {
        if ( ! offside_wf_type( $id ) ) { continue; }
        if ( get_post_type( $id ) === 'offside_change' || ( (int) ( $old[ $lang ] ?? 0 ) !== (int) $id && ! offside_wf_can_work( $id ) ) ) { offside_wf_deny( 'Editorial changes cannot be translation counterparts; foreign articles are protected.' ); }
        if ( get_post_status( $id ) === 'publish' ) {
            foreach ( pll_get_post_translations( $id ) as $existing_lang => $existing_id ) {
                if ( get_post_status( $existing_id ) === 'publish' && (int) ( $new[ $existing_lang ] ?? 0 ) !== (int) $existing_id ) { offside_wf_deny( 'Preserve the existing published translation group.' ); }
            }
        }
    }
}
add_filter( 'wp_update_term_data', function ( $data, $term, $taxonomy, $args ) {
    if ( offside_wf_enabled() && ! offside_wf_trusted() && $taxonomy === 'investigation_topic' ) {
        offside_wf_lock(); $locks = get_option( 'offside_wf_media_locks', array() ); $old = get_term( $term, $taxonomy );
        if ( ! empty( $locks['topics'][ $term ] ) ) {
            foreach ( array( 'name', 'slug', 'description' ) as $field ) { $proposed = $field === 'description' ? ( $args['description'] ?? null ) : ( $data[ $field ] ?? null ); if ( $proposed !== null && wp_unslash( $proposed ) !== $old->$field ) { offside_wf_deny( 'This topic is used in a publication. Create a new topic and assign it in an editorial change.' ); } }
        }
    }
    if ( $taxonomy === 'post_translations' ) { $old = get_term( $term, $taxonomy ); offside_wf_translation_guard( $args['description'] ?? $old->description ?? '', $old->description ?? '' ); }
    return $data;
}, 30, 4 );
add_filter( 'pre_insert_term', function ( $term, $taxonomy, $args ) {
    if ( $taxonomy === 'post_translations' ) { offside_wf_translation_guard( $args['description'] ?? '' ); }
    return $term;
}, 30, 3 );
add_action( 'pre_delete_term', function ( $term, $taxonomy ) {
    if ( ! offside_wf_enabled() || offside_wf_trusted() || $taxonomy !== 'investigation_topic' ) { return; }
    offside_wf_lock();
    $locks = get_option( 'offside_wf_media_locks', array() );
    if ( ! empty( $locks['topics'][ $term ] ) ) { offside_wf_deny( 'A topic used in a publication cannot be deleted. Prepare an editorial change with a different topic.' ); }
    foreach ( get_posts( array( 'post_type' => array( 'investigation', 'offside_change' ), 'post_status' => array( 'pending', 'offside_approved' ), 'tax_query' => array( array( 'taxonomy' => $taxonomy, 'terms' => array( (int) $term ) ) ), 'numberposts' => -1, 'suppress_filters' => true ) ) as $post ) { offside_wf_invalidate( $post->ID ); }
}, 20, 2 );

add_filter( 'rest_prepare_investigation', function ( $response, $post, $request ) {
    if ( $request['context'] === 'edit' || $post->post_password !== '' ) { return $response; }
    $snapshot = offside_wf_publication( $post->ID );
    if ( $snapshot ) {
        $data = $response->get_data();
        $data['content']['rendered'] = $snapshot['content_html'];
        $data['title']['rendered'] = esc_html( $snapshot['core']['post_title'] );
        $data['excerpt']['rendered'] = wpautop( esc_html( $snapshot['core']['post_excerpt'] ) );
        $response->set_data( $data );
    }
    return $response;
}, 30, 3 );
add_filter( 'ajax_query_attachments_args', function ( $query ) { if ( current_user_can( 'edit_others_investigations' ) ) { unset( $query['author'] ); } return $query; } );
add_action( 'delete_attachment', function ( $id ) {
    if ( ! offside_wf_enabled() || offside_wf_trusted() ) { return; }
    offside_wf_lock();
    foreach ( get_posts( array( 'post_type' => array( 'investigation', 'offside_change' ), 'post_status' => array( 'pending', 'offside_approved' ), 'numberposts' => -1, 'suppress_filters' => true ) ) as $post ) {
        if ( in_array( (int) $id, offside_wf_media_ids( $post->ID ), true ) ) { offside_wf_invalidate( $post->ID ); }
    }
} );
add_action( 'edited_investigation_topic', function ( $term ) {
    if ( ! offside_wf_enabled() || offside_wf_trusted() ) { return; }
    foreach ( get_posts( array( 'post_type' => array( 'investigation', 'offside_change' ), 'post_status' => array( 'pending', 'offside_approved' ), 'numberposts' => -1, 'suppress_filters' => true ) ) as $post ) { if ( has_term( $term, 'investigation_topic', $post ) ) { offside_wf_touch( $post->ID ); } }
} );
add_action( 'profile_update', function ( $user_id ) {
    if ( ! offside_wf_enabled() || offside_wf_trusted() ) { return; }
    foreach ( get_posts( array( 'post_type' => array( 'investigation', 'offside_change' ), 'post_status' => array( 'pending', 'offside_approved' ), 'author' => $user_id, 'numberposts' => -1, 'suppress_filters' => true ) ) as $post ) { offside_wf_touch( $post->ID ); }
} );
add_filter( 'the_content', function ( $html ) { if ( post_password_required() ) { return $html; } $snapshot = offside_wf_enabled() ? offside_wf_publication( get_the_ID() ) : array(); return $snapshot ? $snapshot['content_html'] : $html; }, 999 );
