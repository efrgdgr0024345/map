<?php
declare(strict_types=1);
$root=dirname(__DIR__);$tmp=sys_get_temp_dir().'/nextstop-nearby-services-'.bin2hex(random_bytes(6));mkdir($tmp.'/src',0700,true);mkdir($tmp.'/var',0700,true);
copy($root.'/bootstrap.php',$tmp.'/bootstrap.php');foreach(glob($root.'/src/*.php') as $f)copy($f,$tmp.'/src/'.basename($f));require $tmp.'/bootstrap.php';
use App\Transit;
$checks=0;function check(bool $ok,string $message):void{global $checks;if(!$ok)throw new RuntimeException('FAIL: '.$message);$checks++;echo "PASS: $message\n";}
try{
 $db=new PDO('sqlite:'.APP_VAR.'/transit.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $db->exec('CREATE TABLE meta(key TEXT,value TEXT);CREATE TABLE stops(id TEXT PRIMARY KEY,name TEXT,lat REAL,lon REAL);CREATE TABLE routes(id TEXT PRIMARY KEY,name TEXT,type INTEGER);
 CREATE TABLE trips(id TEXT PRIMARY KEY,route_id TEXT,service_id TEXT,headsign TEXT,shape_id TEXT,start INTEGER,end INTEGER);
 CREATE TABLE stop_times(trip_id TEXT,stop_id TEXT,seq INTEGER,arrival INTEGER,departure INTEGER,pickup INTEGER,dropoff INTEGER,PRIMARY KEY(trip_id,seq));
 CREATE TABLE calendar(service_id TEXT,mon INTEGER,tue INTEGER,wed INTEGER,thu INTEGER,fri INTEGER,sat INTEGER,sun INTEGER,start TEXT,end TEXT);
 CREATE TABLE exceptions(service_id TEXT,date TEXT,type INTEGER);CREATE TABLE shapes(id TEXT,seq INTEGER,lat REAL,lon REAL,PRIMARY KEY(id,seq));');
 $db->exec("INSERT INTO meta VALUES('end_date','20991231'),('imported_at','fixture');INSERT INTO calendar VALUES('daily',1,1,1,1,1,1,1,'20000101','20991231');
 INSERT INTO routes VALUES('B','915',3),('T','Rail',2),('F','Ferry',4),('B2','915',3);");
 $base=strtotime(date('Y-m-d'));$now=$base+12*3600;$s=12*3600;
 $stopInsert=$db->prepare('INSERT INTO stops VALUES(?,?,?,?)');
 foreach([['BE','Bus east',-31.95,115.85],['BW','Bus west',-31.9504,115.85],['TN','North platform',-31.952,115.85],['TS','South platform',-31.9524,115.85],['FE','East wharf',-31.954,115.85],['FW','West wharf',-31.9541,115.85],['FAR','Outside radius',-31.955,115.85],['ORIGIN','Origin',-31.97,115.86],['E','East destination',-31.98,115.88],['W','West destination',-31.98,115.82]] as $row)$stopInsert->execute($row);
 $add=function(string $id,string $route,string $stop,string $end,string $head,int $offset=0,int $pickup=0)use($db,$s){
  $db->prepare('INSERT INTO trips VALUES(?,?,?,?,?,?,?)')->execute([$id,$route,'daily',$head,$id,$s-300+$offset,$s+900+$offset]);
  $q=$db->prepare('INSERT INTO stop_times VALUES(?,?,?,?,?,?,?)');foreach([['ORIGIN',$s-300+$offset],[$stop,$s+120+$offset],[$end,$s+900+$offset]] as $i=>$row)$q->execute([$id,$row[0],($i+1)*10,$row[1],$row[1],$i===1?$pickup:0,0]);
  $q=$db->prepare('INSERT INTO shapes VALUES(?,?,?,?)');foreach([[-31.97,115.86],[-31.96,115.855],[-31.95,115.85],[-31.98,$end==='E'?115.88:115.82]] as $i=>$p)$q->execute([$id,$i,$p[0],$p[1]]);
 };
 foreach([['bus-east','B','BE','E','East'],['bus-west','B','BW','W','West'],['train-north','T','TN','E','North'],['train-south','T','TS','W','South'],['ferry-east','F','FE','E','East'],['ferry-west','F','FW','W','West']] as $r){$add(...[...$r,480]);$add($r[0].'-later',$r[1],$r[2],$r[3],$r[4],600);}
 $add('bus-other-operator','B2','BE','E','East',900);$add('no-pickup','B','BE','E','East',-100,1);$add('seventh-stop','B','FAR','W','Outside',600);
 $add('already-too-late','B','BW','W','West',-90);
 $transit=new Transit();$p=['lat'=>-31.95,'lon'=>115.85];$data=$transit->nearbyBus($p,$now);
 check($data['radius']===500&&count($data['nearbyStops'])===6,'search stops expanding when the first area has six boarding stops');check(count($data['services'])===6,'one next service per route destination, including both directions of all three modes');
 $ids=array_column($data['services'],'tripId');foreach(['bus-east','bus-west','train-north','train-south','ferry-east','ferry-west'] as $id)check(in_array($id,$ids,true),'next direction is included: '.$id);
 check(!in_array('bus-other-operator',$ids,true),'duplicate public line and destination across operators are grouped');
 check(!array_intersect(['already-too-late','no-pickup','seventh-stop'],$ids),'buses missed on foot, no-pickup visits and the seventh closest stand are excluded');
 $shortlist=array_column($data['nearbyStops'],'id');
 $refreshed=$transit->nearbyBus($p,$now+30,'','',2000,[],$shortlist);
 check($refreshed['shortlistReused']&&array_column($refreshed['nearbyStops'],'id')===$shortlist,'departures refresh using the previous six-stop shortlist');
 $invalid=$transit->nearbyBus($p,$now,'','',2000,[],['missing-stop']);
 check(!$invalid['shortlistReused']&&array_column($invalid['nearbyStops'],'id')===$shortlist,'an invalid shortlist is rebuilt');
 check(count(array_filter($data['services'],static fn($d)=>$d['mode']==='ferry'&&$d['stop']['distance']>400))===2,'ferry wharves beyond 100 metres and within 500 metres are included');
 $opposite=array_values(array_filter($data['services'],static fn($d)=>$d['tripId']==='train-south'))[0];
 $selected=$transit->nearbyBus($p,$now,'',$opposite['key']);
 check($selected['departure']['tripId']==='train-south'&&$selected['vehicle']['tripId']==='train-south'&&$selected['stop']['id']==='TS','choosing the opposite train direction changes its stop and highlighted vehicle');
 check($selected['geometry'][0]===[-31.97,115.86]&&end($selected['geometry'])===[-31.98,115.82],'selected direction supplies its full verified trip geometry');
 $fresh=new Transit();$far=$fresh->nearbyBus(['lat'=>-32.1,'lon'=>116.2],$now);
 check($far['services']===[]&&$far['stop']===null,'no nearby stop gives an empty response');
 check(count($transit->nearbyBus($p,$now,'','made-up-key')['services'])===6,'an unknown direction key cannot request an unrelated service');
 $db->exec("UPDATE stops SET lat=-31.962 WHERE id='FW'; UPDATE stops SET lat=-31.969 WHERE id='FAR'");
 $db->exec("UPDATE stop_times SET arrival=arrival+3300,departure=departure+3300 WHERE trip_id LIKE 'ferry-west%' AND seq>=20; UPDATE trips SET end=end+3300 WHERE id LIKE 'ferry-west%'");
 $wider=(new Transit())->nearbyBus($p,$now);
 check($wider['radius']===2000&&in_array('FW',array_column($wider['nearbyStops'],'id'),true)&&!in_array('FAR',array_column($wider['nearbyStops'],'id'),true),'search expands up to two kilometres and excludes stops beyond that distance');
 $later=array_values(array_filter($wider['services'],static fn($d)=>$d['stopId']==='FW'));
 check(count($later)===1&&$later[0]['later']&&$later[0]['tripId']==='ferry-west','a quiet stop shows its next later departure as a fallback');
 // Confirmed ride and actual alight-to-walk feasibility, without external providers.
 $db->exec("INSERT INTO routes VALUES('ON','RIDE',3);INSERT INTO stops VALUES('RO','Ride origin',-31.956,115.85),('AL','Alighting stand',-31.95,115.85),('RZ','Ride terminus',-31.947,115.85)");
 $db->prepare('INSERT INTO trips VALUES(?,?,?,?,?,?,?)')->execute(['onboard','ON','daily','Ride terminus','onboard',$s-300,$s+300]);
 $q=$db->prepare('INSERT INTO stop_times VALUES(?,?,?,?,?,?,?)');
 foreach([['RO',-300],['AL',60],['RZ',300]] as $i=>$row)$q->execute(['onboard',$row[0],($i+1)*10,$s+$row[1],$s+$row[1],0,0]);
 $q=$db->prepare('INSERT INTO shapes VALUES(?,?,?,?)');foreach([[-31.956,115.85],[-31.95,115.85],[-31.947,115.85]] as $i=>$p2)$q->execute(['onboard',$i,$p2[0],$p2[1]]);
 $add('bus-west-between','B','BW','W','West',300);
 $fresh=new Transit();$gps=['lat'=>-31.9505,'lon'=>115.85];$date=date('Ymd',$now);
 $context=$fresh->onboardContext('onboard',$date,$gps,0,0,$now);
 check($context['nextStop']['id']==='AL'&&$context['nextStop']['sequence']===20,'GPS progress resolves the next alighting visit ahead');
 check(strtotime($context['alightAt'])>$now,'alighting time includes the remaining ride');
 $ride=['trip'=>'onboard','date'=>$date,'after'=>0,'alight'=>0];
 $calls=[];$walker=static function($from,$to)use(&$calls){$calls[]=[$from,$to];return ['geometry'=>[[$from['lat'],$from['lon']],[$from['lat'],115.8499],[$to['lat'],$to['lon']]],'duration'=>520,'distance'=>650,'accessConnectors'=>[],'routing'=>'street'];};
 $explorer=new App\NearbyExplorer($fresh,$walker);
 $discovery=$explorer->explore($gps,'','',500,$ride,false,null,$now);
 check($discovery['centre']['id']==='AL'&&$discovery['radius']===300,'onboard search is centred 300 metres around the alighting stand, not mid-road GPS');
 check(count($calls)===0,'discovery does not fan out pedestrian provider requests');
 $west=array_values(array_filter($discovery['services'],static fn($d)=>$d['routeName']==='915'&&$d['headsign']==='West'))[0];
 check($west['tripId']==='bus-west-between','discovery excludes buses already missed after the remaining ride and approximate walk');
 $verified=$explorer->explore($gps,'',$west['key'],500,$ride,true,null,$now);
 check($verified['departure']['tripId']==='bus-west-later'&&$verified['departure']['accessVerified'],'verified walk replaces a missed bus with the next reachable service');
 check($verified['walk']['from']['id']==='AL'&&$verified['walk']['to']['id']==='BW','walk starts at the alighting stand and ends at the opposite-direction boarding stop');
 check($verified['walk']['geometry'][1][1]===115.8499,'verified pedestrian geometry retains its bends');
 $place=['lat'=>-31.949,'lon'=>115.849,'name'=>'Fixture place'];
 $visit=$explorer->explore($gps,'','',500,$ride,false,$place,$now);
 check($visit['place']===$place&&$visit['departure']===null&&$visit['walk']['available'],'a post-alight place ends with a walk, without an invented next bus');
 check(!isset(end($calls)[1]['id']),'personal place endpoints are not assigned trusted public-stop IDs');
 $failed=(new App\NearbyExplorer($fresh,static function(){throw new RuntimeException('Fixture footpath failure');}))->explore($gps,'',$west['key'],500,$ride,true,null,$now);
 check(!$failed['walk']['available']&&!isset($failed['walk']['geometry']),'routing failure never fabricates a walking line');
 $same=$explorer->explore(['lat'=>-31.95,'lon'=>115.85],'','',500,null,true,null,$now);
 check($same['walk']['available']&&$same['walk']['duration']===0,'same-location access needs no external walking route');
 $db->exec("UPDATE stop_times SET dropoff=1 WHERE trip_id='onboard' AND stop_id='AL'");
 $restricted=$fresh->onboardContext('onboard',$date,$gps,0,0,$now);
 check($restricted['nextStop']['id']==='RZ','no-dropoff stops are skipped when choosing the next alighting stop');
 try{$fresh->onboardContext('onboard',$date,$gps,0,20,$now);check(false,'restricted alighting rejected');}catch(InvalidArgumentException){check(true,'manual alighting cannot override no-dropoff restrictions');}
 $offRoute=$fresh->onboardContext('onboard',$date,['lat'=>-32.05,'lon'=>115.85],0,0,$now);
 check($offRoute['needsStopChoice']&&$offRoute['nextStop']===null,'off-route or ambiguous GPS requests an explicit alighting stop');
 $manual=$fresh->onboardContext('onboard',$date,['lat'=>-32.05,'lon'=>115.85],0,30,$now);
 check($manual['nextStop']['id']==='RZ'&&$manual['geometry']===[],'manual stop selection works without inventing a GPS-to-route ride segment');
 $db->exec("CREATE TABLE transfers(from_stop_id TEXT,to_stop_id TEXT,transfer_type INTEGER,min_transfer_time INTEGER);INSERT INTO transfers VALUES('AL','BW',3,NULL);UPDATE stop_times SET dropoff=0 WHERE trip_id='onboard'");
 $blocked=(new App\NearbyExplorer(new Transit(),$walker))->explore($gps,'','',500,$ride,false,null,$now);
 check(!array_filter($blocked['services'],static fn($d)=>$d['stopId']==='BW'),'forbidden GTFS transfers are excluded from onward options');
 $db->exec("CREATE TABLE stop_codes(stop_id TEXT PRIMARY KEY,code TEXT);CREATE TABLE trip_directions(trip_id TEXT PRIMARY KEY,direction_id TEXT);INSERT INTO stop_codes VALUES('BE','12345');INSERT INTO trip_directions VALUES('bus-east','0')");
 $metadata=(new Transit())->nearbyBus(['lat'=>-31.95,'lon'=>115.85],$now,'BE');
 $east=array_values(array_filter($metadata['services'],static fn($d)=>$d['tripId']==='bus-east'))[0];
 check($east['stop']['code']==='12345'&&$east['directionId']==='0'&&$east['sequence']===20,'optional metadata returns public stop code, direction and exact boarding sequence');
 // Repeated stop IDs on a loop must retain their stop sequence and ask when GPS is ambiguous.
 $db->prepare('INSERT INTO trips VALUES(?,?,?,?,?,?,?)')->execute(['loop','ON','daily','Loop','loop',$s-300,$s+1200]);
 $q=$db->prepare('INSERT INTO stop_times VALUES(?,?,?,?,?,?,?)');foreach([['RO',-300],['AL',60],['RZ',300],['AL',600],['RO',1200]] as $i=>$row)$q->execute(['loop',$row[0],($i+1)*10,$s+$row[1],$s+$row[1],0,0]);
 $q=$db->prepare('INSERT INTO shapes VALUES(?,?,?,?)');foreach([[-31.956,115.85],[-31.95,115.85],[-31.947,115.85],[-31.95,115.85],[-31.956,115.85]] as $i=>$p2)$q->execute(['loop',$i,$p2[0],$p2[1]]);
 $loop=(new Transit())->onboardContext('loop',$date,$gps,0,0,$now);
 check($loop['needsStopChoice']&&$loop['nextStop']===null,'overlapping outward and return geometry cannot silently select a loop direction');
 $return=(new Transit())->onboardContext('loop',$date,['lat'=>-31.948,'lon'=>115.85],30,0,$now);
 check($return['nextStop']['id']==='AL'&&$return['nextStop']['sequence']===40,'returning to the same stop uses its later visit, not the earlier outward visit');
 try{(new Transit())->nearbyBus($gps,$now,'','',99);check(false,'invalid radius rejected');}catch(InvalidArgumentException){check(true,'backend rejects out-of-bounds search radii');}
 echo "\n$checks nearby service/direction checks passed. Synthetic timetable and walking fixtures only.\n";
}finally{unset($db,$transit,$fresh);foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $e){if($e->isDir())rmdir($e->getPathname());else unlink($e->getPathname());}rmdir($tmp);}
