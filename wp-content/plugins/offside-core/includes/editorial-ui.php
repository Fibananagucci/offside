<?php
/** Presentation of the existing editorial state; transitions remain in workflow-actions. */
defined( 'ABSPATH' ) || exit;
function offside_ui_stage( $id ) {
    if ( get_post_meta( $id, '_offside_wf_applied', true ) ) { return array( 'code' => 'applied', 'label' => 'Архів — застосовано / Applied archive' ); }
    $status = get_post_status( $id );
    if ( $status === 'publish' ) { return array( 'code' => 'published', 'label' => 'Published — чинна публікація' ); }
    if ( $status === 'offside_approved' ) { return array( 'code' => 'approved', 'label' => 'Approved — очікує застосування Publisher' ); }
    if ( $status === 'pending' ) { return get_post_meta( $id, '_offside_wf_reviewed', true ) ? array( 'code' => 'publisher', 'label' => 'Очікує Publisher / Awaiting Publisher' ) : array( 'code' => 'editor', 'label' => 'Очікує Editor / Awaiting Editor' ); }
    return array( 'code' => 'draft', 'label' => 'Draft — підготовка / доопрацювання' );
}
function offside_ui_active_change( $id ) {
    $changes = get_posts( array( 'post_type' => 'offside_change', 'post_status' => array( 'draft', 'pending', 'offside_approved' ), 'numberposts' => 1, 'suppress_filters' => true, 'meta_query' => array( array( 'key' => '_offside_wf_origin', 'value' => $id ), array( 'key' => '_offside_wf_applied', 'compare' => 'NOT EXISTS' ) ) ) );
    return $changes && offside_wf_can_work( $changes[0]->ID ) ? $changes[0] : null;
}
add_filter( 'display_post_states', function ( $states, $post ) {
    if ( ! offside_wf_enabled() || ! offside_wf_type( $post->ID ) || ! offside_wf_can_work( $post->ID ) ) { return $states; }
    if ( $post->post_type === 'offside_change' ) {
        unset( $states['offside_approved'], $states['applied'], $states['draft'], $states['pending'] );
        $states['offside_queue'] = offside_ui_stage( $post->ID )['label'];
    } elseif ( $post->post_status === 'publish' && ( $change = offside_ui_active_change( $post->ID ) ) ) {
        $states['offside_active_change'] = 'Правки #' . $change->ID . ': ' . offside_ui_stage( $change->ID )['label'];
    }
    return $states;
}, 30, 2 );
foreach ( array( 'investigation', 'offside_change' ) as $type ) {
    add_filter( 'manage_' . $type . '_posts_columns', function ( $columns ) { $columns['offside_editorial'] = 'Погодження / Editorial queue'; return $columns; } );
    add_action( 'manage_' . $type . '_posts_custom_column', function ( $column, $id ) {
        if ( $column !== 'offside_editorial' || ! offside_wf_can_work( $id ) ) { return; }
        $change = get_post_type( $id ) === 'offside_change' ? get_post( $id ) : offside_ui_active_change( $id );
        if ( ! $change ) { echo get_post_status( $id ) === 'publish' ? 'Published — немає активних правок' : esc_html( offside_ui_stage( $id )['label'] ); return; }
        $stage = offside_ui_stage( $change->ID );
        $url = offside_wf_can_edit( $change->ID ) ? get_edit_post_link( $change->ID, 'raw' ) : offside_wf_state( $change->ID )['preview'];
        echo '<strong class="offside-queue-stage" data-stage="' . esc_attr( $stage['code'] ) . '">' . esc_html( $stage['label'] ) . '</strong><br><a href="' . esc_url( $url ) . '">Відкрити редакцію #' . esc_html( $change->ID ) . '</a>';
        $origin = (int) get_post_meta( $change->ID, '_offside_wf_origin', true );
        if ( $origin && get_post_status( $origin ) === 'publish' ) { echo '<br><a href="' . esc_url( get_permalink( $origin ) ) . '">Чинна публікація #' . esc_html( $origin ) . '</a>'; }
    }, 10, 2 );
}
add_filter( 'admin_body_class', function ( $classes ) { $screen = get_current_screen(); return $screen && $screen->base === 'post' && in_array( $screen->post_type, array( 'investigation', 'offside_change' ), true ) ? $classes . ' offside-editorial-editor' : $classes; } );
add_action( 'enqueue_block_editor_assets', function () {
    global $post;
    if ( $post && offside_wf_type( $post->ID ) ) { wp_enqueue_style( 'offside-editorial-ui', plugins_url( 'assets/editorial-ui.css', dirname( __DIR__ ) . '/offside-core.php' ), array(), '0.5.0' ); }
} );

// Gutenberg uses the core proxy, whose default edit_posts permission omits Offside roles.
add_filter( 'rest_endpoints', function ( $routes ) {
    $route = '/oembed/1.0/proxy';
    foreach ( $routes[ $route ] ?? array() as $index => $handler ) {
        $permission = $handler['permission_callback'] ?? null;
        if ( ! is_array( $permission ) || ! ( $permission[0] instanceof WP_oEmbed_Controller ) ||
            $permission[1] !== 'get_proxy_item_permissions_check' ) {
            continue;
        }
        $routes[ $route ][ $index ]['permission_callback'] = function ( WP_REST_Request $request ) use ( $permission ) {
            $native = $permission( $request );
            if ( $native === true || ! offside_wf_enabled() || ! current_user_can( 'edit_investigations' )
                || ! offside_mfa_access_allowed( get_current_user_id() ) ) { return $native; }
            return offside_vimeo_id( $request['url'] ) ? true : offside_wf_error( offside_embed_message() );
        };
        $routes[ $route ][ $index ]['callback'] = function ( WP_REST_Request $request ) {
            if ( $id = offside_vimeo_id( $request['url'] ) ) {
                return array( 'version' => '1.0', 'type' => 'video', 'provider_name' => 'Vimeo',
                    'width' => 640, 'height' => 360, 'html' => offside_vimeo_iframe( $id ) );
            }
            // Retain the native same-site provider path, without cache or discovery.
            $local = get_oembed_response_data_for_url( $request['url'], array( 'width' => $request['maxwidth'] ) );
            return $local ?: offside_wf_error( offside_embed_message() );
        };
    }
    return $routes;
} );
