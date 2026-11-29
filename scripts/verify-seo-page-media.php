<?php
/** Social-image-only Page selections must follow native Save, not upload/autosave. */
require __DIR__ . '/page-media-test-helpers.php';
$run = gmdate( 'YmdHis' ) . '-' . bin2hex( random_bytes( 2 ) );
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array(), 'browser_acceptance' => false );
function seo_page_files( $media, $public ) {
    foreach ( offside_media_paths( $media['id'] ) as $path ) {
        $r = wf_http( 'anon', '/wp-content/uploads/' . $path );
        $clean = offside_clean_cached( wp_upload_dir()['basedir'] . '/' . $path );
        wf_check( $public ? ( ! is_wp_error( $clean ) && $r['status'] === 200 && hash( 'sha256', $r['body'] ) === $clean['sha256'] ) : ( $r['status'] === 404 && $r['body'] === 'Not found.' && str_contains( $r['headers']['cache-control'] ?? '', 'no-store' ) ), ( $public ? 'Public exact clean bytes' : 'Private Not found/no-store' ) . ': ' . $path );
    }
}
function seo_page_og( $url ) { $r = wf_http( 'anon', $url ); $dom = new DOMDocument(); @$dom->loadHTML( $r['body'] ); return ( new DOMXPath( $dom ) )->evaluate( 'string(//meta[@property="og:image"]/@content)' ); }
try {
    $r = wf_http( 'admin', '/wp-json/wp/v2/pages', 'POST', array( 'title' => 'SYNTHETIC SEO IMAGE ONLY PAGE ' . $run, 'status' => 'draft', 'content' => '<!-- wp:paragraph --><p>SYNTHETIC SEO IMAGE ONLY BODY</p><!-- /wp:paragraph -->' ) );
    wf_check( $r['status'] === 201, 'Administrator creates isolated synthetic native Page' ); $id = $r['json']['id']; $report['page'] = $id; pll_set_post_language( $id, 'uk' ); update_post_meta( $id, '_offside_fixture', 'seo-image-v1' );
    $old = pm_upload( pm_inputs( 'seo-page-old-' . $run )['image'], $id );
    $r = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $id, 'POST', array( 'meta' => array( '_offside_seo_image' => $old['id'] ) ) );
    wf_check( $r['status'] === 200 && (int) $r['json']['meta']['_offside_seo_image'] === $old['id'], 'Native Draft saves a social-image-only selection' ); seo_page_files( $old, false );
    wf_check( seo_page_og( home_url( '/?page_id=' . $id ) ) === '', 'Draft Page emits no public social image' );
    $r = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $id, 'POST', array( 'status' => 'publish' ) );
    wf_check( $r['status'] === 200 && seo_page_og( $r['json']['link'] ) === $old['source_url'], 'Native Page publish releases selected social image in OG' ); $url = $r['json']['link']; seo_page_files( $old, true );
    $new = pm_upload( pm_inputs( 'seo-page-new-' . $run )['image'], $id ); seo_page_files( $new, false );
    wf_check( seo_page_og( $url ) === $old['source_url'], 'Upload to public parent does not change OG or release new file' );
    $auto = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $id . '/autosaves', 'POST', array( 'meta' => array( '_offside_seo_image' => $new['id'] ) ) );
    wf_check( in_array( $auto['status'], array( 200, 201 ), true ), 'Native Page autosave accepts staged SEO image' ); seo_page_files( $new, false );
    wf_check( seo_page_og( $url ) === $old['source_url'], 'Autosave leaves public OG unchanged' );
    $r = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $id, 'POST', array( 'meta' => array( '_offside_seo_image' => $new['id'] ) ) );
    wf_check( $r['status'] === 200 && seo_page_og( $url ) === $new['source_url'], 'Explicit native public Update switches social image' ); seo_page_files( $new, true ); seo_page_files( $old, true );
    $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
file_put_contents( $local . '/seo-page-media-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); echo 'SEO Page image checks: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n"; exit( $report['status'] === 'passed' ? 0 : 1 );
