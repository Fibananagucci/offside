<?php
/** CLI helpers. Never output row data, credentials or SQL statements. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
function recovery_db( $credentials, $port, $database = true ) {
    $c = json_decode( file_get_contents( $credentials ), true, 512, JSON_THROW_ON_ERROR );
    $db = new mysqli( '127.0.0.1', $c['db_user'], $c['db_password'], $database ? $c['db_name'] : '', $port ); $db->set_charset( 'utf8mb4' ); return $db;
}
function recovery_fingerprint( $db ) {
    $result = array();
    foreach ( $db->query( 'SHOW FULL TABLES' )->fetch_all() as $table ) {
        if ( $table[1] !== 'BASE TABLE' || ! preg_match( '/^[a-zA-Z0-9_]+$/', $table[0] ) ) { throw new RuntimeException( 'Only ordinary WordPress tables are supported by this recovery recipe.' ); }
        $name=$table[0]; $keys=$db->query( "SHOW KEYS FROM `$name` WHERE Key_name='PRIMARY'" )->fetch_all( MYSQLI_ASSOC ); usort( $keys, fn($a,$b)=>$a['Seq_in_index']<=>$b['Seq_in_index'] );
        if ( ! $keys ) { throw new RuntimeException( 'A table lacks a stable primary key.' ); }
        $order=implode( ',',array_map(fn($k)=>'`'.$k['Column_name'].'`',$keys) ); $rows=$db->query("SELECT * FROM `$name` ORDER BY $order", MYSQLI_USE_RESULT); $hash=hash_init('sha256'); $count=0;
        while ( $row=$rows->fetch_assoc() ) { hash_update($hash,serialize($row)); ++$count; } $rows->free();
        $result[$name]=array('rows'=>$count,'sha256'=>hash_final($hash));
    }
    ksort($result); return $result;
}
function recovery_wp_state() {
    global $wpdb;
    $state=array('posts'=>array(),'languages'=>array(),'roles'=>array());
    foreach($wpdb->get_results("SELECT ID,post_type,post_status FROM {$wpdb->posts} WHERE post_type IN ('investigation','offside_change','page') ORDER BY ID") as $p) {
        $id=(int)$p->ID; $row=array('type'=>$p->post_type,'status'=>$p->post_status,'lang'=>pll_get_post_language($id),'translations'=>pll_get_post_translations($id));
        if(offside_wf_type($id)) {
            $hash=offside_wf_hash($id); $row['current_hash']=$hash; $row['reviewed_valid']=get_post_meta($id,'_offside_wf_reviewed',true)===$hash; $row['approval_valid']=get_post_meta($id,'_offside_wf_approval',true)===$hash;
            $row['origin']=(int)get_post_meta($id,'_offside_wf_origin',true); $row['applied']=(bool)get_post_meta($id,'_offside_wf_applied',true);
            $pub=offside_wf_publication($row['origin']?:$id); $row['base_valid']=$row['origin'] && $pub && get_post_meta($id,'_offside_wf_base',true)===($pub['hash']??'');
        }
        $state['posts'][$id]=$row;
    }
    foreach(get_terms(array('taxonomy'=>'investigation_topic','hide_empty'=>false,'lang'=>'')) as $term) { $state['languages'][$term->term_id]=array('lang'=>pll_get_term_language($term->term_id),'translations'=>pll_get_term_translations($term->term_id)); }
    foreach(get_users() as $user) {$state['roles'][$user->ID]=array_values($user->roles);}
    return $state;
}
