<?php
/** Available public metadata interfaces; disabled authentication stays disabled. */
if(PHP_SAPI!=='cli'){exit(1);}define('OFFSIDE_EDITORIAL_MFA',true);require __DIR__.'/page-media-test-helpers.php';
$f=json_decode(file_get_contents($local.'/audit/investigation-alias-verification.json'),true,512,JSON_THROW_ON_ERROR);
try{
    wf_check($f['status']==='passed','Use completed fresh LOCAL-01 fixtures');$ids=$f['fixtures'];
    foreach(array('alias','new_alias','page_alias') as $key){
        $id=$ids[$key];$marker=get_post_field('post_title',$id);$link=get_attachment_link($id);
        $paths=array('/wp-json/wp/v2/MeDiA/'.$id.'?_embed','/?rest_route=/wp/v2/MeDiA/'.$id,'/wp-json/wp/v2/media?include='.$id.'&_embed','/wp-json/wp/v2/media?search='.rawurlencode($f['run']),'/wp-json/wp/v2/search?type=post&subtype=attachment&search='.rawurlencode($f['run']),$link,'/?post_type=attachment&feed=rss2','/?s='.rawurlencode($f['run']),'/wp-json/oembed/1.0/embed?url='.rawurlencode($link));
        foreach(array('anon','journalist_other') as $who){
            foreach($paths as $path){$r=wf_http($who,$path);wf_check(!str_contains($r['body'],$marker)&&!str_contains($r['body'],get_post_field('post_excerpt',$id))&&!str_contains($r['body'],get_post_meta($id,'_wp_attachment_image_alt',true)),$key.' private title/caption/alt absent: '.$who.' '.$path);}
            foreach(array('get-attachment','send-attachment-to-editor') as $action){$r=wf_http($who,'/wp-admin/admin-ajax.php','POST',array('action'=>$action,'id'=>$id,'attachment'=>array('id'=>$id)),true);wf_check(empty($r['json']['success'])&&!str_contains($r['body'],$marker),'Private alias AJAX '.$action.' closed for '.$who);}
        }
        $allowed=wf_http('admin','/wp-json/wp/v2/media/'.$id);wf_check($allowed['status']===200&&str_contains($allowed['body'],$marker)&&str_contains($allowed['headers']['cache-control']??'','no-store'),'Authorized metadata read is correct and no-store '.$key);
        $again=wf_http('anon','/wp-json/wp/v2/media/'.$id);wf_check($again['status']===404&&!str_contains($again['body'],$marker),'Authorized read does not populate anonymous metadata cache '.$key);
    }
    $selected=wf_http('journalist_other','/wp-admin/admin-ajax.php','POST',array('action'=>'get-attachment','id'=>$ids['original']),true);wf_check(!empty($selected['json']['success']),'Legitimate public record still available through native AJAX');
    wf_check(!wp_is_application_passwords_available()&&!apply_filters('xmlrpc_enabled',true),'Application passwords and XML-RPC remain disabled');
    $r=wf_http('anon','/xmlrpc.php','POST',array('synthetic'=>'no-auth'),true);wf_check(!str_contains($r['body'],'UNSELECTED_PRIVATE'),'XML-RPC was not enabled for testing');
    $report['status']='passed';
}catch(Throwable $e){$report['status']='failed';$report['error']=$e->getMessage();echo 'FAIL: '.$e->getMessage()."\n";}
file_put_contents($local.'/audit/local-01-surfaces.json',wp_json_encode($report,JSON_PRETTY_PRINT));echo 'LOCAL-01 metadata surfaces: '.count($report['checks']).'; '.$report['status']."\n";exit($report['status']==='passed'?0:1);
