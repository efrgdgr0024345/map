<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function point(string $value): array
{
    $parts=explode(',',$value);
    if (count($parts)!==2 || !is_numeric($parts[0]) || !is_numeric($parts[1])) { throw new InvalidArgumentException('Choose a valid location.'); }
    $p=['lat'=>(float)$parts[0],'lon'=>(float)$parts[1]];
    if ($p['lat'] < -33.5 || $p['lat'] > -30.5 || $p['lon'] < 114.5 || $p['lon'] > 117.5) { throw new InvalidArgumentException('Choose a location in the Perth region.'); }
    return $p;
}

function matchesEtag(string $etag): bool
{
    foreach (explode(',',$_SERVER['HTTP_IF_NONE_MATCH'] ?? '') as $candidate) {
        if (trim($candidate)==='*' || preg_replace('/^W\//','',trim($candidate))===preg_replace('/^W\//','',$etag)) { return true; }
    }
    return false;
}

function acceptsGzip(): bool
{
    foreach (explode(',',$_SERVER['HTTP_ACCEPT_ENCODING'] ?? '') as $encoding) {
        $parts=explode(';',trim($encoding));
        if (strtolower(trim($parts[0]))!=='gzip') { continue; }
        $quality=1.0;
        foreach (array_slice($parts,1) as $parameter) {
            if (preg_match('/^\s*q\s*=\s*([\d.]+)/i',$parameter,$m)) { $quality=(float)$m[1]; }
        }
        return $quality>0;
    }
    return false;
}

$record=null;
$progress=null;
try {
    foreach ($_GET as $value) {
        if (!is_string($value)) { throw new InvalidArgumentException('Invalid request parameters.'); }
    }
    $action=$_GET['action'] ?? 'status';
    if (!is_string($action)) { throw new InvalidArgumentException('Invalid action.'); }
    if (in_array($action,['plan','nearby-bus'],true) && ($_GET['stream'] ?? '')==='1') {
        header('Content-Type: application/x-ndjson; charset=utf-8');
        header('Cache-Control: no-store, no-transform');
        header('X-Accel-Buffering: no');
        @ini_set('zlib.output_compression','0');
        $record=static function (array $frame,bool $flush=false): void {
            $json=json_encode($frame,JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($flush) {
                // A padded progress frame helps hosts with a small flush threshold.
                echo str_pad($json,4096)."\n";
                if (ob_get_level()>0) { @ob_flush(); }
                flush();
            } else { echo $json."\n"; }
        };
        $lastPhase=null;
        $progress=static function (string $phase) use ($record,&$lastPhase): void {
            if ($phase===$lastPhase) { return; }
            $lastPhase=$phase;
            $record(['progress'=>$phase],true);
        };
    }
    if ($action==='pois') {
        $result=App\PoiCatalog::load();
        $download=($_GET['download'] ?? '')==='1';
        $json=json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|($download ? JSON_PRETTY_PRINT : 0));
        $etag='"'.hash('sha256',$json).'"'; header('Cache-Control: public, max-age=0, must-revalidate'); header('ETag: '.$etag);
        if ($download) { header('Content-Disposition: attachment; filename="perth-pois.json"'); }
        if (matchesEtag($etag)) { http_response_code(304); exit; }
        header('Vary: Accept-Encoding');
        if (acceptsGzip() && function_exists('gzencode') && !ini_get('zlib.output_compression')) { header('Content-Encoding: gzip'); echo gzencode($json,4); }
        else { echo $json; }
        exit;
    }
    if (in_array($action,['weather','suburb'],true)) {
        echo json_encode(App\LocalConditions::load($action,point($_GET['at'] ?? '')),JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    $service=is_file(APP_VAR.'/transit.sqlite') ? new App\Transit() : new App\Demo();
    switch ($action) {
        case 'status':
            $result=$service->status();
            $result['routeRevision']=$service instanceof App\Demo ? 'demo-network-2' : App\RouteCache::revision();
            break;
        case 'routes':
            if ($service instanceof App\Demo) {
                $result=$service->routes(); $etag='W/"'.$result['revision'].'"';
                header('Cache-Control: public, max-age=300, stale-while-revalidate=86400'); header('ETag: '.$etag);
                if (matchesEtag($etag)) { http_response_code(304); exit; }
                break;
            }
            $path=App\RouteCache::path();
            $metadata=json_decode((string)@file_get_contents(APP_VAR.'/routes.meta.json'),true) ?: [];
            $etag='W/"'.hash('sha256',($metadata['revision'] ?? '').':'.filesize($path).':'.filemtime($path)).'"';
            header('Cache-Control: public, max-age=300, stale-while-revalidate=86400');
            header('ETag: '.$etag); header('Vary: Accept-Encoding');
            if (matchesEtag($etag)) { http_response_code(304); exit; }
            if (is_file($path.'.gz') && acceptsGzip() && !ini_get('zlib.output_compression')) {
                header('Content-Encoding: gzip'); $path.='.gz';
            }
            readfile($path);
            exit;
        case 'vehicles':
            $bbox=explode(',',(string)($_GET['bbox'] ?? '115.65,-32.2,116.1,-31.7'));
            if (count($bbox)!==4 || count(array_filter($bbox,'is_numeric'))!==4) { throw new InvalidArgumentException('Invalid map bounds.'); }
            $bbox=array_map('floatval',$bbox);
            if ($bbox[0]>=$bbox[2] || $bbox[1]>=$bbox[3] || $bbox[0]<-180 || $bbox[2]>180 || $bbox[1]<-90 || $bbox[3]>90) { throw new InvalidArgumentException('Invalid map bounds.'); }
            $routes=array_values(array_filter(explode(',',substr((string)($_GET['routes'] ?? ''),0,2000))));
            $result=$service->vehicles($bbox,$routes,substr((string)($_GET['journey'] ?? ''),0,200),($_GET['lines'] ?? '')!=='0',in_array($_GET['rail'] ?? '', ['only','always'],true) ? $_GET['rail'] : '');
            break;
        case 'plan':
            $modes=isset($_GET['modes']) ? (($_GET['modes']==='') ? [] : explode(',',$_GET['modes'])) : ['bus','train','ferry'];
            if (count($modes)>3 || array_diff($modes,['bus','train','ferry'])) { throw new InvalidArgumentException('Choose bus, train or ferry modes.'); }
            $longWalks=($_GET['longWalks'] ?? '1');
            if (!in_array($longWalks,['0','1'],true)) { throw new InvalidArgumentException('Choose a valid walking preference.'); }
            if ($service instanceof App\Transit) { $service->setSearchModes($modes,$longWalks==='1'); }
            $from=point((string)($_GET['from'] ?? '')); $to=point((string)($_GET['to'] ?? ''));
            $from['name']='Your starting point'; $to['name']='Your destination';
            $now=time(); $at=$now; $deadline=null;
            foreach (['at','arriveBy'] as $field) {
                if (!isset($_GET[$field])) { continue; }
                $value=$_GET[$field];
                if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D',$value)) { throw new InvalidArgumentException('Choose a valid planning date and time.'); }
                $timestamp=App\GoogleCalendar::dateTime($value);
                if ($timestamp<$now-120 || $timestamp>$now+14*86400) { throw new InvalidArgumentException('Plan between now and fourteen days ahead.'); }
                if ($field==='at') { $at=max($now,$timestamp); } else { $deadline=$timestamp; }
            }
            $boarding=null;
            if (isset($_GET['boardTrip']) || isset($_GET['boardStop']) || isset($_GET['boardDate']) || isset($_GET['boardAt'])) {
                $trip=$_GET['boardTrip'] ?? ''; $stop=$_GET['boardStop'] ?? ''; $day=$_GET['boardDate'] ?? '';
                $selected=App\GoogleCalendar::dateTime($_GET['boardAt'] ?? '');
                if (!$service instanceof App\Transit || $trip==='' || $stop==='' || max(strlen($trip),strlen($stop))>200
                    || !preg_match('/^[0-9]{8}$/D',$day) || $selected<$at || $selected>$now+14*86400) {
                    throw new InvalidArgumentException('Choose an upcoming scheduled departure.');
                }
                if ($deadline!==null && $selected>=$deadline) { throw new InvalidArgumentException('That departure is after your arrival deadline.'); }
                $boarding=['key'=>$day.'-'.$trip,'stopId'=>$stop,'departure'=>$selected];
                $at=max($at,$selected-10800);
            }
            if ($deadline!==null && $deadline<=$at) { throw new InvalidArgumentException('Arrival must be after departure.'); }
            if (!($service instanceof App\Transit) && (count(array_unique($modes))!==3 || $longWalks==='0')) {
                $result=['mode'=>'demo','journeys'=>[],'message'=>'Import the real timetable to search with transport preferences.']; break;
            }
            $trace=$record && ($_GET['trace'] ?? '')==='1'
                ? new App\RouteTrace(static fn(array $event)=>$record(['trace'=>$event],true)) : null;
            $trace?->emit('search',['from'=>$from,'to'=>$to,'time'=>date(DATE_ATOM,$at),'deadline'=>$deadline!==null ? date(DATE_ATOM,$deadline) : null,'modes'=>$modes]);
            $result=App\StreetJourneys::plan($service,$from,$to,$at,null,null,$deadline,max(0,$at-$now),$progress,$boarding,$trace);
            break;
        case 'walking-access':
            $result=App\WalkingAccess::resolve(point((string)($_GET['at'] ?? '')));
            break;
        case 'toilets':
            $bounds=explode(',',(string)($_GET['bbox'] ?? '115.65,-32.2,116.1,-31.7'));
            $result=App\Toilets::inBounds($bounds);
            break;
        case 'toilet':
            $result=App\Toilets::detail((string)($_GET['id'] ?? ''));
            break;
        case 'phones':
            $parts=explode(',',(string)($_GET['bbox'] ?? '115.65,-32.2,116.1,-31.7'));
            if (count($parts)!==4 || count(array_filter($parts,'is_numeric'))!==4) { throw new InvalidArgumentException('Invalid map bounds.'); }
            $result=App\Payphones::inBounds(array_map('floatval',$parts));
            break;
        case 'nearby-bus':
            $location=point((string)($_GET['at'] ?? ''));
            $stop=trim((string)($_GET['stop'] ?? ''));
            if (strlen($stop)>200) { throw new InvalidArgumentException('Invalid stop.'); }
            $radius=filter_var($_GET['radius'] ?? '2000',FILTER_VALIDATE_INT);
            if ($radius===false || $radius<100 || $radius>2000) { throw new InvalidArgumentException('Choose a search radius between 100 and 2000 metres.'); }
            $knownStops=isset($_GET['stops']) && $_GET['stops']!=='' ? explode(',',$_GET['stops']) : [];
            if (count($knownStops)>6 || array_filter($knownStops,static fn($id)=>$id==='' || strlen($id)>200)) {
                throw new InvalidArgumentException('Choose up to six nearby stops.');
            }
            $knownStops=array_values(array_unique($knownStops));
            $ride=null;
            if (($_GET['trip'] ?? '')!=='') {
                if (strlen($_GET['trip'])>200 || !preg_match('/^\d{8}$/D',$_GET['date'] ?? '')) { throw new InvalidArgumentException('Choose a valid onboard service and date.'); }
                $after=filter_var($_GET['after'] ?? '0',FILTER_VALIDATE_INT); $alight=filter_var($_GET['alight'] ?? '0',FILTER_VALIDATE_INT);
                if ($after===false || $alight===false || $after<0 || $alight<0) { throw new InvalidArgumentException('Choose a valid stop sequence.'); }
                $ride=['trip'=>$_GET['trip'],'date'=>$_GET['date'],'after'=>$after,'alight'=>$alight];
            }
            $place=isset($_GET['to']) ? point($_GET['to'])+['name'=>substr($_GET['name'] ?? 'Your destination',0,160)] : null;
            $result=$service instanceof App\Transit ? (new App\NearbyExplorer($service))->explore($location,$stop,substr((string)($_GET['service'] ?? ''),0,100),$radius,$ride,($_GET['walk'] ?? '')==='1',$place,null,$knownStops,$progress)
                : ['stop'=>null,'nearbyStops'=>[],'departure'=>null,'geometry'=>[],'vehicle'=>null,'message'=>'Import the official timetable to find nearby buses.'];
            break;
        case 'approach':
            $trip=trim((string)($_GET['trip'] ?? '')); $stop=trim((string)($_GET['stop'] ?? ''));
            if (strlen($trip)>200 || strlen($stop)>200) { throw new InvalidArgumentException('Invalid stop or service.'); }
            $result=$service->approach($trip,$stop,null,isset($_GET['date']) ? (string)$_GET['date'] : null,isset($_GET['boarding']) ? (string)$_GET['boarding'] : null);
            break;
        case 'station-map':
            $result=App\StationMap::forStops(trim((string)($_GET['from'] ?? '')),trim((string)($_GET['to'] ?? '')));
            break;
        case 'transfer':
            $from=trim((string)($_GET['from'] ?? '')); $to=trim((string)($_GET['to'] ?? ''));
            $trip=trim((string)($_GET['trip'] ?? ''));
            if (strlen($from)>200 || strlen($to)>200 || strlen($trip)>200) { throw new InvalidArgumentException('Invalid transfer stop or service.'); }
            $result=App\TransferGuide::guide($from,$to,$trip!=='' ? $trip : null,isset($_GET['date']) ? (string)$_GET['date'] : null);
            break;
        case 'later-departure':
            if (!$service instanceof App\Transit) { $result=['checked'=>false]; break; }
            $trip=(string)($_GET['trip'] ?? ''); $date=(string)($_GET['date'] ?? '');
            $from=(string)($_GET['from'] ?? ''); $to=(string)($_GET['to'] ?? '');
            $boarding=(string)($_GET['boarding'] ?? '');
            if ($trip==='' || $from==='' || $to==='' || max(strlen($trip),strlen($from),strlen($to))>200
                || !preg_match('/^[0-9]{8}$/D',$date) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D',$boarding)) {
                throw new InvalidArgumentException('Invalid service or stop information.');
            }
            $result=$service->laterDeparture($trip,$date,$from,$to,App\GoogleCalendar::dateTime($boarding),($_GET['list'] ?? '')==='1' ? time() : null);
            break;
        case 'timetable':
            $stop=trim((string)($_GET['stop'] ?? '')); $trip=trim((string)($_GET['trip'] ?? ''));
            if (strlen($stop)>200 || strlen($trip)>200) { throw new InvalidArgumentException('Invalid stop or service.'); }
            $result=$service->timetable($stop,$trip,null,isset($_GET['date']) ? (string)$_GET['date'] : null);
            break;
        case 'geocode':
            $query=trim((string)($_GET['q'] ?? ''));
            if (strlen($query)<3 || strlen($query)>160) { throw new InvalidArgumentException('Enter an address or place name (3–160 characters).'); }
            $result=App\Geocoder::search($query,($_GET['addresses'] ?? '')==='1');
            break;
        default:
            throw new InvalidArgumentException('Unknown API action.');
    }
    if ($record) { $record(['result'=>$result]); exit; }
    $json=json_encode($result,JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if (strlen($json)>2048 && acceptsGzip() && function_exists('gzencode') && !ini_get('zlib.output_compression')) {
        header('Vary: Accept-Encoding'); header('Content-Encoding: gzip');
        echo gzencode($json,4);
    } else {
        echo $json;
    }
} catch (InvalidArgumentException $e) {
    if (!headers_sent()) { http_response_code(400); }
    if ($record) { $record(['error'=>$e->getMessage()]); }
    else { echo json_encode(['error'=>$e->getMessage()]); }
} catch (RuntimeException $e) {
    if (!headers_sent()) { http_response_code(503); }
    if ($record) { $record(['error'=>$e->getMessage()]); }
    else { echo json_encode(['error'=>$e->getMessage()]); }
} catch (Throwable $e) {
    error_log('Perth Move API: '.$e->getMessage());
    if (!headers_sent()) { http_response_code(500); }
    $error=['error'=>'The transport service is unavailable. Check the PHP error log and refresh the timetable in loader.php.'];
    if ($record) { $record($error); }
    else { echo json_encode($error); }
}
