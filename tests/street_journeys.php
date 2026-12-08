<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use App\Demo;
use App\Geo;
use App\RouteTrace;
use App\StreetJourneys;
use App\Transit;
use App\WalkingRouteException;

$checks=0;
function sjCheck(bool $condition,string $message): void
{
    global $checks;
    if (!$condition) { throw new RuntimeException('FAIL: '.$message); }
    $checks++; echo 'PASS: '.$message.PHP_EOL;
}
function sjProvider(array $a,array $b,int $duration): array
{
    return ['geometry'=>[[$a['lat'],$a['lon']],[$a['lat']+0.0003,($a['lon']+$b['lon'])/2],[$b['lat'],$b['lon']]],
        'duration'=>$duration,'distance'=>$duration*1.25,'routing'=>'street','routingSource'=>'Synthetic pedestrian fixture',
        'approximate'=>false,'accessConnectors'=>[]];
}
function sjRide(string $id,array $a,array $b,int $departure,int $arrival): array
{
    return ['mode'=>'bus','tripId'=>$id,'routeId'=>'fixture','routeName'=>'Fixture', 'from'=>$a,'to'=>$b,
        'departure'=>date(DATE_ATOM,$departure),'arrival'=>date(DATE_ATOM,$arrival),'geometry'=>[[$a['lat'],$a['lon']],[$b['lat'],$b['lon']]]];
}
function sjJourney(array $legs): array
{
    return ['id'=>hash('sha256',json_encode($legs)),'departure'=>$legs[0]['departure'],'arrival'=>$legs[count($legs)-1]['arrival'],'legs'=>$legs];
}
function sjResponse(array $journeys): array { return ['mode'=>'timetable','journeys'=>$journeys,'message'=>'Initial estimate']; }
function sjService(callable $callback): object
{
    return new class($callback) {
        public int $calls=0;
        public function __construct(private $callback) {}
        public function plan(array $a,array $b,int $now,array $overrides=[]): array
        {
            $this->calls++; return ($this->callback)($a,$b,$now,$overrides,$this->calls);
        }
    };
}
function sjTransitFixture(string $path,int $now): Transit
{
    $db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE meta(key TEXT PRIMARY KEY,value TEXT);
        CREATE TABLE stops(id TEXT PRIMARY KEY,name TEXT,lat REAL,lon REAL);
        CREATE TABLE routes(id TEXT PRIMARY KEY,name TEXT,type INTEGER);
        CREATE TABLE trips(id TEXT PRIMARY KEY,route_id TEXT,service_id TEXT,headsign TEXT,shape_id TEXT,start INTEGER,end INTEGER);
        CREATE TABLE stop_times(trip_id TEXT,stop_id TEXT,seq INTEGER,arrival INTEGER,departure INTEGER,pickup INTEGER,dropoff INTEGER,PRIMARY KEY(trip_id,seq));
        CREATE TABLE connections(trip_id TEXT,seq INTEGER,from_id TEXT,to_id TEXT,departure INTEGER,arrival INTEGER,pickup INTEGER,dropoff INTEGER);
        CREATE TABLE calendar(service_id TEXT PRIMARY KEY,mon INTEGER,tue INTEGER,wed INTEGER,thu INTEGER,fri INTEGER,sat INTEGER,sun INTEGER,start TEXT,end TEXT);
        CREATE TABLE exceptions(service_id TEXT,date TEXT,type INTEGER,PRIMARY KEY(service_id,date));
        CREATE TABLE shapes(id TEXT,seq INTEGER,lat REAL,lon REAL,PRIMARY KEY(id,seq));');
    $db->prepare('INSERT INTO meta VALUES (?,?)')->execute(['end_date',date('Ymd',$now+7*86400)]);
    $db->exec("INSERT INTO stops VALUES ('A','Boarding stop',-31.95,115.85),('B','Arrival stop',-31.95,115.90);
        INSERT INTO routes VALUES ('R','Fixture bus',3);
        INSERT INTO shapes VALUES ('AB',10,-31.95,115.85),('AB',20,-31.95,115.90);");
    $db->prepare('INSERT INTO calendar VALUES (?,1,1,1,1,1,1,1,?,?)')->execute(['DAILY',date('Ymd',$now-86400),date('Ymd',$now+7*86400)]);
    $day=strtotime(date('Y-m-d',$now));
    foreach (['early'=>[300,900],'late'=>[900,1500],'following'=>[1200,1800]] as $id=>$times) {
        [$dep,$arr]=[$now-$day+$times[0],$now-$day+$times[1]];
        $db->prepare('INSERT INTO trips VALUES (?,\'R\',\'DAILY\',\'Fixture destination\',\'AB\',?,?)')->execute([$id,$dep,$arr]);
        $db->prepare('INSERT INTO stop_times VALUES (?,\'A\',10,?,?,0,0)')->execute([$id,$dep,$dep]);
        $db->prepare('INSERT INTO stop_times VALUES (?,\'B\',20,?,?,0,0)')->execute([$id,$arr,$arr]);
        $db->prepare('INSERT INTO connections VALUES (?,10,\'A\',\'B\',?,?,0,0)')->execute([$id,$dep,$arr]);
    }
    $db=null;
    return new Transit($path);
}

$temporary=sys_get_temp_dir().'/nextstop-street-'.bin2hex(random_bytes(6));
mkdir($temporary,0700,true);
try {
    $now=strtotime(date('Y-m-d').' 12:00:00');
    $home=['name'=>'Home','lat'=>-31.95,'lon'=>115.849];
    $a=['id'=>'A','name'=>'Board','lat'=>-31.95,'lon'=>115.85];
    $b=['id'=>'B','name'=>'Alight','lat'=>-31.95,'lon'=>115.90];
    $goal=['name'=>'Destination','lat'=>-31.95,'lon'=>115.901];
    $service=sjTransitFixture($temporary.'/transit.sqlite',$now);
    $initial=$service->plan($home,$goal,$now);
    $firstRide=array_values(array_filter($initial['journeys'][0]['legs'],static fn($leg)=>$leg['mode']!=='walk'))[0];
    sjCheck($firstRide['tripId']==='early','real timetable initially finds the bus feasible under its rough access estimate');
    $providerCalls=[];
    $provider=static function(array $from,array $to) use (&$providerCalls,$a): array {
        $key=Geo::walkingKey($from,$to); $providerCalls[$key]=($providerCalls[$key] ?? 0)+1;
        return sjProvider($from,$to,Geo::distance($to,$a)<1 ? 480 : 180);
    };
    $result=StreetJourneys::plan($service,$home,$goal,$now,$provider);
    $journey=$result['journeys'][0];
    $rides=array_values(array_filter($journey['legs'],static fn($leg)=>$leg['mode']!=='walk'));
    sjCheck(count($result['journeys'])===2 && $rides[0]['tripId']==='late','longer street access removes the missed bus and replans to a later feasible service');
    sjCheck($result['walkRouting']==='street' && $journey['walkRouting']==='street','only street-verified results are labelled street walking');
    sjCheck(strtotime($journey['leaveAt'])===$now+300 && $journey['walkToBoardSeconds']===480 && $journey['boardingBufferSeconds']===120,'leave-by uses actual walking duration plus a two-minute boarding allowance');
    sjCheck(strtotime($journey['boardingAt'])===$now+900,'boarding time remains the selected scheduled departure');
    sjCheck(strtotime($journey['arrival'])===$now+1680 && $journey['duration']===1680 && $journey['walkMinutes']===11,'street destination walking updates final arrival, total journey duration and walking minutes');
    $walks=array_values(array_filter($journey['legs'],static fn($leg)=>$leg['mode']==='walk'));
    sjCheck(count($walks[0]['geometry'])===3 && $walks[0]['routingSource']==='Synthetic pedestrian fixture' && $walks[0]['approximate']===false,'walk legs receive actual provider geometry and source rather than the original chord');
    sjCheck(count($providerCalls)===2 && max($providerCalls)===1,'shared endpoint walks are looked up once across alternatives and replanning rounds');
    sjCheck(strtotime($walks[0]['arrival'])+120<=strtotime($rides[0]['departure']),'the offered boarding remains physically feasible after road walking and its buffer');

    $calls=0;
    $failure=StreetJourneys::plan($service,$home,$goal,$now,static function() use (&$calls): array { $calls++; throw new RuntimeException('Private provider request must not appear in the response'); });
    sjCheck($failure['journeys']===[] && $failure['walkRouting']==='unavailable','a failed walking provider produces no fabricated road route or leave time');
    sjCheck(!str_contains(json_encode($failure),'Private provider request'),'raw provider errors and personal requests are not echoed to the client');
    sjCheck($calls===2,'a shared failed walking link is not retried for every bus alternative');

    $otherBoarding=['id'=>'OTHER','name'=>'Different stand','lat'=>-31.951,'lon'=>115.85];
    $traceService=sjService(static fn()=>sjResponse([
        sjJourney([Demo::walk($home,$a,$now,$now+120),sjRide('good',$a,$b,$now+600,$now+1200),Demo::walk($b,$goal,$now+1200,$now+1320)]),
        sjJourney([Demo::walk($home,$otherBoarding,$now,$now+120),sjRide('bad',$otherBoarding,$b,$now+600,$now+1260),Demo::walk($b,$goal,$now+1260,$now+1380)]),
    ]));
    $events=[];
    $trace=new RouteTrace(static function(array $event) use (&$events):void { $events[]=$event; });
    $lookupCount=0;
    $traceRouter=static function(array $from,array $to) use (&$events,&$lookupCount):array {
        $lookupCount++;
        sjCheck(end($events)['type']==='walk-start'&&end($events)['attempt']===$lookupCount,'walking lookup is reported before the provider begins');
        if (($to['id'] ?? '')==='OTHER') { throw new WalkingRouteException('no_route'); }
        return sjProvider($from,$to,120);
    };
    $traced=StreetJourneys::plan($traceService,$home,$goal,$now,$traceRouter,static fn()=>0.0,trace:$trace);
    $byType=static fn(string $type):array=>array_values(array_filter($events,static fn($event)=>$event['type']===$type));
    $walkStart=$byType('walk-start'); $walkResult=$byType('walk-result'); $walkFailed=$byType('walk-failed');
    sjCheck(array_column($walkStart,'attempt')===[1,2,3]&&count($walkResult)===2&&count($walkFailed)===1,'trace includes each distinct walking attempt and its outcome');
    sjCheck($walkFailed[0]['id']===$walkStart[2]['id']&&$walkFailed[0]['to']===$otherBoarding&&!isset($walkFailed[0]['geometry'])&&count($walkResult[0]['geometry'])===3,'trace preserves returned geometry and shows failed attempts by their endpoints');
    sjCheck(count($traced['journeys'])===1&&$byType('candidate-rejected')[0]['reason']==='unverified-walk'&&$byType('selection')[0]['chosen']===RouteTrace::candidateId($traced['journeys'][0]),'the trace records the actual rejection and selection');

    $empty=sjService(static fn()=>['mode'=>'timetable','journeys'=>[],'message'=>'No timetable service']);
    $unused=0;
    $emptyResult=StreetJourneys::plan($empty,$home,$goal,$now,static function() use (&$unused): array { $unused++; return []; });
    sjCheck($unused===0 && $emptyResult['journeys']===[] && $emptyResult['message']==='No timetable service','no timetable journey does not trigger unnecessary external walking requests');

    $same=sjService(static fn()=>sjResponse([sjJourney([Demo::walk($a,$a,$now,$now),sjRide('at-stop',$a,$b,$now+30,$now+600)])]));
    $sameResult=StreetJourneys::plan($same,$a,$b,$now,static function(): array { throw new RuntimeException('A zero-length walk must not route'); });
    sjCheck(count($sameResult['journeys'])===1 && count($sameResult['journeys'][0]['legs'])===1,'coincident zero-length walks are omitted without routing');
    sjCheck($sameResult['journeys'][0]['walkToBoardSeconds']===0 && strtotime($sameResult['journeys'][0]['leaveAt'])===$now+30,'already being at the stop adds no fictitious walk or house buffer');

    $x=['id'=>'X','lat'=>-31.95,'lon'=>115.899];
    $transfer=sjService(static fn()=>sjResponse([
        sjJourney([sjRide('first',$a,$b,$now+120,$now+600),Demo::walk($b,$x,$now+600,$now+660),sjRide('missed-transfer',$x,$goal,$now+900,$now+1200)]),
        sjJourney([sjRide('first',$a,$b,$now+120,$now+600),Demo::walk($b,$x,$now+600,$now+660),sjRide('safe-transfer',$x,$goal,$now+1200,$now+1500)]),
    ]));
    $transfers=StreetJourneys::plan($transfer,$a,$goal,$now,static fn($from,$to)=>sjProvider($from,$to,300));
    $transferRides=array_values(array_filter($transfers['journeys'][0]['legs'],static fn($leg)=>$leg['mode']!=='walk'));
    sjCheck(count($transfers['journeys'])===1 && $transferRides[1]['tripId']==='safe-transfer','longer pedestrian transfers reject a missed connection while preserving a feasible alternative');
    sjCheck($transfers['journeys'][0]['transfers']===1 && $transfers['journeys'][0]['walkMinutes']===5,'verified transfer counts and walk minutes remain consistent');

    $tight=[]; $reachable=null; $unneeded=[];
    for ($choice=1;$choice<=3;$choice++) {
        $board=['id'=>'start'.$choice,'lat'=>-31.949,'lon'=>115.849+$choice*.001];
        $out=['id'=>'out'.$choice,'lat'=>-31.949,'lon'=>115.88+$choice*.001];
        $in=['id'=>'transfer'.$choice,'lat'=>-31.948,'lon'=>$out['lon']];
        $end=['id'=>'end'.$choice,'lat'=>-31.95,'lon'=>115.901+$choice*.001];
        $depart=$now+($choice===3 ? 1440 : 1140);
        $candidate=sjJourney([Demo::walk($home,$board,$now,$now+90),
            sjRide('feeder'.$choice,$board,$out,$now+600,$now+900),Demo::walk($out,$in,$now+900,$now+960),
            sjRide('onward'.$choice,$in,$end,$depart,$depart+600),Demo::walk($end,$goal,$depart+600,$depart+690)]);
        if ($choice===3) { $reachable=$candidate; }
        else { $tight[]=$candidate; $unneeded[]=Geo::walkingKey($end,$goal); }
    }
    $fallback=sjService(static fn($from,$to,$at,$overrides,$round)=>sjResponse($round===1 ? $tight : [$reachable]));
    $fallbackCalls=[];
    $fallbackRouter=static function(array $from,array $to) use (&$fallbackCalls):array {
        $fallbackCalls[]=Geo::walkingKey($from,$to);
        return sjProvider($from,$to,str_starts_with($to['id'] ?? '','transfer') ? 240 : 90);
    };
    $fallbackResult=StreetJourneys::plan($fallback,$home,$goal,$now,$fallbackRouter,static fn()=>0.0);
    sjCheck(count($fallbackCalls)===7&&!array_intersect($fallbackCalls,$unneeded),'a confirmed missed transfer skips later walking checks and saves work for the next pass');
    $fallbackRides=array_column(array_filter($fallbackResult['journeys'][0]['legs'] ?? [],static fn($leg)=>$leg['mode']!=='walk'),'tripId');
    sjCheck($fallbackRides===['feeder3','onward3'],'walking checks left after two missed transfers verify a feasible fallback within the same cap');

    $walkOnly=sjService(static fn()=>sjResponse([sjJourney([Demo::walk($home,$a,$now,$now+100)])]));
    $walking=StreetJourneys::plan($walkOnly,$home,$a,$now,static fn($from,$to)=>sjProvider($from,$to,180));
    sjCheck($walking['journeys'][0]['leaveAt']===null && $walking['journeys'][0]['boardingAt']===null && $walking['journeys'][0]['walkToBoardSeconds']===0,'a walking-only journey does not invent a transit boarding or leave deadline');
    sjCheck(strtotime($walking['journeys'][0]['arrival'])===$now+180,'walking-only arrival uses the verified pedestrian route');
    $invalid=StreetJourneys::plan($walkOnly,$home,$a,$now,static fn()=>['routing'=>'street','duration'=>60,'distance'=>75,'geometry'=>[[NAN,115.8],[-31.95,115.85]]]);
    sjCheck($invalid['journeys']===[],'invalid provider geometry cannot be labelled a street route');

    $personalGoal=['name'=>'Venue centre','lat'=>$a['lat'],'lon'=>$a['lon']];
    $personalWalk=sjService(static fn()=>sjResponse([sjJourney([Demo::walk($home,$personalGoal,$now,$now+100)])]));
    $unmapped=StreetJourneys::plan($personalWalk,$home,$personalGoal,$now,static function(): array { throw new WalkingRouteException('no_segment',1); });
    sjCheck($unmapped['journeys']===[] && $unmapped['walkingIssue']['endpoint']==='destination' && $unmapped['walkingIssue']['reason']==='no_segment','an unmapped venue destination is classified without inventing a route');
    sjCheck(str_contains($unmapped['message'],'public entrance') && !str_contains($unmapped['message'],'temporarily unavailable'),'venue-centre access errors explain how to choose a mapped entrance rather than pretending the routing server is down');
    sjCheck(!isset($unmapped['walkingIssue']['lat'],$unmapped['walkingIssue']['lon'],$unmapped['walkingIssue']['url']),'the public access hint contains no provider URL or incidental endpoint coordinates');
    $unmappedOrigin=StreetJourneys::plan($personalWalk,$home,$personalGoal,$now,static function(): array { throw new WalkingRouteException('no_segment',0); });
    sjCheck($unmappedOrigin['walkingIssue']['endpoint']==='origin' && str_contains($unmappedOrigin['message'],'starting point'),'an unmapped initial location points to the starting field rather than the destination');
    $unmappedTransfer=StreetJourneys::plan($transfer,$a,$goal,$now,static function(): array { throw new WalkingRouteException('no_segment',1); });
    sjCheck($unmappedTransfer['walkingIssue']['endpoint']==='connection' && !str_contains($unmappedTransfer['message'],'The destination'),'an unmapped intermediate transfer is not mislabelled as the final destination');
    $unmappedStop=StreetJourneys::plan($walkOnly,$home,$a,$now,static function(): array { throw new WalkingRouteException('no_segment',1); });
    sjCheck($unmappedStop['walkingIssue']['endpoint']==='connection','a trusted GTFS stop stays a stop access issue even if its coordinates coincide with the requested endpoint');
    $zeroStop=['id'=>'0','name'=>'Zero stop identifier','lat'=>$a['lat'],'lon'=>$a['lon']];
    $zeroStopWalk=sjService(static fn()=>sjResponse([sjJourney([Demo::walk($home,$zeroStop,$now,$now+100)])]));
    $zeroStopIssue=StreetJourneys::plan($zeroStopWalk,$home,$personalGoal,$now,static function(): array { throw new WalkingRouteException('no_segment',1); });
    sjCheck($zeroStopIssue['walkingIssue']['endpoint']==='connection','numeric-looking GTFS stop zero is not mistaken for a personal venue endpoint');
    sjCheck(!isset($failure['walkingIssue']),'an actual provider failure is not mislabelled as a confirmed venue entrance problem');

    $many=[];
    for ($choice=0;$choice<2;$choice++) {
        $legs=[]; $point=$home;
        for ($i=0;$i<6;$i++) {
            $next=['lat'=>-31.95+$choice*0.001,'lon'=>115.85+$i*0.001];
            $legs[]=Demo::walk($point,$next,$now+$i*30,$now+($i+1)*30); $point=$next;
        }
        $many[]=sjJourney($legs);
    }
    $manyService=sjService(static fn()=>sjResponse($many)); $manyCalls=0;
    $bounded=StreetJourneys::plan($manyService,$home,$goal,$now,static function($from,$to) use (&$manyCalls): array { $manyCalls++; return sjProvider($from,$to,30); });
    sjCheck($manyCalls===8 && count($bounded['journeys'])===1 && $bounded['walkingLimited']===true,'lookup cap preserves an already verified candidate and omits unverified alternatives');

    $clock=0.0; $timedCalls=0;
    $timed=StreetJourneys::plan($manyService,$home,$goal,$now,static function($from,$to) use (&$clock,&$timedCalls): array {
        $timedCalls++; $clock+=6.0; return sjProvider($from,$to,30);
    },static function() use (&$clock): float { return $clock; });
    sjCheck($timedCalls===4 && $clock<=24 && $timed['journeys']===[],'separate pedestrian time budget reserves a provider timeout and never offers an incompletely checked journey');

    $slowPlannerClock=0.0; $slowPlannerLookups=0;
    $slowPlanner=sjService(static function($from,$to,$at) use (&$slowPlannerClock,$a,$b,$now): array {
        $slowPlannerClock+=11.0;
        return sjResponse([sjJourney([Demo::walk($from,$a,$at,$at+180),sjRide('shared-host',$a,$b,$now+600,$now+1200),Demo::walk($b,$to,$now+1200,$now+1380)])]);
    });
    $slowPlannerResult=StreetJourneys::plan($slowPlanner,$home,$goal,$now,static function($from,$to) use (&$slowPlannerClock,&$slowPlannerLookups): array {
        $slowPlannerLookups++; $slowPlannerClock+=2.0; return sjProvider($from,$to,180);
    },static function() use (&$slowPlannerClock): float { return $slowPlannerClock; });
    sjCheck(count($slowPlannerResult['journeys'])===1 && $slowPlannerLookups===2,'an eleven-second shared-host timetable scan still permits both required verified walking connections');
    sjCheck($slowPlanner->calls===1 && $slowPlannerClock===15.0,'unchanged verified walking durations avoid an unnecessary second timetable scan');
    sjCheck($slowPlannerResult['journeys'][0]['walkRouting']==='street' && strtotime($slowPlannerResult['journeys'][0]['leaveAt'])===$now+300,'shared-host budget fix preserves measured walking and the leave-home boarding allowance');

    $exhaustedClock=0.0; $exhaustedLookups=0;
    $exhausted=sjService(static function($from,$to,$at) use (&$exhaustedClock,$a,$b,$now): array {
        $exhaustedClock+=44.0;
        return sjResponse([sjJourney([Demo::walk($from,$a,$at,$at+180),sjRide('too-slow',$a,$b,$now+600,$now+1200)])]);
    });
    $exhaustedResult=StreetJourneys::plan($exhausted,$home,$goal,$now,static function() use (&$exhaustedLookups): array { $exhaustedLookups++; return []; },static function() use (&$exhaustedClock): float { return $exhaustedClock; });
    sjCheck($exhaustedLookups===0 && $exhaustedResult['journeys']===[],'exhausting the overall shared-host deadline still cannot admit an unsafe or unverified route');

    $replanClock=0.0;
    $slowRounds=sjService(static function($from,$to,$at,$overrides,$round) use (&$replanClock): array {
        $replanClock+=16.0;
        $end=['lat'=>-31.95,'lon'=>115.85+$round*0.001];
        return sjResponse([sjJourney([Demo::walk($from,$end,$at,$at+60)])]);
    });
    StreetJourneys::plan($slowRounds,$home,$goal,$now,static function($from,$to) use (&$replanClock): array { $replanClock+=1.0; return sjProvider($from,$to,90); },static function() use (&$replanClock): float { return $replanClock; });
    sjCheck($slowRounds->calls===2 && $replanClock===34.0,'a slow shared-host scan is not restarted when the remaining deadline cannot cover its observed cost');

    $slowClock=0.0;
    $departing=sjService(static fn()=>sjResponse([
        sjJourney([sjRide('just-departing',$a,$b,$now+4,$now+600),Demo::walk($b,$goal,$now+600,$now+660)]),
        sjJourney([sjRide('still-boardable',$a,$b,$now+30,$now+660),Demo::walk($b,$goal,$now+660,$now+720)]),
    ]));
    $afterLookup=StreetJourneys::plan($departing,$a,$goal,$now,static function($from,$to) use (&$slowClock): array {
        $slowClock+=6.0; return sjProvider($from,$to,60);
    },static function() use (&$slowClock): float { return $slowClock; });
    sjCheck(count($afterLookup['journeys'])===1 && $afterLookup['journeys'][0]['legs'][0]['tripId']==='still-boardable',
        'a service that departed during a slow directions lookup is not offered afterwards');
    sjCheck(strtotime($afterLookup['journeys'][0]['departure'])===$now+6,
        'planning time advances with bounded provider work rather than freezing at request start');

    $changing=sjService(static function($from,$to,$at,$overrides,$round): array {
        $end=['lat'=>-31.95,'lon'=>115.85+$round*0.001];
        return sjResponse([sjJourney([Demo::walk($from,$end,$at,$at+60)])]);
    });
    StreetJourneys::plan($changing,$home,$goal,$now,static fn($from,$to)=>sjProvider($from,$to,90));
    sjCheck($changing->calls===3,'planning rounds are bounded even when new candidate walks keep appearing');

    $accessFrom=['lat'=>-31.9523,'lon'=>115.8613];$accessTo=['lat'=>-31.952331,'lon'=>115.861282];
    $accessService=sjService(static fn($from,$to,$at)=>sjResponse([sjJourney([Demo::walk($from,$to,$at,$at+4)])]));
    $accessPath=['routing'=>'street','accessOnly'=>true,'approximate'=>true,'duration'=>4,'distance'=>3.8,
        'geometry'=>[[$accessTo['lat'],$accessTo['lon']],[$accessTo['lat'],$accessTo['lon']]],'accessConnectors'=>[['routing'=>'unrouted_access','approximate'=>true]]];
    $accessTrip=StreetJourneys::plan($accessService,$accessFrom,$accessTo,$now,static fn()=>$accessPath);
    sjCheck(count($accessTrip['journeys'])===1&&$accessTrip['journeys'][0]['duration']===4,'an access-only walk remains a usable journey with real positive time');
    sjCheck($accessTrip['journeys'][0]['legs'][0]['accessOnly']&&$accessTrip['journeys'][0]['legs'][0]['approximate'],'access-only uncertainty survives itinerary refinement');
    $demoCalls=0;
    $demo=StreetJourneys::plan(new Demo(),$home,$goal,$now,static function() use (&$demoCalls): array { $demoCalls++; return []; });
    sjCheck($demoCalls===0 && $demo['walkRouting']==='demo' && $demo['journeys'][0]['leaveAt']===null,'demo journeys stay illustrative and never claim verified street routing or a real leave time');
    echo PHP_EOL.$checks.' street-journey checks passed. Pedestrian fixtures only; no public service calls.'.PHP_EOL;
} finally {
    foreach (glob($temporary.'/*') as $file) { if (is_file($file)) { unlink($file); } }
    rmdir($temporary);
}
