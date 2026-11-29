<?php
/** Synthetic legacy-state rehearsal and read-only verification after explicit repair. */
if ( PHP_SAPI !== 'cli' ) { exit(1); }
define( 'OFFSIDE_EDITORIAL_MFA', true );
require __DIR__ . '/page-media-test-helpers.php';
function lr_hash( $s ) { return hash( 'sha256', wp_json_encode( array_intersect_key( $s, array_flip( array( 'core','meta','terms','language','media','caption','author_name' ) ) ) ) ); }
function lr_create( $label, $content ) {
    $r = wf_http( 'journalist', '/wp-json/wp/v2/investigations', 'POST', array( 'title' => 'SYNTHETIC LOCAL-01 MIGRATION ' . $label, 'content' => $content, 'status' => 'draft' ) );
    wf_check( $r['status'] === 201, 'Marked migration fixture created: ' . $label ); $id = $r['json']['id'];
    offside_wf_internal( function () use ( $id ) { pll_set_post_language( $id, 'uk' ); update_post_meta( $id, '_offside_fixture', 'local-01-migration' ); } ); return $id;
}
$file = $local . '/audit/local-01-repair-baseline.json'; $mode = $argv[1] ?? '';
try {
    if ( $mode === 'setup' ) {
        $before = json_decode( file_get_contents( $local . '/audit/local-01-before.json' ), true, 512, JSON_THROW_ON_ERROR );
        $source = $before['fixtures']['uk']; $image = $before['fixtures']['original']; $alias = $before['fixtures']['alias'];
        $content = get_post_field( 'post_content', $source );
        $unaffected = lr_create( 'UNAFFECTED ' . gmdate('YmdHis'), $content ); wf_cycle( $unaffected );
        $late_alias = offside_wf_internal(function()use($image,$accounts){$a=wp_insert_attachment(array('post_title'=>'SYNTHETIC LATE UNSELECTED ALIAS','post_excerpt'=>'LATE_ALIAS_PRIVATE','post_status'=>'inherit','post_mime_type'=>'image/png','post_author'=>$accounts['journalist']['id']),get_attached_file($image),0);wp_update_attachment_metadata($a,wp_get_attachment_metadata($image));return $a;});
        clean_post_cache($unaffected);wf_check(get_post_meta($unaffected,'_offside_wf_approval',true)===offside_wf_hash($unaffected),'Adding an unselected alias after approval does not change the selected snapshot fingerprint');
        $legacy = lr_create( 'LEGACY-IMPORTED ' . gmdate('YmdHis'), $content ); wf_cycle( $legacy );
        // Reconstruct exactly the legacy resolver payload on this marked synthetic
        // object only. Native roles/MFA/approval actions above are never bypassed.
        offside_wf_internal( function () use ( $legacy, $alias ) {
            $s = get_post_meta( $legacy, '_offside_wf_candidate', true ); $s['media'][$alias] = offside_wf_media( $alias ); ksort($s['media']); $s['hash'] = lr_hash($s);
            update_post_meta( $legacy, '_offside_wf_candidate', $s ); update_post_meta( $legacy, '_offside_wf_approval', $s['hash'] ); update_post_meta( $legacy, '_offside_wf_reviewed', $s['hash'] );
            update_post_meta( $alias, '_offside_media_bindings', array_values( array_unique( array_merge( (array)get_post_meta( $alias, '_offside_media_bindings', true ), array($legacy) ) ) ) );
        } );
        $change = wf_action_test( 'journalist', $source, 'start_change' )['id']; wf_cycle($change);
        $baseline = array( 'source' => $source, 'image' => $image, 'alias' => $alias, 'unaffected' => $unaffected, 'unaffected_hash' => offside_wf_hash($unaffected), 'legacy' => $legacy, 'change' => $change, 'change_hash' => offside_wf_hash($change), 'public' => array(), 'files' => array(), 'grants' => offside_media_grants(true) );
        global $wpdb;
        foreach ( $wpdb->get_col("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_offside_wf_public'") as $id ) {
            $s = get_post_meta($id,'_offside_wf_public',true); $copy=$s; unset($copy['media'],$copy['hash']); $baseline['public'][$id]=array('content_hash'=>hash('sha256',serialize($copy)),'old_hash'=>$s['hash']);
        }
        foreach ( array(1464,$source,12,17) as $id ) { $r=wf_http('anon',get_permalink($id)); if($r['status']===200){$baseline['html'][$id]=hash('sha256',$r['body']);} }
        foreach ( offside_media_catalog() as $relative=>$ids ) { $path=wp_upload_dir()['basedir'].'/'.$relative; if(is_file($path)){$baseline['files'][$relative]=hash_file('sha256',$path);} }
        file_put_contents($file,wp_json_encode($baseline,JSON_PRETTY_PRINT)); echo "Legacy fixture baseline prepared; no existing content modified.\n";
    } elseif ( $mode === 'verify' ) {
        $b=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
        foreach($b['public'] as $id=>$old){$s=get_post_meta($id,'_offside_wf_public',true);unset($s['media'],$s['hash']);wf_check(hash('sha256',serialize($s))===$old['content_hash'],'Existing public content/rendered HTML/SEO/terms/language preserved #'.$id);}
        foreach($b['html'] as $id=>$hash){wf_check(hash('sha256',wf_http('anon',get_permalink($id))['body'])===$hash,'Existing complete public HTTP HTML unchanged #'.$id);}
        foreach($b['files'] as $path=>$hash){wf_check(hash_file('sha256',wp_upload_dir()['basedir'].'/'.$path)===$hash,'Existing raw original/derivative unchanged '.$path);}
        $locks=offside_media_grants(true);wf_check($locks['files']===$b['grants']['files'],'Every existing public byte grant preserved exactly');
        foreach(array(1470,$b['alias']) as $alias){
            wf_check(!offside_media_public($alias),'Legacy erroneous record grant revoked #'.$alias);
            foreach(array('anon','journalist_other') as $who){$r=wf_http($who,'/wp-json/wp/v2/media/'.$alias);wf_check($r['status']>=400&&!str_contains($r['body'],'UNSELECTED'),'Legacy alias metadata closed for '.$who.' #'.$alias);}
        }
        wf_check(get_post_status($b['unaffected'])==='offside_approved'&&get_post_meta($b['unaffected'],'_offside_wf_approval',true)===$b['unaffected_hash']&&offside_wf_hash($b['unaffected'])===$b['unaffected_hash'],'Unaffected existing Approved and its fingerprint preserved');
        wf_check(get_post_status($b['legacy'])==='draft'&&!get_post_meta($b['legacy'],'_offside_wf_approval',true)&&!get_post_meta($b['legacy'],'_offside_wf_reviewed',true)&&!get_post_meta($b['legacy'],'_offside_wf_candidate',true),'Legacy contaminated Approved reset to Draft without silently re-approving');
        $s=get_post_meta($b['source'],'_offside_wf_public',true);
        wf_check(get_post_meta($b['change'],'_offside_wf_base',true)===$s['hash']&&get_post_meta($b['change'],'_offside_wf_approval',true)===$b['change_hash'],'Valid active change base follows only its own repaired public snapshot; approval unchanged');
        foreach($b['grants']['ids'] as $id=>$_){if(in_array((int)$id,array(1470,(int)$b['alias']),true)){continue;}wf_check(!empty($locks['ids'][$id]),'Legitimate existing record grant retained #'.$id);}
        foreach(array($b['image'],1469,23,24) as $id){$r=wf_http('anon',wp_get_attachment_url($id));$clean=offside_clean_cached(get_attached_file($id));wf_check($r['status']===200&&!is_wp_error($clean)&&hash('sha256',$r['body'])===$clean['sha256'],'Existing selected file/UK-EN alias still serves certified bytes #'.$id);}
        wf_action_test('publisher',$b['change'],'publish');wf_check(!offside_media_public($b['alias']),'Applying existing valid Approved after repair cannot reintroduce old alias grant');
        offside_wf_internal(function()use($b){$s=get_post_meta($b['unaffected'],'_offside_wf_candidate',true);$s['media'][$b['alias']]=offside_wf_media($b['alias']);ksort($s['media']);update_post_meta($b['unaffected'],'_offside_wf_candidate',$s);});
        $reject=wf_http('publisher','/wp-json/offside/v1/workflow/'.$b['unaffected'],'POST',array('operation'=>'publish'));
        clean_post_cache($b['unaffected']);offside_media_grants(true);
        wf_check($reject['status']===409&&get_post_status($b['unaffected'])==='draft'&&!offside_media_public($b['alias']),'Snapshot payload integrity guard rejects a contaminated stored candidate even with a current approval hash');
        $report['status']='passed';file_put_contents($local.'/audit/local-01-repair-verification.json',wp_json_encode($report,JSON_PRETTY_PRINT));echo 'Repair verification: '.count($report['checks'])."; passed\n";
    } else {throw new RuntimeException('Choose setup or verify.');}
} catch(Throwable $e){$report['status']='failed';$report['error']=$e->getMessage();file_put_contents($local.'/audit/local-01-repair-verification.json',wp_json_encode($report,JSON_PRETTY_PRINT));fwrite(STDERR,'FAIL: '.$e->getMessage()."\n");exit(1);}
