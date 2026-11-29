<?php
defined( 'ABSPATH' ) || exit;
/** Pure launch decision is also tested without changing the running site's settings. */
function offside_seo_launch_ready( $env = null, $url = null, $flag = null, $visible = null ) {
    $env = $env ?? wp_get_environment_type(); $url = $url ?? get_option( 'home' ); $flag = $flag ?? ( defined( 'OFFSIDE_PUBLIC_LAUNCH' ) && OFFSIDE_PUBLIC_LAUNCH === true ); $visible = $visible ?? get_option( 'blog_public' );
    $host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
    return $flag === true && $env === 'production' && (int) $visible === 1 && wp_parse_url( $url, PHP_URL_SCHEME ) === 'https' && $host && str_contains( $host, '.' ) && ! filter_var( $host, FILTER_VALIDATE_IP ) && ! preg_match( '/(^localhost$|\.(localhost|local|test|invalid)$)/', $host );
}
function offside_seo_noindex() {
    $data = offside_seo_context();
    return ! offside_seo_launch_ready() || ! $data || ! empty( $data['filtered'] );
}
add_filter( 'wp_robots', function ( $robots ) {
    if ( offside_seo_noindex() ) { return array( 'noindex' => true, offside_seo_context() ? 'follow' : 'nofollow' => true ); }
    return array( 'max-image-preview' => 'large' );
}, 100 );
add_action( 'send_headers', function () { if ( offside_seo_noindex() ) { header( 'X-Robots-Tag: noindex, ' . ( offside_seo_context() ? 'follow' : 'nofollow' ) . ', noarchive', true ); } }, 100 );
add_filter( 'robots_txt', function () {
    if ( ! offside_seo_launch_ready() ) { return "User-agent: *\nDisallow: /\n"; }
    return "User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\nSitemap: " . trailingslashit( get_option( 'home' ) ) . "wp-sitemap.xml\n";
}, 100 );
// QA can inspect the actual XML locally, with noindex headers and robots Disallow: /.
add_filter( 'wp_sitemaps_enabled', '__return_true' );
add_filter( 'wp_sitemaps_posts_show_on_front_entry', function ( $entry ) { unset( $entry['lastmod'] ); return $entry; } );
add_filter( 'wp_sitemaps_post_types', function ( $types ) { return array_intersect_key( $types, array_flip( array( 'page', 'investigation' ) ) ); } );
add_filter( 'wp_sitemaps_taxonomies', function ( $types ) { return array_intersect_key( $types, array_flip( array( 'investigation_topic' ) ) ); } );
add_filter( 'wp_sitemaps_add_provider', function ( $provider, $name ) { return $name === 'users' ? false : $provider; }, 100, 2 );
add_filter( 'wp_sitemaps_posts_query_args', function ( $args, $type ) {
    $args['has_password'] = false;
    if ( $type === 'investigation' ) { $args['meta_query'][] = array( 'key' => '_offside_wf_public', 'compare' => 'EXISTS' ); }
    return $args;
}, 100, 2 );
add_filter( 'wp_sitemaps_taxonomies_query_args', function ( $args, $taxonomy ) {
    if ( $taxonomy !== 'investigation_topic' ) { return $args; }
    $args['lang'] ??= offside_seo_lang();
    return offside_public_topic_query_args( $args );
}, 100, 2 );
add_action( 'wp_sitemaps_init', function () {
    wp_register_sitemap_provider( 'offside', new class extends WP_Sitemaps_Provider {
        public function __construct() { $this->name = 'offside'; $this->object_type = 'offside'; }
        public function get_url_list( $page_num, $object_subtype = '' ) { return $page_num === 1 ? array( array( 'loc' => offside_seo_archive( offside_seo_lang() ) ) ) : array(); }
        public function get_max_num_pages( $object_subtype = '' ) { return 1; }
    } );
} );
add_action( 'template_redirect', function () {
    $invalid = ( is_front_page() && (int) get_query_var( 'paged' ) > 1 );
    if ( $invalid ) { global $wp_query; $wp_query->set_404(); status_header( 404 ); nocache_headers(); remove_action( 'template_redirect', 'redirect_canonical' ); }
}, 1 );
