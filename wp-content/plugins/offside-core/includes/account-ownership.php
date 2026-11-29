<?php
defined( 'ABSPATH' ) || exit;

function offside_account_dependencies( $id ) {
    global $wpdb;
    $posts = $wpdb->get_results( $wpdb->prepare(
        "SELECT p.ID, p.post_type, p.post_status, EXISTS (SELECT 1 FROM {$wpdb->postmeta} m
            WHERE m.post_id = p.ID AND m.meta_key = '_offside_wf_applied' AND m.meta_value <> '') AS applied
        FROM {$wpdb->posts} p WHERE p.post_author = %d ORDER BY p.ID", $id
    ), ARRAY_A );
    if ( $wpdb->last_error ) { throw new RuntimeException( 'Unable to inspect authored content.' ); }
    $owners = $wpdb->get_col( $wpdb->prepare(
        "SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
        WHERE p.post_type = 'offside_change' AND m.meta_key = '_offside_wf_owner' AND m.meta_value = %s ORDER BY p.ID", (string) $id
    ) );
    if ( $wpdb->last_error ) { throw new RuntimeException( 'Unable to inspect editorial ownership.' ); }
    $links = $wpdb->get_col( $wpdb->prepare(
        "SELECT link_id FROM {$wpdb->links} WHERE link_owner = %d ORDER BY link_id", $id
    ) );
    if ( $wpdb->last_error ) { throw new RuntimeException( 'Unable to inspect link ownership.' ); }

    $revisions = array();
    $authored = array();
    $archived = array();
    foreach ( $posts as $post ) {
        $post['ID'] = (int) $post['ID'];
        if ( $post['post_type'] === 'revision' ) { $revisions[] = $post['ID']; }
        elseif ( $post['post_type'] === 'offside_change' && $post['applied'] ) { $archived[] = $post['ID']; }
        else { unset( $post['applied'] ); $authored[] = $post; }
    }
    return array(
        'authored' => $authored, 'editorial_owners' => array_map( 'intval', $owners ),
        'links' => array_map( 'intval', $links ), 'historical_revisions' => $revisions, 'applied_changes' => $archived,
    );
}

function offside_account_has_dependencies( $plan ) {
    return $plan['authored'] || $plan['editorial_owners'] || $plan['links'];
}

// Runs before core touches posts, attachments, user meta or links.
add_action( 'delete_user', function ( $id, $reassign ) {
    if ( ! offside_wf_enabled() ) { return; }
    offside_wf_lock();
    try { $plan = offside_account_dependencies( $id ); }
    catch ( RuntimeException $error ) { offside_wf_deny( $error->getMessage() ); }
    if ( offside_account_has_dependencies( $plan ) ) {
        offside_wf_deny( 'Перенесіть залежні матеріали й вкладення через процедуру Offside до видалення акаунта. / Transfer dependent content with Offside before deleting this account.' );
    }
    if ( $reassign !== null && ( $plan['historical_revisions'] || $plan['applied_changes'] ) ) {
        offside_wf_deny( 'Після перевірки перенесення видаліть лише акаунт. Штатне перепризначення змінило б авторів архівних ревізій. / After verifying the transfer, delete the account without reassignment to preserve historical authors.' );
    }
}, PHP_INT_MIN, 2 );

add_filter( 'post_types_to_delete_with_user', function ( $types ) {
    return offside_wf_enabled() ? array_diff( $types, array( 'revision', 'offside_change' ) ) : $types;
} );

function offside_account_verify_recipient( $id, $recipient ) {
    $type = get_post_type( $id );
    if ( $type === 'attachment' ) {
        return user_can( $recipient, 'upload_files' ) && offside_media_can_read_private( $id, $recipient );
    }
    if ( offside_wf_type( $id ) ) { return offside_wf_can_work( $id, $recipient ); }
    return user_can( $recipient, 'edit_post', $id );
}

function offside_account_plan_token( $source, $recipient, $plan ) {
    return hash( 'sha256', wp_json_encode( array( $source, $recipient, $plan ) ) );
}

function offside_account_transfer( $source, $recipient, $expected ) {
    global $wpdb;
    offside_wf_lock();
    if ( $source === $recipient || ! get_userdata( $source ) || ! get_userdata( $recipient )
        || get_user_meta( $recipient, 'wp_2fa_enabled_methods', true ) !== 'totp' ) {
        throw new RuntimeException( 'The source and the enrolled recipient must be distinct existing accounts.' );
    }
    $plan = offside_account_dependencies( $source );
    if ( ! hash_equals( offside_account_plan_token( $source, $recipient, $plan ), $expected ) ) {
        throw new RuntimeException( 'Ownership dependencies changed. Inspect the plan again.' );
    }
    $affected = array_unique( array_merge( array_column( $plan['authored'], 'ID' ), $plan['editorial_owners'] ) );
    $reset = array();
    if ( $wpdb->query( 'START TRANSACTION' ) === false ) {
        throw new RuntimeException( 'Unable to start the ownership transfer.' );
    }
    try {
        foreach ( $plan['authored'] as $post ) {
            $id = $post['ID'];
            if ( $wpdb->update( $wpdb->posts, array( 'post_author' => $recipient ), array( 'ID' => $id, 'post_author' => $source ),
                array( '%d' ), array( '%d', '%d' ) ) !== 1 ) {
                throw new RuntimeException( 'Could not reassign authored item #' . $id . '.' );
            }
            // post_author is part of the reviewed payload. Historical candidates and
            // the live snapshot (including its frozen byline) remain byte-for-byte.
            if ( ! in_array( $post['post_type'], array( 'investigation', 'offside_change' ), true )
                || ! in_array( $post['post_status'], array( 'pending', 'offside_approved' ), true )
                || get_post_meta( $id, '_offside_wf_applied', true ) ) { continue; }
            if ( $post['post_status'] === 'offside_approved' && $wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ),
                array( 'ID' => $id, 'post_status' => 'offside_approved' ), array( '%s' ), array( '%d', '%s' ) ) !== 1 ) {
                throw new RuntimeException( 'Could not reset outdated approval for #' . $id . '.' );
            }
            foreach ( array( '_offside_wf_reviewed', '_offside_wf_approval', '_offside_wf_candidate' ) as $key ) {
                if ( $wpdb->delete( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => $key ), array( '%d', '%s' ) ) === false ) {
                    throw new RuntimeException( 'Unable to clear outdated review state for #' . $id . '.' );
                }
            }
            $reset[] = $id;
        }
        foreach ( $plan['editorial_owners'] as $id ) {
            if ( $wpdb->update( $wpdb->postmeta, array( 'meta_value' => (string) $recipient ),
                array( 'post_id' => $id, 'meta_key' => '_offside_wf_owner', 'meta_value' => (string) $source ),
                array( '%s' ), array( '%d', '%s', '%s' ) ) !== 1 ) {
                throw new RuntimeException( 'Could not transfer editorial ownership for #' . $id . '.' );
            }
        }
        foreach ( $plan['links'] as $id ) {
            if ( $wpdb->update( $wpdb->links, array( 'link_owner' => $recipient ), array( 'link_id' => $id, 'link_owner' => $source ),
                array( '%d' ), array( '%d', '%d' ) ) !== 1 ) {
                throw new RuntimeException( 'Could not transfer link #' . $id . '.' );
            }
        }
        foreach ( $affected as $id ) {
            clean_post_cache( $id );
            if ( ! offside_account_verify_recipient( $id, $recipient ) ) {
                throw new RuntimeException( 'The receiving role lacks access to item #' . $id . '. Transfer rolled back.' );
            }
        }
        if ( offside_account_has_dependencies( offside_account_dependencies( $source ) ) ) {
            throw new RuntimeException( 'Account still has operational dependencies. Transfer rolled back.' );
        }
        if ( $wpdb->query( 'COMMIT' ) === false ) { throw new RuntimeException( 'Unable to commit ownership transfer.' ); }
    } catch ( Throwable $error ) {
        $wpdb->query( 'ROLLBACK' );
        throw $error;
    } finally {
        foreach ( $affected as $id ) { clean_post_cache( $id ); }
        foreach ( $plan['links'] as $id ) { clean_bookmark_cache( $id ); }
    }
    return $plan + array( 'review_state_reset' => $reset );
}
