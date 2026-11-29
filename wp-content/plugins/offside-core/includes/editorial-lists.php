<?php
defined( 'ABSPATH' ) || exit;

function offside_editorial_list_restricted( $type ) {
    return in_array( $type, array( 'investigation', 'offside_change' ), true )
        && offside_wf_enabled() && offside_wf_role( 'journalist' ) && ! current_user_can( 'edit_others_investigations' );
}

function offside_editorial_list_request( $type ) {
    if ( ! is_admin() || ! offside_editorial_list_restricted( $type ) ) { return false; }
    if ( wp_doing_ajax() ) {
        return ( $_REQUEST['action'] ?? '' ) === 'fetch-list' && ( $_GET['list_args']['class'] ?? '' ) === 'WP_Posts_List_Table';
    }
    $screen = get_current_screen();
    return $screen && $screen->base === 'edit' && $screen->post_type === $type;
}

/** Conditions shared by row selection and status/language totals. */
function offside_editorial_list_where( $type, $editable = false ) {
    global $wpdb;
    $posts = $wpdb->posts;
    $user = get_current_user_id();
    if ( $type === 'offside_change' ) {
        $owner = $wpdb->prepare( "(SELECT CAST(owner.meta_value AS UNSIGNED) FROM {$wpdb->postmeta} owner
            WHERE owner.post_id = {$posts}.ID AND owner.meta_key = '_offside_wf_owner' ORDER BY owner.meta_id LIMIT 1) = %d", $user );
    } else {
        $owner = $wpdb->prepare( "{$posts}.post_author = %d", $user );
        if ( ! $editable ) { return "({$owner} OR ({$posts}.post_status = 'publish' AND {$posts}.post_password = ''))"; }
    }
    if ( $editable ) {
        $owner .= " AND {$posts}.post_status IN ('draft','auto-draft')";
        if ( $type === 'offside_change' ) {
            $owner .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} applied WHERE applied.post_id = {$posts}.ID
                AND applied.meta_key = '_offside_wf_applied' AND applied.meta_value NOT IN ('', '0'))";
        }
    }
    return "({$owner})";
}

add_action( 'pre_get_posts', function ( $query ) {
    $type = $query->get( 'post_type' );
    $list = $query->is_main_query() && offside_editorial_list_request( $type );
    $refresh = wp_doing_ajax() && ( $_REQUEST['action'] ?? '' ) === 'pll_update_post_rows' && offside_editorial_list_restricted( $type );
    if ( ! $list && ! $refresh ) { return; }
    // Core's default Mine filter uses post_author. A revision is owned through workflow metadata.
    if ( $list && $type === 'offside_change' ) {
        if ( ! isset( $_REQUEST['author'] ) ) { $query->set( 'author', '' ); }
        // The query already holds the requested author. A stale page number must fall back to scoped totals.
        if ( (int) ( $_GET['author'] ?? 0 ) === get_current_user_id() ) { unset( $_GET['author'] ); }
    }
    $query->set( '_offside_editorial_list', $type );
    $query->set( 'suppress_filters', false );
}, PHP_INT_MAX );

foreach ( array( 'investigation', 'offside_change' ) as $type ) {
    add_filter( "rest_{$type}_query", function ( $args, $request ) use ( $type ) {
        if ( offside_editorial_list_restricted( $type ) ) {
            $args['_offside_editorial_list'] = $type;
            $args['_offside_editorial_edit'] = $request['context'] === 'edit';
            $args['suppress_filters'] = false;
        }
        return $args;
    }, PHP_INT_MAX, 2 );
}

add_filter( 'posts_where', function ( $where, $query ) {
    $type = $query->get( '_offside_editorial_list' );
    if ( $type === $query->get( 'post_type' ) && offside_editorial_list_restricted( $type ) ) {
        $where .= ' AND ' . offside_editorial_list_where( $type, $query->get( '_offside_editorial_edit' ) );
    }
    return $where;
}, 100, 2 );

function offside_editorial_list_counts( $type, $language = '' ) {
    global $wpdb;
    $counts = array_fill_keys( get_post_stati(), 0 );
    $where = offside_editorial_list_where( $type );
    if ( $language !== '' ) {
        $term = get_term_by( 'slug', $language, 'language' );
        if ( ! $term ) { return $counts; }
        $where .= $wpdb->prepare( " AND EXISTS (SELECT 1 FROM {$wpdb->term_relationships} language
            WHERE language.object_id = {$wpdb->posts}.ID AND language.term_taxonomy_id = %d)", $term->term_taxonomy_id );
    }
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_status, COUNT(*) AS total FROM {$wpdb->posts}
        WHERE post_type = %s AND {$where} GROUP BY post_status", $type ) );
    foreach ( $rows as $row ) { $counts[ $row->post_status ] = (int) $row->total; }
    return $counts;
}

add_filter( 'wp_count_posts', function ( $counts, $type ) {
    // Never overwrite the shared WordPress count cache with personalized totals.
    return offside_editorial_list_request( $type ) ? (object) offside_editorial_list_counts( $type ) : $counts;
}, 100, 2 );

add_filter( 'pre_months_dropdown_query', function ( $months, $type ) {
    if ( ! offside_editorial_list_request( $type ) ) { return $months; }
    global $wpdb;
    $where = offside_editorial_list_where( $type );
    $status = ( $_GET['post_status'] ?? '' ) === 'trash' ? "post_status = 'trash'" : "post_status NOT IN ('trash','auto-draft')";
    return $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT YEAR(post_date) AS year, MONTH(post_date) AS month
        FROM {$wpdb->posts} WHERE post_type = %s AND {$status} AND {$where} ORDER BY year DESC, month DESC", $type ) );
}, 100, 2 );

foreach ( array( 'investigation', 'offside_change' ) as $type ) {
    add_filter( "views_edit-{$type}", function ( $views ) use ( $type ) {
        if ( ! offside_editorial_list_request( $type ) ) { return $views; }
        if ( $type === 'offside_change' ) { unset( $views['mine'] ); }
        if ( ! function_exists( 'pll_languages_list' ) ) { return $views; }
        foreach ( pll_languages_list( array( 'fields' => 'slug' ) ) as $language ) {
            if ( ! isset( $views[ $language ] ) ) { continue; }
            $counts = offside_editorial_list_counts( $type, $language );
            $visible = array_intersect_key( $counts, array_flip( get_post_stati( array( 'show_in_admin_all_list' => true ) ) ) );
            $total = number_format_i18n( array_sum( $visible ) );
            $views[ $language ] = preg_replace( '~<span class="count">[^<]*</span>~', '<span class="count">(' . esc_html( $total ) . ')</span>', $views[ $language ], 1, $replaced );
            if ( $replaced !== 1 ) { unset( $views[ $language ] ); }
        }
        return $views;
    }, PHP_INT_MAX );
}

// Polylang refreshes list rows from a source ID. Reject an inaccessible source before resolving translations.
add_action( 'wp_ajax_pll_update_post_rows', function () {
    $id = absint( $_POST['post_id'] ?? 0 );
    if ( ! $id ) { return; }
    $type = get_post_type( $id );
    if ( ! offside_editorial_list_restricted( $type ) || offside_wf_can_work( $id ) ) { return; }
    if ( $type === 'investigation' && get_post_status( $id ) === 'publish' && get_post_field( 'post_password', $id ) === '' ) { return; }
    check_ajax_referer( 'inlineeditnonce', '_pll_nonce' );
    wp_send_json_error( null, 403 );
}, 0 );
