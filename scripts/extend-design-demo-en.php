<?php
/** Explicit additive v1 -> v2 demo migration: no settings or existing stories reset. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'OFFSIDE_DESIGN_SEED_HELPERS_ONLY', true );
require __DIR__ . '/setup-design-demo.php';
if ( empty( $manifest['complete'] ) || empty( $manifest['author']['id'] ) || count( $manifest['posts']['uk'] ?? array() ) !== 12 ) { throw new RuntimeException( 'An existing completed design demo is required.' ); }
if ( count( $manifest['posts']['en'] ?? array() ) >= 9 && count( array_filter( array_slice( $manifest['posts']['en'], 0, 9 ), function ( $id ) { return get_post_status( $id ) === 'publish'; } ) ) === 9 ) {
    if ( (int) ( $manifest['version'] ?? 1 ) < 2 ) { $manifest['version'] = 2; $manifest['english_extended_at'] = gmdate( DATE_ATOM ); offside_design_seed_checkpoint(); }
    echo "Nine English demo stories already published; existing stories and settings preserved.\n"; return;
}

$titles = array( 3 => 'One arena, three different budgets', 4 => 'When a partnership needs scrutiny', 5 => 'From ticket to report: following the money', 6 => 'What happens behind closed doors', 7 => 'The connections surrounding a tournament', 8 => 'Promises of transparency on paper' );
$leads = array( 3 => 'Why different versions of a document need comparison before they support a conclusion.', 4 => 'The questions to ask about an agreement and its parties before a partnership is announced.', 5 => 'A ticket, a payment and a final total: understanding the difference through a fictional example.', 6 => 'Making an invented decision-making process understandable to its readers.', 7 => 'An acquaintance, a collaboration and a right to sign are three different relationships.', 8 => 'Publishing a document is only the beginning of explaining what it means.' );
$topics = array( 3 => 'money', 4 => 'connections', 5 => 'money', 6 => 'governance', 7 => 'connections', 8 => 'governance' );
$images = array( 3 => 'hero-stadium', 4 => 'architecture', 5 => 'documents', 6 => 'architecture', 7 => 'hero-stadium', 8 => 'documents' );
offside_design_seed_role( 'journalist' );
foreach ( $titles as $index => $title ) {
    $uk = (int) $manifest['posts']['uk'][ $index ];
    if ( get_post_type( $uk ) !== 'investigation' || get_post_status( $uk ) !== 'publish' || ! get_post_meta( $uk, '_offside_design_demo', true ) || ! offside_wf_can_work( $uk ) ) { throw new RuntimeException( 'Demo source is unavailable; refusing to change existing content.' ); }
    $existing = (int) pll_get_post( $uk, 'en' );
    if ( $existing && $existing !== (int) ( $manifest['posts']['en'][ $index ] ?? 0 ) ) { throw new RuntimeException( 'A source already has an English translation outside this manifest; it was preserved.' ); }
}
$base_time = min( time() - 120, strtotime( get_post_field( 'post_date_gmt', $manifest['posts']['en'][0] ) . ' UTC' ) ?: time() - 120 );
try {
    foreach ( $titles as $index => $title ) {
        if ( empty( $manifest['posts']['en'][ $index ] ) ) {
            offside_design_seed_role( 'journalist' );
            $content = offside_design_seed_p( 'DEMONSTRATION STORY. All events, organisations and data are fictional.' ) . offside_design_seed_h( 'The question that starts a review' ) . offside_design_seed_p( $leads[ $index ] ) . offside_design_seed_p( 'This story belongs to Offside’s demonstration edition. It shows how a headline, introduction, topic, date and illustration work together in a readable editorial page. It describes no actual organisation, contains no genuine documents and makes no allegation. Before real publication the editorial team must replace it with verified reporting and appropriate source material.' ) . offside_design_seed_h( 'A method, not a verdict' ) . offside_design_seed_p( 'In this fictional model, comparing a plan with a later report creates questions rather than automatic conclusions. A useful explanation identifies the purpose of each document, keeps its date and unit visible, and states what remains unknown. A repeated name or a shared date does not establish causation. The reader should be able to tell an observation from an inference without decoding the layout.' ) . offside_design_seed_list( array( 'Define the question before starting the review.', 'Compare equivalent dates, units and document versions.', 'Separate an established fact from an inference.', 'State which information is missing before drawing a conclusion.' ) ) . offside_design_seed_p( 'Every detail on this page is synthetic. The illustration was generated for the design review and does not depict the event described. The related links lead to other demonstration stories, not corroborating evidence. The sample exists to assess Offside’s visual presentation while preserving a clear boundary between a finished layout and real journalism.' );
            $stamp = $base_time - $index * 60;
            $id = offside_design_seed_result( wp_insert_post( wp_slash( array( 'post_type' => 'investigation', 'post_status' => 'draft', 'post_author' => get_current_user_id(), 'post_title' => $title, 'post_name' => 'demo-story-' . ( $index + 1 ) . '-en', 'post_content' => $content, 'post_excerpt' => $leads[ $index ], 'post_date' => wp_date( 'Y-m-d H:i:s', $stamp ), 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $stamp ), 'meta_input' => array( '_offside_fixture' => 'design-v1', '_offside_design_demo' => 1, '_offside_key_findings' => "Demonstration data establishes no real event.\nComparisons require a date, unit and context.\nA conclusion should state the limits of what is known.", '_offside_caption_override' => true, '_offside_image_caption' => 'Generated illustration for a fictional demonstration story.', '_offside_related_ids' => array_values( array_slice( $manifest['posts']['en'], 0, 3 ) ) ) ) ), true ) );
            pll_set_post_language( $id, 'en' ); wp_set_object_terms( $id, array( $manifest['topics'][ $topics[ $index ] ]['en'] ), 'investigation_topic' ); set_post_thumbnail( $id, $manifest['media']['en'][ $images[ $index ] ] );
            pll_save_post_translations( array( 'uk' => $manifest['posts']['uk'][ $index ], 'en' => $id ) );
            $manifest['posts']['en'][ $index ] = $id; $manifest['english_extension_pending'][ $index ] = offside_wf_hash( $id ); offside_design_seed_checkpoint();
        }
        $id = (int) $manifest['posts']['en'][ $index ];
        if ( get_post_status( $id ) !== 'publish' ) {
            if ( empty( $manifest['english_extension_pending'][ $index ] ) || offside_wf_hash( $id ) !== $manifest['english_extension_pending'][ $index ] ) { throw new RuntimeException( 'An unpublished extension story changed after preparation; its edits were preserved.' ); }
            offside_design_seed_publish( $id );
        }
        unset( $manifest['english_extension_pending'][ $index ] ); offside_design_seed_checkpoint();
    }
    ksort( $manifest['posts']['en'] ); $manifest['version'] = 2; $manifest['english_extended_at'] = gmdate( DATE_ATOM ); offside_design_seed_checkpoint();
    echo "English demonstration extended to nine published stories through Journalist/Editor/Publisher. Existing stories, canaries, Pages and homepage settings preserved.\n";
} catch ( Throwable $error ) { $manifest['english_extension_error'] = $error->getMessage(); offside_design_seed_checkpoint(); throw $error; }
