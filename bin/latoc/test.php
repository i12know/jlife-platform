<?php
/** Dependency-free installer safety checks, no WordPress/database. GPL-2.0-or-later. */
declare(strict_types=1);
require __DIR__.'/installer.php';
$filters=[];
function add_filter($name,$callback,$priority=10,$args=1): void { global $filters; $filters[$name][]=$callback; }
function remove_filter($name,$callback,$priority=10): void { global $filters; $filters[$name]=array_values(array_filter($filters[$name] ?? [],static fn($f)=>$f!==$callback)); }
function add_action($name,$callback,$priority=10,$args=1): void { global $actions; $actions[$name][$priority][]=$callback; }
function remove_action($name,$callback,$priority=10): void { global $actions; $actions[$name][$priority]=array_values(array_filter($actions[$name][$priority] ?? [],static fn($f)=>$f!==$callback)); }
#[AllowDynamicProperties]
class Synthetic_Mailer {
    public $Mailer='mail';
    public static $smtp=0,$mail=0,$before=null,$fail=false;
    public function __construct($exceptions=true) {}
    public function isSMTP(): void { $this->Mailer='smtp'; }
    public function setFrom($address,$name,$automatic): void {}
    public function clearReplyTos(): void {}
    public function addReplyTo($address): void {}
    public function smtpClose(): void {}
}
function wp_mail($to,$subject,$message,$headers=[],$attachments=[],$embeds=[]): bool {
    global $phpmailer,$actions;
    if(Synthetic_Mailer::$before){(Synthetic_Mailer::$before)();}
    if(!$phpmailer){$phpmailer=new Synthetic_Mailer();}
    $hooks=$actions['phpmailer_init'] ?? [];ksort($hooks);foreach($hooks as $callbacks){foreach($callbacks as $callback){$callback($phpmailer);}}
    if($phpmailer->Mailer==='smtp'){++Synthetic_Mailer::$smtp;return !Synthetic_Mailer::$fail;}
    ++Synthetic_Mailer::$mail;return true;
}
// Stand-ins for jlife-auth's route decision (#412 delegated mode).
$GLOBALS['jlife_route']='legacy';$GLOBALS['jlife_verdict']='legacy';
function jlife_mail_transport(): string { return $GLOBALS['jlife_route']; }
function jlife_mail_verdict(): string { return $GLOBALS['jlife_verdict']; }
function home_url(): string { return 'https://example.test'; }
function untrailingslashit($value): string { return rtrim($value,'/'); }
function is_email($value) { return filter_var($value,FILTER_VALIDATE_EMAIL); }
function wp_json_encode($value): string { return json_encode($value); }
$count=0;
function check(bool $ok,string $name): void { global $count;require_ok($ok,$name);++$count;echo 'PASS '.$name."\n"; }
function refuses(callable $run,string $name): void { try{$run();}catch(RuntimeException $e){check(true,$name);return;}throw new RuntimeException('Expected refusal: '.$name); }
$dir=sys_get_temp_dir().'/latoc-tool-test-'.bin2hex(random_bytes(10));mkdir($dir,0700);
try {
    check(below('/a/b','/a')&&!below('/ab','/a'),'path boundary is component-based');
    check(tree_hash(['b'=>'2','a'=>'1'])===tree_hash(['a'=>'1','b'=>'2']),'fingerprint order independent');
    mkdir($dir.'/root');mkdir($dir.'/state');
    file_put_contents($dir.'/root/index.php','<?php throw new Exception("MUST NEVER EXECUTE");');
    refuses(static fn()=>preflight(['root'=>$dir.'/root','state'=>$dir.'/state','_apache_preamble'=>'']),'unknown nonempty root refused without WordPress/database load');
    $column="CREATE TABLE `t` (\n  `a` varchar(9) %sCOLLATE utf8mb4_unicode_520_ci NOT NULL,\n  `b` longtext %sCOLLATE utf8mb4_bin\n);\nINSERT INTO `t` VALUES ('%s');\n";
    $dump=static function(string $set,string $row) use($dir,$column): string { file_put_contents($dir.'/dump.sql',sprintf($column,$set,$set,$row));return dump_hash($dir.'/dump.sql'); };
    $plain=$dump('','x');
    check($dump('CHARACTER SET utf8mb4 ','x')===$plain,'a redundant character set is not a database difference');
    check($dump('CHARACTER SET latin1 ','x')!==$plain,'another character set is a difference');
    check($dump('','y')!==$plain&&$dump('','  `a` text CHARACTER SET utf8mb4 COLLATE utf8mb4_bin')!==$dump('','  `a` text COLLATE utf8mb4_bin'),'row data is compared byte for byte');
    mkdir($dir.'/switch');$switched=['_apache_preamble'=>"# rules\n# LATOC QA switch: ".$dir."/switch\nRewriteEngine On\n"];
    check(anonymous_status(['_apache_preamble'=>'AuthType Basic'])===401,'without the switch strangers must get the password prompt');
    check(anonymous_status($switched)===503,'switch with no file is closed');
    touch($dir.'/switch/OPEN');check(anonymous_status($switched)===200,'switch OPEN is public');
    touch($dir.'/switch/CLOSE');check(anonymous_status($switched)===503,'switch with both files is closed');
    unlink($dir.'/switch/OPEN');check(anonymous_status($switched)===503,'switch CLOSE is closed');
    put_known($dir.'/managed','first');put_known($dir.'/managed','first');
    refuses(static fn()=>put_known($dir.'/managed','second'),'managed bytes never overwritten on drift');
    check(file_get_contents($dir.'/managed')==='first','drift refusal preserves bytes');
    $zip=new ZipArchive();$zip->open($dir.'/valid.zip',ZipArchive::CREATE);$zip->addFromString('example/example.php','<?php // synthetic');$zip->close();
    check(count(zip_files($dir.'/valid.zip','example'))===1,'valid pinned layout accepted');
    foreach(['example/../escape.php','wrong/example.php','/example/root.php','example\\escape.php'] as $i=>$member){$zip=new ZipArchive();$zip->open($dir.'/bad'.$i.'.zip',ZipArchive::CREATE);$zip->addFromString($member,'synthetic');$zip->close();refuses(static fn()=>zip_files($dir.'/bad'.$i.'.zip','example'),'unsafe ZIP layout '.$i);}
    symlink($dir.'/root',$dir.'/link');refuses(static fn()=>directory($dir.'/link'),'symlink directory refused');
    refuses(static fn()=>inventory($dir),'symlink in archive source refused');unlink($dir.'/link');
    atomic_json($dir.'/receipt.json',['format'=>1]);check((fileperms($dir.'/receipt.json')&0077)===0,'private receipt permissions');
    check(read_json($dir.'/receipt.json')===['format'=>1],'atomic receipt round trip');
    $mask=umask(0077);
    try {
        put_known($dir.'/public/one/two/asset.css','synthetic');
        foreach(['public','public/one','public/one/two'] as $new){check((fileperms($dir.'/'.$new)&0777)===0755,'public directory survives restrictive mask: '.$new);}
        check((fileperms($dir.'/public/one/two/asset.css')&0777)===0644,'public asset mode remains0644');
        mkdir($dir.'/existing-private',0700);put_known($dir.'/existing-private/new/asset.css','synthetic');
        check((fileperms($dir.'/existing-private')&0777)===0700,'existing ancestor permissions preserved');
        put_known($dir.'/private-new/nested/photo','synthetic',0600);
        check((fileperms($dir.'/private-new/nested')&0777)===0700,'private directory remains0700');
        check((fileperms($dir.'/private-new/nested/photo')&0777)===0600,'private file remains0600');
        check(umask()===0077,'directory creation preserves caller umask');
    } finally { umask($mask); }
    // The installer-owned invitation key (#341).
    check(hash('sha256',configuration_php(['_file'=>'/private/installation.json','state'=>'/private/state']))==='b3c952756894e363ccee8608fe3be91e4f5ad38e09789b48d792915fb91e4028','wp-config.php bytes unchanged for existing installations');
    mkdir($dir.'/keys');$k=['state'=>$dir.'/keys'];$key_file=$dir.'/keys/invite-key.json';$fake=base64_encode(str_repeat("\x01",32));
    atomic_json($dir.'/keys/salts.json',['AUTH_KEY'=>'synthetic']);
    check(installed_invite_key_id($k)===null,'an installation without a key is reported as such');
    ensure_invite_key($k);$first=file_get_contents($key_file);
    check(strlen(base64_decode(read_json($key_file)['key'],true))===32&&(fileperms($key_file)&0777)===0600,'generated key is 32 bytes, owner-only');
    ensure_invite_key($k);check(file_get_contents($key_file)===$first&&read_json($dir.'/keys/salts.json')===['AUTH_KEY'=>'synthetic'],'an existing key and the salts are never replaced');
    unlink($key_file);ensure_invite_key($k);check(file_get_contents($key_file)!==$first,'each generation is random');
    unlink($key_file);atomic_json($dir.'/keys/salts.json',['AUTH_KEY'=>'synthetic','JLIFE_INVITE_KEY'=>$fake]);$id=installed_invite_key_id($k);ensure_invite_key($k);
    check(read_json($key_file)['key']===$fake&&installed_invite_key_id($k)===$id&&read_json($dir.'/keys/salts.json')===['AUTH_KEY'=>'synthetic'],'a key kept in salts.json moves with the same id');
    atomic_json($dir.'/keys/salts.json',['AUTH_KEY'=>'synthetic','JLIFE_INVITE_KEY'=>$fake]);ensure_invite_key($k);
    check(read_json($dir.'/keys/salts.json')===['AUTH_KEY'=>'synthetic'],'an interrupted move finishes on rerun');
    $other=base64_encode(str_repeat("\x02",32));atomic_json($dir.'/keys/salts.json',['JLIFE_INVITE_KEY'=>$other]);
    refuses(static fn()=>ensure_invite_key($k),'two different keys refused');
    check(read_json($key_file)['key']===$fake&&read_json($dir.'/keys/salts.json')['JLIFE_INVITE_KEY']===$other,'refusal leaves both keys in place');
    foreach(['{broken','{"format":1}','{"key":["x"]}','{"key":"'.base64_encode('short').'"}'] as $i=>$bad) {
        file_put_contents($key_file,$bad);atomic_json($dir.'/keys/salts.json',['AUTH_KEY'=>'synthetic']);
        refuses(static fn()=>ensure_invite_key($k),'malformed key file refused '.$i);
        check(file_get_contents($key_file)===$bad,'malformed key file kept for repair '.$i);
    }
    atomic_json($dir.'/state/invite-key.json',['format'=>1,'key'=>$fake]);
    define('ABSPATH',$dir.'/root/');define('WP_CLI',true);define('JLIFE_INSTALL_STATE',$dir.'/state');define('JLIFE_INSTALL_MAIL',$dir.'/mail.json');mkdir($dir.'/state/mail',0700);
    require __DIR__.'/runtime.php';
    check(defined('JLIFE_INVITE_KEY')&&JLIFE_INVITE_KEY===$fake,'runtime supplies the key from private state');
    file_put_contents($dir.'/state/invite-key.json','{broken');check(latoc_operator_invite_key()==='','runtime reads a broken key file as missing');
    unlink($dir.'/state/invite-key.json');check(latoc_operator_invite_key()==='','runtime reports a missing key file as missing');
    $guard=$filters['pre_wp_mail'][0];$message=['to'=>['tester@example.test'],'subject'=>'synthetic','message'=>'synthetic','headers'=>[]];
    atomic_json($dir.'/mail.json',['site_url'=>'https://example.test','mode'=>'blocked']);check($guard(null,$message)===false,'blocked mode cannot dispatch');
    atomic_json($dir.'/mail.json',['site_url'=>'https://wrong.test','mode'=>'capture']);check($guard(null,$message)===false,'wrong site binding cannot dispatch');
    atomic_json($dir.'/mail.json',['site_url'=>'https://example.test','mode'=>'capture']);check($guard(null,$message)===true,'local capture accepts synthetic mail');
    check((fileperms($dir.'/state/mail/messages.jsonl')&0077)===0,'captured codes owner-only');
    $outside=$message;$outside['to']=['tester@example.org'];check($guard(null,$outside)===false,'capture rejects real-domain recipient');
    $cc=$message;$cc['headers']="  BcC : outsider@example.test";check($guard(null,$cc)===false,'hidden Bcc cannot bypass roster');
    $policy=['site_url'=>'https://example.test','mode'=>'smtp','approved_recipients'=>['tester@example.test'],'host'=>'smtp.example.test','port'=>465,'encryption'=>'ssl','username'=>'synthetic','password'=>'synthetic','from_email'=>'sender@example.test','from_name'=>'Synthetic'];
    $phpmailer=new Synthetic_Mailer();$previous=$phpmailer;
    atomic_json($dir.'/mail.json',$policy);check($guard(null,$message)===true&&Synthetic_Mailer::$smtp===1&&Synthetic_Mailer::$mail===0,'approved recipient uses isolated SMTP only');
    check($phpmailer===$previous,'previous global mailer restored');
    $outside['to']=['other@example.test'];check($guard(null,$outside)===false,'SMTP blocks non-roster recipient');
    $open=$policy;$open['recipient_policy']='any';atomic_json($dir.'/mail.json',$open);
    // Eligibility comes from the configuration the installer-owned wp-config.php loads, which web PHP must read;
    // never from the CLI-owned private journal (another web identity may not read it after an atomic rewrite).
    $hosted=['url'=>'https://example.test','local_http'=>false,'http_basic'=>['username'=>'synthetic','password'=>'synthetic']];
    $eligible=static function($config) use($dir){ if($config===null){@unlink($dir.'/config.json');}elseif(is_string($config)){file_put_contents($dir.'/config.json',$config);}else{atomic_json($dir.'/config.json',$config);} };
    $before=Synthetic_Mailer::$smtp;check($guard(null,$outside)===false&&Synthetic_Mailer::$smtp===$before,'open recipients refused without an installer wp-config.php');
    file_put_contents($dir.'/root/wp-config.php',configuration_php(['_file'=>$dir.'/config.json','state'=>$dir.'/state']));
    $eligible(null);check($guard(null,$outside)===false&&Synthetic_Mailer::$smtp===$before,'open recipients refused when the configuration is unreadable');
    $eligible('{broken');check($guard(null,$outside)===false&&Synthetic_Mailer::$smtp===$before,'broken configuration fails closed for open recipients');
    $eligible(['local_http'=>true]+$hosted);check($guard(null,$outside)===false&&Synthetic_Mailer::$smtp===$before,'open recipients refused on a local installation');
    $eligible(array_diff_key($hosted,['http_basic'=>1]));check($guard(null,$outside)===false&&Synthetic_Mailer::$smtp===$before,'open recipients refused without private HTTP access');
    $eligible(['url'=>'https://wrong.test']+$hosted);check($guard(null,$outside)===false&&Synthetic_Mailer::$smtp===$before,'configuration for another URL is not eligible');
    $eligible($hosted);atomic_json($dir.'/state/installation.json',['open_recipients_eligible'=>false]);chmod($dir.'/state/installation.json',0);
    $before=Synthetic_Mailer::$smtp;check($guard(null,$outside)===true&&Synthetic_Mailer::$smtp===$before+1&&Synthetic_Mailer::$mail===0,'open recipients send any address over isolated SMTP when the configuration is eligible (private journal unreadable and saying false: not consulted)');
    $cc['to']=['other@example.test'];check($guard(null,$cc)===false,'open recipients still refuse hidden Bcc');
    $open['recipient_policy']='everyone';atomic_json($dir.'/mail.json',$open);check($guard(null,$outside)===false,'unknown recipient policy fails closed');
    $open['recipient_policy']='any';$open['mode']='capture';atomic_json($dir.'/mail.json',$open);$real=$message;$real['to']=['tester@example.org'];check($guard(null,$real)===false,'open recipients never widen local capture');
    atomic_json($dir.'/mail.json',$policy);
    check($guard(false,$message)===false,'mail guard preserves earlier refusal');
    $policy['encryption']='';atomic_json($dir.'/mail.json',$policy);check($guard(null,$message)===false,'unencrypted SMTP refused');
    file_put_contents($dir.'/mail.json','{broken');check($guard(null,$message)===false,'broken mail policy fails closed');
    $policy['encryption']='ssl';
    foreach(['blocked','missing','malformed','wrong-site','unencrypted'] as $race){
        atomic_json($dir.'/mail.json',$policy);
        Synthetic_Mailer::$before=static function() use($race,$dir,$policy){
            if($race==='missing'){unlink($dir.'/mail.json');return;}
            if($race==='malformed'){file_put_contents($dir.'/mail.json','{broken');return;}
            $changed=$policy;if($race==='blocked'){$changed['mode']='blocked';}elseif($race==='wrong-site'){$changed['site_url']='https://wrong.test';}else{$changed['encryption']='';}atomic_json($dir.'/mail.json',$changed);
        };
        $before=Synthetic_Mailer::$smtp;check($guard(null,$message)===true&&Synthetic_Mailer::$smtp===$before+1&&Synthetic_Mailer::$mail===0,'policy race stays on validated SMTP snapshot: '.$race);
        Synthetic_Mailer::$before=null;check($guard(null,$message)===false,'next send sees changed policy: '.$race);
    }
    atomic_json($dir.'/mail.json',$policy);Synthetic_Mailer::$fail=true;
    check($guard(null,$message)===false&&Synthetic_Mailer::$mail===0,'SMTP failure cannot fall back to PHP mail');
    check($phpmailer===$previous,'failed send restores previous mailer');
    Synthetic_Mailer::$fail=false;
    // Delegated mode (#412): installer safeguards first, then hand off only to the selected, ready FluentSMTP route.
    check(defined('FLUENTMAIL_LOG_OFF') && FLUENTMAIL_LOG_OFF===true,'runtime keeps FluentSMTP email logs off');
    $delegated=['site_url'=>'https://example.test','mode'=>'delegated','approved_recipients'=>['tester@example.test']];atomic_json($dir.'/mail.json',$delegated);
    $sends=[Synthetic_Mailer::$smtp,Synthetic_Mailer::$mail];
    check($guard(null,$message)===false,'delegated refuses while the legacy route is selected');
    $GLOBALS['jlife_route']='fluentsmtp';$GLOBALS['jlife_verdict']='not_configured';
    check($guard(null,$message)===false,'delegated refuses an unready FluentSMTP route');
    $GLOBALS['jlife_verdict']='ready';
    check($guard(null,$message)===null,'delegated hands the original wp_mail() to the selected, ready route');
    check([Synthetic_Mailer::$smtp,Synthetic_Mailer::$mail]===$sends,'delegated never sends itself or uses PHP mail');
    check($guard(false,$message)===false,'delegated preserves an earlier refusal');
    $GLOBALS['jlife_route']='legacy';$GLOBALS['jlife_verdict']='ready';check($guard(null,$message)===false,'delegated needs the explicitly selected route, not only a ready verdict');
    $GLOBALS['jlife_route']='fluentsmtp';
    $cc=$message;$cc['headers']="Cc: tester@example.test";check($guard(null,$cc)===false,'delegated refuses Cc/Bcc');
    check($guard(null,$outside)===false,'delegated keeps the recipient allowlist');
    $bad=$message;$bad['to']=['not-an-address'];check($guard(null,$bad)===false,'delegated refuses an invalid address');
    $delegated['recipient_policy']='any';atomic_json($dir.'/mail.json',$delegated);check($guard(null,$outside)===null,'delegated open recipients hand off any valid address');
    $eligible(['local_http'=>true]+$hosted);check($guard(null,$outside)===false,'delegated open recipients refused after a policy edit on an ineligible installation, even with a ready route');
    check($guard(null,$message)===false,'delegated open recipients refuse even roster addresses when ineligible');
    $eligible($hosted);
    $cc['to']=['other@example.test'];$cc['headers']="Bcc: outsider@example.test";check($guard(null,$cc)===false,'delegated open recipients still refuse Bcc');
    $delegated['recipient_policy']='everyone';atomic_json($dir.'/mail.json',$delegated);check($guard(null,$outside)===false,'delegated unknown recipient policy fails closed');
    check([Synthetic_Mailer::$smtp,Synthetic_Mailer::$mail]===$sends,'no transport ran during delegated checks');
    check(open_recipients_eligible(['http_basic'=>['username'=>'u','password'=>'p'],'local_http'=>false])===true,'eligibility: hosted with private HTTP access');
    check(open_recipients_eligible(['http_basic'=>['username'=>'u','password'=>'p'],'local_http'=>true])===false&&open_recipients_eligible(['local_http'=>false])===false,'eligibility: local or no private access is ineligible');
    // Optional pinned FluentSMTP in the bundle (#412).
    mkdir($dir.'/inputs');mkdir($dir.'/core');mkdir($dir.'/notices');file_put_contents($dir.'/core/index.php','<?php // synthetic core');
    foreach(['LICENSE','THIRD_PARTY_NOTICES.md'] as $notice){file_put_contents($dir.'/notices/'.$notice,'synthetic');}
    $inputs=['jlife-studies'=>'jlife-studies.zip','jlife-huddles'=>'jlife-huddles.zip','jlife-challenges'=>'jlife-challenges.zip','jlife-auth'=>'jlife-auth.zip','jlife-scripture'=>'jlife-scripture.zip','polylang'=>'polylang.3.9.2.zip'];
    foreach($inputs as $name=>$file){$zip=new ZipArchive();$zip->open($dir.'/inputs/'.$file,ZipArchive::CREATE);$zip->addFromString($name.'/'.$name.'.php','<?php // synthetic');$zip->close();}
    $profile=['version'=>'synthetic','title'=>'Synthetic','core_version'=>'0.0','approved_for_this_deployment'=>true,'rights_review'=>'synthetic test only','seed_scripts'=>[],'reading_plans'=>[]];
    atomic_json($dir.'/inputs/manifest.json',['commit'=>str_repeat('a',40),'files'=>inventory($dir.'/inputs',['manifest.json'])]);
    assemble_bundle($dir.'/inputs',$dir.'/core',$profile,$dir.'/bundle-a',$dir.'/notices');
    check(read_json($dir.'/bundle-a/manifest.json')['plugins']===$inputs,'without the FluentSMTP input the plugin set is unchanged');
    $zip=new ZipArchive();$zip->open($dir.'/inputs/'.LATOC_FLUENTSMTP_ZIP,ZipArchive::CREATE);$zip->addFromString('fluent-smtp/fluent-smtp.php','<?php // not the reviewed plugin');$zip->close();
    atomic_json($dir.'/inputs/manifest.json',['commit'=>str_repeat('a',40),'files'=>inventory($dir.'/inputs',['manifest.json'])]);
    refuses(static fn()=>assemble_bundle($dir.'/inputs',$dir.'/core',$profile,$dir.'/bundle-b',$dir.'/notices'),'FluentSMTP input differing from the pinned ZIP refused');
    check(!file_exists($dir.'/bundle-b'),'refused FluentSMTP input leaves no bundle');
    echo $count." safety checks passed.\n";
} finally {
    // Only the random test directory created above; no operator cleanup/reset.
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $item){if($item->isDir()&&!$item->isLink()){rmdir($item->getPathname());}else{unlink($item->getPathname());}}rmdir($dir);
}
