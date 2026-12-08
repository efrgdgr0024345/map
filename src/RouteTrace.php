<?php
declare(strict_types=1);
namespace App;

/** Request-local observations of the journey planner, emitted only when requested. */
final class RouteTrace
{
    private int $sequence=0;
    private int $round=0;
    private int $started;
    private array $shown=[];

    public function __construct(private \Closure $write)
    {
        $this->started=hrtime(true);
    }

    public function round(int $round,bool $wide): void
    {
        $this->round=$round;
        $this->emit('round',['wide'=>$wide]);
    }

    public function emit(string $type,array $data=[]): void
    {
        ($this->write)(['type'=>$type,'sequence'=>++$this->sequence,'round'=>$this->round,'elapsedMs'=>(int)((hrtime(true)-$this->started)/1_000_000)]+$data);
    }

    public function candidate(string $type,?array $journey,array $data=[]): void
    {
        if ($journey===null) { $this->emit($type,$data+['candidate'=>null]); return; }
        $key=self::candidateId($journey);
        $candidate=['id'=>$key,'arrival'=>$journey['arrival'],'departure'=>$journey['departure'],
            'transfers'=>$journey['transfers'] ?? 0,'walkMinutes'=>$journey['walkMinutes'] ?? 0];
        if (!isset($this->shown[$key])) {
            $this->shown[$key]=true;
            $candidate['segments']=array_map(static fn(array $leg): array=>[
                'mode'=>$leg['mode'],'route'=>$leg['routeName'] ?? '', 'from'=>$leg['from'],'to'=>$leg['to'],
                'departure'=>$leg['departure'],'arrival'=>$leg['arrival'],
                // Timetable estimates for unverified walks supply time only.
                'geometry'=>$leg['mode']==='walk' ? [] : self::line($leg['geometry'] ?? []),
            ],$journey['legs']);
        }
        $this->emit($type,$data+['candidate'=>$candidate]);
    }

    public static function walkId(array $leg): string
    {
        return substr(hash('sha256',Geo::walkingKey($leg['from'],$leg['to'])),0,20);
    }

    public static function candidateId(array $journey): string
    {
        $parts=[];
        foreach ($journey['legs'] as $leg) {
            if ($leg['mode']==='walk' && Geo::distance($leg['from'],$leg['to'])<0.5) { continue; }
            $parts[]=self::walkId($leg).':'.($leg['tripId'] ?? '').':'.(isset($leg['tripId']) ? $leg['departure'] : '');
        }
        return substr(hash('sha256',implode('|',$parts)),0,20);
    }

    /** Bound the drawing payload for very detailed footpaths. The final result keeps its full geometry. */
    public static function line(array $geometry): array
    {
        if (count($geometry)<=2500) { return $geometry; }
        $stride=(int)ceil(count($geometry)/2500);
        $line=[];
        for ($index=0,$last=count($geometry)-1;$index<$last;$index+=$stride) { $line[]=$geometry[$index]; }
        $line[]=$geometry[$last];
        return $line;
    }
}
