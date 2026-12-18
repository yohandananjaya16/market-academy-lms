<?php
ini_set('display_errors',0);
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
if($_SERVER['REQUEST_METHOD']==='GET'){readfile(__DIR__.'/app.html');exit;}
header('Content-Type: application/json');
function send($v){echo json_encode($v);exit;}
function check($ok,$why='Access denied'){if(!$ok)send(['error'=>$why]);}
check(($_SERVER['HTTP_X_LMS']??'')==='1');
session_set_cookie_params(['httponly'=>true,'secure'=>!in_array($_SERVER['SERVER_NAME'],['localhost','127.0.0.1']),'samesite'=>'Strict']);
session_start();
set_exception_handler(function($e){error_log($e->getMessage());send(['error'=>'Could not save. Check for duplicate entries or database availability.']);});
$dir=getenv('LMS_DIR')?:dirname(__DIR__).'/.staff-academy';
check($dir!==__DIR__.'/.staff-academy','Set LMS_DIR outside web root');
if(!is_dir($dir))mkdir($dir,0700,true);
$db=new PDO('sqlite:'.$dir.'/learn.db');
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
function q($sql,...$a){global $db;$s=$db->prepare($sql);$s->execute($a);return $s;}
function one($sql,...$a){return q($sql,...$a)->fetch();}
$db->exec("PRAGMA busy_timeout=5000; BEGIN IMMEDIATE;
CREATE TABLE IF NOT EXISTS jobs(name TEXT PRIMARY KEY);
CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY,name TEXT UNIQUE COLLATE NOCASE,pw TEXT,role TEXT,job TEXT,token TEXT,ip TEXT,device TEXT,seen INTEGER);
CREATE TABLE IF NOT EXISTS courses(id INTEGER PRIMARY KEY,title TEXT,job TEXT,required INTEGER,video TEXT,duration INTEGER,quiz TEXT,points INTEGER);
CREATE TABLE IF NOT EXISTS progress(uid INTEGER,cid INTEGER,pos INTEGER DEFAULT 0,tick INTEGER,passed INTEGER DEFAULT 0,tries INTEGER DEFAULT 0,PRIMARY KEY(uid,cid));
CREATE TABLE IF NOT EXISTS fails(ip TEXT,t INTEGER);");
if(!one('SELECT id FROM users')){
foreach(['Cashier','Store Assistant','Supervisor'] as $j)q('INSERT INTO jobs VALUES(?)',$j);
$hash=getenv('LMS_ADMIN_HASH');
check($hash && password_get_info($hash)['algoName']!=='unknown','Set LMS_ADMIN_HASH before first use');
q('INSERT INTO users(name,pw,role) VALUES(?,?,?)','owner',$hash,'Super Admin');}
function done($v=[]){global $db;$db->exec('COMMIT');send($v);}
$i=json_decode(file_get_contents('php://input'),true);
q('CREATE TABLE IF NOT EXISTS activation(uid INTEGER PRIMARY KEY, digest TEXT)');

function val($k,$max=120){global $i;$v=trim($i[$k]??'');check(strlen($v)>0&&strlen($v)<=$max,'Check '.$k);return $v;}
$a=val('action');$now=time();$ip=$_SERVER['REMOTE_ADDR'];$device=substr($_SERVER['HTTP_USER_AGENT']??'',0,300);
if($a==='login'){
q('DELETE FROM fails WHERE t<?',$now-300);
check(one('SELECT count(*) n FROM fails WHERE ip=?',$ip)['n']<20,'Try again in 5 minutes');
$u=one('SELECT * FROM users WHERE name=?',val('name'));
if(!$u||!password_verify(val('password'),$u['pw'])){q('INSERT INTO fails VALUES(?,?)',$ip,$now);done(['error'=>'Invalid login']);}
check(!$u['token']||$u['seen']<$now-900||$u['token']===($_SESSION['key']??''),'Already online. Sign out on the other device or wait 15 minutes after inactivity.');
if($activation=one('SELECT digest FROM activation WHERE uid=?',$u['id'])){
 if(!hash_equals($activation['digest'],hash('sha256',trim($i['code']??'')))){
 q('INSERT INTO fails VALUES(?,?)',$ip,$now);done(['activation'=>true]);}
}
session_regenerate_id(true);$_SESSION['key']=bin2hex(random_bytes(32));
q('UPDATE users SET token=?,ip=?,device=?,seen=? WHERE id=?',$_SESSION['key'],$ip,$device,$now,$u['id']);}
$u=one('SELECT * FROM users WHERE token=? AND seen>=? AND device=? AND ip=?',$_SESSION['key']??'',$now-900,$device,$ip);
check($u,'Sign in again');
$id=$u['id'];$root=$u['role']==='Super Admin';$staff=$u['role']==='Student';
q('UPDATE users SET seen=? WHERE id=?',$now,$id);
if($a==='logout'){q('UPDATE users SET token=NULL WHERE id=?',$id);session_destroy();done();}
if(one('SELECT uid FROM activation WHERE uid=?',$id)){
 if($a==='password')q('DELETE FROM activation WHERE uid=?',$id);
 else done(['reset'=>true]);
}
if($a==='password'){check(password_verify(val('old'),$u['pw'])&&strlen(val('password'))>=10,'Check existing password and use 10+ characters');q('UPDATE users SET pw=? WHERE id=?',password_hash(val('password'),PASSWORD_DEFAULT),$id);done();}
$jobs=q('SELECT name FROM jobs ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
if($a==='job'){check($root);q('INSERT INTO jobs VALUES(?)',val('job'));done();}
if($a==='user'){check($root&&in_array(val('role'),['Student','Admin','Super Admin'],true)&&in_array(val('job'),$jobs,true)&&strlen(val('password'))>=10,'Check role, designation and password length');q('INSERT INTO users(name,pw,role,job) VALUES(?,?,?,?)',val('name'),password_hash(val('password'),PASSWORD_DEFAULT),val('role'),val('job'));done();}
if($a==='unlock'){check($root);q('UPDATE users SET token=NULL WHERE id=?',(int)$i['uid']);done();}
$db->exec("CREATE TABLE IF NOT EXISTS items(id INTEGER PRIMARY KEY,cid INTEGER,title TEXT,kind TEXT,source TEXT,duration INTEGER,points INTEGER);
CREATE TABLE IF NOT EXISTS results(uid INTEGER,mid INTEGER,pos INTEGER DEFAULT 0,tick INTEGER,passed INTEGER DEFAULT 0,tries INTEGER DEFAULT 0,PRIMARY KEY(uid,mid));");
foreach(q("SELECT * FROM courses WHERE video<>'' AND NOT EXISTS(SELECT 1 FROM items WHERE cid=courses.id)")->fetchAll() as $old){
 $c=$old['id'];
 q("INSERT INTO items VALUES(NULL,?,?,'Video',?,?,0)",$c,$old['title'],$old['video'],$old['duration']);
 q("INSERT INTO results SELECT uid,?,pos,NULL,CASE WHEN pos>=? OR passed THEN 1 ELSE 0 END,0 FROM progress WHERE cid=?",$db->lastInsertId(),$old['duration'],$c);
 q("INSERT INTO items VALUES(NULL,?,'Knowledge check','Quiz',?,0,?)",$c,$old['quiz'],$old['points']);
 q("INSERT INTO results SELECT uid,?,0,NULL,passed,tries FROM progress WHERE cid=?",$db->lastInsertId(),$c);
}
if($a==='course'){
 check($root&&in_array(val('job'),array_merge(['*'],$jobs),true));
 q("INSERT INTO courses(title,job,required,video,duration,quiz,points) VALUES(?,?,?,'',0,'[]',0)",val('title'),val('job'),isset($i['required'])?1:0);
 done(['cid'=>(int)$db->lastInsertId()]);}
$c=(int)($i['cid']??0);
if($a==='removeDraftItem'){
check($root&&one('SELECT id FROM courses WHERE id=? AND duration=0',$c));
q('DELETE FROM items WHERE id=? AND cid=?',(int)$i['mid'],$c);done();}
if($a==='publish'||$a==='material'){
 check($root&&one('SELECT id FROM courses WHERE id=?',$c));
 if($a==='publish'){
 check(one('SELECT id FROM items WHERE cid=?',$c),'Add a material first');
 q('UPDATE courses SET duration=max(1,duration) WHERE id=?',$c);done();}
 $kind=val('kind');$points=0;$len=0;
 if($kind==='Video'){
 $src=val('video');$len=(int)$i['duration'];
 check(preg_match('/^[a-zA-Z0-9_-]{11}$/D',$src)&&$len>0,'Check video duration');
 }elseif($kind==='Document'){
 if(!empty($i['pdf'])){
 $pdf=base64_decode(val('pdf',7100000),true);
 check($pdf&&strlen($pdf)<=5242880&&substr($pdf,0,5)==='%PDF-','Select a PDF up to 5 MB');
 $src='pdf:'.$i['pdf'];
 }else{
 $src=val('url',2048);check(filter_var($src,FILTER_VALIDATE_URL)&&parse_url($src,PHP_URL_SCHEME)==='https','Use an HTTPS document link');}
 }else{
 check(in_array($kind,['Quiz','Exam'],true));
 $points=(int)$i['points'];$quiz=$i['quiz'];
 check($points>0&&$points<=10000&&is_array($quiz)&&count($quiz)>0&&count($quiz)<=50,'Use 1–50 questions');
 foreach($quiz as $r){check(count($r)===5&&in_array($r[4],['1','2','3'],true));foreach($r as $z)check(is_string($z)&&trim($z)!=='','Complete each question');}
 $src=json_encode($quiz);
 }
 q('INSERT INTO items VALUES(NULL,?,?,?,?,?,?)',$c,val('title'),$kind,$src,$len,$points);done();}
$uid=$a==='adjust'?(int)$i['uid']:$id;
if(in_array($a,['outline','start','watch','read','submit','adjust'],true)){
 $course=one('SELECT * FROM courses WHERE id=?',$c);check($course);
 if($staff)check($course['duration']>0&&in_array($course['job'],['*',$u['job']],true));
 if($a==='outline'){
 if(!$staff)$uid=(int)($i['uid']??0);
 done(['items'=>q("SELECT m.id,m.title,m.kind,m.duration,m.points,coalesce(r.pos,0) pos,coalesce(r.passed,0) passed,coalesce(r.tries,0) tries FROM items m LEFT JOIN results r ON r.mid=m.id AND r.uid=? WHERE m.cid=? ORDER BY m.id",$uid,$c)->fetchAll()]);}
 check($a==='adjust'?$root:$staff);
 $mid=(int)$i['mid'];$m=one('SELECT * FROM items WHERE id=? AND cid=?',$mid,$c);check($m);
 $kind=$m['kind'];$len=$m['duration'];
 q('INSERT OR IGNORE INTO results(uid,mid) VALUES(?,?)',$uid,$mid);
 $p=one('SELECT * FROM results WHERE uid=? AND mid=?',$uid,$mid);$pos=$p['pos'];
 if($a==='adjust'){
 check($kind==='Video'&&one("SELECT id FROM users WHERE id=? AND role='Student' AND (job=? OR ?='*')",$uid,$course['job'],$course['job']));
 $pos=min($len,max(0,(int)$i['pos']));
 q('UPDATE results SET pos=?,passed=?,tick=NULL WHERE uid=? AND mid=?',$pos,(int)($pos===$len),$uid,$mid);done();}
 check(!one("SELECT m.id FROM items m LEFT JOIN results r ON r.mid=m.id AND r.uid=? WHERE m.cid=? AND m.id<? AND coalesce(r.passed,0)=0",$id,$c,$mid),'Finish the previous material first');
 if($kind==='Document'){
 if($a==='start'){q('UPDATE results SET tick=? WHERE uid=? AND mid=?',$now,$id,$mid);done(['doc'=>$m['source']]);}
 check($a==='read'&&$p['tick']);q('UPDATE results SET passed=1 WHERE uid=? AND mid=?',$id,$mid);done();}
 if($kind==='Video'){
 check(in_array($a,['start','watch'],true));
 if($a==='watch'&&$p['tick'])$pos=max($pos,min($len,(int)$i['pos'],$pos+min(8,max(0,$now-$p['tick']))));
 q('UPDATE results SET pos=?,tick=?,passed=? WHERE uid=? AND mid=?',$pos,$now,(int)($pos>=$len),$id,$mid);
 done(['pos'=>$pos,'video'=>$m['source'],'finished'=>$pos>=$len]);}
 $quiz=json_decode($m['source']);
 if($a==='start')done(['quiz'=>array_map(fn($r)=>array_slice($r,0,4),$quiz)]);
 check($a==='submit');$score=0;
 foreach($quiz as $k=>$r)if(($i['answers'][$k]??null)===$r[4])$score++;
 $pass=$score===count($quiz);
 q('UPDATE results SET passed=max(passed,?),tries=tries+1 WHERE uid=? AND mid=?',(int)$pass,$id,$mid);
 done(['score'=>$score,'pass'=>$pass]);}
$rows=q("SELECT u.id uid,u.name,u.job,c.id cid,c.title,c.required,count(m.id) duration,sum(m.points) points,sum(coalesce(r.passed,0)) pos,min(coalesce(r.passed,0)) passed,sum(coalesce(r.tries,0)) tries,max(coalesce(r.pos,0)+coalesce(r.tries,0)+coalesce(r.passed,0)) started FROM users u JOIN courses c ON (c.job='*' OR c.job=u.job) JOIN items m ON m.cid=c.id LEFT JOIN results r ON r.uid=u.id AND r.mid=m.id WHERE u.role='Student' AND c.duration>0 AND (CAST(? AS INTEGER)=0 OR u.id=?) GROUP BY u.id,c.id ORDER BY c.required DESC,c.id DESC",(int)$staff,$id)->fetchAll();
$rank=q("SELECT u.id,u.name,coalesce(sum(m.points),0) score FROM users u LEFT JOIN results r ON r.uid=u.id AND r.passed=1 LEFT JOIN items m ON m.id=r.mid WHERE u.role='Student' GROUP BY u.id ORDER BY score DESC,u.name")->fetchAll();
done(['me'=>array_intersect_key($u,array_flip(['id','name','job','role'])),'jobs'=>$jobs,'rows'=>$rows,'rank'=>$rank,'users'=>$root?q('SELECT id,name,role,job,ip,device,seen FROM users')->fetchAll():[],'catalog'=>$staff?[]:q('SELECT c.id cid,c.title,c.job,c.required,c.duration live,count(m.id) total,coalesce(sum(m.points),0) points FROM courses c LEFT JOIN items m ON m.cid=c.id GROUP BY c.id ORDER BY c.id DESC')->fetchAll()]);

