<?php
/** Verify scoped editorial lists on a patched isolated WordPress restore. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'OFFSIDE_EDITORIAL_MFA', true );
require __DIR__ . '/page-media-test-helpers.php';
if ( ! isset( $offside_restore ) || ! function_exists( 'offside_editorial_list_counts' ) ) {
    throw new RuntimeException( 'A patched isolated restore is required.' );
}

function sec07_draft( $role, $title, $content, $lang ) {
    $response = wf_http( $role, '/wp-json/wp/v2/investigations', 'POST', array( 'title' => $title, 'content' => '<p>' . esc_html( $content ) . '</p>', 'status' => 'draft' ) );
    wf_check( $response['status'] === 201, 'Created a synthetic ' . $lang . ' investigation' );
    $id = (int) $response['json']['id'];
    offside_wf_internal( function () use ( $id, $lang ) {
        pll_set_post_language( $id, $lang );
        update_post_meta( $id, '_offside_fixture', 'sec-07' );
    } );
    return $id;
}

function sec07_list( $role, $args = array(), $type = 'investigation' ) {
    $response = wf_http( $role, '/wp-admin/edit.php?' . http_build_query( array( 'post_type' => $type ) + $args ) );
    $doc = new DOMDocument();
    @$doc->loadHTML( '<?xml encoding="UTF-8">' . $response['body'] );
    $xpath = new DOMXPath( $doc );
    $rows = array();
    foreach ( $xpath->query( '//tbody[@id="the-list"]/tr[starts-with(@id,"post-")]' ) as $node ) {
        $rows[ (int) substr( $node->getAttribute( 'id' ), 5 ) ] = trim( $node->textContent );
    }
    $views = array();
    foreach ( $xpath->query( '//ul[contains(concat(" ",normalize-space(@class)," ")," subsubsub ")]/li' ) as $item ) {
        $count = $xpath->query( './/span[@class="count"]', $item )->item( 0 );
        if ( $count ) { $views[ $item->getAttribute( 'class' ) ] = (int) preg_replace( '/[^0-9]/', '', $count->textContent ); }
    }
    $total = $xpath->query( '(//span[@class="displaying-num"])[1]' )->item( 0 );
    $months = array();
    foreach ( $xpath->query( '//select[@id="filter-by-date"]/option' ) as $option ) { $months[] = $option->getAttribute( 'value' ); }
    return array( 'status' => $response['status'], 'rows' => $rows, 'views' => $views, 'body' => $response['body'],
        'months' => $months,
        'total' => $total ? (int) preg_replace( '/[^0-9]/', '', $total->textContent ) : count( $rows ),
        'inline_nonce' => $xpath->query( '//input[@name="_inline_edit"]' )->item( 0 )?->getAttribute( 'value' ) );
}

function sec07_rows( $result ) { return array_keys( $result['rows'] ); }

function sec07_refresh( $role, $nonce, $source, $related ) {
    return wf_http( $role, '/wp-admin/admin-ajax.php', 'POST', array( 'action' => 'pll_update_post_rows', '_pll_nonce' => $nonce,
        'pll_ajax_backend' => 1, 'post_type' => 'investigation', 'post_id' => $source, 'screen' => 'edit-investigation', 'translations' => implode( ',', $related ) ), true );
}

function sec07_date( $id, $date ) {
    offside_wf_internal( fn() => wp_update_post( array( 'ID' => $id, 'post_date' => $date, 'post_date_gmt' => get_gmt_from_date( $date ), 'edit_date' => true ) ) );
}

$author_a = (int) $accounts['journalist']['id'];
$author_b = (int) $accounts['journalist_other']['id'];
$old_per_page = get_user_meta( $author_a, 'edit_investigation_per_page', true );
$per_page_existed = metadata_exists( 'user', $author_a, 'edit_investigation_per_page' );
$exit = 0;
try {
    update_user_meta( $author_a, 'edit_investigation_per_page', 2 );
    $run = bin2hex( random_bytes( 4 ) );
    $shared = 'sec07common' . $run;
    $own = array(
        'draft' => sec07_draft( 'journalist', $shared . ' A Draft', 'Own draft', 'uk' ),
        'pending' => sec07_draft( 'journalist', $shared . ' A Review', 'Own review', 'en' ),
        'offside_approved' => sec07_draft( 'journalist', $shared . ' A Approved', 'Own approved', 'uk' ),
    );
    sec07_date( $own['draft'], '1997-03-15 12:00:00' );
    wf_action_test( 'journalist', $own['pending'], 'submit' );
    wf_cycle( $own['offside_approved'] );

    $public_marker = 'sec07public' . $run;
    $published = sec07_draft( 'journalist_other', $public_marker . ' UK', 'Approved UK state', 'uk' );
    $en = sec07_draft( 'journalist_other', $public_marker . ' EN', 'Approved EN state', 'en' );
    offside_wf_internal( fn() => pll_save_post_translations( array( 'uk' => $published, 'en' => $en ) ) );
    foreach ( array( $published, $en ) as $id ) {
        wf_cycle( $id, 'journalist_other' );
        wf_action_test( 'publisher', $id, 'publish' );
    }
    $all = array( 'all_posts' => 1, 'lang' => 'all' );
    $before = sec07_list( 'journalist', $all );
    $changes_before = sec07_list( 'journalist', $all, 'offside_change' );
    $count_keys = array( 'all', 'mine', 'draft', 'pending', 'offside_approved', 'publish', 'uk', 'en' );
    wf_check( $before['status'] === 200 && ! array_diff( $count_keys, array_keys( $before['views'] ) ), 'Status and UK/EN counters are visible and testable' );

    $closed_title = 'sec07closedtitle' . $run;
    $closed_text = 'sec07closedtext' . $run;
    $foreign = array(
        'draft' => sec07_draft( 'journalist_other', $closed_title . ' Draft', $closed_text . ' ' . $shared, 'uk' ),
        'pending' => sec07_draft( 'journalist_other', $closed_title . ' Review', $closed_text . ' ' . $shared, 'en' ),
        'offside_approved' => sec07_draft( 'journalist_other', $closed_title . ' Approved', $closed_text . ' ' . $shared, 'uk' ),
    );
    sec07_date( $foreign['draft'], '1997-02-15 12:00:00' );
    wf_action_test( 'journalist_other', $foreign['pending'], 'submit' );
    wf_cycle( $foreign['offside_approved'], 'journalist_other' );
    $change = (int) wf_action_test( 'journalist_other', $published, 'start_change' )['id'];
    $own_change_source = sec07_draft( 'journalist', 'SEC-07 owned public ' . $run, 'Own published source', 'uk' );
    wf_cycle( $own_change_source );
    wf_action_test( 'publisher', $own_change_source, 'publish' );
    $own_change = (int) wf_action_test( 'journalist', $own_change_source, 'start_change' )['id'];
    $revision_title = 'sec07revisiontitle' . $run;
    $revision_text = 'sec07revisiontext' . $run;
    wf_check( wf_rest( 'journalist_other', $change, array( 'title' => $revision_title, 'content' => '<p>' . $revision_text . '</p>' ), true )['status'] === 200, 'Saved synthetic revision of public material' );
    wf_cycle( $change, 'journalist_other' );

    $after = sec07_list( 'journalist', $all );
    $delta = array( 'all' => 1, 'mine' => 1, 'publish' => 1, 'uk' => 1 ); // Only A's new publication changes public/own totals.
    foreach ( $count_keys as $key ) {
        wf_check( ( $after['views'][ $key ] ?? 0 ) === $before['views'][ $key ] + ( $delta[ $key ] ?? 0 ), "$key counts omit newly created foreign private investigations" );
    }
    $date_view = sec07_list( 'journalist', $all + array( 'm' => 199702, 's' => $closed_text ) );
    wf_check( in_array( '199703', $after['months'], true ) && ! in_array( '199702', $after['months'], true )
        && $date_view['status'] === 200 && ! sec07_rows( $date_view ) && $date_view['total'] === 0,
        'Date dropdown and date filter omit the month of the foreign draft' );
    $default = sec07_list( 'journalist' );
    wf_check( $default['status'] === 200 && ! array_intersect( sec07_rows( $default ), $foreign ) && sec07_rows( $default ), 'Default list keeps visible records and omits foreign private rows' );
    foreach ( $own as $stage => $id ) {
        $filtered = sec07_list( 'journalist', $all + array( 'post_status' => $stage, 's' => $shared ) );
        wf_check( $filtered['status'] === 200 && sec07_rows( $filtered ) === array( $id ) && $filtered['total'] === 1, "Stage $stage returns only A's own matching row and total" );
    }
    foreach ( array( $closed_title, $closed_text, $revision_title, $revision_text ) as $marker ) {
        $hit = sec07_list( 'journalist', $all + array( 's' => $marker ) );
        wf_check( $hit['status'] === 200 && ! sec07_rows( $hit ) && $hit['total'] === 0, 'Searching a closed title or body yields zero visible results' );
    }
    foreach ( array( 'uk' => $published, 'en' => $en ) as $lang => $id ) {
        $view = sec07_list( 'journalist', array( 'author' => $author_b, 'lang' => $lang, 'all_posts' => 1, 's' => $public_marker ) );
        wf_check( $view['status'] === 200 && sec07_rows( $view ) === array( $id ) && str_contains( $view['rows'][ $id ], $public_marker )
            && ! str_contains( $view['rows'][ $id ], $revision_title ), 'Author and language filter keeps only the corresponding public release' );
        $hidden = sec07_list( 'journalist', array( 'author' => $author_b, 'lang' => $lang, 'all_posts' => 1, 's' => $closed_text ) );
        wf_check( $hidden['status'] === 200 && ! sec07_rows( $hidden ) && $hidden['total'] === 0, 'Author and language filter cannot expand search to foreign drafts' );
    }
    $page1 = sec07_list( 'journalist', $all + array( 's' => $shared, 'paged' => 1 ) );
    $page2 = sec07_list( 'journalist', $all + array( 's' => $shared, 'paged' => 2 ) );
    $paged = array_merge( sec07_rows( $page1 ), sec07_rows( $page2 ) );
    wf_check( $page1['status'] === 200 && $page2['status'] === 200 && count( $page1['rows'] ) === 2 && count( $page2['rows'] ) === 1
        && $page1['total'] === 3 && $page2['total'] === 3 && ! array_diff( $own, $paged ), 'Two pages and found-count contain exactly the three allowed matches' );

    $changes = sec07_list( 'journalist', $all, 'offside_change' );
    $closed_change = sec07_list( 'journalist', $all + array( 's' => $revision_text, 'post_status' => 'offside_approved' ), 'offside_change' );
    wf_check( in_array( $own_change, sec07_rows( $changes ), true ) && ! in_array( $change, sec07_rows( $changes ), true ) && ! sec07_rows( $closed_change ), 'Revision list and search are restricted to the workflow owner' );
    wf_check( ( $changes['views']['offside_approved'] ?? 0 ) === ( $changes_before['views']['offside_approved'] ?? 0 )
        && $changes['views']['all'] === ( $changes_before['views']['all'] ?? 0 ) + 1, 'Foreign Approved revision leaves the revision counts unchanged' );

    foreach ( array( 'editor', 'publisher', 'admin' ) as $role ) {
        foreach ( $foreign as $stage => $id ) {
            $result = sec07_list( $role, $all + array( 's' => $closed_text, 'post_status' => $stage ) );
            wf_check( $result['status'] === 200 && sec07_rows( $result ) === array( $id ) && $result['total'] === 1 && ( $result['views'][ $stage ] ?? 0 ) > 0,
                "$role retains access to $stage search rows and status counts" );
        }
        $result = sec07_list( $role, $all + array( 's' => $revision_text, 'post_status' => 'offside_approved' ), 'offside_change' );
        wf_check( sec07_rows( $result ) === array( $change ) && $result['total'] === 1, "$role retains the authorized revision queue" );
        $date = sec07_list( $role, $all + array( 'm' => 199702, 's' => $closed_text ) );
        wf_check( in_array( '199702', $date['months'], true ) && sec07_rows( $date ) === array( $foreign['draft'] ), "$role retains the authorized date filter" );
    }

    foreach ( array( 'investigations' => array( $foreign['draft'], 'draft' ), 'investigation-changes' => array( $change, 'offside_approved' ) ) as $route => $target ) {
        $reply = wf_http( 'journalist', '/wp-json/wp/v2/' . $route . '?' . http_build_query( array( 'context' => 'edit', 'status' => $target[1], 'include' => $target[0] ) ) );
        wf_check( $reply['status'] === 200 && $reply['json'] === array() && (int) ( $reply['headers']['x-wp-total'] ?? -1 ) === 0,
            "REST $route excludes foreign rows and their totals" );
    }
    $own_rest = wf_http( 'journalist', '/wp-json/wp/v2/investigations?context=edit&status=draft&include=' . $own['draft'] );
    wf_check( $own_rest['status'] === 200 && ( $own_rest['json'][0]['id'] ?? 0 ) === $own['draft'] && (int) $own_rest['headers']['x-wp-total'] === 1, 'REST edit collection retains A’s own editable draft' );

    $nonce_page = sec07_list( 'journalist', $all + array( 'post_status' => 'draft', 's' => $shared ) );
    wf_check( ! empty( $nonce_page['inline_nonce'] ), 'Native list provides the Polylang row refresh nonce' );
    $refresh = sec07_refresh( 'journalist', $nonce_page['inline_nonce'], $own['draft'], array( $own['draft'], $published, ...$foreign ) );
    $xml = @simplexml_load_string( $refresh['body'] );
    $refreshed = $xml ? array_map( static fn( $node ) => (int) $node, $xml->xpath( '//supplemental/post_id' ) ) : array();
    wf_check( $refresh['status'] === 200 && count( $refreshed ) === 2 && ! array_diff( array( $own['draft'], $published ), $refreshed )
        && ! str_contains( $refresh['body'], $closed_title ), 'Polylang row refresh returns permitted related rows and omits foreign private rows' );
    $denied_source = sec07_refresh( 'journalist', $nonce_page['inline_nonce'], $foreign['draft'], array( $published ) );
    wf_check( $denied_source['status'] === 403 && ! str_contains( $denied_source['body'], $closed_title ), 'Polylang rejects an inaccessible source before resolving related rows' );

    clean_post_cache( $published ); clean_post_cache( $en );
    $before_live = wf_http( 'anon', get_permalink( $published ) );
    $before_en = wf_http( 'anon', get_permalink( $en ) );
    wf_check( $before_live['status'] === 200 && str_contains( $before_live['body'], $public_marker . ' UK' ) && ! str_contains( $before_live['body'], $revision_text )
        && $before_en['status'] === 200 && str_contains( $before_en['body'], $public_marker . ' EN' ), 'Both language publications remain stable before apply' );
    wf_action_test( 'publisher', $change, 'publish' );
    $released = sec07_list( 'journalist', $all + array( 's' => $revision_text, 'author' => $author_b ) );
    wf_check( sec07_rows( $released ) === array( $published ) && str_contains( $released['rows'][ $published ], $revision_title ), 'Explicit apply makes the new content searchable as the same public record' );
    wf_check( wf_http( 'anon', get_permalink( $en ) )['body'] === $before_en['body'], 'Applying UK has no effect on EN' );
} catch ( Throwable $error ) {
    fwrite( STDERR, 'FAIL: ' . $error->getMessage() . "\n" );
    $exit = 1;
} finally {
    if ( $per_page_existed ) { update_user_meta( $author_a, 'edit_investigation_per_page', $old_per_page ); }
    else { delete_user_meta( $author_a, 'edit_investigation_per_page' ); }
}
if ( $exit ) { exit( $exit ); }
echo 'SEC-07 checks: ' . count( $report['checks'] ) . "; passed\n";
