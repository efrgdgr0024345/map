<?php
declare(strict_types=1);
namespace App;

/** Verify pedestrian links before offering a timetable journey or leave-by time. */
final class StreetJourneys
{
    private const MAX_ROUNDS = 3;
    private const MAX_LOOKUPS = 8;
    // Shared hosting can spend several seconds scanning the real timetable.
    // Keep a separate, bounded pedestrian budget so that scan cannot consume
    // almost the entire allowance before even one walking request is admitted.
    private const MAX_SECONDS = 45.0;
    private const MAX_ROUTING_SECONDS = 24.0;
    private const ROUTER_TIMEOUT_SECONDS = 6.0;
    private const BOARDING_BUFFER = 120;

    /**
     * The injected provider/monotonic clock are local dependencies, never HTTP inputs.
     * Street paths containing personal endpoints are memoized only in this request.
     */
    public static function plan(object $service, array $from, array $to, int $now, ?callable $router = null, ?callable $clock = null, ?int $arriveBy = null, int $startDelaySeconds = 0, ?callable $progress = null, ?array $boarding = null, ?RouteTrace $trace = null): array
    {
        if ($service instanceof Demo) {
            $trace?->emit('demo');
            $response=$service->plan($from,$to,$now);
            $response['walkRouting']='demo';
            foreach ($response['journeys'] as &$journey) {
                $journey['walkRouting']='demo'; $journey['leaveAt']=null;
            }
            unset($journey);
            return $response;
        }
        $clock ??= static fn(): float => hrtime(true)/1_000_000_000;
        $started=(float)$clock(); $lookups=0; $routingSeconds=0.0; $lastPlanSeconds=0.0;
        $paths=[]; $durations=[]; $failed=[]; $issues=[]; $pool=[]; $discarded=[];
        $response=['mode'=>'timetable','journeys'=>[],'message'=>'No upcoming journey was found.'];
        $limited=false; $providerFailed=false; $wide=false;
        for ($round=0;$round<self::MAX_ROUNDS;$round++) {
            $remaining=self::MAX_SECONDS-((float)$clock()-$started);
            if ($remaining<=0 || ($round>0 && $remaining<max(1.0,$lastPlanSeconds))) {
                $limited=true; $trace?->emit('budget',['phase'=>'planning']); break;
            }
            $trace?->round($round+1,$wide);
            $planningNow=$now+max(0,(int)floor((float)$clock()-$started)-max(0,$startDelaySeconds));
            $planStarted=(float)$clock();
            if ($service instanceof Transit) {
                $response=$arriveBy!==null
                    ? $service->planArrivingBy($from,$to,$planningNow,$arriveBy,$durations,$wide,$progress,$boarding,$trace)
                    : $service->plan($from,$to,$planningNow,$durations,$wide,$progress,$boarding,$trace);
                $wide=$wide || !empty($response['searchedWider']);
            } else { $response=$service->plan($from,$to,$planningNow,$durations); }
            $lastPlanSeconds=max(0.0,(float)$clock()-$planStarted);
            $candidates=array_slice(is_array($response['journeys'] ?? null) ? $response['journeys'] : [],0,2);
            if (!$candidates) { $trace?->emit('no-candidates'); break; }
            foreach ($candidates as $journey) { $pool[self::candidateKey($journey)]=$journey; }
            $added=0; $changed=false;
            foreach ($candidates as $journey) {
                $trace?->candidate('candidate',$journey);
                $journeyKey=self::candidateKey($journey);
                if (isset($discarded[$journeyKey])) { continue; }
                // Verify in travel order so a missed boarding or transfer never
                // uses a lookup for a walk later in the rejected journey.
                foreach ($journey['legs'] ?? [] as $leg) {
                    if (($leg['mode'] ?? '')!=='walk') { continue; }
                    if (self::zeroWalk($leg)) { $trace?->emit('skip-same-stop',['point'=>$leg['from']]); continue; }
                    $key=Geo::walkingKey($leg['from'],$leg['to']);
                    $observed=$trace ? ['id'=>RouteTrace::walkId($leg),'from'=>$leg['from'],'to'=>$leg['to']] : [];
                    if (isset($paths[$key]) || isset($failed[$key])) {
                        $trace?->emit('walk-reused',$observed+['failed'=>isset($failed[$key])]); continue;
                    }
                    $elapsed=(float)$clock()-$started;
                    $readyNow=$now+max(0,(int)floor($elapsed)-max(0,$startDelaySeconds));
                    $rejection=self::beforeUncheckedWalk($journey,$paths,$readyNow,$service);
                    if ($rejection!==null) {
                        $discarded[$journeyKey]=true;
                        if ($trace) $trace->emit('candidate-rejected',['id'=>RouteTrace::candidateId($journey),'early'=>true]+$rejection);
                        break;
                    }
                    $limit=match(true) {
                        $lookups>=self::MAX_LOOKUPS=>'lookup-limit',
                        self::MAX_SECONDS-$elapsed<self::ROUTER_TIMEOUT_SECONDS=>'search-time',
                        self::MAX_ROUTING_SECONDS-$routingSeconds<self::ROUTER_TIMEOUT_SECONDS=>'walking-time',
                        default=>null,
                    };
                    if ($limit!==null) {
                        $limited=true; $trace?->emit('walk-skipped',$observed+['reason'=>$limit]); continue;
                    }
                    $lookups++;
                    $lookupStarted=(float)$clock();
                    if ($progress) { $progress('walking'); }
                    $trace?->emit('walk-start',$observed+['attempt'=>$lookups]);
                    try {
                        $observe=$trace ? static fn(string $stage)=>$trace->emit('walk-provider',$observed+['stage'=>$stage]) : null;
                        $path=$router ? $router($leg['from'],$leg['to']) : WalkingRouter::route($leg['from'],$leg['to'],(int)self::ROUTER_TIMEOUT_SECONDS,$observe);
                        if (!self::validPath($path)) { throw new \RuntimeException('The walking service did not return a usable pedestrian route.'); }
                        $path['duration']=(int)ceil((float)$path['duration']);
                        $path['distance']=(float)$path['distance'];
                        $paths[$key]=$path; $durations[$key]=$path['duration']; $added++;
                        $changed=$changed || $path['duration']!==strtotime((string)$leg['arrival'])-strtotime((string)$leg['departure']);
                        if ($trace) $trace->emit('walk-result',$observed+['duration'=>$path['duration'],'distance'=>$path['distance'],
                            'geometry'=>RouteTrace::line($path['geometry']),'accessConnectors'=>$path['accessConnectors'] ?? [],'accessOnly'=>!empty($path['accessOnly'])]);
                    } catch (\Throwable $error) {
                        // Do not persist personal coordinates, provider bodies, or raw errors.
                        $failed[$key]=true; $providerFailed=true;
                        $trace?->emit('walk-failed',$observed+['reason'=>$error instanceof WalkingRouteException ? $error->reason : 'unavailable']);
                        if ($service instanceof Transit && $error instanceof WalkingRouteException) { $durations[$key]=null; }
                        if ($error instanceof WalkingRouteException) {
                            $point=$error->endpoint===0 ? $leg['from'] : ($error->endpoint===1 ? $leg['to'] : null);
                            $personal=$point!==null && (!isset($point['id']) || (string)$point['id']==='');
                            $endpoint=$personal && Geo::distance($point,$from)<1 ? 'origin'
                                : ($personal && Geo::distance($point,$to)<1 ? 'destination' : 'connection');
                            $message=$endpoint==='destination'
                                ? 'The destination is away from a mapped walking path. Choose its public entrance on the map.'
                                : ($endpoint==='origin' ? 'The starting point is away from a mapped walking path. Choose its public entrance on the map.'
                                    : 'A mapped walking connection could not be found. Check the public entrance or choose another connection.');
                            $issues[$key]=['reason'=>$error->reason,'endpoint'=>$endpoint,'message'=>$message];
                        }
                    } finally {
                        $routingSeconds+=max(0.0,(float)$clock()-$lookupStarted);
                    }
                }
            }
            if (!$wide && !empty($response['widerStopsAvailable'])) {
                $readyNow=$now+max(0,(int)floor((float)$clock()-$started)-max(0,$startDelaySeconds));
                $best=$candidates[0];
                $checked=self::finish($best,$paths,$arriveBy===null ? $readyNow : max($readyNow,strtotime($best['departure'])),$service);
                if (!$checked || ($checked['transfers'] ?? 0)>0 || ($checked['walkMinutes'] ?? 0)>=12
                    || ($arriveBy!==null && strtotime($checked['arrival'])>$arriveBy)) {
                    $wide=true;
                    $trace?->emit('retry',['reason'=>'widen']);
                    continue;
                }
            }
            if ($added===0) { $trace?->emit('refinement-finished',['reason'=>'no-new-walks']); break; }
            if (!$changed) {
                // No corrected duration requires another metro-wide scan
                // while an already verified boarding remains valid.
                $readyNow=$now+max(0,(int)floor((float)$clock()-$started)-max(0,$startDelaySeconds));
                foreach ($candidates as $candidate) {
                    $finished=self::finish($candidate,$paths,$arriveBy===null ? $readyNow : max($readyNow,strtotime($candidate['departure'])),$service);
                    if ($finished!==null && ($arriveBy===null || strtotime($finished['arrival'])<=$arriveBy)) {
                        $trace?->emit('refinement-finished',['reason'=>'unchanged']); break 2;
                    }
                }
            }
            if ($round+1<self::MAX_ROUNDS) $trace?->emit('retry',['reason'=>'verified-walks']);
        }
        if ($progress) { $progress('finalising'); }
        $trace?->emit('verify-start',['candidates'=>count($pool)]);
        $verified=[];$preferenceRejected=false;
        $readyNow=$now+max(0,(int)floor((float)$clock()-$started)-max(0,$startDelaySeconds));
        foreach ($pool as $journeyKey=>$journey) {
            if (isset($discarded[$journeyKey])) { continue; }
            $id=$trace ? RouteTrace::candidateId($journey) : '';
            $reject=$trace ? static fn(string $reason,array $details=[])=>$trace->emit('candidate-rejected',['id'=>$id,'reason'=>$reason]+$details) : null;
            $ready=self::finish($journey,$paths,$arriveBy===null ? $readyNow : max($readyNow,strtotime($journey['departure'])),$service,$reject);
            if($ready!==null && $service instanceof Transit && !$service->permitsJourney($ready)){
                $preferenceRejected=true; if($reject) $reject('preferences'); continue;
            }
            if ($boarding && !empty($ready['leaveAt'])) {
                $shift=strtotime($ready['leaveAt'])-strtotime($ready['departure']);
                foreach ($ready['legs'] as &$leg) {
                    if ($leg['mode']!=='walk') { break; }
                    $leg['departure']=date(DATE_ATOM,strtotime($leg['departure'])+$shift);
                    $leg['arrival']=date(DATE_ATOM,strtotime($leg['arrival'])+$shift);
                }
                unset($leg);
                $ready['departure']=$ready['leaveAt'];
                $ready['duration']-=$shift;
            }
            if ($ready!==null && ($arriveBy===null || strtotime($ready['arrival'])<=$arriveBy)) {
                $verified[self::candidateKey($ready)]=$ready;
                $trace?->emit('candidate-verified',['id'=>$id,'arrival'=>$ready['arrival']]);
            } elseif ($ready!==null && $reject) { $reject('deadline',['arrival'=>$ready['arrival']]); }
        }
        $verified=array_values($verified);
        usort($verified,$arriveBy!==null
            ? static fn($a,$b)=>(strtotime($b['leaveAt'] ?? $b['departure'])<=>strtotime($a['leaveAt'] ?? $a['departure'])) ?: ($a['walkToBoardSeconds']<=>$b['walkToBoardSeconds'])
            : static fn($a,$b)=>(strtotime($a['arrival'])<=>strtotime($b['arrival'])) ?: ($a['walkToBoardSeconds']<=>$b['walkToBoardSeconds']));
        if (count($verified)>2) {
            $best=$verified[0];
            foreach (array_slice($verified,1) as $option) {
                $cost=$arriveBy===null ? strtotime($option['arrival'])-strtotime($best['arrival'])
                    : strtotime($best['leaveAt'] ?? $best['departure'])-strtotime($option['leaveAt'] ?? $option['departure']);
                if ($cost<=900 && ($option['transfers']<$best['transfers'] || $option['walkMinutes']+5<=$best['walkMinutes'])) {
                    $verified=[$best,$option]; break;
                }
            }
        }
        $response['journeys']=array_slice($verified,0,2);
        if ($trace) $trace->emit('selection',['chosen'=>isset($verified[0]) ? RouteTrace::candidateId($verified[0]) : null,
            'alternate'=>isset($verified[1]) ? RouteTrace::candidateId($verified[1]) : null,'verified'=>count($verified),'walkLookups'=>$lookups,
            'walkIds'=>array_values(array_map([RouteTrace::class,'walkId'],array_filter($verified[0]['legs'] ?? [],static fn($leg)=>$leg['mode']==='walk')))]);
        $response['walkRouting']=$verified ? 'street' : 'unavailable';
        if ($verified) {
            $response['message']='';
            if ($limited || $providerFailed) { $response['walkingLimited']=true; }
        } elseif ($pool) {
            $allAccessBlocked=$issues!==[];
            foreach ($pool as $journey) {
                $blocked=false;
                foreach ($journey['legs'] ?? [] as $leg) {
                    if (($leg['mode'] ?? '')==='walk' && isset($issues[Geo::walkingKey($leg['from'],$leg['to'])])) { $blocked=true; break; }
                }
                if (!$blocked) { $allAccessBlocked=false; break; }
            }
            if ($preferenceRejected) {
                $response['message']='No journey matches the selected travel options. Try another mode or destination.';
            } elseif ($allAccessBlocked) {
                $ordered=array_values($issues);
                $priority=['destination'=>0,'origin'=>1,'connection'=>2];
                usort($ordered,static fn($a,$b)=>$priority[$a['endpoint']]<=>$priority[$b['endpoint']]);
                $response['walkingIssue']=$ordered[0]; $response['message']=$ordered[0]['message'];
            } elseif (!$limited && !$providerFailed) {
                $response['message']=$arriveBy===null
                    ? 'No verified journey fits the scheduled boarding and transfer times.'
                    : 'No verified journey can reach the destination by the requested time.';
            } else {
                $response['message']=$providerFailed
                    ? 'Walking directions are temporarily unavailable. Please try again shortly.'
                    : 'A safe walking connection could not be checked in time. Try a nearby stop or try again.';
            }
        }
        return $response;
    }

    private static function zeroWalk(array $leg): bool
    {
        return isset($leg['from']['lat'],$leg['from']['lon'],$leg['to']['lat'],$leg['to']['lon'])
            && Geo::distance($leg['from'],$leg['to'])<0.5;
    }

    private static function candidateKey(array $journey): string
    {
        $parts=[];
        foreach ($journey['legs'] ?? [] as $leg) {
            $parts[]=($leg['mode'] ?? '').':'.($leg['serviceDate'] ?? '').':'.($leg['tripId'] ?? '').':'
                .Geo::walkingKey($leg['from'],$leg['to']);
        }
        return hash('sha256',implode('|',$parts));
    }

    private static function validPath(array $path): bool
    {
        if (($path['routing'] ?? '')!=='street' || !is_numeric($path['duration'] ?? null)
            || !is_finite((float)$path['duration']) || $path['duration']<=0 || $path['duration']>86400
            || !is_numeric($path['distance'] ?? null) || !is_finite((float)$path['distance']) || $path['distance']<=0
            || !is_array($path['geometry'] ?? null) || count($path['geometry'])<2) { return false; }
        foreach ($path['geometry'] as $point) {
            if (!is_array($point) || count($point)!==2 || !is_numeric($point[0]) || !is_numeric($point[1])
                || !is_finite((float)$point[0]) || !is_finite((float)$point[1])
                || abs((float)$point[0])>90 || abs((float)$point[1])>180) { return false; }
        }
        return true;
    }

    /** Return a definite rejection found within the already verified prefix. */
    private static function beforeUncheckedWalk(array $journey,array $paths,int $now,object $service): ?array
    {
        $rejection=null;
        self::finish($journey,$paths,$now,$service,static function(string $reason,array $details=[]) use (&$rejection):void {
            if ($reason!=='unverified-walk') { $rejection=['reason'=>$reason]+$details; }
        });
        return $rejection;
    }

    /** Re-clock walks and reject any missed boarding, including a missed transfer. */
    private static function finish(array $journey,array $paths,int $now,object $service,?callable $reject=null): ?array
    {
        $legs=[]; $cursor=$now; $walkSeconds=0; $initialWalk=0; $boardings=0; $firstBoarding=null; $previousRide=null;
        foreach ($journey['legs'] ?? [] as $leg) {
            if (($leg['mode'] ?? '')==='walk') {
                if (self::zeroWalk($leg)) { continue; }
                $key=Geo::walkingKey($leg['from'],$leg['to']);
                if (!isset($paths[$key])) {
                    if ($reject) $reject('unverified-walk',['walkId'=>RouteTrace::walkId($leg),'point'=>$leg['to']]);
                    return null;
                }
                $path=$paths[$key]; $duration=(int)$path['duration'];
                $leg['departure']=date(DATE_ATOM,$cursor); $cursor+=$duration;
                $leg['arrival']=date(DATE_ATOM,$cursor);
                foreach (['geometry','duration','distance','routingSource','accessConnectors','snappedFrom','snappedTo','accessOnly'] as $field) {
                    if (array_key_exists($field,$path)) { $leg[$field]=$path[$field]; }
                }
                $leg['routing']='street'; $leg['approximate']=!empty($path['accessOnly']); $leg['estimated']=true;
                $walkSeconds+=$duration;
                if ($boardings===0) { $initialWalk+=$duration; }
                $legs[]=$leg;
                continue;
            }
            $departure=strtotime((string)($leg['departure'] ?? ''));
            $arrival=strtotime((string)($leg['arrival'] ?? ''));
            if ($departure===false || $arrival===false || $arrival<$departure) { if ($reject) $reject('timetable'); return null; }
            $buffer=$boardings>0 || $initialWalk>0 ? self::BOARDING_BUFFER : 0;
            $readyAt=$cursor+$buffer;
            if ($previousRide!==null) {
                if (isset($leg['transferType']) && !in_array((int)$leg['transferType'],[0,1,2],true)) {
                    if ($reject) $reject('transfer-rule',['point'=>$leg['from']]); return null;
                }
                $minimum=max(0,(int)($leg['transferMinimumSeconds'] ?? 0));
                if ($service instanceof Transit) {
                    $rule=$service->transferRule((string)($previousRide['to']['id'] ?? ''),(string)($leg['from']['id'] ?? ''),[
                        'fromTripId'=>$previousRide['tripId'] ?? '', 'fromRouteId'=>$previousRide['routeId'] ?? '',
                        'toTripId'=>$leg['tripId'] ?? '', 'toRouteId'=>$leg['routeId'] ?? '']);
                    if (!$rule['allowed']) { if ($reject) $reject('transfer-rule',['point'=>$leg['from']]); return null; }
                    $minimum=$rule['minimumSeconds'];
                    if ($rule['matched']) {
                        $leg['transferMinimumSeconds']=$minimum; $leg['transferType']=$rule['type'];
                        $leg['transferRuleSource']=$rule['source'];
                    }
                }
                $readyAt=max($readyAt,strtotime($previousRide['arrival'])+$minimum);
            }
            if ($departure<$readyAt) {
                if ($reject) $reject($previousRide===null ? 'missed-boarding' : 'missed-transfer',
                    ['point'=>$leg['from'],'departure'=>$leg['departure'],'ready'=>date(DATE_ATOM,$readyAt)]);
                return null;
            }
            $firstBoarding ??= $departure;
            $boardings++; $cursor=$arrival; $legs[]=$leg; $previousRide=$leg;
        }
        if (!$legs || $cursor<$now) { if ($reject) $reject('empty'); return null; }
        $journey['legs']=$legs;
        $journey['departure']=date(DATE_ATOM,$now); $journey['arrival']=date(DATE_ATOM,$cursor);
        $journey['duration']=$cursor-$now; $journey['walkMinutes']=(int)ceil($walkSeconds/60);
        $journey['transfers']=max(0,$boardings-1);
        $journey['walkRouting']='street';
        $journey['boardingAt']=$firstBoarding===null ? null : date(DATE_ATOM,$firstBoarding);
        $journey['walkToBoardSeconds']=$firstBoarding===null ? 0 : $initialWalk;
        $journey['boardingBufferSeconds']=$firstBoarding!==null && $initialWalk>0 ? self::BOARDING_BUFFER : 0;
        $journey['leaveAt']=$firstBoarding===null ? null : date(DATE_ATOM,$firstBoarding-$initialWalk-$journey['boardingBufferSeconds']);
        $journey['id']=substr(hash('sha256',self::candidateKey($journey).':'.$cursor),0,16);
        return $journey;
    }
}
