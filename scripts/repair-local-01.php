<?php
/** Local-only, explicitly invoked metadata-grant repair. No files or MFA data are changed. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
require __DIR__ . '/load-local-wordpress.php';
function l01_hash( $v ) { return hash( 'sha256', serialize( $v ) ); }
function l01_snapshot_hash( $s ) { return hash( 'sha256', wp_json_encode( array_intersect_key( $s, array_flip( array( 'core', 'meta', 'terms', 'language', 'media', 'caption', 'author_name' ) ) ) ) ); }
function l01_explicit( $s ) {
    $ids = array_values( array_unique( array_filter( array_map( 'absint', array_merge( offside_media_explicit_ids( $s['core']['post_content'] ?? '' ), $s['meta']['_thumbnail_id'] ?? array(), $s['meta']['_offside_seo_image'] ?? array() ) ) ) ) );
    // A frozen global SEO default was also a deliberate selection. Its identity
    // may be absent from post meta; never infer it from today's mutable setting.
    if ( empty($s['meta']['_thumbnail_id'][0]) && empty($s['meta']['_offside_seo_image'][0]) && !empty($s['seo_image']['url']) ) {
        $matches = array(); foreach($s['media'] ?? array() as $id=>$m){if(($m['url']??'')===$s['seo_image']['url'] && ($m['alt']??'')===($s['seo_image']['alt']??'')){$matches[]=(int)$id;}}
        $ids = array_values(array_unique(array_merge($ids,$matches))); // Preserve ambiguous frozen SEO identity conservatively.
    }
    return $ids;
}
function l01_state() {
    global $wpdb;
    $posts = $wpdb->get_results( "SELECT * FROM {$wpdb->posts} ORDER BY ID", ARRAY_A );
    $meta = $wpdb->get_results( "SELECT * FROM {$wpdb->postmeta} ORDER BY meta_id", ARRAY_A );
    $option = $wpdb->get_row( "SELECT * FROM {$wpdb->options} WHERE option_name='offside_wf_media_locks'", ARRAY_A );
    return array( 'posts' => $posts, 'meta' => $meta, 'option' => $option );
}
function l01_plan() {
    $state = l01_state(); $posts = array_column( $state['posts'], null, 'ID' ); $meta = array(); $snapshots = array();
    foreach ( $state['meta'] as $row ) {
        $meta[$row['post_id']][$row['meta_key']][] = $row;
        if ( in_array( $row['meta_key'], array( '_offside_wf_public', '_offside_wf_candidate' ), true ) ) {
            $s = maybe_unserialize( $row['meta_value'] ); if ( is_array( $s ) && isset( $s['media'], $s['hash'] ) ) { $snapshots[$row['meta_id']] = array( 'row' => $row, 'value' => $s ); }
        }
    }
    $value = function ( $id, $key ) use ( $meta ) { return isset( $meta[$id][$key][0] ) ? maybe_unserialize( $meta[$id][$key][0]['meta_value'] ) : ''; };
    $keep = array(); $pruned = array(); $affected = array(); $pub_hashes = array(); $changes = array(); $invalidated = array();
    // Only public snapshots/applied archives and public Page history justify a public record grant.
    foreach ( $snapshots as $entry ) {
        $r = $entry['row']; $id = $r['post_id']; $s = $entry['value'];
        if ( $r['meta_key'] === '_offside_wf_public' || $value( $id, '_offside_wf_applied' ) ) { foreach ( l01_explicit( $s ) as $a ) { $keep[$a] = true; } }
    }
    foreach ( $posts as $p ) {
        $parent = $p['post_type'] === 'revision' ? ( $posts[$p['post_parent']] ?? array() ) : $p;
        if ( ( $parent['post_status'] ?? '' ) !== 'publish' || ( $parent['post_password'] ?? '' ) !== '' || ! in_array( $parent['post_type'] ?? '', array( 'page', 'investigation', 'post' ), true ) ) { continue; }
        foreach ( offside_media_explicit_ids( $p['post_content'] ) as $a ) { $keep[$a] = true; }
        foreach ( array( '_thumbnail_id', '_offside_seo_image' ) as $key ) { if ( $value( $p['ID'], $key ) ) { $keep[(int)$value( $p['ID'], $key )] = true; } }
    }
    foreach ( $snapshots as $mid => $entry ) {
        $r = $entry['row']; $id = (int)$r['post_id']; $s = $entry['value']; $selected = l01_explicit( $s ); $remove = array();
        foreach ( $s['media'] as $a => $media ) {
            if ( in_array( (int)$a, $selected, true ) ) { continue; }
            foreach ( $selected as $chosen ) {
                if ( isset( $s['media'][$chosen] ) && array_intersect_key( $media['files'] ?? array(), $s['media'][$chosen]['files'] ?? array() ) ) { $remove[] = (int)$a; break; }
            }
        }
        if ( ! $remove ) { continue; }
        foreach ( $remove as $a ) { unset( $s['media'][$a] ); $affected[$a][$id] = true; }
        $s['hash'] = l01_snapshot_hash( $s ); $pruned[$mid] = array( 'post' => $id, 'key' => $r['meta_key'], 'removed_records' => $remove );
        if ( $r['meta_key'] === '_offside_wf_public' ) { $pub_hashes[$id] = array( 'before' => $entry['value']['hash'], 'after' => $s['hash'] ); }
        $changes[$mid] = array( 'before' => $r, 'after' => array_merge( $r, array( 'meta_value' => maybe_serialize( $s ) ) ) );
        if ( $r['meta_key'] === '_offside_wf_candidate' ) {
            if ( $posts[$id]['post_status'] !== 'publish' && ! $value( $id, '_offside_wf_applied' ) ) { $invalidated[$id] = true; }
            else {
                foreach ( array( '_offside_wf_approval', '_offside_wf_reviewed' ) as $key ) {
                    if ( $value( $id, $key ) === $entry['value']['hash'] ) { foreach ( $meta[$id][$key] as $row ) { $changes[$row['meta_id']] = array( 'before' => $row, 'after' => array_merge( $row, array( 'meta_value' => $s['hash'] ) ) ); } }
                }
            }
        }
    }
    // Never refresh a stale approval; affected pending reviews require a new human cycle.
    foreach ( $invalidated as $id => $_ ) {
        foreach ( array( '_offside_wf_reviewed', '_offside_wf_approval', '_offside_wf_candidate' ) as $key ) {
            foreach ( $meta[$id][$key] ?? array() as $row ) { $changes[$row['meta_id']] = array( 'before' => $row, 'after' => null ); }
        }
    }
    foreach ( $meta as $id => $fields ) {
        $origin = (int)$value( $id, '_offside_wf_origin' );
        if ( isset( $pub_hashes[$origin] ) && $value( $id, '_offside_wf_base' ) === $pub_hashes[$origin]['before'] ) {
            foreach ( $fields['_offside_wf_base'] ?? array() as $row ) { $changes[$row['meta_id']] = array( 'before' => $row, 'after' => array_merge( $row, array( 'meta_value' => $pub_hashes[$origin]['after'] ) ) ); }
        }
    }
    $locks = maybe_unserialize( $state['option']['option_value'] ); $removed = array(); $bindings = array();
    foreach ( $affected as $a => $materials ) {
        if ( isset( $locks['ids'][$a] ) && empty( $keep[$a] ) ) { unset( $locks['ids'][$a] ); $removed[] = $a; }
        foreach ( $meta[$a]['_offside_media_bindings'] ?? array() as $row ) {
            $before = maybe_unserialize( $row['meta_value'] ); $after = array_values( array_filter( (array)$before, function ( $parent ) use ( $materials, $a ) { return empty( $materials[$parent] ) || in_array( $a, offside_wf_media_ids( $parent ), true ); } ) );
            if ( $after !== $before ) { $changes[$row['meta_id']] = array( 'before' => $row, 'after' => array_merge( $row, array( 'meta_value' => maybe_serialize( $after ) ) ) ); $bindings[$a] = array_values( array_diff( (array)$before, $after ) ); }
        }
    }
    // The byte grants, captions, content, language links, raw files and receipts are untouched.
    $post_changes = array(); foreach ( $invalidated as $id => $_ ) { if ( $posts[$id]['post_status'] === 'offside_approved' ) { $post_changes[$id] = array( 'before' => $posts[$id], 'after' => array_merge( $posts[$id], array( 'post_status' => 'draft' ) ) ); } }
    $unresolved = array();
    foreach ( $locks['ids'] ?? array() as $a => $_ ) {
        if ( ! empty( $keep[$a] ) ) { continue; }
        foreach ( offside_media_paths( $a ) as $path ) { if ( count( offside_media_catalog()[$path] ?? array() ) > 1 ) { $unresolved[] = (int)$a; break; } }
    }
    $after_option = array_merge( $state['option'], array( 'option_value' => maybe_serialize( $locks ) ) );
    return array( 'version' => 1, 'site' => home_url(), 'created' => gmdate( DATE_ATOM ), 'state_hash' => l01_hash( $state ), 'meta' => array_values( $changes ), 'posts' => array_values( $post_changes ), 'option' => array( 'before' => $state['option'], 'after' => $after_option ), 'summary' => array( 'removed_record_grants' => $removed, 'preserved_file_grants' => count( $locks['files'] ?? array() ), 'pruned_snapshots' => array_values( $pruned ), 'removed_bindings' => $bindings, 'invalidated_reviews' => array_keys( $invalidated ), 'public_hash_refs' => array_keys( $pub_hashes ), 'unresolved_shared_grants' => $unresolved ) );
}
function l01_write( $plan, $reverse = false ) {
    global $wpdb;
    $from = $reverse ? 'after' : 'before'; $to = $reverse ? 'before' : 'after';
    $wpdb->query( 'START TRANSACTION' );
    try {
        if ( ! $reverse && l01_hash( l01_state() ) !== $plan['state_hash'] ) { throw new RuntimeException( 'Site changed since plan. Create a new plan.' ); }
        foreach ( $plan['meta'] as $change ) {
            $id = $change['before']['meta_id']; $now = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->postmeta} WHERE meta_id=%d FOR UPDATE", $id ), ARRAY_A );
            if ( $now !== $change[$from] ) { throw new RuntimeException( 'Metadata changed; refusing overwrite at row ' . $id ); }
        }
        foreach ( $plan['posts'] as $change ) {
            $now = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE", $change['before']['ID'] ), ARRAY_A );
            if ( $now !== $change[$from] ) { throw new RuntimeException( 'Post changed; refusing overwrite.' ); }
        }
        $now = $wpdb->get_row( "SELECT * FROM {$wpdb->options} WHERE option_name='offside_wf_media_locks' FOR UPDATE", ARRAY_A );
        if ( $now !== $plan['option'][$from] ) { throw new RuntimeException( 'Grants changed; refusing overwrite.' ); }
        foreach ( $plan['meta'] as $change ) {
            $id = $change['before']['meta_id']; $row = $change[$to];
            if ( $row === null ) { $ok = $wpdb->delete( $wpdb->postmeta, array( 'meta_id' => $id ) ); }
            elseif ( $change[$from] === null ) { $ok = $wpdb->insert( $wpdb->postmeta, $row ); }
            else { $ok = $wpdb->update( $wpdb->postmeta, array( 'meta_value' => $row['meta_value'] ), array( 'meta_id' => $id ) ); }
            if ( $ok === false ) { throw new RuntimeException( 'Metadata write failed.' ); }
        }
        foreach ( $plan['posts'] as $change ) { if ( $wpdb->update( $wpdb->posts, array( 'post_status' => $change[$to]['post_status'] ), array( 'ID' => $change['before']['ID'] ) ) === false ) { throw new RuntimeException( 'Status write failed.' ); } }
        if ( $wpdb->update( $wpdb->options, array( 'option_value' => $plan['option'][$to]['option_value'] ), array( 'option_id' => $plan['option']['before']['option_id'] ) ) === false ) { throw new RuntimeException( 'Grant write failed.' ); }
        if ( $wpdb->query( 'COMMIT' ) === false ) { throw new RuntimeException( 'Commit failed.' ); }
        foreach ( $plan['meta'] as $change ) { clean_post_cache( (int)$change['before']['post_id'] ); }
        foreach ( $plan['posts'] as $change ) { clean_post_cache( (int)$change['before']['ID'] ); }
        wp_cache_delete( 'offside_wf_media_locks', 'options' ); offside_media_grants( true );
    } catch ( Throwable $e ) { $wpdb->query( 'ROLLBACK' ); throw $e; }
}
if ( ($argv[1] ?? '') === '--state-hash' ) { offside_wf_lock(); echo l01_hash(l01_state()) . "\n"; exit; }
try {
    $mode = $argv[1] ?? ''; $dir = realpath( $argv[2] ?? '' ); $root = realpath( dirname(__DIR__) . '/.local/backups/local-01' );
    if ( ! $dir || ! $root || ! offside_media_within( $dir, $root ) || $dir === $root ) { throw new RuntimeException( 'Use a private generation directory created by repair-local-01.ps1.' ); }
    offside_wf_lock();
    foreach ( array( $wpdb->posts, $wpdb->postmeta, $wpdb->options ) as $table ) {
        if ( strtoupper( (string)$wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table ) ) ) !== 'INNODB' ) { throw new RuntimeException( 'Repair requires transactional InnoDB tables.' ); }
    }
    if ( $mode === 'plan' ) {
        $plan = l01_plan(); if ( is_file( $dir . '/plan.json' ) ) { throw new RuntimeException( 'Generation already exists.' ); }
        $json = wp_json_encode( $plan, JSON_PRETTY_PRINT ); if ( file_put_contents( $dir . '/plan.json', $json ) !== strlen( $json ) ) { throw new RuntimeException( 'Cannot write recovery plan.' ); }
        file_put_contents( $dir . '/plan.sha256', hash( 'sha256', $json ) ); echo wp_json_encode( $plan['summary'], JSON_PRETTY_PRINT ) . "\n";
    } elseif ( in_array( $mode, array( 'apply', 'rollback' ), true ) ) {
        $json = file_get_contents( $dir . '/plan.json' ); if ( ! hash_equals( trim( file_get_contents( $dir . '/plan.sha256' ) ), hash( 'sha256', $json ) ) ) { throw new RuntimeException( 'Recovery plan checksum mismatch.' ); }
        $plan = json_decode( $json, true, 512, JSON_THROW_ON_ERROR ); if ( $plan['site'] !== home_url() || $plan['version'] !== 1 ) { throw new RuntimeException( 'Recovery plan environment mismatch.' ); }
        l01_write( $plan, $mode === 'rollback' ); file_put_contents( $dir . '/' . $mode . '.json', wp_json_encode( array( 'status' => 'passed', 'at' => gmdate(DATE_ATOM), 'summary' => $plan['summary'] ), JSON_PRETTY_PRINT ) ); echo strtoupper( $mode ) . " PASSED\n";
    } else { throw new RuntimeException( 'Choose plan, apply or rollback.' ); }
} catch ( Throwable $e ) { fwrite( STDERR, 'LOCAL-01 repair failed: ' . $e->getMessage() . "\n" ); exit(1); }
