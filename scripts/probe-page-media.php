<?php
/** Record the existing Page behavior before fixing confirmed gaps. */
require __DIR__ . '/page-media-test-helpers.php';
if ( is_file( $local . '/page-media-baseline.json' ) ) { echo "Existing Page media baseline preserved.\n"; return; }
$run = gmdate( 'YmdHis' ); $inputs = pm_inputs( $run );
$r = wf_http( 'admin', '/wp-json/wp/v2/pages', 'POST', array( 'title' => 'SYNTHETIC PAGE MEDIA BASELINE ' . $run, 'status' => 'draft' ) );
if ( $r['status'] !== 201 ) { throw new RuntimeException( 'Cannot create baseline Page.' ); }
$id = $r['json']['id']; $image = pm_upload( $inputs['image'], $id ); $pdf = pm_upload( $inputs['pdf'], $id );
$saved = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $id, 'POST', array( 'content' => pm_content( 'PAGE_MEDIA_BASELINE_PRIVATE_' . $run, $image, $pdf ) ) );
$preview = '/?page_id=' . $id . '&preview=true'; $authorized = wf_http( 'admin', $preview ); $anonymous = wf_http( 'anon', $preview );
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'page' => $id, 'image' => $image['id'], 'pdf' => $pdf['id'], 'saved' => $saved['status'], 'draft_preview_admin' => array( 'status' => $authorized['status'], 'contains_body' => str_contains( $authorized['body'], 'PAGE_MEDIA_BASELINE_PRIVATE_' . $run ), 'cache_control' => $authorized['headers']['cache-control'] ?? '' ), 'draft_preview_anon' => array( 'status' => $anonymous['status'], 'contains_body' => str_contains( $anonymous['body'], 'PAGE_MEDIA_BASELINE_PRIVATE_' . $run ) ) );
foreach ( array( 'admin', 'anon', 'editor' ) as $who ) { $f = wf_http( $who, $image['source_url'] ); $report['draft_file'][ $who ] = array( 'status' => $f['status'], 'exact_bytes' => hash( 'sha256', $f['body'] ) === hash_file( 'sha256', $inputs['image'] ) ); }
$published = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $id, 'POST', array( 'status' => 'publish' ) ); $report['publish_status'] = $published['status'];
foreach ( array( 'image' => $image, 'pdf' => $pdf ) as $key => $item ) { $f = wf_http( 'anon', $item['source_url'] ); $report['published_file'][ $key ] = array( 'status' => $f['status'], 'exact_bytes' => hash( 'sha256', $f['body'] ) === hash_file( 'sha256', $inputs[ $key ] ) ); }
update_post_meta( $id, '_offside_fixture', 'page-media-baseline-v1' );
file_put_contents( $local . '/page-media-baseline.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) );
echo wp_json_encode( $report, JSON_PRETTY_PRINT ) . "\n";
