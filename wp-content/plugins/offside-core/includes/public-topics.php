<?php
defined( 'ABSPATH' ) || exit;

/** One request-local map, with no separate persisted grants or term-count cache. */
function offside_public_topic_posts( $reset = false ) {
    static $topics;
    if ( $reset ) { $topics = null; return; }
    if ( isset( $topics ) ) { return $topics; }

    $topics = array();
    if ( ! function_exists( 'pll_get_post_language' ) ) { return $topics; }
    $posts = get_posts( array(
        'post_type' => 'investigation', 'post_status' => 'publish', 'has_password' => false,
        'numberposts' => -1, 'lang' => '', 'update_post_term_cache' => false,
        'meta_key' => '_offside_wf_public',
    ) );
    $languages = array();
    foreach ( $posts as $post ) {
        $snapshot = offside_wf_publication( $post->ID );
        if ( ! is_array( $snapshot ) ) { continue; }
        $lang = $snapshot['language'] ?? '';
        if ( ! $lang || pll_get_post_language( $post->ID ) !== $lang ) { continue; }
        foreach ( $snapshot['terms']['investigation_topic'] ?? array() as $topic ) {
            $id = (int) $topic['id'];
            $languages[ $id ] ??= pll_get_term_language( $id );
            if ( $languages[ $id ] === $lang ) { $topics[ $id ][ $post->ID ] = $post->ID; }
        }
    }
    return $topics;
}

function offside_reset_public_topics() { offside_public_topic_posts( true ); }
add_action( 'clean_post_cache', 'offside_reset_public_topics' );
add_action( 'clean_term_cache', 'offside_reset_public_topics' );
add_action( 'set_object_terms', 'offside_reset_public_topics' );
foreach ( array( 'added', 'updated', 'deleted' ) as $operation ) {
    add_action( $operation . '_post_meta', function ( $meta_id, $post_id, $key ) {
        if ( $key === '_offside_wf_public' ) { offside_reset_public_topics(); }
    }, 10, 3 );
}

function offside_seo_term_public( $id ) { return isset( offside_public_topic_posts()[ $id ] ); }

function offside_topic_in_language( $term, $lang ) {
    return $term instanceof WP_Term && $term->taxonomy === 'investigation_topic'
        && offside_seo_term_public( $term->term_id ) && pll_get_term_language( $term->term_id ) === $lang;
}

function offside_catalog_topic( $slug ) {
    if ( ! is_string( $slug ) ) { return null; }
    $term = get_term_by( 'slug', sanitize_title( wp_unslash( $slug ) ), 'investigation_topic' );
    return offside_topic_in_language( $term, offside_seo_lang() ) ? $term : null;
}

function offside_public_topic_query_args( $args ) {
    $ids = array_keys( offside_public_topic_posts() );
    if ( ! empty( $args['include'] ) ) { $ids = array_intersect( wp_parse_id_list( $args['include'] ), $ids ); }
    if ( ! empty( $args['exclude'] ) ) { $ids = array_diff( $ids, wp_parse_id_list( $args['exclude'] ) ); }
    $args['include'] = $ids ?: array( 0 );
    // Polylang can translate included term IDs when no language argument is set.
    $args['lang'] ??= '';
    $args['hide_empty'] = false;
    $args['hierarchical'] = false;
    $args['pad_counts'] = false;
    return $args;
}

function offside_topics_for_catalog( $lang ) {
    $terms = get_terms( offside_public_topic_query_args( array( 'taxonomy' => 'investigation_topic', 'lang' => $lang ) ) );
    if ( is_wp_error( $terms ) ) { return array(); }
    $posts = offside_public_topic_posts();
    usort( $terms, static function ( $left, $right ) use ( $posts ) {
        return count( $posts[ $right->term_id ] ) <=> count( $posts[ $left->term_id ] );
    } );
    return $terms;
}

function offside_topic_editor() { return current_user_can( 'edit_investigations' ) || current_user_can( 'offside_manage_topics' ); }

function offside_public_topics_for_post( $post_id ) {
    return array_keys( array_filter( offside_public_topic_posts(), static function ( $posts ) use ( $post_id ) {
        return isset( $posts[ $post_id ] );
    } ) );
}

function offside_public_topic_labels( $snapshot, $post_id ) {
    $posts = offside_public_topic_posts();
    return array_values( array_filter( $snapshot['terms']['investigation_topic'] ?? array(), static function ( $topic ) use ( $posts, $post_id ) {
        return isset( $posts[ $topic['id'] ][ $post_id ] );
    } ) );
}

add_filter( 'rest_investigation_topic_query', function ( $args, $request ) {
    if ( offside_topic_editor() ) { return $args; }
    if ( in_array( $request['lang'], array( 'uk', 'en' ), true ) ) { $args['lang'] = $request['lang']; }
    $post = (int) ( $args['post'] ?? 0 );
    if ( $post ) {
        // Resolve the post filter against the approved relations, not live term assignments.
        $ids = offside_public_topics_for_post( $post );
        if ( ! empty( $args['include'] ) ) { $ids = array_intersect( $ids, wp_parse_id_list( $args['include'] ) ); }
        $args['include'] = $ids ?: array( 0 );
        unset( $args['post'] );
    }
    return offside_public_topic_query_args( $args );
}, 100, 2 );

add_filter( 'rest_request_before_callbacks', function ( $response, $handler, $request ) {
    if ( $response !== null || offside_topic_editor() || ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ) { return $response; }
    if ( preg_match( '#^/wp/v2/investigation-topics/(\d+)$#iD', $request->get_route(), $route )
        && ( ! offside_seo_term_public( (int) $route[1] ) || ! offside_seo_term_public( (int) $request['id'] ) ) ) {
        return new WP_Error( 'rest_term_invalid', __( 'Term does not exist.' ), array( 'status' => 404 ) );
    }
    return $response;
}, 10, 3 );

add_filter( 'rest_prepare_investigation_topic', function ( $response, $term ) {
    if ( offside_topic_editor() ) { return $response; }
    $data = $response->get_data();
    if ( isset( $data['count'] ) ) { $data['count'] = count( offside_public_topic_posts()[ $term->term_id ] ?? array() ); }
    if ( $term->parent && ! offside_seo_term_public( $term->parent ) ) {
        if ( isset( $data['parent'] ) ) { $data['parent'] = 0; }
        $response->remove_link( 'up' );
    }
    $response->set_data( $data );
    return $response;
}, 100, 2 );

add_filter( 'rest_term_search_query', function ( $args ) {
    if ( ! offside_topic_editor() && in_array( 'investigation_topic', $args['taxonomy'], true ) ) { $args['offside_public_topics'] = true; }
    return $args;
} );
add_filter( 'terms_clauses', function ( $clauses, $taxonomies, $args ) {
    if ( empty( $args['offside_public_topics'] ) ) { return $clauses; }
    $ids = implode( ',', array_keys( offside_public_topic_posts() ) ?: array( 0 ) );
    $clauses['where'] .= " AND (tt.taxonomy <> 'investigation_topic' OR t.term_id IN ($ids))";
    return $clauses;
}, 20, 3 );

// An article's public REST terms and embedded terms use the same approved relations as its cards.
add_filter( 'rest_prepare_investigation', function ( $response, $post, $request ) {
    if ( $request['context'] === 'edit' ) { return $response; }
    $data = $response->get_data();
    if ( isset( $data['investigation-topics'] ) ) {
        $ids = offside_public_topics_for_post( $post->ID );
        sort( $ids );
        $data['investigation-topics'] = $ids;
        $response->set_data( $data );
    }
    return $response;
}, 35, 3 );

function offside_investigation_topic_block( $block ) {
    $attrs = $block['attrs'] ?? array();
    return match ( $block['blockName'] ) {
        'core/categories', 'core/tag-cloud' => ( $attrs['taxonomy'] ?? '' ) === 'investigation_topic',
        'core/post-terms' => ( $attrs['term'] ?? '' ) === 'investigation_topic',
        'core/terms-query' => in_array( 'investigation_topic', (array) ( $attrs['termQuery']['taxonomy'] ?? '' ), true )
            || ( ! empty( $attrs['termQuery']['inherit'] ) && is_tax( 'investigation_topic' ) ),
        'core/navigation-link', 'core/navigation-submenu' => ( $attrs['type'] ?? '' ) === 'investigation_topic',
        default => false,
    };
}

// Keep dynamically generated topic metadata out of frozen article HTML. The catalogue stays live.
function offside_snapshot_topic_block( $rendered, $block ) {
    if ( $rendered !== null || ! offside_investigation_topic_block( $block ) ) { return $rendered; }
    return offside_public_topic_catalog_link();
}

function offside_topic_snapshot_safe( $snapshot ) {
    if ( ( $snapshot['topic_policy'] ?? null ) === 1 ) { return true; }
    $raw = $snapshot['core']['post_content'] ?? '';
    $html = $snapshot['content_html'] ?? '';
    return ! has_block( 'core/terms-query', $raw ) && ! str_contains( $raw, 'core/term-data' )
        && ! preg_match( '/\bwp-block-(?:terms-query|term-(?:template|name|description|count)|tag-cloud)\b/', $html );
}

function offside_topic_block_language( $block = null ) {
    $post_id = (int) ( $block->context['postId'] ?? get_the_ID() );
    $lang = $post_id && function_exists( 'pll_get_post_language' ) ? pll_get_post_language( $post_id ) : null;
    return $lang ?: offside_seo_lang();
}

function offside_public_topic_catalog_link() {
    $lang = offside_topic_block_language();
    return '<p><a href="' . esc_url( offside_seo_archive( $lang ) ) . '">'
        . esc_html( $lang === 'en' ? 'Browse public topics' : 'Переглянути публічні теми' ) . '</a></p>';
}

function offside_render_public_topic_query( $lang, $render ) {
    $limit_topics = static function ( $args, $taxonomies ) use ( $lang ) {
        if ( $taxonomies !== array( 'investigation_topic' ) ) { return $args; }
        $args['lang'] = $lang;
        $args = offside_public_topic_query_args( $args );
        // A term's parent may be hidden. Core must not reintroduce it while walking a hierarchy.
        unset( $args['exclude_tree'] );
        return $args;
    };
    add_filter( 'get_terms_args', $limit_topics, 20, 2 );
    try { return $render(); }
    finally { remove_filter( 'get_terms_args', $limit_topics, 20 ); }
}

function offside_block_context_topic( $block ) {
    if ( isset( $block->context['termId'], $block->context['taxonomy'] ) ) {
        return $block->context['taxonomy'] === 'investigation_topic'
            ? (int) $block->context['termId'] : null;
    }
    return is_tax( 'investigation_topic' ) ? get_queried_object_id() : null;
}

add_filter( 'block_type_metadata_settings', function ( $settings, $metadata ) {
    $name = $metadata['name'];
    $term_fields = array( 'core/term-name', 'core/term-description', 'core/term-count' );
    if ( empty( $settings['render_callback'] ) || ! in_array( $name, array_merge(
        $term_fields, array( 'core/categories', 'core/tag-cloud', 'core/term-template', 'core/post-terms' )
    ), true ) ) { return $settings; }
    $render = $settings['render_callback'];
    $settings['render_callback'] = static function ( $attributes, $content, $block ) use ( $name, $term_fields, $render ) {
        $lang = offside_topic_block_language( $block );
        if ( in_array( $name, $term_fields, true ) ) {
            $id = offside_block_context_topic( $block );
            if ( $id !== null && ( $name === 'core/term-count'
                || ! offside_topic_in_language( get_term( $id, 'investigation_topic' ), $lang )
                || has_filter( 'pre_render_block', 'offside_snapshot_topic_block' ) ) ) { return ''; }
        } elseif ( $name === 'core/term-template' ) {
            $query = $block->context['termQuery'] ?? array();
            $taxonomy = ! empty( $query['inherit'] ) && is_tax()
                ? ( get_queried_object()->taxonomy ?? '' ) : ( $query['taxonomy'] ?? '' );
            if ( ! is_string( $taxonomy ) && in_array( 'investigation_topic', (array) $taxonomy, true ) ) { return ''; }
            if ( $taxonomy === 'investigation_topic' ) {
                return has_filter( 'pre_render_block', 'offside_snapshot_topic_block' )
                    ? offside_public_topic_catalog_link()
                    : offside_render_public_topic_query( $lang, fn () => $render( $attributes, $content, $block ) );
            }
        } elseif ( offside_investigation_topic_block( array( 'blockName' => $name, 'attrs' => $attributes ) ) ) {
            if ( $name === 'core/post-terms' ) {
                $filter_terms = static function ( $terms, $post_id, $taxonomy ) use ( $lang ) {
                    if ( $taxonomy !== 'investigation_topic' || ! is_array( $terms ) ) { return $terms; }
                    $public = offside_public_topics_for_post( $post_id );
                    return array_filter( $terms, fn ( $term ) => in_array( $term->term_id, $public, true )
                        && offside_topic_in_language( $term, $lang ) );
                };
                add_filter( 'get_the_terms', $filter_terms, 30, 3 );
                try { return $render( $attributes, $content, $block ); }
                finally { remove_filter( 'get_the_terms', $filter_terms, 30 ); }
            }
            $attributes['showPostCounts'] = false;
            $attributes['showTagCounts'] = false;
            $attributes['largestFontSize'] = $attributes['smallestFontSize'] ?? '8pt';
            return offside_render_public_topic_query( $lang, fn () => $render( $attributes, $content, $block ) );
        }
        return $render( $attributes, $content, $block );
    };
    return $settings;
}, 20, 2 );

// Navigation terms are selected by ID and bypass a term query. Other bindings
// read the current term context and must apply the same public constraint.
add_filter( 'pre_render_block', function ( $rendered, $block ) {
    if ( $rendered !== null || ! in_array( $block['blockName'], array( 'core/navigation-link', 'core/navigation-submenu' ), true )
        || ! offside_investigation_topic_block( $block ) ) { return $rendered; }
    $id = (int) ( $block['attrs']['id'] ?? 0 );
    return $id && offside_topic_in_language( get_term( $id, 'investigation_topic' ), offside_topic_block_language() ) ? null : '';
}, 20, 2 );

add_filter( 'block_bindings_source_value', function ( $value, $source, $args, $block ) {
    if ( $source !== 'core/term-data' ) { return $value; }
    $id = in_array( $block->name, array( 'core/navigation-link', 'core/navigation-submenu' ), true )
        ? ( ( $block->attributes['type'] ?? '' ) === 'investigation_topic' ? (int) ( $block->attributes['id'] ?? 0 ) : null )
        : ( ( $block->context['taxonomy'] ?? '' ) === 'investigation_topic' ? (int) ( $block->context['termId'] ?? 0 ) : null );
    if ( $id === null ) { return $value; }
    $lang = offside_topic_block_language( $block );
    if ( ! $id || has_filter( 'pre_render_block', 'offside_snapshot_topic_block' )
        || ! offside_topic_in_language( get_term( $id, 'investigation_topic' ), $lang ) ) { return null; }
    if ( ( $args['field'] ?? '' ) === 'count' ) { return (string) count( offside_public_topic_posts()[ $id ] ); }
    if ( ( $args['field'] ?? '' ) === 'parent' && ! offside_seo_term_public( (int) $value ) ) { return '0'; }
    return $value;
}, 20, 4 );

add_filter( 'get_the_terms', function ( $terms, $post_id, $taxonomy ) {
    if ( $taxonomy !== 'investigation_topic' || ! is_array( $terms ) || is_admin()
        || ( wp_is_serving_rest_request() && offside_topic_editor() ) ) { return $terms; }
    $posts = offside_public_topic_posts();
    return array_filter( $terms, static function ( $term ) use ( $posts, $post_id ) { return isset( $posts[ $term->term_id ][ $post_id ] ); } );
}, 20, 3 );

add_action( 'pre_get_posts', function ( $query ) {
    if ( is_admin() || ! $query->is_main_query() ) { return; }
    $topic_archive = $query->is_tax( 'investigation_topic' );
    if ( ! $topic_archive && ! $query->is_post_type_archive( 'investigation' ) ) { return; }

    $query->set( 'post_type', 'investigation' );
    $query->set( 'post_status', 'publish' );
    $query->set( 'has_password', false );
    $query->set( 'meta_query', array( array( 'key' => '_offside_wf_public', 'compare' => 'EXISTS' ) ) );

    if ( $topic_archive ) {
        $term = $query->get_queried_object();
        // Preserve the resolved archive for WordPress and Polylang, but select posts by snapshot.
        foreach ( array( 'taxonomy', 'term', 'investigation_topic', 'tax_query' ) as $key ) { unset( $query->query_vars[ $key ] ); }
        if ( ! offside_topic_in_language( $term, offside_seo_lang() ) ) { $term = null; }
    } elseif ( isset( $_GET['topic'] ) && $_GET['topic'] !== '' ) {
        $term = offside_catalog_topic( $_GET['topic'] );
    } else {
        return;
    }

    $query->set( 'offside_topic_missing', ! $term );
    $ids = $term ? offside_public_topic_posts()[ $term->term_id ] : array();
    if ( $query->get( 'post__in' ) ) { $ids = array_intersect( $ids, $query->get( 'post__in' ) ); }
    $query->set( 'post__in', $ids ?: array( 0 ) );
    $query->set( 'ignore_sticky_posts', true );
}, 25 );

add_action( 'template_redirect', function () {
    global $wp_query;
    if ( ! $wp_query->get( 'offside_topic_missing' ) ) { return; }

    $wp_query->set_404();
    $wp_query->is_feed = false;
    $wp_query->queried_object = null;
    $wp_query->queried_object_id = 0;
    status_header( 404 );
    nocache_headers();
    remove_action( 'template_redirect', 'redirect_canonical' );
}, 0 );
