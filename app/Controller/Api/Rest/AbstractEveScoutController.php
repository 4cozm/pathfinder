<?php


namespace Exodus4D\Pathfinder\Controller\Api\Rest;

use Exodus4D\Pathfinder\Controller\Ccp\Universe;
use Exodus4D\Pathfinder\Enum\ConnectionType;
use Exodus4D\Pathfinder\Lib\Config;

abstract class AbstractEveScoutController extends AbstractRestController {

    /**
     * EVE system ID for the source system (e.g. Thera, Turnur)
     */
    const SOURCE_SYSTEM_ID = 0;

    /**
     * Cache key for HTTP response
     */
    const CACHE_KEY = '';

    /**
     * cache time (seconds) for an empty/failed eve-scout response
     */
    const CACHE_TTL_EMPTY_RESPONSE = 15;

    /**
     * @param \Base $f3
     */
    public function get(\Base $f3): void{
        $ttl = 60 * 3;
        if(!$exists = $f3->exists(static::CACHE_KEY, $connectionsData)){
            $connectionsData = $this->getEveScoutConnections();

            // eve-scout 호출 실패/빈 응답을 정상 결과와 똑같이 3분 캐시하면,
            // 클라이언트 테이블의 eve-scout 행이 통째로 지워졌다가 캐시 만료 후 되살아나면서
            // "N deleted" / "N added" 알림이 몇 분 주기로 무한 반복된다.
            // -> 빈 결과는 짧게만 캐시해서 곧바로 재시도한다.
            if(empty($connectionsData)){
                $ttl = self::CACHE_TTL_EMPTY_RESPONSE;
            }

            $f3->set(static::CACHE_KEY, $connectionsData, $ttl);
        }

        $f3->expire(Config::ttlLeft($exists, $ttl));

        $this->out($connectionsData);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getEveScoutConnections() : array {
        $connectionsData = [];

        $enrichWithSystemData = function(string $key,  $eveScoutConnection, array &$connectionData) : void {
            $eveScoutSystem = (array)$eveScoutConnection[$key];
            $universe = new Universe();
            $staticData = $universe->getSystemData($eveScoutSystem['id']);
            if($staticData === null){
                throw new \RuntimeException('System data not found for id: ' . $eveScoutSystem['id']);
            }

            $connectionData[$key] = [
                'id' => (int)$staticData->id,
                'name' => (string)$staticData->name,
                'system_class' => round((float)$staticData->trueSec, 4),
                'constellation' => ['id' => (int)$staticData->constellation->id],
                'region' => [
                    'id' => (int)$staticData->constellation->region->id,
                    'name' => (string)$staticData->constellation->region->name
                ]
            ];
        };

        $enrichWithSignatureData = function(string $key,  $eveScoutConnection, array &$connectionData) : void {
            $eveScoutSignature = (array)$eveScoutConnection[$key];
            $signatureData = [
                'name' => ($eveScoutSignature['name'] ?? null) ?: null,
                'short_name' => str_split((string)($eveScoutSignature['name'] ?? ''), 3)[0] ?: null
            ];
            if($key == 'sourceSignature' && ($eveScoutConnection['wh_exits_outward'] ?? false)) {
                $signatureData['type'] = ['name' => strtoupper((string)($eveScoutConnection['wh_type'] ?? ''))];
            }
            if($key == 'targetSignature' && !($eveScoutConnection['wh_exits_outward'] ?? false)) {
                $signatureData['type'] = ['name' => strtoupper((string)($eveScoutConnection['wh_type'] ?? ''))];
            }
            $connectionData[$key] = $signatureData;
        };

        $enrichWithWormholeData = function( $wormholeData, array &$connectionsData) : void {
            $type = [ConnectionType::WhFresh->value];

            $estimatedEol = $wormholeData['estimatedEol'] ?? null;
            if($estimatedEol !== null && $estimatedEol <= 4){
                if($estimatedEol > 1){
                    $type[] = ConnectionType::WhEol1->value;
                }elseif($estimatedEol > 0){
                    $type[] = ConnectionType::WhEol2->value;
                }else{
                    $type[] = ConnectionType::WhEol3->value;
                }
            }
            switch($wormholeData['jumpMass'] ?? '') {
                case 'capital':
                case 'xlarge':
                    $type[] = ConnectionType::WhJumpMassXl->value;
                    break;
                case 'large':
                    $type[] = ConnectionType::WhJumpMassL->value;
                    break;
                case 'medium':
                    $type[] = ConnectionType::WhJumpMassM->value;
                    break;
                case 'small':
                    $type[] = ConnectionType::WhJumpMassS->value;
                    break;
            }

            $connectionsData['type'] = $type;
            $connectionsData['estimatedEol'] = $estimatedEol;
        };

        $eveScoutResponse = $this->getF3()->eveScoutClient()->send('getTheraConnections');
        if(!empty($eveScoutResponse) && !isset($eveScoutResponse['error'])){
            // EVE-Scout response keys are not guaranteed -> skip entries with missing required keys
            // (F3 turns an undefined key warning into a 500)
            foreach((array)($eveScoutResponse['connections'] ?? []) as $eveScoutConnection){
                $eveScoutConnection = (array)$eveScoutConnection;
                if(
                    ($eveScoutConnection['type'] ?? null) === 'wormhole' &&
                    isset($eveScoutConnection['id'], $eveScoutConnection['created'], $eveScoutConnection['updated']) &&
                    isset(((array)($eveScoutConnection['source'] ?? []))['id']) &&
                    isset(((array)($eveScoutConnection['target'] ?? []))['id']) &&
                    ((array)$eveScoutConnection['source'])['id'] === static::SOURCE_SYSTEM_ID
                ){
                    try{
                        $data = [
                            'id' => (int)$eveScoutConnection['id'],
                            'scope' => ConnectionType::Wh->value,
                            'created' => [
                                'created' => (new \DateTime($eveScoutConnection['created']))->getTimestamp(),
                                'character' => (array)($eveScoutConnection['character'] ?? [])
                            ],
                            'updated' => (new \DateTime($eveScoutConnection['updated']))->getTimestamp()
                        ];
                        $enrichWithWormholeData((array)($eveScoutConnection['wormhole'] ?? []), $data);
                        $enrichWithSystemData('source', $eveScoutConnection, $data);
                        $enrichWithSystemData('target', $eveScoutConnection, $data);
                        $enrichWithSignatureData('sourceSignature', $eveScoutConnection, $data);
                        $enrichWithSignatureData('targetSignature', $eveScoutConnection, $data);
                        $connectionsData[] = $data;
                    }catch(\Exception){
                        // DateTime parse failure -> skip connection
                    }
                }
            }
        }

        return $connectionsData;
    }
}
