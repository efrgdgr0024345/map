<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use App\Transit;
use App\StreetJourneys;
use App\RouteTrace;
$path=sys_get_temp_dir().'/nextstop-arrival-'.bin2hex(random_bytes(6)).'.sqlite';$checks=0;
function abCheck(bool $value,string $label):void{global $checks;if(!$value)throw new RuntimeException('FAIL: '.$label);$checks++;echo 'PASS: '.$label.PHP_EOL;}
try{
 $db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $db->exec('CREATE TABLE meta(key TEXT PRIMARY KEY,value TEXT);CREATE TABLE stops(id TEXT PRIMARY KEY,name TEXT,lat REAL,lon REAL);CREATE TABLE routes(id TEXT PRIMARY KEY,name TEXT,type INTEGER);CREATE TABLE trips(id TEXT PRIMARY KEY,route_id TEXT,service_id TEXT,headsign TEXT,shape_id TEXT,start INTEGER,end INTEGER);CREATE TABLE stop_times(trip_id TEXT,stop_id TEXT,seq INTEGER,arrival INTEGER,departure INTEGER,pickup INTEGER,dropoff INTEGER,PRIMARY KEY(trip_id,seq));CREATE TABLE connections(trip_id TEXT,seq INTEGER,from_id TEXT,to_id TEXT,departure INTEGER,arrival INTEGER,pickup INTEGER,dropoff INTEGER);CREATE TABLE calendar(service_id TEXT PRIMARY KEY,mon INTEGER,tue INTEGER,wed INTEGER,thu INTEGER,fri INTEGER,sat INTEGER,sun INTEGER,start TEXT,end TEXT);CREATE TABLE exceptions(service_id TEXT,date TEXT,type INTEGER);CREATE TABLE shapes(id TEXT,seq INTEGER,lat REAL,lon REAL);CREATE TABLE transfers(from_stop_id TEXT,to_stop_id TEXT,transfer_type INTEGER,min_transfer_time INTEGER,from_route_id TEXT,to_route_id TEXT,from_trip_id TEXT,to_trip_id TEXT);');
 $now=strtotime(date('Y-m-d').' 10:00:00');$base=strtotime(date('Y-m-d',$now));
 $db->prepare('INSERT INTO meta VALUES (\'end_date\',?)')->execute([date('Ymd',$now+7*86400)]);
 $db->prepare('INSERT INTO calendar VALUES (\'D\',1,1,1,1,1,1,1,?,?)')->execute([date('Ymd',$now-86400),date('Ymd',$now+7*86400)]);
 $db->exec("INSERT INTO stops VALUES ('A','Home stop',-31.95,115.80),('B','Interchange',-31.95,115.88),('C','Appointment stop',-31.95,115.95);INSERT INTO routes VALUES ('BUS','10',3),('TRAIN','Fremantle Line',2);");
 $events=[['early','BUS','A','C',600,3000],['feeder','BUS','A','B',1200,1800],['train','TRAIN','B','C',2100,2700],['direct','BUS','A','C',1500,3600],['too-late','BUS','A','C',2400,3660]];
 foreach($events as [$id,$route,$a,$b,$dep,$arr]){$dep+=$now-$base;$arr+=$now-$base;$db->prepare('INSERT INTO trips VALUES (?,?,\'D\',\'Destination\',\'\',?,?)')->execute([$id,$route,$dep,$arr]);$db->prepare('INSERT INTO stop_times VALUES (?,?,10,?,?,0,0)')->execute([$id,$a,$dep,$dep]);$db->prepare('INSERT INTO stop_times VALUES (?,?,20,?,?,0,0)')->execute([$id,$b,$arr,$arr]);$db->prepare('INSERT INTO connections VALUES (?,10,?,?,?,?,0,0)')->execute([$id,$a,$b,$dep,$arr]);}
 $home=['lat'=>-31.9501,'lon'=>115.80];$goal=['lat'=>-31.9501,'lon'=>115.95];$deadline=$now+3660;
 $router=static function(array $a,array $b):array{$duration=isset($a['id'])?60:120;return ['routing'=>'street','duration'=>$duration,'distance'=>$duration*1.25,'geometry'=>[[$a['lat'],$a['lon']],[$b['lat'],$b['lon']]]];};
 $result=StreetJourneys::plan(new Transit($path),$home,$goal,$now,$router,null,$deadline);
 abCheck(count($result['journeys'])>0,'arrival-by search returns verified candidate journeys');
 $first=$result['journeys'][0];$rides=array_values(array_filter($first['legs'],fn($l)=>$l['mode']!=='walk'));
 abCheck($rides[0]['tripId']==='direct','latest feasible direct departure wins over an earlier arrival');
 abCheck(strtotime($first['arrival'])===$deadline,'final walking time fits the appointment deadline exactly');
 abCheck(strtotime($first['leaveAt'])===$now+1260,'leave time subtracts verified initial walking and boarding allowance');
 abCheck(!in_array('too-late',array_column($rides,'tripId'),true),'a service arriving too late is never offered');
 $elapsed=0.0;
 $futureRouter=static function(array $a,array $b)use(&$elapsed,$router):array{$elapsed+=2;return $router($a,$b);};
 $futureClock=static function()use(&$elapsed):float{return $elapsed;};
 $future=StreetJourneys::plan(new Transit($path),$home,$goal,$now,$futureRouter,$futureClock,null,3600);
 abCheck(strtotime($future['journeys'][0]['legs'][0]['departure'])===$now,'future not-before times do not drift forward while provider work runs');
 $longRouter=static function(array $a,array $b)use($router):array{$r=$router($a,$b);if(isset($a['id'])&&$b['lon']>115.94){$r['duration']=600;$r['distance']=750;}return $r;};
 $refined=StreetJourneys::plan(new Transit($path),$home,$goal,$now,$longRouter,null,$deadline);
 $rides=array_values(array_filter($refined['journeys'][0]['legs'],fn($l)=>$l['mode']!=='walk'));
 abCheck(array_column($rides,'tripId')===['feeder','train'],'a longer destination walk triggers an earlier feasible connection');
 abCheck(strtotime($refined['journeys'][0]['arrival'])<=$deadline,'refinement cannot retain a late-arriving appointment journey');
 $db->exec("INSERT INTO transfers VALUES ('B','B',3,NULL,'','','','')");
 $forbidden=StreetJourneys::plan(new Transit($path),$home,$goal,$now,$longRouter,null,$deadline);
 $rides=array_values(array_filter($forbidden['journeys'][0]['legs'],fn($l)=>$l['mode']!=='walk'));
 abCheck(array_column($rides,'tripId')===['early'],'reverse planning respects prohibited transfers');
 $db->exec("DELETE FROM transfers; INSERT INTO transfers VALUES ('B','B',2,600,'','','','')");
 $minimum=StreetJourneys::plan(new Transit($path),$home,$goal,$now,$longRouter,null,$deadline);
 $rides=array_values(array_filter($minimum['journeys'][0]['legs'],fn($l)=>$l['mode']!=='walk'));
 abCheck(array_column($rides,'tripId')===['early'],'reverse planning enforces the official minimum rather than only the boarding buffer');
 $db->exec("INSERT INTO trips VALUES ('night','BUS','D','Night destination','',90000,91200); INSERT INTO stop_times VALUES ('night','A',10,90000,90000,0,0),('night','C',20,91200,91200,0,0); INSERT INTO connections VALUES ('night',10,'A','C',90000,91200,0,0)");
 $night=StreetJourneys::plan(new Transit($path),$home,$goal,$base+3000,$router,null,$base+5400);
 $rides=array_values(array_filter($night['journeys'][0]['legs'],fn($l)=>$l['mode']!=='walk'));
 abCheck($rides[0]['tripId']==='night' && $rides[0]['serviceDate']===date('Ymd',$base-86400),'arrival-by search preserves the previous service day for after-midnight trips');
 abCheck(strtotime($night['journeys'][0]['arrival'])<=$base+5400,'after-midnight walking refinement still meets the actual local deadline');
 $empty=(new Transit($path))->planArrivingBy($home,$goal,$now+4000,$deadline);
 abCheck($empty['journeys']===[],'no departure is invented when the earliest start is after the deadline');
 abCheck(App\GoogleCalendar::dateTime('2026-10-27T12:00:00+08:00')===App\GoogleCalendar::dateTime('2026-10-27T04:00:00Z'),'planning clocks accept equivalent explicit timezones');
 $bad=false;try{App\GoogleCalendar::dateTime('2026-02-30T12:00:00+08:00');}catch(InvalidArgumentException){$bad=true;}abCheck($bad,'normalised invalid dates are rejected');
 $db->exec("INSERT INTO routes VALUES ('FERRY','Ferry',4);INSERT INTO trips VALUES ('direct-rail','TRAIN','D','Rail destination','',0,100000),('direct-ferry','FERRY','D','Ferry destination','',0,100000)");
 foreach(['direct-rail','direct-ferry'] as $id){$dep=$now-$base+1200;$arr=$now-$base+3000;$db->prepare('INSERT INTO stop_times VALUES (?,\'A\',10,?,?,0,0)')->execute([$id,$dep,$dep]);$db->prepare('INSERT INTO stop_times VALUES (?,\'C\',20,?,?,0,0)')->execute([$id,$arr,$arr]);$db->prepare('INSERT INTO connections VALUES (?,10,\'A\',\'C\',?,?,0,0)')->execute([$id,$dep,$arr]);}
 foreach(['bus','train','ferry'] as $mode){
  $filtered=new Transit($path);$filtered->setSearchModes([$mode],false);
  foreach([false,true] as $reverse){
   $p=StreetJourneys::plan($filtered,$home,$goal,$now,$router,null,$reverse?$deadline:null);
   $modes=array_values(array_unique(array_column(array_filter($p['journeys'][0]['legs']??[],fn($l)=>$l['mode']!=='walk'),'mode')));
   abCheck($modes===[$mode],$mode.' toggle constrains '.($reverse?'arrival-by':'leave-now').' search before ranking');
   abCheck(count(array_filter($p['journeys'][0]['legs']??[],fn($l)=>$l['mode']==='walk'))>0,'walk-off retains access walking for '.$mode);
  }
  (new ReflectionProperty(Transit::class,'materializedTrips'))->setValue($filtered,false);
  $p=StreetJourneys::plan($filtered,$home,$goal,$now,$router);
  abCheck(array_values(array_unique(array_column(array_filter($p['journeys'][0]['legs']??[],fn($l)=>$l['mode']!=='walk'),'mode')))===[$mode],$mode.' filtering also works on older SQLite');
 }
 $walks=new Transit($path);$walks->setSearchModes([],true);$near=['lat'=>$home['lat'],'lon'=>$home['lon']+.01];
 abCheck(count($walks->plan($home,$near,$now)['journeys'])>0,'walk-only option works with all transit modes off');
 $walks->setSearchModes([],false);
 abCheck($walks->plan($home,$near,$now)['journeys']===[],'walk-off suppresses long walking-only shortcuts');
 abCheck(count($walks->plan($home,['lat'=>$home['lat'],'lon'=>$home['lon']+.001],$now)['journeys'])>0,'walk-off still permits a short local walk');
 $longActual=StreetJourneys::plan($walks,$home,['lat'=>$home['lat'],'lon'=>$home['lon']+.001],$now,static function($a,$b){return ['routing'=>'street','duration'=>900,'distance'=>1125,'geometry'=>[[$a['lat'],$a['lon']],[$b['lat'],$b['lon']]]];});
 abCheck($longActual['journeys']===[]&&str_contains($longActual['message'],'travel options'),'actual refined walking duration also respects walk-off and gives a preference message');
 $db->exec("INSERT INTO stops VALUES ('FarBoard','Farther stand',-32.00,115.713),('DeadEnd','Different corridor',-32.08,115.70),('Junction','Junction',-32.00,115.82),('Goal','End stop',-32.00,115.95)");
 $addRide=static function(string $id,string $a,string $b,int $depart,int $arrive)use($db,$now,$base):void{
  $dep=$now-$base+$depart;$arr=$now-$base+$arrive;
  $db->prepare("INSERT INTO trips VALUES (?, 'BUS', 'D', 'Fixture route', '', ?, ?)")->execute([$id,$dep,$arr]);
  $db->prepare('INSERT INTO stop_times VALUES (?,?,10,?,?,0,0),(?,?,20,?,?,0,0)')->execute([$id,$a,$dep,$dep,$id,$b,$arr,$arr]);
  $db->prepare('INSERT INTO connections VALUES (?,10,?,?,?,?,0,0)')->execute([$id,$a,$b,$dep,$arr]);
 };
 $db->exec("INSERT INTO stops VALUES ('First','First stand',-32.15,115.724),('Next','Closer stand',-32.15,115.721),('Link','Transfer stand',-32.15,115.84),('Beyond','Onward destination',-32.15,115.95)");
 $addRide('through','First','Link',600,2100);
 $nextTime=$now-$base+900;
 $db->prepare("INSERT INTO stop_times VALUES ('through','Next',15,?,?,0,0)")->execute([$nextTime,$nextTime]);
 $db->prepare("UPDATE connections SET to_id='Next',arrival=? WHERE trip_id='through'")->execute([$nextTime]);
 $db->prepare("INSERT INTO connections VALUES ('through',15,'Next','Link',?,?,0,0)")->execute([$nextTime,$now-$base+2100]);
 $addRide('onward','Link','Beyond',2400,3300);
 $local=['lat'=>-32.15,'lon'=>115.7209];$link=['lat'=>-32.15,'lon'=>115.84];$beyond=['lat'=>-32.15,'lon'=>115.95];
 $board=static function(array $data): string {
  foreach($data['journeys'][0]['legs'] as $leg) { if($leg['mode']!=='walk') return $leg['from']['id']; }
  return '';
 };
 $planner=new Transit($path);
 abCheck($board($planner->plan($local,$link,$now))==='Next','same direct bus and arrival favour the nearer boarding stop within 500 metres');
 abCheck($board($planner->plan($local,$beyond,$now))==='Next','shorter boarding walk survives the same service and onward transfer');
 $next=['id'=>'Next','lat'=>-32.15,'lon'=>115.721];
 abCheck($board($planner->plan($local,$link,$now,[App\Geo::walkingKey($local,$next)=>1000]))==='First','a closer stop with a verified walk that misses the bus is skipped');
 $traceEvents=[];
 $trace=new RouteTrace(static function(array $event)use(&$traceEvents):void{$traceEvents[]=$event;});
 $fixedClock=static fn():float=>0.0;
 $unobserved=StreetJourneys::plan(new Transit($path),$local,$beyond,$now,$router,$fixedClock);
 $observed=StreetJourneys::plan(new Transit($path),$local,$beyond,$now,$router,$fixedClock,trace:$trace);
 $traceOf=static fn(string $type):array=>array_values(array_filter($traceEvents,static fn($event)=>$event['type']===$type));
 abCheck($observed===$unobserved&&$board($observed)==='Next','live observations preserve the real result and its boarding stop');
 abCheck(array_column($traceEvents,'sequence')===range(1,count($traceEvents))&&$traceOf('stops')&&$traceOf('scan-count'),'trace reports stop and connection scans in execution order');
 $passed=$traceOf('walk-result'); $selection=$traceOf('selection')[0];
 abCheck($selection['chosen']===RouteTrace::candidateId($observed['journeys'][0])&&in_array($passed[0]['id'],$selection['walkIds'],true),'selection identifies the actual journey and its verified walks');
 $addRide('later-through','Next','Link',3600,4000);
 $addRide('later-onward','Link','Beyond',4300,4900);
 $day=date('Ymd',$now);
 $boardTimes=$planner->laterDeparture('through',$day,'Next','Link',$now+900,$now);
 abCheck(array_column($boardTimes['departures'],'tripId')===['through','later-through'],'departure picker lists every upcoming compatible ride from the selected stop');
 $pinned=['key'=>$day.'-later-through','stopId'=>'Next','departure'=>$now+3600];
 $fixed=StreetJourneys::plan($planner,$local,$beyond,$now,$router,null,null,0,null,$pinned);
 abCheck(array_column($fixed['journeys'][0]['legs'],'tripId')===['later-through','later-onward'],'selected departure remains fixed while the planner recalculates the onward connection');
 abCheck($fixed['journeys'][0]['departure']===$fixed['journeys'][0]['leaveAt'],'picked trip starts at the verified leave time, excluding the wait before leaving home');
 $expectedDeadline=StreetJourneys::plan($planner,$local,$beyond,$now,$router,null,$now+4500,0,null,$pinned);
 abCheck(!$expectedDeadline['journeys'],'selected departure cannot bypass the arrival deadline');
 for($i=0;$i<6;$i++){
  $stop='Close'.$i;
  $db->prepare('INSERT INTO stops VALUES (?,?,?,?)')->execute([$stop,$stop,-32.00,115.70+$i*.0001]);
  $addRide($stop,$stop,'DeadEnd',600,1800);
 }
 $addRide('outer-feeder','FarBoard','Junction',1800,2400);
 $addRide('outer-link','Junction','Goal',2700,3400);
 $origin=['lat'=>-32.00,'lon'=>115.70];$destination=['lat'=>-32.00,'lon'=>115.95];
 $planner=new Transit($path);
 $stages=[];
 $notify=static function(string $stage)use(&$stages):void{$stages[]=$stage;};
 $widened=$planner->plan($origin,$destination,$now,[],false,$notify);
 abCheck(in_array('widening',$stages,true)&&array_column($widened['journeys'][0]['legs'],'tripId')===['outer-feeder','outer-link'],'first six stops fail, then wider search finds an onward connection');
 $addRide('outer-direct','FarBoard','Goal',2500,3200);
 $stages=[];
 $through=(new Transit($path))->planArrivingBy($origin,$destination,$now,$now+3600,[],false,$notify);
 abCheck(array_column($through['journeys'][0]['legs'],'tripId')===['outer-direct']&&$stages===['endpoints','direct','arrive-by'],'arrival-by checks a promising direct service beyond the closest six before widening');
 echo $checks.' arrival-by/mode checks passed. Synthetic timetable and walking fixtures.'.PHP_EOL;
}finally{$db=null;@unlink($path);}
