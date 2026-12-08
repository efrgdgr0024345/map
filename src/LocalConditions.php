<?php
declare(strict_types=1);
namespace App;

use RuntimeException;

/** Current modelled weather and reverse locality lookup for shared map cells. */
final class LocalConditions
{
    public static function load(string $kind,array $point): array
    {
        $weather=$kind==='weather';
        $step=$weather ? 0.02 : 0.003;
        $lat=round(round($point['lat']/$step)*$step,3);
        $lon=round(round($point['lon']/$step)*$step,3);
        $cache=APP_VAR.'/local-'.($weather ? 'weather-v2' : $kind).'-'.hash('sha256',"$lat,$lon").'.php';
        $ttl=$weather ? 600 : 86400;
        if (is_file($cache) && !is_link($cache) && filemtime($cache)>time()-$ttl && filesize($cache)<4096) {
            $saved=json_decode(explode("\n",(string)file_get_contents($cache),2)[1] ?? '',true);
            if (is_array($saved)) { return $saved; }
        }
        $url=$weather
            ? 'https://api.open-meteo.com/v1/forecast?'.http_build_query(['latitude'=>$lat,'longitude'=>$lon,'current'=>'temperature_2m,weather_code,wind_gusts_10m,uv_index','temperature_unit'=>'celsius','forecast_days'=>1,'timezone'=>'Australia/Perth'])
            : 'https://photon.komoot.io/reverse?'.http_build_query(['lat'=>$lat,'lon'=>$lon,'limit'=>5,'radius'=>1,'lang'=>'en']);
        if (!function_exists('curl_init')) { throw new RuntimeException('Local conditions are unavailable.'); }
        $curl=curl_init($url);
        $body='';
        curl_setopt_array($curl,[CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>6,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_USERAGENT=>'Nextstop/1.0 (Perth map)',CURLOPT_WRITEFUNCTION=>static function($connection,string $chunk) use (&$body): int {
                if (strlen($body)+strlen($chunk)>262144) { return 0; }
                $body.=$chunk;
                return strlen($chunk);
            }]);
        if (!curl_exec($curl) || (int)curl_getinfo($curl,CURLINFO_HTTP_CODE)!==200) { throw new RuntimeException('Local conditions are unavailable.'); }
        $result=self::parse($kind,json_decode($body,true));
        if (is_dir(APP_VAR) && is_writable(APP_VAR) && !is_link($cache)) {
            file_put_contents($cache,"<?php http_response_code(404); exit; ?>\n".json_encode($result),LOCK_EX);
        }
        return $result;
    }

    public static function parse(string $kind,mixed $data): array
    {
        if ($kind==='weather') {
            $current=$data['current'] ?? [];
            if (!is_numeric($current['temperature_2m'] ?? null) || !is_int($current['weather_code'] ?? null)) {
                throw new RuntimeException('Current weather is unavailable.');
            }
            $result=['temperature'=>(float)$current['temperature_2m'],'weatherCode'=>$current['weather_code']];
            foreach (['uv_index'=>'uvIndex','wind_gusts_10m'=>'windGusts'] as $field=>$key) {
                if (is_numeric($current[$field] ?? null)) { $result[$key]=(float)$current[$field]; }
            }
            return $result;
        }
        if (!is_array($data['features'] ?? null)) { throw new RuntimeException('Current suburb is unavailable.'); }
        $city=null;
        foreach ($data['features'] as $feature) {
            $properties=$feature['properties'] ?? [];
            if (($properties['state'] ?? '')!=='Western Australia') { continue; }
            foreach (['suburb','district','locality'] as $field) {
                $value=$properties[$field] ?? '';
                if (is_string($value) && trim($value)!=='') { return ['suburb'=>substr(trim($value),0,100)]; }
            }
            $city ??= $properties['city'] ?? null;
        }
        return ['suburb'=>is_string($city) ? substr(trim($city),0,100) : null];
    }
}
