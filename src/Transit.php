<?php
declare(strict_types=1);
namespace App;

use PDO;
use RuntimeException;

final class Transit
{
    private PDO $db;
    private array $shapes=[];
    private array $routeStyles=[];
    private array $walkDurations=[];
    private array $stops=[];
    private array $computedStyles=[];
    private array $nearbyStops=[];
    private bool $materializedTrips;
    private TransferRules $transferRules;
    private array $metadataTables=[];
    private array $searchModes=['bus','train','ferry'];
    private int $directWalkLimit=2400;

    public function setSearchModes(array $modes, bool $longWalks=true): void
    {
        if (array_diff($modes,['bus','train','ferry'])) { throw new \InvalidArgumentException('Unknown transport mode.'); }
        $this->searchModes=array_values(array_unique($modes));
        $this->directWalkLimit=$longWalks ? 2400 : 600;
    }

    private function searchModeSql(): string
    {
        if (count($this->searchModes)===3) { return ''; }
        $train='(r.type IN (0,1,2) OR r.type BETWEEN 100 AND 199)';
        $ferry='(r.type=4 OR r.type BETWEEN 1000 AND 1099)';
        $conditions=[];
        foreach ($this->searchModes as $mode) { $conditions[]=match($mode) {'train'=>$train,'ferry'=>$ferry,default=>'(NOT '.$train.' AND NOT '.$ferry.')'}; }
        return ' AND ('.($conditions ? implode(' OR ',$conditions) : '0').')';
    }

    public function permitsJourney(array $journey): bool
    {
        $rides=array_filter($journey['legs'] ?? [],static fn($l)=>($l['mode'] ?? '')!=='walk');
        if (!$rides) { return (int)($journey['duration'] ?? PHP_INT_MAX)<=$this->directWalkLimit; }
        foreach($rides as $leg){if(!in_array($leg['mode'] ?? '',$this->searchModes,true))return false;}
        return true;
    }

    public function __construct(?string $path = null)
    {
        $this->db=new PDO('sqlite:'.($path ?? APP_VAR.'/transit.sqlite'),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $this->db->exec('PRAGMA query_only=ON; PRAGMA busy_timeout=3000;');
        $this->materializedTrips=version_compare((string)$this->db->query('SELECT sqlite_version()')->fetchColumn(),'3.35.0','>=');
        $this->transferRules=new TransferRules($this->db);
        $this->metadataTables=$this->db->query("SELECT name FROM sqlite_master WHERE name IN ('trip_directions','stop_codes')")->fetchAll(PDO::FETCH_COLUMN);
        // Older cPanel databases work immediately; a refresh adds optional feed colours.
        if ($this->db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='route_styles'")->fetchColumn()) {
            $this->routeStyles=$this->db->query('SELECT route_id,color,text_color FROM route_styles')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        }
    }

    public function status(): array
    {
        $meta=$this->db->query('SELECT key,value FROM meta')->fetchAll(PDO::FETCH_KEY_PAIR);
        $expired=($meta['end_date'] ?? '')<date('Ymd');
        return ['mode'=>'timetable','timezone'=>'Australia/Perth','updatedAt'=>$meta['imported_at'] ?? null,'validUntil'=>$meta['end_date'] ?? null,'expired'=>$expired,'realtime'=>false,
            'message'=>$expired ? 'Timetable expired. Import a current feed; current services cannot be estimated.' : 'Vehicle positions are timetable estimates, not live vehicle GPS. Walking directions use verified mapped pedestrian paths when available.'];
    }

    /** Service days include yesterday for trips whose GTFS clocks pass 24:00. */
    public function serviceDays(int $now, int $horizon=0): array
    {
        $days=[];
        $midnight=strtotime(date('Y-m-d',$now));
        foreach ([-86400,0,86400] as $offset) {
            $base=$midnight+$offset;
            if ($base>$now+$horizon) { continue; }
            $date=date('Ymd',$base);
            $col=['mon','tue','wed','thu','fri','sat','sun'][(int)date('N',$base)-1];
            $q=$this->db->prepare("SELECT service_id FROM calendar WHERE start<=? AND end>=? AND $col=1");
            $q->execute([$date,$date]);
            $ids=array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN),true);
            $q=$this->db->prepare('SELECT service_id,type FROM exceptions WHERE date=?'); $q->execute([$date]);
            foreach ($q as $row) {
                if ((int)$row['type']===1) { $ids[$row['service_id']]=true; } else { unset($ids[$row['service_id']]); }
            }
            if ($ids) { $days[]=['base'=>$base,'date'=>$date,'ids'=>array_map('strval',array_keys($ids))]; }
        }
        return $days;
    }

    private function activeGuard(): void
    {
        if ($this->status()['expired']) { throw new RuntimeException('The imported timetable has expired. Refresh it in loader.php.'); }
    }

    private static function mode(int $type): string
    {
        return in_array($type,[0,1,2,100,109],true) || ($type>=100 && $type<200) ? 'train' : ($type===4 || ($type>=1000 && $type<1100) ? 'ferry' : 'bus');
    }

    private function routeStyle(string $id,string $name,int $type): array
    {
        if (isset($this->computedStyles[$id])) { return $this->computedStyles[$id]; }
        $feed=$this->routeStyles[$id] ?? [];
        $style=NetworkStyle::forRoute($name,$type,$feed['color'] ?? null,$feed['text_color'] ?? null);
        return $this->computedStyles[$id]=['routeColor'=>$style['color'],'routeTextColor'=>$style['textColor'],
            'colorSource'=>$style['colorSource'],'lineName'=>$style['lineName']];
    }

    private function shape(string $id): array
    {
        if (!$id) { return []; }
        if (!isset($this->shapes[$id])) {
            $q=$this->db->prepare('SELECT lat,lon FROM shapes WHERE id=? ORDER BY seq'); $q->execute([$id]);
            $this->shapes[$id]=array_map(static fn($r)=>[(float)$r['lat'],(float)$r['lon']],$q->fetchAll());
        }
        return $this->shapes[$id];
    }

    private function stop(string $id): array
    {
        if (isset($this->stops[$id])) { return $this->stops[$id]; }
        $q=$this->db->prepare('SELECT id,name,lat,lon FROM stops WHERE id=?'); $q->execute([$id]);
        $r=$q->fetch();
        if (!$r) { throw new RuntimeException('Timetable refers to an unknown stop. Re-import the feed.'); }
        $r['lat']=(float)$r['lat']; $r['lon']=(float)$r['lon'];
        return $this->stops[$id]=$r;
    }

    private function publicStop(string $id): array
    {
        $r=$this->stop($id);
        if (in_array('stop_codes',$this->metadataTables,true)) {
            $code=$this->db->prepare('SELECT code FROM stop_codes WHERE stop_id=?'); $code->execute([$id]);
            $r['code']=(string)($code->fetchColumn() ?: '');
        }
        return $r;
    }

    public function vehicles(array $bbox,array $routes=[],string $selected='',bool $includeLines=true,string $rail=''): array
    {
        $this->activeGuard();
        $now=time(); $vehicles=[]; $lines=[]; $truncated=false;
        foreach ($this->serviceDays($now,3600) as $day) {
            $marks=implode(',',array_fill(0,count($day['ids']),'?'));
            $sql="SELECT t.*,r.name route_name,r.type FROM trips t JOIN routes r ON r.id=t.route_id WHERE t.service_id IN ($marks) AND ((t.start<=? AND t.end>=?) OR t.id=?)";
            $args=array_merge($day['ids'],[$now-$day['base'],$now-$day['base'],$selected]);
            if ($rail==='only') { $sql.=' AND r.type IN (2,4)'; }
            elseif ($routes) {
                $sql.=' AND (t.route_id IN ('.implode(',',array_fill(0,count($routes),'?')).')'.($rail==='always' ? ' OR r.type IN (2,4)' : '').')';
                $args=array_merge($args,$routes);
            }
            // Trains and ferries are never dropped by the general fleet cap.
            $sql.=' ORDER BY CASE WHEN r.type IN (2,4) THEN 0 ELSE 1 END,t.id';
            $q=$this->db->prepare($sql); $q->execute($args);
            foreach ($q as $trip) {
                if (count($vehicles)>=700 && !in_array((int)$trip['type'],[2,4],true) && $trip['id']!==$selected) { $truncated=true; continue; }
                $seconds=$now-$day['base'];
                // Selected upcoming vehicles wait at their first stop; never invent earlier GPS movement.
                if ($seconds<$trip['start'] && $trip['start']-$seconds>3600) { continue; }
                if ($seconds>$trip['end']) { continue; }
                $a=$this->db->prepare('SELECT s.*,st.arrival,st.departure,st.seq FROM stop_times st JOIN stops s ON s.id=st.stop_id WHERE st.trip_id=? AND st.arrival<=? ORDER BY st.seq DESC LIMIT 1');
                $a->execute([$trip['id'],$seconds]); $before=$a->fetch();
                if (!$before) {
                    $a=$this->db->prepare('SELECT s.*,st.arrival,st.departure,st.seq FROM stop_times st JOIN stops s ON s.id=st.stop_id WHERE st.trip_id=? ORDER BY st.seq LIMIT 1');
                    $a->execute([$trip['id']]); $before=$a->fetch();
                }
                if (!$before) { continue; }
                $a=$this->db->prepare('SELECT s.*,st.arrival,st.departure,st.seq FROM stop_times st JOIN stops s ON s.id=st.stop_id WHERE st.trip_id=? AND st.seq>? ORDER BY st.seq LIMIT 1');
                $a->execute([$trip['id'],$before['seq']]); $after=$a->fetch() ?: $before;
                $f=max(0,min(1,($seconds-(int)$before['departure'])/max(1,(int)$after['arrival']-(int)$before['departure'])));
                $shape=$this->shape($trip['shape_id']);
                $segment=Geo::slice($shape,$before,$after);
                if ($trip['id']===$selected && $shape) {
                    $visitQuery=$this->db->prepare('SELECT s.*,st.seq FROM stop_times st JOIN stops s ON s.id=st.stop_id WHERE st.trip_id=? ORDER BY st.seq');
                    $visitQuery->execute([$trip['id']]); $visits=$visitQuery->fetchAll();
                    $indices=Geo::stopIndices($shape,$visits); $seqs=array_column($visits,'seq');
                    $from=array_search($before['seq'],$seqs); $to=array_search($after['seq'],$seqs);
                    if ($from!==false && $to!==false) {
                        $segment=Geo::betweenStops($shape,$visits,$indices,$from,$to);
                        $trip['shapeStopIndices']=array_combine($seqs,$indices);
                    }
                }
                $position=Geo::position($segment,$f);
                $lat=$position['lat']; $lon=$position['lon'];
                if (!Geo::inside(['lat'=>$lat,'lon'=>$lon],$bbox) && $trip['id']!==$selected) { continue; }
                $style=$this->routeStyle($trip['route_id'],$trip['route_name'],(int)$trip['type']);
                $vehicles[]=array_merge(['id'=>$day['date'].'-'.$trip['id'],'tripId'=>$trip['id'],'serviceDate'=>$day['date'],'routeId'=>$trip['route_id'],'routeName'=>$trip['route_name'],'mode'=>self::mode((int)$trip['type']),'lat'=>$lat,'lon'=>$lon,'bearing'=>$position['bearing'],'headsign'=>$trip['headsign'],'estimated'=>true,'nextStop'=>$after['name'],'nextStopId'=>$after['id'],'progress'=>max(0,min(1,($seconds-$trip['start'])/max(1,$trip['end']-$trip['start']))),'upcoming'=>$seconds<$trip['start'],
                    'motion'=>VehicleMotion::predict($this->db,$trip,$before,$after,$shape,$seconds,$position,$segment)],$style);
                $key=$trip['route_id'].'-'.$trip['shape_id'];
                if ($includeLines && count($lines)<100 && !isset($lines[$key]) && $shape) {
                    $step=max(1,(int)ceil(count($shape)/600));
                    $display=[];
                    for ($i=0;$i<count($shape);$i+=$step) { $display[]=$shape[$i]; }
                    $display[]=end($shape);
                    $lines[$key]=array_merge(['routeId'=>$trip['route_id'],'routeName'=>$trip['route_name'],'mode'=>self::mode((int)$trip['type']),'geometry'=>$display],$style);
                }
            }
        }
        $stopArgs=[$bbox[0],$bbox[2],$bbox[1],$bbox[3]];
        $stopSql='SELECT id,name,lat,lon FROM stops WHERE lon BETWEEN ? AND ? AND lat BETWEEN ? AND ? LIMIT 400';
        if ($routes) {
            $tripIds=array_values(array_unique(array_filter(array_merge(array_column($vehicles,'tripId'),[$selected]))));
            if ($tripIds) {
                $marks=implode(',',array_fill(0,count($tripIds),'?'));
                $stopSql="SELECT DISTINCT s.id,s.name,s.lat,s.lon FROM stop_times st JOIN stops s ON s.id=st.stop_id
                    WHERE st.trip_id IN ($marks) AND s.lon BETWEEN ? AND ? AND s.lat BETWEEN ? AND ? LIMIT 400";
                $stopArgs=array_merge($tripIds,$stopArgs);
            } else {
                $stopSql='SELECT id,name,lat,lon FROM stops WHERE 0'; $stopArgs=[];
            }
        }
        $q=$this->db->prepare($stopSql);
        $q->execute($stopArgs);
        $stops=$q->fetchAll();
        foreach ($stops as &$s) { $s['lat']=(float)$s['lat']; $s['lon']=(float)$s['lon']; } unset($s);
        return ['vehicles'=>$vehicles,'stops'=>$stops,'lines'=>array_values($lines),'generatedAt'=>date(DATE_ATOM),'estimated'=>true,'truncated'=>$truncated,'mode'=>'timetable','message'=>$this->status()['message']];
    }

    private function walkingSeconds(array $from,array $to): int
    {
        $key=Geo::walkingKey($from,$to);
        if (array_key_exists($key,$this->walkDurations)) {
            return $this->walkDurations[$key]===null ? PHP_INT_MAX : max(0,(int)ceil($this->walkDurations[$key]));
        }
        return (int)ceil(Geo::distance($from,$to)*1.3/1.25);
    }

    private function nearby(array $point,float $radius=1500,bool $reverse=false,bool $endpoint=false): array
    {
        $key=json_encode([$point['lat'],$point['lon'],$radius,$endpoint ? [$reverse,$this->searchModes] : null],JSON_THROW_ON_ERROR);
        if (!isset($this->nearbyStops[$key])) {
            $sql='SELECT s.id,s.name,s.lat,s.lon FROM stops s WHERE lat BETWEEN ? AND ? AND lon BETWEEN ? AND ?';
            if ($endpoint) {
                $permission=$reverse ? 'st.dropoff=0' : 'st.pickup=0';
                $direction=$reverse ? '<' : '>';
                $sql.=" AND EXISTS (SELECT 1 FROM stop_times st JOIN trips t ON t.id=st.trip_id JOIN routes r ON r.id=t.route_id
                    WHERE st.stop_id=s.id AND $permission".$this->searchModeSql()."
                    AND EXISTS (SELECT 1 FROM stop_times other WHERE other.trip_id=t.id AND other.seq $direction st.seq))";
            }
            $q=$this->db->prepare($sql);
            $dlat=$radius/110000; $dlon=$radius/(111000*cos(deg2rad($point['lat'])));
            $q->execute([$point['lat']-$dlat,$point['lat']+$dlat,$point['lon']-$dlon,$point['lon']+$dlon]);
            $this->nearbyStops[$key]=[];
            foreach ($q as $row) {
                $row['lat']=(float)$row['lat']; $row['lon']=(float)$row['lon'];
                if (Geo::distance($point,$row)<=$radius) {
                    $this->stops[$row['id']]=$row;
                    $this->nearbyStops[$key][]=$row['id'];
                }
            }
        }
        $out=[];
        foreach ($this->nearbyStops[$key] as $id) {
            $row=$this->stops[$id];
            // Only locations are cached: every planning round must use its newly verified walk times.
            $row['walk']=$reverse ? $this->walkingSeconds($row,$point) : $this->walkingSeconds($point,$row);
            if ($row['walk']!==PHP_INT_MAX) { $out[]=$row; }
        }
        usort($out,static fn($a,$b)=>$a['walk']<=>$b['walk']);
        return array_slice($out,0,30);
    }

    private const NEARBY_STOP_LIMIT = 6;
    private const CLOSE_BOARDING_RADIUS = 500;
    private const NEARBY_WINDOW = 1800;
    private const NEARBY_LATER_WINDOW = 86400;
    private const NEARBY_TYPES = '(r.type IN (0,1,2,3,4) OR r.type BETWEEN 100 AND 199 OR r.type BETWEEN 700 AND 799 OR r.type BETWEEN 1000 AND 1099)';

    /** Choose physical boarding stops before reading their departure times. */
    private function nearbyBoardingStops(array $point, int $radius, array $knownStops): array
    {
        $find = function (int $limit, array $ids = []) use ($point): array {
            $select = 'SELECT s.id,s.lat,s.lon FROM stops s WHERE s.lat BETWEEN ? AND ? AND s.lon BETWEEN ? AND ?';
            if ($ids) { $select .= ' AND s.id IN ('.implode(',',array_fill(0,count($ids),'?')).')'; }
            $select .= ' AND EXISTS (SELECT 1 FROM stop_times st JOIN trips t ON t.id=st.trip_id JOIN routes r ON r.id=t.route_id
                WHERE st.stop_id=s.id AND st.pickup<>1 AND '.self::NEARBY_TYPES.'
                AND EXISTS (SELECT 1 FROM stop_times later WHERE later.trip_id=t.id AND later.seq>st.seq))';
            $query=$this->db->prepare($select);
            // Slightly generous bounding box. The geographic distance check is the actual limit.
            $dlat=$limit/110000; $dlon=$dlat/cos(deg2rad($point['lat']));
            $query->execute(array_merge([$point['lat']-$dlat,$point['lat']+$dlat,$point['lon']-$dlon,$point['lon']+$dlon],$ids));
            $stops=[];
            foreach ($query as $row) {
                $distance=Geo::distance($point,$row);
                if ($distance<=$limit) { $stops[]=['id'=>$row['id'],'distance'=>$distance]; }
            }
            usort($stops,static fn($a,$b)=>($a['distance']<=>$b['distance']) ?: strcmp($a['id'],$b['id']));
            return $stops;
        };
        $rings=array_unique([min(500,$radius),min(1000,$radius),$radius]);
        if ($knownStops) {
            $stops=$find($radius,$knownStops);
            if (count($stops)===count($knownStops)) {
                $searched=$radius;
                if (count($stops)===self::NEARBY_STOP_LIMIT) {
                    foreach ($rings as $ring) {
                        if (end($stops)['distance']<=$ring) { $searched=$ring; break; }
                    }
                }
                return [$stops,$searched,true];
            }
        }
        foreach ($rings as $searched) {
            $stops=$find($searched);
            if (count($stops)>=self::NEARBY_STOP_LIMIT) { break; }
        }
        return [array_slice($stops,0,self::NEARBY_STOP_LIMIT),$searched,false];
    }

    /** Read departures in boarding order using the (stop_id, departure) index. */
    private function nearbyDepartures(array $stop, array $day, int $from, int $to, array $access): \Generator
    {
        if ($from>$to || $to<$day['base']) { return; }
        $marks=implode(',',array_fill(0,count($day['ids']),'?'));
        $direction=in_array('trip_directions',$this->metadataTables,true) ? '(SELECT direction_id FROM trip_directions WHERE trip_id=t.id)' : 'NULL';
        $q=$this->db->prepare("SELECT t.id trip_id,t.route_id,t.headsign,t.shape_id,r.name route_name,r.type,st.stop_id,st.seq,st.arrival,st.departure,st.pickup,$direction direction_id,
                (SELECT last.stop_id FROM stop_times last WHERE last.trip_id=t.id ORDER BY last.seq DESC LIMIT 1) terminal_id
            FROM stop_times st JOIN trips t ON t.id=st.trip_id JOIN routes r ON r.id=t.route_id
            WHERE st.stop_id=? AND st.departure BETWEEN ? AND ? AND st.pickup<>1 AND ".self::NEARBY_TYPES."
            AND t.service_id IN ($marks)
            AND EXISTS (SELECT 1 FROM stop_times later WHERE later.trip_id=t.id AND later.seq>st.seq)
            ORDER BY st.departure");
        $q->execute(array_merge([$stop['id'],$from-$day['base'],$to-$day['base']],$day['ids']));
        foreach ($q as $row) {
            if (($access['fromTripId'] ?? '')===$row['trip_id'] && ($access['serviceDate'] ?? '')===$day['date']) { continue; }
            if (isset($access['fromStopId'])) {
                $rule=$this->transferRules->between((string)$access['fromStopId'],$row['stop_id'],[
                    'fromTripId'=>$access['fromTripId'] ?? '', 'fromRouteId'=>$access['fromRouteId'] ?? '',
                    'toTripId'=>$row['trip_id'],'toRouteId'=>$row['route_id']]);
                if (!$rule['allowed'] || $day['base']+(int)$row['departure']<($access['arrival'] ?? $from)+(int)$rule['minimumSeconds']) { continue; }
            }
            $row['base']=$day['base']; $row['date']=$day['date']; $row['mode']=self::mode((int)$row['type']);
            $row['stop']=$stop;
            yield $this->nearbyDirectionKey($row) => $row;
        }
    }

    private function nearbyDirectionKey(array $row): string
    {
        return substr(hash('sha256',$row['mode']."\0".$row['route_name']."\0".($row['headsign'] ?: $row['terminal_id'])."\0".($row['direction_id'] ?? '')),0,24);
    }

    /** The nearest six boarding stops, with a short window and one later service for quiet stops. */
    public function nearbyBus(array $point, ?int $now=null, string $stopId='', string $serviceKey='', int $radius=2000, array $access=[], array $knownStops=[], ?callable $progress=null): array
    {
        $this->activeGuard(); $now ??= time();
        if ($radius<100 || $radius>2000) { throw new \InvalidArgumentException('Choose a search radius between 100 and 2000 metres.'); }
        if (count($knownStops)>self::NEARBY_STOP_LIMIT) { throw new \InvalidArgumentException('Choose up to six nearby stops.'); }
        if ($progress && !$knownStops) { $progress('nearby-stops'); }
        [$nearby,$searched,$reused]=$this->nearbyBoardingStops($point,$radius,$knownStops);
        $nearby=array_map(fn($stop)=>$this->publicStop((string)$stop['id'])+$stop,$nearby);
        $requestedStop=array_column($nearby,null,'id')[$stopId] ?? null;
        $result=['stop'=>$requestedStop ?? $nearby[0] ?? null,'nearbyStops'=>$nearby,'departure'=>null,'geometry'=>[],'vehicle'=>null,'services'=>[],
            'generatedAt'=>date(DATE_ATOM,$now),'estimated'=>true,'radius'=>$searched,'centre'=>$point,'shortlistReused'=>$reused,
            'message'=>$nearby ? 'No reachable departures are in the timetable for these stops.' : "No boarding stop within $radius metres."];
        if (!$nearby) { return $result; }
        if ($progress) { $progress('nearby-departures'); }
        $groups=[];
        $days=$this->serviceDays($now,self::NEARBY_LATER_WINDOW);
        foreach ($nearby as $stop) {
            $walk=$access['walkSeconds'][$stop['id']] ?? ($stop['distance']<0.5 ? 0 : (int)ceil($stop['distance']*1.3/1.25));
            $reference=max($now,$access['arrival'] ?? $now);
            $ready=$reference+$walk+($walk>0 || isset($access['fromStopId']) ? 120 : 0);
            $until=$ready+self::NEARBY_WINDOW;
            $atStop=[];
            foreach ($days as $day) {
                foreach ($this->nearbyDepartures($stop,$day,$ready,$until,$access) as $key=>$row) {
                    if (!isset($atStop[$key]) || $row['base']+$row['departure']<$atStop[$key]['base']+$atStop[$key]['departure']) { $atStop[$key]=$row; }
                }
            }
            $requiredKey=$stop['id']===$stopId ? $serviceKey : '';
            if (!$atStop || ($requiredKey!=='' && !isset($atStop[$requiredKey]))) {
                $later=null; $laterKey='';
                foreach ($days as $day) {
                    foreach ($this->nearbyDepartures($stop,$day,$until+1,$now+self::NEARBY_LATER_WINDOW,$access) as $key=>$row) {
                        if ($requiredKey!=='' && $key!==$requiredKey) { continue; }
                        if (!$later || $row['base']+$row['departure']<$later['base']+$later['departure']) { $later=$row; $laterKey=$key; }
                        break;
                    }
                }
                if ($later) { $atStop[$laterKey]=$later+['later'=>true]; }
            }
            foreach ($atStop as $key=>$row) {
                $old=$groups[$key] ?? null;
                // Keep the exact requested boarding stop for an explicit selection.
                if (!$old || ($stopId!=='' && $row['stop_id']===$stopId)
                    || ($old['stop_id']!==$stopId && !empty($old['later']) && empty($row['later']))) { $groups[$key]=$row; }
            }
        }
        foreach ($groups as $key=>$trip) {
            $terminal=$this->stop($trip['terminal_id']);
            $result['services'][]=array_merge(['key'=>$key,'tripId'=>$trip['trip_id'],'routeId'=>$trip['route_id'],'routeName'=>$trip['route_name'],'shapeId'=>(string)$trip['shape_id'],
                'headsign'=>$trip['headsign'] ?: $terminal['name'],'destination'=>$terminal['name'],'mode'=>$trip['mode'],
                'serviceDate'=>$trip['date'],'stopId'=>$trip['stop_id'],'stopName'=>$trip['stop']['name'],'stop'=>$trip['stop'],
                'sequence'=>(int)$trip['seq'],'directionId'=>$trip['direction_id'],
                'accessVerified'=>array_key_exists($trip['stop_id'],$access['walkSeconds'] ?? []),'later'=>!empty($trip['later']),
                'arrival'=>date(DATE_ATOM,$trip['base']+(int)$trip['arrival']),
                'departure'=>date(DATE_ATOM,$trip['base']+(int)$trip['departure']),'pickupType'=>(int)$trip['pickup']],
                $this->routeStyle($trip['route_id'],$trip['route_name'],(int)$trip['type']));
        }
        usort($result['services'],static fn($a,$b)=>($a['later']<=>$b['later']) ?: (($a['stop']['distance']<=>$b['stop']['distance']) ?: (strtotime($a['departure'])<=>strtotime($b['departure']))));
        if (!$result['services']) { return $result; }
        $selected=$result['services'][0];
        foreach ($result['services'] as $service) {
            if ($service['key']===$serviceKey || ($serviceKey==='' && $service['stopId']===$stopId)) { $selected=$service; break; }
        }
        $fixedSelection=$serviceKey!=='' && $requestedStop!==null;
        if ((($access['requireKey'] ?? false) || $fixedSelection) && ($selected['key']!==$serviceKey || $selected['stopId']!==$stopId)) {
            $result['message']='No reachable departure in this direction at the selected stop.'; return $result;
        }
        $result['stop']=$selected['stop']; $result['departure']=$selected;
        $result['geometry']=$this->shape($groups[$selected['key']]['shape_id']);
        $result['vehicle']=$this->approach($selected['tripId'],$selected['stopId'],$now,$selected['serviceDate'],$selected['departure']);
        $result['message']='Next reachable departures at nearby boarding stops. Positions and arrivals are timetable estimates.';
        return $result;
    }

    /** Explicitly confirmed trip: locate the next legal alighting visit, never infer boarding. */
    public function onboardContext(string $tripId,string $date,array $point,int $afterSequence=0,int $alightSequence=0,?int $now=null): array
    {
        $now ??= time();
        $board=$this->timetable('',$tripId,$now,$date); $stops=$board['stops']; $trip=$board['trip'];
        if (count($stops)<2 || strtotime($stops[0]['departure'])>$now+300 || strtotime(end($stops)['arrival'])<$now-7200) {
            throw new \InvalidArgumentException('Choose a service that is running before confirming you are on board.');
        }
        $q=$this->db->prepare('SELECT shape_id FROM trips WHERE id=?'); $q->execute([$tripId]); $shape=$this->shape((string)$q->fetchColumn());
        if (count($shape)<2) { $shape=[]; }
        $visits=array_map(static fn($s)=>['lat'=>$s['lat'],'lon'=>$s['lon']],$stops);
        $indices=Geo::stopIndices($shape,$visits); $candidates=[]; $choices=[];
        foreach ($stops as $i=>$stop) {
            if ($i>0 && $stop['sequence']>$afterSequence && $stop['dropoffType']!==1) { $choices[]=$stop; }
            if (!$shape || !isset($stops[$i+1]) || $stop['sequence']<$afterSequence) { continue; }
            $line=Geo::betweenStops($shape,$visits,$indices,$i,$i+1); $projection=Geo::project($line,$point);
            $candidates[]=array_merge($projection,['index'=>$i,'line'=>$line]);
        }
        usort($candidates,static fn($a,$b)=>$a['distance']<=>$b['distance']);
        $match=$candidates[0] ?? null; $ambiguous=!$match || $match['distance']>120;
        foreach ($candidates as $other) {
            if (!$match || $other['index']===$match['index'] || $other['distance']>$match['distance']+10) { continue; }
            // Adjacent legs legitimately meet at one stop; a long retraced road is ambiguous.
            if (abs($other['index']-$match['index'])===1 && Geo::distance($point,$stops[max($other['index'],$match['index'])])<40) { continue; }
            $ambiguous=true;
        }
        $context=['trip'=>$trip,'choices'=>$choices,'nextStop'=>null,'needsStopChoice'=>$ambiguous && !$alightSequence,
            'passedSequence'=>$afterSequence,'estimated'=>true,'geometry'=>[], 'message'=>'Choose the stop you will get off at.'];
        if ($context['needsStopChoice']) { return $context; }
        $chosen=null;
        foreach ($stops as $i=>$stop) {
            if ($i===0 || $stop['sequence']<=$afterSequence || $stop['dropoffType']===1) { continue; }
            if ($alightSequence ? $stop['sequence']===$alightSequence : $i>($match['index'] ?? -1)) { $chosen=$i; break; }
        }
        if ($chosen===null || ($match && !$ambiguous && $chosen<=$match['index'])) {
            throw new \InvalidArgumentException('Choose an alighting stop ahead that allows passengers to get off.');
        }
        $stop=$stops[$chosen]; $seconds=max(0,strtotime($stop['arrival'])-$now);
        if ($match && !$ambiguous) {
            $i=$match['index']; $remaining=max(0,strtotime($stops[$i+1]['arrival'])-strtotime($stops[$i]['departure']))*(1-$match['fraction']);
            $seconds=(int)ceil($remaining+max(0,strtotime($stop['arrival'])-strtotime($stops[$i+1]['arrival'])));
            if (Geo::distance($point,$stop)<25) { $seconds=0; }
            $context['geometry']=Geo::betweenStops($shape,$visits,$indices,$i,$chosen);
            $projection=Geo::project($context['geometry'],$point);
            $context['geometry']=Geo::tail($context['geometry'],$projection['fraction']);
            $context['passedSequence']=$stops[$i]['sequence'];
        }
        $context['choices']=array_values(array_filter($choices,static fn($s)=>$s['sequence']>$context['passedSequence']));
        $context['nextStop']=$this->publicStop($stop['id'])+['sequence'=>$stop['sequence'],'dropoffType'=>$stop['dropoffType']];
        $context['alightAt']=date(DATE_ATOM,$now+$seconds);
        $context['message']='Alight here, then walk. Arrival and vehicle positions are estimates.';
        return $context;
    }

    /** In-app scheduled departures or the full stop-by-stop timetable of a trip. */
    public function timetable(string $stopId='', string $tripId='', ?int $now=null, ?string $serviceDate=null): array
    {
        $this->activeGuard();
        if (($stopId==='') === ($tripId==='')) {
            throw new \InvalidArgumentException('Choose one stop or one service to view its timetable.');
        }
        $now ??= time();
        $result=['mode'=>'timetable','timezone'=>'Australia/Perth','generatedAt'=>date(DATE_ATOM,$now),
            'estimated'=>true,'departures'=>[], 'message'=>'Scheduled times in Perth time. Live delays and cancellations are not included.'];
        if ($tripId!=='') {
            $q=$this->db->prepare('SELECT t.*,r.name route_name,r.type FROM trips t JOIN routes r ON r.id=t.route_id WHERE t.id=?');
            $q->execute([$tripId]); $trip=$q->fetch();
            if (!$trip) { throw new \InvalidArgumentException('This service was not found in the imported timetable.'); }
            $reference=$now; $horizon=86400;
            if ($serviceDate!==null) {
                $date=\DateTimeImmutable::createFromFormat('!Ymd',$serviceDate,new \DateTimeZone('Australia/Perth'));
                if (!$date || $date->format('Ymd')!==$serviceDate) { throw new \InvalidArgumentException('Choose a valid service date (YYYYMMDD).'); }
                $reference=$date->setTime(12,0)->getTimestamp(); $horizon=0;
            }
            $chosen=null; $best=PHP_INT_MAX;
            foreach ($this->serviceDays($reference,$horizon) as $day) {
                if ($serviceDate!==null && $serviceDate!==$day['date']) { continue; }
                if (!in_array($trip['service_id'],$day['ids'],true)) { continue; }
                $start=$day['base']+(int)$trip['start']; $end=$day['base']+(int)$trip['end'];
                $distance=$now<=$end ? max(0,$start-$now) : 172800+$now-$end;
                if ($distance<$best) { $best=$distance; $chosen=$day; }
            }
            if (!$chosen) { throw new \InvalidArgumentException('This service does not run on the selected day.'); }
            $result['serviceDate']=$chosen['date'];
            $result['trip']=array_merge(['id'=>$trip['id'],'routeId'=>$trip['route_id'],'routeName'=>$trip['route_name'],
                'mode'=>self::mode((int)$trip['type']),'headsign'=>$trip['headsign'],'serviceDate'=>$chosen['date']],
                $this->routeStyle($trip['route_id'],$trip['route_name'],(int)$trip['type']));
            $q=$this->db->prepare('SELECT s.*,st.arrival,st.departure,st.seq,st.pickup,st.dropoff FROM stop_times st JOIN stops s ON s.id=st.stop_id WHERE st.trip_id=? ORDER BY st.seq');
            $q->execute([$tripId]); $result['stops']=[];
            foreach ($q as $row) {
                $result['stops'][]=['id'=>$row['id'],'name'=>$row['name'],'lat'=>(float)$row['lat'],'lon'=>(float)$row['lon'],
                    'sequence'=>(int)$row['seq'],
                    'arrival'=>date(DATE_ATOM,$chosen['base']+(int)$row['arrival']),
                    'departure'=>date(DATE_ATOM,$chosen['base']+(int)$row['departure']),
                    'pickupType'=>(int)$row['pickup'],'dropoffType'=>(int)$row['dropoff']];
            }
            return $result;
        }
        $q=$this->db->prepare('SELECT id,name,lat,lon FROM stops WHERE id=?'); $q->execute([$stopId]);
        $stop=$q->fetch();
        if (!$stop) { throw new \InvalidArgumentException('This stop was not found in the imported timetable.'); }
        $stop['lat']=(float)$stop['lat']; $stop['lon']=(float)$stop['lon']; $result['stop']=$stop;
        $horizon=21600;
        foreach ($this->serviceDays($now,$horizon) as $day) {
            $marks=implode(',',array_fill(0,count($day['ids']),'?'));
            $q=$this->db->prepare("SELECT st.arrival,st.departure,st.pickup,t.id trip_id,t.route_id,t.headsign,r.name route_name,r.type
                FROM stop_times st JOIN trips t ON t.id=st.trip_id JOIN routes r ON r.id=t.route_id
                WHERE st.stop_id=? AND st.pickup<>1 AND t.service_id IN ($marks) AND st.departure>=? AND st.departure<=?
                ORDER BY st.departure,st.trip_id LIMIT 20");
            $q->execute(array_merge([$stopId],$day['ids'],[$now-$day['base'],$now+$horizon-$day['base']]));
            foreach ($q as $row) {
                $result['departures'][]=array_merge(['tripId'=>$row['trip_id'],'serviceDate'=>$day['date'],'routeId'=>$row['route_id'],
                    'routeName'=>$row['route_name'],'mode'=>self::mode((int)$row['type']),'headsign'=>$row['headsign'],
                    'departure'=>date(DATE_ATOM,$day['base']+(int)$row['departure']),
                    'arrival'=>date(DATE_ATOM,$day['base']+(int)$row['arrival']),
                    'stopId'=>$stop['id'],'stopName'=>$stop['name'],'pickupType'=>(int)$row['pickup']],
                    $this->routeStyle($row['route_id'],$row['route_name'],(int)$row['type']));
            }
        }
        usort($result['departures'],static fn($a,$b)=>strtotime($a['departure'])<=>strtotime($b['departure']));
        $result['departures']=array_slice($result['departures'],0,20);
        if (!$result['departures']) { $result['message']='No scheduled departures at this stop in the next six hours. Try a nearby platform or stop.'; }
        return $result;
    }

    /** Find the next ride on the same route and service day between the two selected stops. */
    public function laterDeparture(string $tripId, string $serviceDate, string $from, string $to, int $boarding, ?int $listFrom=null): array
    {
        $this->activeGuard();
        $date=\DateTimeImmutable::createFromFormat('!Ymd',$serviceDate,new \DateTimeZone('Australia/Perth'));
        if (!$date || $date->format('Ymd')!==$serviceDate || $from===$to) {
            throw new \InvalidArgumentException('Choose a scheduled service and two different stops.');
        }
        $base=$date->getTimestamp();
        $seconds=$boarding-$base;
        $serviceIds=[];
        foreach ($this->serviceDays($base) as $day) {
            if ($day['date']===$serviceDate) { $serviceIds=$day['ids']; break; }
        }
        if (!$serviceIds || $seconds<0) { return ['checked'=>false]; }
        $marks=implode(',',array_fill(0,count($serviceIds),'?'));
        $query=$this->db->prepare("SELECT t.route_id
            FROM trips t JOIN stop_times b ON b.trip_id=t.id
            WHERE t.id=? AND b.stop_id=? AND b.departure=? AND b.pickup<>1 AND t.service_id IN ($marks)
            AND EXISTS (SELECT 1 FROM stop_times a WHERE a.trip_id=t.id AND a.stop_id=? AND a.seq>b.seq AND a.dropoff<>1)");
        $query->execute(array_merge([$tripId,$from,$seconds],$serviceIds,[$to]));
        $route=$query->fetchColumn();
        if ($route===false) { return ['checked'=>false]; }
        $range=$listFrom===null ? 'b.departure>?' : 'b.departure>=?';
        $dropoff=$listFrom===null ? 'a.dropoff' : 'MIN(a.dropoff)';
        $order=$listFrom===null ? 'ORDER BY b.departure,t.id,a.seq LIMIT 1' : 'GROUP BY t.id,b.seq ORDER BY b.departure,t.id';
        $query=$this->db->prepare("SELECT t.id,t.headsign,b.departure,b.pickup,$dropoff dropoff
            FROM trips t JOIN stop_times b ON b.trip_id=t.id JOIN stop_times a ON a.trip_id=t.id
            WHERE t.route_id=? AND b.stop_id=? AND $range AND b.pickup<>1
            AND a.stop_id=? AND a.seq>b.seq AND a.dropoff<>1 AND t.service_id IN ($marks)
            $order");
        $query->execute(array_merge([$route,$from,$listFrom===null ? $seconds : max(0,$listFrom-$base),$to],$serviceIds));
        if ($listFrom!==null) {
            $departures=[];
            foreach ($query as $row) {
                $departures[]=['tripId'=>(string)$row['id'],'serviceDate'=>$serviceDate,'stopId'=>$from,'headsign'=>$row['headsign'],
                    'departure'=>date(DATE_ATOM,$base+(int)$row['departure']), 'arrangement'=>(int)$row['pickup']!==0 || (int)$row['dropoff']!==0];
            }
            return ['checked'=>true,'departures'=>$departures];
        }
        $next=$query->fetch();
        return ['checked'=>true,'tripId'=>$next ? (string)$next['id'] : null,'departure'=>$next ? date(DATE_ATOM,$base+(int)$next['departure']) : null,
            'arrangement'=>$next && ((int)$next['pickup']!==0 || (int)$next['dropoff']!==0)];
    }

    /** The remaining incoming path to a particular scheduled boarding-stop visit. */
    public function approach(string $tripId,string $stopId,?int $now=null,?string $serviceDate=null,?string $boardingAt=null): array
    {
        if ($tripId==='' || $stopId==='') { throw new \InvalidArgumentException('Choose a service and its boarding stop.'); }
        $now ??= time();
        $table=$this->timetable('',$tripId,$now,$serviceDate);
        $stops=$table['stops']; $target=null; $firstMatch=null;
        $requested=null;
        if ($boardingAt!==null) {
            $normalized=str_ends_with($boardingAt,'Z') ? substr($boardingAt,0,-1).'+00:00' : $boardingAt;
            $parsed=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP',$normalized);
            $errors=\DateTimeImmutable::getLastErrors();
            if (!$parsed || ($errors!==false && ($errors['warning_count'] || $errors['error_count'])) || $parsed->format(DATE_ATOM)!==$normalized) {
                throw new \InvalidArgumentException('Choose a valid boarding time.');
            }
            $requested=$parsed->getTimestamp();
        }
        foreach ($stops as $i=>$stop) {
            if ($stop['id']!==$stopId) { continue; }
            $firstMatch ??= $i;
            if ($requested!==null) {
                if (strtotime($stop['departure'])===$requested) { $target=$i; break; }
            } elseif (strtotime($stop['departure'])>=$now) { $target=$i; break; }
        }
        if ($target===null && $requested===null) { $target=$firstMatch; }
        if ($target===null) { throw new \InvalidArgumentException('That boarding-stop visit was not found on this service.'); }
        $boarding=$stops[$target]; $arrival=strtotime($boarding['arrival']); $departure=strtotime($boarding['departure']);
        $q=$this->db->prepare('SELECT id,shape_id,start,end FROM trips WHERE id=?'); $q->execute([$tripId]);
        $trip=$q->fetch();
        $shape=$this->shape((string)$trip['shape_id']);
        $indices=Geo::stopIndices($shape,$stops);
        $currentIndex=0;
        foreach ($stops as $i=>$stop) { if (strtotime($stop['arrival'])<=$now) { $currentIndex=$i; } }
        $before=$stops[$currentIndex]; $after=$stops[min(count($stops)-1,$currentIndex+1)];
        $segment=Geo::betweenStops($shape,$stops,$indices,$currentIndex,min(count($stops)-1,$currentIndex+1));
        $f=max(0,min(1,($now-strtotime($before['departure']))/max(1,strtotime($after['arrival'])-strtotime($before['departure']))));
        $position=Geo::position($segment,$f);
        $notStarted=$now<strtotime($stops[0]['departure']);
        $phase=$now>$departure ? 'departed' : ($now>=$arrival ? 'at-stop' : ($notStarted ? 'not-started' : 'approaching'));
        $geometry=[];
        if (in_array($phase,['approaching','not-started'],true) && $currentIndex<$target) {
            $geometry=Geo::tail($segment,$f);
            for ($i=$currentIndex+1;$i<$target;$i++) {
                $next=Geo::betweenStops($shape,$stops,$indices,$i,$i+1);
                if ($geometry && $next && end($geometry)===$next[0]) { array_shift($next); }
                $geometry=array_merge($geometry,$next);
            }
        } elseif ($phase==='at-stop') {
            $geometry=[[$boarding['lat'],$boarding['lon']]];
            $position=['lat'=>$boarding['lat'],'lon'=>$boarding['lon'],'bearing'=>$position['bearing']];
        }
        // The small approach response can render the selected vehicle independently
        // of the viewport fleet request, including trips that have not started yet.
        $base=(new \DateTimeImmutable($table['serviceDate'],new \DateTimeZone('Australia/Perth')))->setTime(0,0)->getTimestamp();
        $timedStops=[];
        foreach ($stops as $i=>$stop) {
            $timedStops[]=array_merge($stop,['seq'=>$stop['sequence'],
                'arrival'=>strtotime($stop['arrival'])-$base,'departure'=>strtotime($stop['departure'])-$base]);
            $trip['shapeStopIndices'][$stop['sequence']]=$indices[$i];
        }
        $motion=VehicleMotion::predict($this->db,$trip,$timedStops[$currentIndex],
            $timedStops[min(count($stops)-1,$currentIndex+1)],$shape,$now-$base,$position,$segment);
        return array_merge($table['trip'],['id'=>$table['serviceDate'].'-'.$tripId,'tripId'=>$tripId,'stop'=>$boarding,'geometry'=>$geometry,'position'=>$position,'motion'=>$motion,
            'arrival'=>$boarding['arrival'],'departure'=>$boarding['departure'],'secondsToStop'=>max(0,$arrival-$now),
            'phase'=>$phase,'upcoming'=>$notStarted,'estimated'=>true,'generatedAt'=>date(DATE_ATOM,$now)]);
    }

    public function plan(array $from,array $to,int $now,array $walkDurations=[],bool $wide=false,?callable $progress=null,?array $boarding=null,?RouteTrace $trace=null): array
    {
        return $this->journeyCandidates($from,$to,$now,null,$walkDurations,$wide,$progress,$boarding,$trace);
    }

    public function transferRule(string $fromId,string $toId,array $context=[]): array
    {
        return $this->transferRules->between($fromId,$toId,$context);
    }

    public function planArrivingBy(array $from,array $to,int $now,int $deadline,array $walkDurations=[],bool $wide=false,?callable $progress=null,?array $boarding=null,?RouteTrace $trace=null): array
    {
        return $this->journeyCandidates($from,$to,$now,$deadline,$walkDurations,$wide,$progress,$boarding,$trace);
    }

    private function journeyCandidates(array $from,array $to,int $now,?int $deadline,array $walkDurations,bool $wide,?callable $progress,?array $boarding,?RouteTrace $trace): array
    {
        $this->activeGuard();
        $this->walkDurations=$walkDurations;
        if ($progress) { $progress($wide ? 'widening' : 'endpoints'); }
        $origins=$this->nearby($from,2000,false,true);
        $destinations=$this->nearby($to,2000,true,true);
        $moreStops=count($origins)>6 || count($destinations)>6;
        $starts=$wide ? $origins : array_slice($origins,0,6);
        $ends=$wide ? $destinations : array_slice($destinations,0,6);
        $trace?->emit('stops',['origins'=>$origins,'destinations'=>$destinations,'startCount'=>count($starts),'endCount'=>count($ends)]);
        if ($progress && !$boarding) { $progress('direct'); }
        // Direct trips only touch departures at endpoint stops. Include farther stops
        // here so a single through service can compete without a second network scan.
        if (!$boarding) $trace?->emit('direct-start');
        $direct=$boarding ? null : $this->directJourney($from,$to,$now,$deadline,$origins,$destinations,$trace);
        if (!$boarding) $trace?->candidate('direct-result',$direct);
        if ($progress) { $progress($deadline===null ? 'connections' : 'arrive-by'); }
        $search=function (array $starts,array $ends,string $skip='',?array $seed=null) use ($from,$to,$now,$deadline,$boarding,$trace): ?array {
            $forward=$deadline===null || $boarding;
            $trace?->emit('scan-start',['direction'=>$forward ? 'forward' : 'reverse','startCount'=>count($starts),'endCount'=>count($ends),'alternate'=>$skip!=='']);
            $found=$forward
                ? $this->scan($from,$to,$now,$starts,$ends,$skip,$seed,$boarding,$trace)
                : $this->scanArrivingBy($from,$to,$now,$deadline,$starts,$ends,$skip,$seed,$trace);
            $trace?->candidate('scan-result',$found);
            return $found;
        };
        $first=$search($starts,$ends,'',$direct);
        if (!$first && !$wide && $moreStops) {
            if ($progress) { $progress('widening'); }
            $starts=$origins; $ends=$destinations; $wide=true;
            $trace?->emit('widen',['startCount'=>count($starts),'endCount'=>count($ends)]);
            $first=$search($starts,$ends);
        }
        $journeys=[];
        if ($first) {
            $journeys[]=$first;
            // Keep a nearby direct alternative when it saves a change for a modest time cost.
            $timeCost=$direct ? ($deadline===null
                ? strtotime($direct['arrival'])-strtotime($first['arrival'])
                : strtotime($first['departure'])-strtotime($direct['departure'])) : PHP_INT_MAX;
            if ($direct && $first['transfers']>0 && $timeCost<=900) { $journeys[]=$direct; }
            elseif (!$boarding) {
                foreach ($first['legs'] as $leg) {
                    if ($leg['mode']==='walk') { continue; }
                    $alternate=$search($starts,$ends,$leg['tripId']);
                    if ($alternate && $alternate['id']!==$first['id']) { $journeys[]=$alternate; }
                    break;
                }
            }
        }
        return ['journeys'=>$journeys,'mode'=>'timetable','widerStopsAvailable'=>$moreStops && !$wide,'searchedWider'=>$wide,
            'message'=>$journeys ? '' : ($boarding ? 'No journey can use that departure from the selected stop. Try another time.' : ($deadline===null ? 'No journey found in the next three hours. Try another time or a nearby entrance.'
                : 'No feasible arrival found in the three hours before your appointment. Try an earlier arrival or a nearby public entrance.'))];
    }

    private function directJourney(array $from,array $to,int $now,?int $deadline,array $origins,array $destinations,?RouteTrace $trace=null): ?array
    {
        if (!$origins || !$destinations || !$this->searchModes) { return null; }
        $origins=array_column($origins,null,'id'); $destinations=array_column($destinations,null,'id');
        $fromMarks=implode(',',array_fill(0,count($origins),'?'));
        $toMarks=implode(',',array_fill(0,count($destinations),'?'));
        $earliest=$deadline===null ? $now : max($now,$deadline-10800);
        $end=$deadline ?? $now+10800;
        $best=null; $bestScore=PHP_INT_MAX; $bestAccess=PHP_INT_MAX; $examined=0; $feasible=0;
        $localOrigins=array_filter($origins,static fn($stop)=>Geo::distance($from,$stop)<=self::CLOSE_BOARDING_RADIUS);
        foreach ($this->serviceDays($earliest,$end-$earliest) as $day) {
            $marks=implode(',',array_fill(0,count($day['ids']),'?'));
            $q=$this->db->prepare("SELECT t.id trip_id,t.route_id,t.headsign,t.shape_id,r.name route_name,r.type,
                    a.stop_id from_id,b.stop_id to_id,a.departure,b.arrival
                FROM stop_times a JOIN trips t ON t.id=a.trip_id JOIN routes r ON r.id=t.route_id
                JOIN stop_times b ON b.trip_id=a.trip_id AND b.seq>a.seq
                WHERE a.stop_id IN ($fromMarks) AND a.departure BETWEEN ? AND ? AND a.pickup=0
                AND b.stop_id IN ($toMarks) AND b.dropoff=0 AND t.service_id IN ($marks)".$this->searchModeSql());
            $q->execute(array_merge(array_keys($origins),[$earliest-$day['base'],$end-$day['base']],array_keys($destinations),$day['ids']));
            foreach ($q as $ride) {
                if ($trace) $examined++;
                $start=$origins[$ride['from_id']]; $finish=$destinations[$ride['to_id']];
                $board=$day['base']+(int)$ride['departure']; $alight=$day['base']+(int)$ride['arrival'];
                $leave=$board-$start['walk']-($start['walk'] ? 120 : 0);
                $arrive=$alight+$finish['walk'];
                if ($leave<$earliest || $alight<$board || ($deadline!==null && $arrive>$deadline)) { continue; }
                if ($trace) $feasible++;
                $score=$deadline===null ? $arrive : -$leave;
                $access=isset($localOrigins[$ride['from_id']]) ? $start['walk'] : PHP_INT_MAX;
                if ($score>$bestScore || ($score===$bestScore && $access>=$bestAccess)) { continue; }
                $bestScore=$score; $bestAccess=$access;
                $best=[$ride,$day['date'],$start,$finish,$board,$alight,$deadline===null ? $now : $leave,$arrive];
            }
        }
        $trace?->emit('direct-count',['examined'=>$examined,'feasible'=>$feasible]);
        if (!$best) { return null; }
        [$ride,$date,$start,$finish,$board,$alight,$leave,$arrive]=$best;
        $legs=[];
        if ($start['walk']) { $legs[]=Demo::walk($from,$start,$leave,$leave+$start['walk']); }
        $legs[]=array_merge(['mode'=>self::mode((int)$ride['type']),'tripId'=>$ride['trip_id'],'routeId'=>$ride['route_id'],'routeName'=>$ride['route_name'],
            'headsign'=>$ride['headsign'],'serviceDate'=>$date,'from'=>$this->stop($start['id']),'to'=>$this->stop($finish['id']),'departure'=>date(DATE_ATOM,$board),
            'arrival'=>date(DATE_ATOM,$alight),'geometry'=>Geo::slice($this->shape($ride['shape_id']),$start,$finish)],
            $this->routeStyle($ride['route_id'],$ride['route_name'],(int)$ride['type']));
        if ($finish['walk']) { $legs[]=Demo::walk($finish,$to,$alight,$arrive); }
        $journey=['id'=>substr(hash('sha256',$ride['trip_id'].($deadline===null ? '-'.$arrive : '-'.$leave)),0,16),
            'departure'=>date(DATE_ATOM,$leave),'arrival'=>date(DATE_ATOM,$arrive),'duration'=>$arrive-$leave,
            'walkMinutes'=>(int)ceil(($start['walk']+$finish['walk'])/60),'transfers'=>0,'legs'=>$legs];
        if ($deadline!==null) { $journey['arriveBy']=date(DATE_ATOM,$deadline); }
        return $journey;
    }

    private function scanArrivingBy(array $from,array $to,int $now,int $deadline,array $starts,array $ends,string $skipTrip='',?array $seed=null,?RouteTrace $trace=null): ?array
    {
        $earliest=max($now,$deadline-10800); $queries=[]; $args=[];
        $direct=$this->walkingSeconds($from,$to); $best=$direct<=$this->directWalkLimit ? $deadline-$direct : PHP_INT_MIN;
        if ($seed && strtotime($seed['departure'])>$best) { $best=strtotime($seed['departure']); }
        else { $seed=null; }
        $earliest=max($earliest,$best);
        foreach ($earliest<=$deadline ? $this->serviceDays($earliest,$deadline-$earliest) : [] as $day) {
            $marks=implode(',',array_fill(0,count($day['ids']),'?'));
            $queries[]="SELECT c.*,c.departure+? dep,c.arrival+? arr,t.route_id,t.headsign,t.shape_id,r.name route_name,r.type,? || '-' || t.id AS service_key
                FROM connections c JOIN trips t ON t.id=c.trip_id JOIN routes r ON r.id=t.route_id
                WHERE t.service_id IN ($marks) AND c.departure>=? AND c.arrival<=? AND t.id<>?".$this->searchModeSql();
            $args=array_merge($args,[$day['base'],$day['base'],$day['date']],$day['ids'],[$earliest-$day['base'],$deadline-$day['base'],$skipTrip]);
        }
        $connections=[];
        if ($queries) {
            $connections=$this->db->prepare(implode(' UNION ALL ',$queries).' ORDER BY dep DESC,seq DESC');
            $connections->execute($args);
        }
        $nodes=[]; $labels=[]; $onboard=[]; $near=[]; $directDepartures=[];
        $origins=array_column($starts,null,'id');
        $chosen=null; $access=null;
        $qualified=$this->transferRules->hasQualifiedRules();
        $label=static function(string $id,array $node,?int $index=null) use (&$nodes,&$labels,$qualified): void {
            $ride=$node['nextRide'] ?? null;
            // Preserve following-trip context: forbidden and qualified transfers
            // cannot be dominated by a later but incompatible departure.
            $key=$node['boardings'].':'.($ride ? ($qualified ? $ride['tripId'].':' : '').$ride['stopId'] : 'destination');
            $old=$labels[$id][$key] ?? null;
            if ($old!==null && $nodes[$old]['time']>=$node['time']) { return; }
            $index ??= count($nodes); $nodes[$index]=$node; $labels[$id][$key]=$index;
        };
        foreach ($ends as $stop) {
            $time=$deadline-$stop['walk'];
            $label($stop['id'],['time'=>$time,'next'=>null,'boardings'=>0,'nextRide'=>null,
                'leg'=>$stop['walk'] ? Demo::walk($stop,$to,$time,$deadline) : null]);
        }
        $examined=0; $reachable=0;
        foreach ($connections as $c) {
            // Every earlier connection departs before our best complete origin
            // departure, so none can produce a later feasible start.
            if ($c['dep']<$best) { break; }
            if ($trace && ++$examined%4000===0) $trace->emit('scan-progress',['examined'=>$examined,'reachable'=>$reachable,'point'=>$this->stop($c['from_id'])]);
            $next=$onboard[$c['service_key']] ?? null; $alighting=false;
            if ($next===null && (int)$c['dropoff']===0) {
                foreach ($labels[$c['to_id']] ?? [] as $candidate) {
                    $node=$nodes[$candidate]; if ($node['boardings']>=4) { continue; }
                    $limit=$node['time']; $following=$node['nextRide'];
                    if ($following) {
                        $rule=$this->transferRule($c['to_id'],$following['stopId'],['fromTripId'=>$c['trip_id'],'fromRouteId'=>$c['route_id'],'toTripId'=>$following['tripId'],'toRouteId'=>$following['routeId']]);
                        if (!$rule['allowed']) { continue; }
                        $limit=min($limit-120,$following['departure']-$rule['minimumSeconds']);
                    }
                    if ($c['arr']>$limit) { continue; }
                    if ($next===null || $nodes[$next]['boardings']>$node['boardings']) { $next=$candidate; $alighting=true; }
                }
            }
            if ($next===null) { continue; }
            if ($trace) $reachable++;
            $a=$this->stop($c['from_id']); $b=$this->stop($c['to_id']); $index=count($nodes);
            $node=['time'=>(int)$c['dep'],'next'=>$next,'boardings'=>$nodes[$next]['boardings']+($alighting ? 1 : 0),
                'nextRide'=>['tripId'=>$c['trip_id'],'routeId'=>$c['route_id'],'stopId'=>$a['id'],'departure'=>(int)$c['dep']],
                'leg'=>array_merge(['mode'=>self::mode((int)$c['type']),'tripId'=>$c['trip_id'],'routeId'=>$c['route_id'],'routeName'=>$c['route_name'],
                    'headsign'=>$c['headsign'],'shapeId'=>$c['shape_id'],'serviceDate'=>substr($c['service_key'],0,8),'from'=>$a,'to'=>$b,
                    'departure'=>date(DATE_ATOM,(int)$c['dep']),'arrival'=>date(DATE_ATOM,(int)$c['arr'])],$this->routeStyle($c['route_id'],$c['route_name'],(int)$c['type']))];
            $nodes[$index]=$node; $onboard[$c['service_key']]=$index;
            if ((int)$c['pickup']!==0) { continue; }
            if (isset($origins[$a['id']])) {
                $stop=$origins[$a['id']]; $leave=$node['time']-$stop['walk']-($stop['walk'] ? 120 : 0);
                if ($leave>=$now && $leave>$best) {
                    $best=$leave; $chosen=$index; $access=$stop;
                    if ($trace) $trace->emit('improved',['point'=>$stop,'time'=>date(DATE_ATOM,$leave),'direction'=>'reverse']);
                }
            }
            $label($a['id'],$node,$index);
            if (!$qualified) {
                $key=$a['id'].':'.$node['boardings'];
                if (isset($directDepartures[$key]) && $directDepartures[$key]>=$node['time']) { continue; }
                $directDepartures[$key]=$node['time'];
            }
            $near[$a['id']] ??= $this->nearby($a,250,true);
            foreach ($near[$a['id']] as $stop) {
                if ($stop['id']===$a['id']) { continue; }
                $time=$node['time']-$stop['walk'];
                $label($stop['id'],['time'=>$time,'next'=>$index,'boardings'=>$node['boardings'],'nextRide'=>$node['nextRide'],
                    'leg'=>Demo::walk($stop,$a,$time,$node['time'])]);
            }
        }
        $trace?->emit('scan-count',['examined'=>$examined,'reachable'=>$reachable]);
        if ($best<$now) { return null; }
        $legs=[];
        if ($chosen===null && $seed) { return $seed; }
        if ($chosen===null) { $legs[]=Demo::walk($from,$to,$best,$deadline); }
        else {
            if ($access['walk']) { $legs[]=Demo::walk($from,$access,$best,$best+$access['walk']); }
            for ($index=$chosen;$index!==null;$index=$nodes[$index]['next']) { if ($nodes[$index]['leg']) { $legs[]=$nodes[$index]['leg']; } }
        }
        $merged=[];
        foreach ($legs as $leg) {
            $last=count($merged)-1;
            if ($last>=0 && $leg['mode']!=='walk' && ($merged[$last]['tripId'] ?? '')===($leg['tripId'] ?? '')) { $merged[$last]['to']=$leg['to']; $merged[$last]['arrival']=$leg['arrival']; }
            else { $merged[]=$leg; }
        }
        $rides=0; $walk=0; $ids=[];
        foreach ($merged as &$leg) {
            if ($leg['mode']==='walk') { $walk+=strtotime($leg['arrival'])-strtotime($leg['departure']); }
            else { $rides++; $ids[]=$leg['tripId']; $leg['geometry']=Geo::slice($this->shape($leg['shapeId']),$leg['from'],$leg['to']); unset($leg['shapeId']); }
        } unset($leg);
        return ['id'=>substr(hash('sha256',implode('|',$ids).'-'.$best),0,16),'departure'=>date(DATE_ATOM,$best),'arrival'=>end($merged)['arrival'],
            'duration'=>strtotime(end($merged)['arrival'])-$best,'walkMinutes'=>(int)ceil($walk/60),'transfers'=>max(0,$rides-1),'legs'=>$merged,'arriveBy'=>date(DATE_ATOM,$deadline)];
    }

    private function boardingReady(array $node,string $stopId,array $next=[]): ?int
    {
        if ($node['initial']) { return $node['time']+($node['boardingBuffer'] ?? 0); }
        $ready=$node['time']+120;
        $previous=$node['lastRide'] ?? null;
        if (!$previous) { return $ready; }
        $rule=$this->transferRule($previous['stopId'],$stopId,['fromTripId'=>$previous['tripId'],
            'fromRouteId'=>$previous['routeId'],'toTripId'=>$next['trip_id'] ?? '', 'toRouteId'=>$next['route_id'] ?? '']);
        if (!$rule['allowed']) { return null; }
        return max($ready,$previous['arrival']+$rule['minimumSeconds']);
    }

    /** Earliest-arrival connection scan, with nearby walking transfers and immutable predecessor paths. */
    private function scan(array $from,array $to,int $now,array $starts,array $ends,string $skipTrip='',?array $seed=null,?array $required=null,?RouteTrace $trace=null): ?array
    {
        if ($required && $required['departure']<$now) { return null; }
        $direct=$required ? PHP_INT_MAX : $this->walkingSeconds($from,$to);
        $bestArrival=$direct<=$this->directWalkLimit ? $now+$direct : PHP_INT_MAX;
        if ($seed && strtotime($seed['arrival'])<$bestArrival) { $bestArrival=strtotime($seed['arrival']); }
        else { $seed=null; }
        $end=min(($required['departure'] ?? $now)+10800,$bestArrival); $queries=[]; $args=[]; $tripQueries=[]; $tripArgs=[];
        foreach ($this->serviceDays($now,$end-$now) as $day) {
            $marks=implode(',',array_fill(0,count($day['ids']),'?'));
            if ($this->materializedTrips) {
                // Join connections to one small active-trip table instead of repeatedly
                // reading trip and route metadata from disk for every connection.
                $name='active_trips_'.count($queries);
                $tripQueries[]="$name AS MATERIALIZED (SELECT t.id,t.route_id,t.headsign,t.shape_id,r.name route_name,r.type FROM trips t JOIN routes r ON r.id=t.route_id WHERE t.service_id IN ($marks) AND t.start<=? AND t.end>=?".$this->searchModeSql().')';
                $tripArgs=array_merge($tripArgs,$day['ids'],[$end-$day['base'],$now-$day['base']]);
                $queries[]="SELECT c.trip_id,c.seq,c.from_id,c.to_id,c.departure+? departure,c.arrival+? arrival,c.pickup,c.dropoff,t.route_id,t.headsign,t.shape_id,t.route_name,t.type,? || '-' || c.trip_id AS key FROM connections c JOIN $name t ON t.id=c.trip_id WHERE c.departure>=? AND c.departure<=? AND c.trip_id<>?";
                $args=array_merge($args,[$day['base'],$day['base'],$day['date'],$now-$day['base'],$end-$day['base'],$skipTrip]);
            } else {
                // Older cPanel SQLite builds keep the established compatible query.
                $queries[]="SELECT c.trip_id,c.seq,c.from_id,c.to_id,c.departure+? departure,c.arrival+? arrival,c.pickup,c.dropoff,t.route_id,t.headsign,t.shape_id,r.name route_name,r.type,? || '-' || c.trip_id AS key FROM connections c JOIN trips t ON t.id=c.trip_id JOIN routes r ON r.id=t.route_id WHERE t.service_id IN ($marks) AND c.departure>=? AND c.departure<=? AND c.trip_id<>?".$this->searchModeSql();
                $args=array_merge($args,[$day['base'],$day['base'],$day['date']],$day['ids'],[$now-$day['base'],$end-$day['base'],$skipTrip]);
            }
        }
        // Let SQLite sort on disk; don't load a metro-wide time window into PHP memory.
        $connections=[];
        if ($queries) {
            $with=$tripQueries ? 'WITH '.implode(',',$tripQueries).' ' : '';
            $connections=$this->db->prepare($with.implode(' UNION ALL ',$queries).' ORDER BY departure,seq');
            $connections->execute(array_merge($tripArgs,$args));
        }
        $labels=[]; $onboard=[]; $nodes=[]; $nearCache=[]; $directArrivals=[];
        $qualifiedRules=$this->transferRules->hasQualifiedRules();
        $rulesActive=$this->transferRules->hasRules();
        // Keep distinct trip/alighting contexts when a rule depends on them. Otherwise
        // compare boarding-ready times rather than only physical arrival times.
        $label=function(string $stopId,array $node,?int $existing=null) use (&$labels,&$nodes,$qualifiedRules,$rulesActive): bool {
            $last=$node['lastRide'] ?? null;
            $key=$qualifiedRules ? (string)$node['boardings'] : '';
            if ($qualifiedRules && $last) { $key.=':'.$last['tripId'].':'.$last['stopId']; }
            $score=$qualifiedRules ? $node['time'] : $this->boardingReady($node,$stopId);
            if ($score===null) { return false; }
            $old=$labels[$stopId][$key] ?? null;
            if ($old!==null && $nodes[$old]['labelScore']<=$score) { return false; }
            $node['labelScore']=$score;
            $index=$existing ?? count($nodes);
            $nodes[$index]=$node; $labels[$stopId][$key]=$index;
            return true;
        };
        $localOrigins=[];
        foreach ($starts as $stop) {
            $local=Geo::distance($from,$stop)<=self::CLOSE_BOARDING_RADIUS;
            if ($local) { $localOrigins[$stop['id']]=count($nodes); }
            $label($stop['id'],['time'=>$now+$stop['walk'],'prev'=>null,'leg'=>Demo::walk($from,$stop,$now,$now+$stop['walk']),'initial'=>true,
                'boardingBuffer'=>$stop['walk']>0 ? 120 : 0,'boardings'=>0,'access'=>$local ? $stop['walk'] : PHP_INT_MAX]);
        }
        $dest=[];
        foreach ($ends as $stop) { $dest[$stop['id']]=$stop['walk']; }
        $bestIdx=null; $bestStop=null;
        $boarded=$required===null;
        $examined=0; $reachable=0;
        foreach ($connections as $c) {
            if ($c['departure']>$bestArrival || (!$boarded && $c['departure']>$required['departure'])) { break; }
            if ($trace && ++$examined%4000===0) $trace->emit('scan-progress',['examined'=>$examined,'reachable'=>$reachable,'point'=>$this->stop($c['to_id'])]);
            $selectedDeparture=!$boarded && $c['key']===$required['key'] && $c['from_id']===$required['stopId']
                && (int)$c['departure']===$required['departure'] && (int)$c['pickup']===0;
            if (!$boarded && !$selectedDeparture && $c['key']===$required['key']) { continue; }
            $prev=$onboard[$c['key']] ?? null;
            $boarding=false;
            $walkIn=$localOrigins[$c['from_id']] ?? null;
            // A short walk can catch this same trip at a later stop. Keep the
            // shorter boarding path for the onward ride and its connections.
            if ($prev!==null && $walkIn!==null && (int)$c['pickup']===0 && $nodes[$prev]['boardings']===1
                && $nodes[$walkIn]['access']<$nodes[$prev]['access']
                && $this->boardingReady($nodes[$walkIn],$c['from_id'])<=$c['departure']) {
                $prev=$walkIn; $boarding=true;
            }
            if ($prev===null && (int)$c['pickup']===0 && isset($labels[$c['from_id']])) {
                foreach ($labels[$c['from_id']] as $candidate) {
                    $ready=$this->boardingReady($nodes[$candidate],$c['from_id'],$c);
                    if ($ready===null || $ready>$c['departure'] || $nodes[$candidate]['boardings']>=4) { continue; }
                    if ($prev===null || $nodes[$candidate]['boardings']<$nodes[$prev]['boardings']) { $prev=$candidate; $boarding=true; }
                }
            }
            if ($prev===null) { continue; }
            if ($trace) $reachable++;
            if ($selectedDeparture) {
                // Preserve the predecessor used to reach this boarding, and
                // continue the scan from the chosen service alone.
                $labels=[]; $onboard=[]; $directArrivals=[]; $boarded=true;
            }
            $a=$this->stop($c['from_id']); $b=$this->stop($c['to_id']);
            $idx=count($nodes);
            $nodes[]=['time'=>$c['arrival'],'prev'=>$prev,'initial'=>false,'boardings'=>$nodes[$prev]['boardings']+($boarding?1:0),'access'=>$nodes[$prev]['access'] ?? PHP_INT_MAX,
                'lastRide'=>['arrival'=>$c['arrival'],'stopId'=>$b['id'],'tripId'=>$c['trip_id'],'routeId'=>$c['route_id']],
                'leg'=>array_merge(['mode'=>self::mode((int)$c['type']),'routeId'=>$c['route_id'],'routeName'=>$c['route_name'],'tripId'=>$c['trip_id'],'serviceDate'=>substr($c['key'],0,8),'headsign'=>$c['headsign'],'shapeId'=>$c['shape_id'],'from'=>$a,'to'=>$b,'departure'=>date(DATE_ATOM,$c['departure']),'arrival'=>date(DATE_ATOM,$c['arrival'])],$this->routeStyle($c['route_id'],$c['route_name'],(int)$c['type']))];
            if ($boarding && isset($nodes[$prev]['lastRide'])) {
                $previous=$nodes[$prev]['lastRide'];
                $rule=$this->transferRule($previous['stopId'],$a['id'],['fromTripId'=>$previous['tripId'],'fromRouteId'=>$previous['routeId'],
                    'toTripId'=>$c['trip_id'],'toRouteId'=>$c['route_id']]);
                if ($rule['matched']) {
                    $nodes[$idx]['leg']['transferMinimumSeconds']=$rule['minimumSeconds'];
                    $nodes[$idx]['leg']['transferType']=$rule['type'];
                    $nodes[$idx]['leg']['transferRuleSource']=$rule['source'];
                }
            }
            $onboard[$c['key']]=$idx;
            if ((int)$c['dropoff']!==0) { continue; }
            if ($boarded && isset($dest[$b['id']]) && $c['arrival']+$dest[$b['id']]<$bestArrival) {
                $bestArrival=$c['arrival']+$dest[$b['id']]; $bestIdx=$idx; $bestStop=$b;
                if ($trace) $trace->emit('improved',['point'=>$b,'time'=>date(DATE_ATOM,$bestArrival),'direction'=>'forward']);
            }
            $improved=$label($b['id'],$nodes[$idx],$idx);
            if (!$rulesActive && !$improved) { continue; }
            if ($rulesActive && !$qualifiedRules) {
                // Generic stop/station rules depend only on the alighting stop and
                // arrival, so a later arrival at that same stop cannot improve any
                // outgoing walking transfer. A walk-in label at B cannot make that
                // assumption about a new vehicle arrival at B with different rules.
                if (isset($directArrivals[$b['id']]) && $directArrivals[$b['id']]<=$c['arrival']) { continue; }
                $directArrivals[$b['id']]=$c['arrival'];
            }
            $nearCache[$b['id']] ??= $this->nearby($b,250);
            foreach ($nearCache[$b['id']] as $transfer) {
                if ($transfer['id']===$b['id']) { continue; }
                $arr=$c['arrival']+$transfer['walk'];
                $label($transfer['id'],['time'=>$arr,'prev'=>$idx,'leg'=>Demo::walk($b,$transfer,$c['arrival'],$arr),'initial'=>false,
                    'boardings'=>$nodes[$idx]['boardings'],'access'=>$nodes[$idx]['access'],'lastRide'=>$nodes[$idx]['lastRide']]);
            }
        }
        $trace?->emit('scan-count',['examined'=>$examined,'reachable'=>$reachable]);
        if ($bestIdx===null) {
            if ($seed) { return $seed; }
            if ($direct>$this->directWalkLimit) { return null; }
            $legs=[Demo::walk($from,$to,$now,$now+$direct)];
        } else {
            $legs=[]; $cursor=$bestIdx;
            while ($cursor!==null) { array_unshift($legs,$nodes[$cursor]['leg']); $cursor=$nodes[$cursor]['prev']; }
            if ($dest[$bestStop['id']]>0) { $legs[]=Demo::walk($bestStop,$to,$nodes[$bestIdx]['time'],$bestArrival); }
        }
        $merged=[];
        foreach ($legs as $leg) {
            $last=count($merged)-1;
            if ($last>=0 && $leg['mode']!=='walk' && ($merged[$last]['tripId'] ?? '')===($leg['tripId'] ?? '')) {
                $merged[$last]['to']=$leg['to']; $merged[$last]['arrival']=$leg['arrival'];
            } elseif ($leg['mode']!=='walk' || strtotime($leg['arrival'])>strtotime($leg['departure'])) { $merged[]=$leg; }
        }
        $rides=0; $walk=0; $ids=[];
        foreach ($merged as &$leg) {
            if ($leg['mode']==='walk') { $walk+=strtotime($leg['arrival'])-strtotime($leg['departure']); }
            else { $rides++; $ids[]=$leg['tripId']; $leg['geometry']=Geo::slice($this->shape($leg['shapeId']),$leg['from'],$leg['to']); unset($leg['shapeId']); }
        } unset($leg);
        return ['id'=>substr(hash('sha256',implode('|',$ids).'-'.$bestArrival),0,16),'departure'=>date(DATE_ATOM,$now),'arrival'=>date(DATE_ATOM,$bestArrival),'duration'=>$bestArrival-$now,'walkMinutes'=>(int)ceil($walk/60),'transfers'=>max(0,$rides-1),'legs'=>$merged];
    }
}
