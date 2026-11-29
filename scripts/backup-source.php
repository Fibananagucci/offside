<?php
if(PHP_SAPI!=='cli'){exit(1);} set_time_limit(0); require __DIR__.'/recovery-db.php'; define('WP_ADMIN',true); require __DIR__.'/load-local-wordpress.php';
$project=dirname(__DIR__); $local=$project.'/.local'; $target=realpath($argv[1]??'');
if(!$target || !offside_media_within($target,realpath($local.'/backups/recovery'))){throw new RuntimeException('Invalid private backup target.');}
$c=json_decode(file_get_contents($local.'/credentials.json'),true); $root=null;
// WordPress metadata readers may refresh transients: warm them before the read lock.
require_once ABSPATH.'wp-admin/includes/plugin.php';$plugins=array();foreach(get_plugins() as $file=>$plugin){$plugins[$file]=array('version'=>$plugin['Version'],'active'=>is_plugin_active($file));}
$themes=array();foreach(wp_get_themes() as $slug=>$theme){$themes[$slug]=array('version'=>$theme->get('Version'),'active'=>$slug===get_stylesheet());}
$versions=array('wordpress'=>get_bloginfo('version'),'php'=>PHP_VERSION,'polylang'=>defined('POLYLANG_VERSION')?POLYLANG_VERSION:'unknown','core'=>$plugins['offside-core/offside-core.php']['version'],'theme'=>wp_get_theme()->get('Version'));
try {
    $root=new mysqli('127.0.0.1','root',$c['db_root_password'],'',3307); $root->set_charset('utf8mb4');
    $identity=$root->query('SELECT @@port AS port,@@datadir AS dir,@@basedir AS basedir')->fetch_assoc();
    if((int)$identity['port']!==3307 || realpath($identity['dir'])!==realpath($local.'/data')){throw new RuntimeException('Source database identity mismatch.');}
    $maria=realpath($identity['basedir']); $directory=basename($maria ?: '');
    if(!$maria || dirname($maria)!==realpath($local) || !preg_match('/^mariadb-(\d+\.\d+\.\d+)-winx64$/',$directory,$match) ||
        explode('-',$root->server_info,2)[0]!==$match[1] || !is_file($maria.'/bin/mariadb-dump.exe')) {
        throw new RuntimeException('Source MariaDB runtime does not match the running version.');
    }
    $root->query('SET SESSION lock_wait_timeout=15'); $root->query('FLUSH TABLES WITH READ LOCK');
    $db=recovery_db($local.'/credentials.json',3307); $before=recovery_fingerprint($db);
    $state=recovery_wp_state();
    $versions['mariadb']=$db->server_info;
    $mfa_key_storage=null;
    $database_key=get_option( 'wp_2fa_secret_key', null );
    if ( defined( 'OFFSIDE_MFA_KEY_MANAGED' ) ) {
        require_once __DIR__.'/mfa-key-readonly.php';
        if ( $database_key !== null ) {
            throw new RuntimeException( 'Unexpected database copy of the managed MFA key.' );
        }
        offside_mfa_check_existing_factors();
        $mfa_key_storage='private-config-v1';
    } elseif ( is_string( $database_key ) && defined( 'WP2FA_ENCRYPT_KEY' ) && hash_equals( $database_key, WP2FA_ENCRYPT_KEY ) ) {
        $mfa_key_storage='native-db';
    }
    unset( $database_key );
    $snapshot=array('origin'=>get_option('home'),'media_root'=>offside_media_root(),'table_prefix'=>$wpdb->prefix,'database'=>$before,'state'=>$state,'versions'=>$versions,'plugins'=>$plugins,'themes'=>$themes,'mfa_key_storage'=>$mfa_key_storage);
    mkdir($target.'/payload'); file_put_contents($target.'/payload/snapshot.json',wp_json_encode($snapshot,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
    $pipes=array(); $dump=proc_open(array($maria.'/bin/mariadb-dump.exe','--defaults-file='.$local.'/db-admin.ini','--skip-lock-tables','--skip-add-locks','--quick','--routines','--triggers','--events','--hex-blob','--result-file='.$target.'/payload/database.sql',$c['db_name']),array(0=>array('pipe','r'),1=>array('file',$target.'/dump.stdout','w'),2=>array('file',$target.'/dump.stderr','w')),$pipes,null,null,array('bypass_shell'=>true));
    if(!is_resource($dump)){throw new RuntimeException('Could not start SQL dump.');} fclose($pipes[0]); if(proc_close($dump)!==0){throw new RuntimeException('SQL dump failed.');}
    $pack=proc_open(array(OFFSIDE_MEDIA_PYTHON,'-B',$project.'/scripts/recovery-files.py','pack',$target,$project,$directory),array(0=>array('pipe','r'),1=>STDOUT,2=>STDERR),$pipes,null,null,array('bypass_shell'=>true));
    if(!is_resource($pack)){throw new RuntimeException('Could not start file snapshot.');} fclose($pipes[0]); if(proc_close($pack)!==0){throw new RuntimeException('File snapshot failed.');}
    if ( $mfa_key_storage === 'private-config-v1' ) {
        $effective_digest = hash( 'sha256', WP2FA_ENCRYPT_KEY );
        foreach ( array( $local.'/mfa-key/encryption.key', $target.'/payload/config/mfa-key/encryption.key' ) as $key_path ) {
            $digest = hash_file( 'sha256', $key_path );
            if ( ! is_string( $digest ) || ! hash_equals( $effective_digest, $digest ) ) {
                throw new RuntimeException( 'Source or copied MFA key changed during backup.' );
            }
        }
    }
    if(recovery_fingerprint($db)!==$before){throw new RuntimeException('Database changed during snapshot.');}
    foreach(array('dump.stdout','dump.stderr') as $f){if(is_file($target.'/'.$f)){unlink($target.'/'.$f);}}
    echo "Database and files captured under the same read lock.\n";
} catch(Throwable $e){$failed=true;fwrite(STDERR,'BACKUP ERROR: '.$e->getMessage()."\n");}
finally{if($root){$root->query('UNLOCK TABLES');$root->close();}}
exit(empty($failed)?0:1);
