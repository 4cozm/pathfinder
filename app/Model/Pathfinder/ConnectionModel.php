<?php
/**
 * Created by PhpStorm.
 * User: exodus4d
 * Date: 26.02.15
 * Time: 21:12
 */

namespace Exodus4D\Pathfinder\Model\Pathfinder;

use DB\SQL\Schema;
use Exodus4D\Pathfinder\Controller\Api\Rest\Route;
use Exodus4D\Pathfinder\Enum\ConnectionType;
use Exodus4D\Pathfinder\Lib\Logging;
use Exodus4D\Pathfinder\Exception;
use Exodus4D\Pathfinder\Lib\Config;
use Exodus4D\Pathfinder\Model\Universe;

class ConnectionModel extends AbstractMapTrackingModel {

    /**
     * @var string
     */
    protected $table = 'connection';

    /**
     * @var array<string, mixed>
     */
    protected $fieldConf = [
        'active' => [
            'type' => Schema::DT_BOOL,
            'nullable' => false,
            'default' => 1,
            'index' => true
        ],
        'mapId' => [
            'type' => Schema::DT_INT,
            'index' => true,
            'belongs-to-one' => \Exodus4D\Pathfinder\Model\Pathfinder\MapModel::class,
            'constraint' => [
                [
                    'table' => 'map',
                    'on-delete' => 'CASCADE'
                ]
            ]
        ],
        'source' => [
            'type' => Schema::DT_INT,
            'index' => true,
            'belongs-to-one' => \Exodus4D\Pathfinder\Model\Pathfinder\SystemModel::class,
            'constraint' => [
                [
                    'table' => 'system',
                    'on-delete' => 'CASCADE'
                ]
            ],
            'activity-log' => true
        ],
        'target' => [
            'type' => Schema::DT_INT,
            'index' => true,
            'belongs-to-one' => \Exodus4D\Pathfinder\Model\Pathfinder\SystemModel::class,
            'constraint' => [
                [
                    'table' => 'system',
                    'on-delete' => 'CASCADE'
                ]
            ],
            'activity-log' =>  true
        ],
        'scope' => [
            'type' => Schema::DT_VARCHAR128,
            'nullable' => false,
            'default' => '',
            'activity-log' => true
        ],
        'type' => [
            'type' => self::DT_JSON,
            'activity-log' => true
        ],
        'sourceEndpointType' => [
            'type' => self::DT_JSON,
            'activity-log' => true
        ],
        'targetEndpointType' => [
            'type' => self::DT_JSON,
            'activity-log' => true
        ],
        'eolUpdated' => [
            'type' => Schema::DT_TIMESTAMP,
            'default' => null
        ],
        'nominalLifespan' => [
            'type' => Schema::DT_INT,
            'default' => null
        ],
        'signatures' => [
            'has-many' => [\Exodus4D\Pathfinder\Model\Pathfinder\SystemSignatureModel::class, 'connectionId']
        ],
        'connectionLog' => [
            'has-many' => [\Exodus4D\Pathfinder\Model\Pathfinder\ConnectionLogModel::class, 'connectionId']
        ]
    ];

    // Jump-mass type strings (sourced from enum for single source of truth)
    private const JUMP_MASS_TYPES = [
        ConnectionType::WhJumpMassS->value,
        ConnectionType::WhJumpMassM->value,
        ConnectionType::WhJumpMassL->value,
        ConnectionType::WhJumpMassXl->value,
    ];

    // Thresholds match Init.wormholeSizes in init.js (descending order)
    private const JUMP_MASS_BUCKETS = [
        1_000_000_000 => ConnectionType::WhJumpMassXl->value,
        375_000_000   => ConnectionType::WhJumpMassL->value,
        62_000_000    => ConnectionType::WhJumpMassM->value,
        5_000         => ConnectionType::WhJumpMassS->value,
    ];

    // Allowed values in sourceEndpointType / targetEndpointType
    public const ENDPOINT_TYPES = ['bubble'];

    /**
     * @return string[]
     */
    public static function getConnectionTypeAllowlist() : array {
        return ConnectionType::allowlist();
    }

    /**
     * map legacy EOL types of this fork (v2) to EOL phases
     * -> 'wh_eol' -> phase 1, 'wh_super_eol' (always stored together with 'wh_eol') -> phase 2
     * -> phases are mutually exclusive: the latest one wins
     * @param array<int, mixed> $type
     * @return array<int, mixed>
     */
    public static function normalizeEolTypes(array $type) : array {
        $type = array_map(fn(mixed $t) : mixed => match($t){
            'wh_eol'        => ConnectionType::WhEol1->value,
            'wh_super_eol'  => ConnectionType::WhEol2->value,
            default         => $t
        }, $type);

        $eolValues = array_map(fn(ConnectionType $c) : string => $c->value, ConnectionType::eolCases());
        $eolTypes = array_values(array_intersect($eolValues, $type)); // phase order
        if(count($eolTypes) > 1){
            $type = array_diff($type, array_slice($eolTypes, 0, -1));
        }
        return array_values(array_unique($type));
    }

    /**
     * get connection data
     * @param bool $addSignatureData
     * @param bool $addLogData
     * @return \stdClass
     */
    public function getData($addSignatureData = false, $addLogData = false){
        $connectionData = (object) [];
        $connectionData->id             = $this->id;
        $connectionData->source         = $this->source->id;
        $connectionData->target         = $this->target->id;
        $connectionData->scope          = $this->scope;
        $type = (array)json_decode($this->get('type', true) ?? 'null');
        // backward compat: legacy wh_eol -> wh_eol1, wh_super_eol -> wh_eol2
        $connectionData->type           = self::normalizeEolTypes($type);
        $connectionData->updated        = strtotime($this->updated);
        $connectionData->created        = strtotime($this->created);
        $connectionData->eolUpdated     = $this->eolUpdated ? strtotime($this->eolUpdated) : false;

        if( !empty($endpointsData = $this->getEndpointsData()) ){
            $connectionData->endpoints = $endpointsData;
        }

        if($addSignatureData){
            if( !empty($signaturesData = $this->getSignaturesData()) ){
                $connectionData->signatures = $signaturesData;
            }
        }

        if($addLogData){
            if( !empty($logsData = $this->getLogsData()) ){
                $connectionData->logs = $logsData;
            }
        }

        return $connectionData;
    }

    /**
     * setter for connection type
     * @param  $type
     * @return array<string, mixed>
     */
    public function set_type( array $type){
        // normalise: map legacy 'wh_eol' to 'wh_eol1', then validate via enum
        // (unknown strings return null from tryFrom and are filtered out)
        // -> reset keys! otherwise JSON format results in object and not in array
        $type = array_values(array_unique(array_filter(array_map(
            function(mixed $t): ?string {
                return ConnectionType::tryFrom((string)$t)?->value;
            },
            self::normalizeEolTypes((array)$type)
        ))));

        // set EOL timestamp per phase transition
        $eolValues = array_map(fn(ConnectionType $c) => $c->value, ConnectionType::eolCases());
        $newEolType = array_values(array_intersect($type, $eolValues));
        $currentEolType = array_values(array_intersect(self::normalizeEolTypes((array)$this->type), $eolValues));
        if(empty($newEolType)){
            $this->eolUpdated = null;
        }elseif($newEolType !== $currentEolType){
            // phase added or changed -> reset per-phase timer
            $this->touch('eolUpdated');
        }

        return $type;
    }

    /**
     * reset the "super EOL" (= EOL phase 2) countdown timer
     * -> re-stamp "eolUpdated" so that ~EXPIRE_CONNECTIONS_SUPER_EOL remains again (fresh ~1h countdown)
     * -> only valid while the connection is currently "super EOL"
     * @return bool whether the timer was reset
     */
    public function resetSuperEol() : bool {
        if( !in_array(ConnectionType::WhEol2->value, (array)$this->type) ){
            return false;
        }
        $this->touch('eolUpdated');
        return true;
    }

    /**
     * setter for connection scope
     * -> unknown values are ignored: the current scope is kept. On insert an empty
     *    scope is set by setAutoScopeAndType()
     * @param mixed $scope
     * @return string
     */
    public function set_scope(mixed $scope) : string {
        if(is_string($scope) && in_array(ConnectionType::tryFrom($scope), ConnectionType::scopeCases(), true)){
            return $scope;
        }
        return (string)$this->get('scope', true);
    }

    /**
     * setter for endpoints data (data for source/target endpoint)
     * @param  $endpointsData
     */
    public function set_endpoints( array $endpointsData): void {
        if(!empty($endpointData = (array)($endpointsData['source'] ?? []))){
            $this->setEndpointData('source', $endpointData);
        }
        if(!empty($endpointData = (array)($endpointsData['target'] ?? []))){
            $this->setEndpointData('target', $endpointData);
        }
    }

    /**
     * set connection endpoint related data
     * @param string $label (source||target)
     * @param  $endpointData
     */
    public function setEndpointData(string $label,  array $endpointData = []): void {
        if($this->exists($field = $label . 'EndpointType')){
            // keep known endpoint types only
            $types = array_values(array_unique(array_filter(
                (array)($endpointData['types'] ?? []),
                fn(mixed $t): bool => is_string($t) && in_array($t, self::ENDPOINT_TYPES, true)
            )));
            $types = empty($types) ? null : $types;
            if($this->$field != $types){
                $this->$field = $types;
            }
        }
    }

    /**
     * check object for model access
     * @param CharacterModel $characterModel
     * @return bool
     */
    public function hasAccess(CharacterModel $characterModel) : bool {
        $access = false;
        if( !$this->dry() ){
            $access = $this->mapId->hasAccess($characterModel);
        }
        return $access;
    }

    /**
     * set default connection scope + type by search route between endpoints
     * @throws \Exception
     */
    public function setAutoScopeAndType(): void {
        if(
            is_object($this->source) &&
            is_object($this->target)
        ){
            if(
                $this->source->isAbyss() ||
                $this->target->isAbyss()
            ){
                $this->scope = ConnectionType::Abyssal->value;
                $this->type = [ConnectionType::Abyssal->value];
            }elseif(
                $this->source->isKspace() &&
                $this->target->isKspace() &&
                $this->source->systemId !== null &&
                $this->target->systemId !== null &&
                (new Route())->searchRoute($this->source->systemId, $this->target->systemId, 1)['routePossible']
            ){
                $this->scope = ConnectionType::Stargate->value;
                $this->type = [ConnectionType::Stargate->value];
            }else{
                $this->scope = ConnectionType::Wh->value;
                $type = [ConnectionType::WhFresh->value];
                if($defaultMass = $this->defaultMassFromEndpoints()){
                    $type[] = $defaultMass;
                }
                $this->type = $type;
            }
        }
    }

    /**
     * map massIndividual (kg) to a wh_jump_mass_* type using the same thresholds as Init.wormholeSizes
     */
    public static function jumpMassTypeFromMass(?int $massIndividual) : ?string {
        $result = null;
        if($massIndividual !== null){
            foreach(self::JUMP_MASS_BUCKETS as $threshold => $type){
                if($massIndividual >= $threshold){
                    $result = $type;
                    break;
                }
            }
        }
        return $result;
    }

    /**
     * replace any existing wh_jump_mass_* with $massType (mutual exclusion)
     * returns the new type array on change, or null if unchanged
     * @return array<string, mixed>
     */
    public function setJumpMassType(string $massType) : ?array {
        if(!in_array($massType, self::JUMP_MASS_TYPES, true)) return null;
        $current = (array)$this->type;
        if(in_array($massType, $current, true)) return null;
        $next = array_values(array_diff($current, self::JUMP_MASS_TYPES));
        $next[] = $massType;
        $this->type = $next;
        return $next;
    }

    /**
     * look up a Universe wormhole typeId and apply the matching mass class to this connection.
     * uses a direct SQL update to avoid AbstractMapTrackingModel::save() requiring a CharacterModel.
     * only reads the local Universe DB: K162 options and other non-EVE typeIds must not reach ESI
     */
    public function applyMassFromWormholeTypeId(int $typeId) : bool {
        if($typeId <= 0 || $this->dry()) return false;
        /** @var Universe\TypeModel $typeModel */
        $typeModel = Universe\AbstractUniverseModel::getNew('TypeModel');
        $typeModel->getById($typeId);
        if($typeModel->dry()) return false;
        if((int)$typeModel->get('groupId', true) !== Config::ESI_GROUP_WORMHOLE_ID) return false;
        $whData = $typeModel->getWormholeData();
        $massIndividual = isset($whData->massIndividual) ? (int)$whData->massIndividual : null;
        $massType = self::jumpMassTypeFromMass($massIndividual);
        if($massType === null) return false;
        $newType = $this->setJumpMassType($massType);
        if($newType === null) return false;
        // bypass AbstractMapTrackingModel::save() — it requires a CharacterModel and would
        // fail with not-null validation on updatedCharacterId when called without one
        $this->db->exec(
            'UPDATE `' . $this->getTable() . '` SET `type`=? WHERE `id`=?',
            [json_encode($newType), $this->_id]
        );
        return true;
    }

    /**
     * infer default jump-mass class from endpoint system security classes
     * most restrictive endpoint wins: C13 → small, C1 → medium
     */
    private function defaultMassFromEndpoints() : ?string {
        $securities = [];
        if(is_object($this->source)){
            $securities[] = (string)$this->source->security;
        }
        if(is_object($this->target)){
            $securities[] = (string)$this->target->security;
        }
        if(in_array('C13', $securities, true)){
            return ConnectionType::WhJumpMassS->value;
        }
        if(in_array('C1',  $securities, true)){
            return ConnectionType::WhJumpMassM->value;
        }
        return null;
    }

    /**
     * check whether this connection is a wormhole or not
     * @return bool
     */
    public function isWormhole() : bool {
        return ($this->scope === ConnectionType::Wh->value);
    }

    /**
     * check whether this model is valid or not
     * @return bool
     * @throws Exception\DatabaseException
     */
    public function isValid() : bool {
        if($valid = parent::isValid()){
            // check if source/target system are not equal
            // check if source/target belong to same map
            if(
                is_object($this->source) &&
                is_object($this->target) &&
                $this->get('source', true) === $this->get('target', true) ||
                $this->source->get('mapId', true) !== $this->target->get('mapId', true)
            ){
                $valid = false;
            }
        }

        return $valid;
    }

    /**
     * Event "Hook" function
     * can be overwritten
     * return false will stop any further action
     * @param \Exodus4D\Pathfinder\Model\AbstractModel $self
     * @param array<string, mixed> $pkeys
     * @return bool
     * @throws Exception\DatabaseException
     * @throws \Exception
     */
    public function beforeInsertEvent($self, $pkeys) : bool {
        // check for "default" connection type and add them if missing
        // -> get() with "true" returns RAW data! important for JSON table column check!
        $types = (array)json_decode($this->get('type', true) ?? 'null');
        if(
            !$this->scope ||
            empty($types)
        ){
            $this->setAutoScopeAndType();
        }

        return $this->isValid() ? parent::beforeInsertEvent($self, $pkeys) : false;
    }

    /**
     * Event "Hook" function
     * return false will stop any further action
     * @param self $self
     * @param array<string, mixed> $pkeys
     */
    public function afterInsertEvent($self, $pkeys): void {
        $self->clearCacheData();
        $self->logActivity('connectionCreate');
    }

    /**
     * Event "Hook" function
     * return false will stop any further action
     * @param self $self
     * @param array<string, mixed> $pkeys
     */
    public function afterUpdateEvent($self, $pkeys): void {
        $self->clearCacheData();
        $self->logActivity('connectionUpdate');
    }

    /**
     * Event "Hook" function
     * can be overwritten
     * @param self $self
     * @param array<string, mixed> $pkeys
     */
    public function afterEraseEvent($self, $pkeys): void {
        $self->clearCacheData();
        $self->logActivity('connectionDelete');
    }

    /**
     * @param string $action
     * @return Logging\LogInterface
     * @throws Exception\ConfigException
     */
    public function newLog(string $action = '') : Logging\LogInterface {
        return $this->getMap()->newLog($action)->setTempData($this->getLogObjectData());
    }

    /**
     * @return MapModel
     */
    public function getMap() : MapModel {
        return $this->get('mapId');
    }

    /**
     * delete a connection
     * @param CharacterModel $characterModel
     * @return bool
     */
    public function delete(CharacterModel $characterModel) : bool {
        return ($this->valid() && $this->hasAccess($characterModel)) ? $this->erase() : false;
    }

    /**
     * get object relevant data for model log
     * @return array<string, mixed>
     */
    public function getLogObjectData() : array {
        return [
            'objId' => $this->_id,
            'objName' => $this->scope
        ];
    }

    /**
     * see parent
     */
    public function clearCacheData(): void {
        $this->mapId->clearCacheData();
    }

    /**
     * get all signatures that are connected with this connection
     * @return array|mixed
     */
    public function getSignatures(){
        $signatures = [];
        $this->filter('signatures', [
            'active = :active',
            ':active' => 1
        ]);

        if($this->signatures){
            $signatures = $this->signatures;
        }

        return $signatures;
    }

    /**
     * get all jump logs that are connected with this connection
     * @return array|mixed
     */
    public function getLogs(){
        $logs = [];

        if($this->connectionLog){
            $logs = $this->connectionLog;
        }

        return $logs;
    }

    /**
     * get endpoint data for $type (source || target)
     * @param string $type
     * @return array<string, mixed>
     */
    protected function getEndpointData(string $type) : array {
        $endpointData = [];

        if($this->exists($field = $type . 'EndpointType') && !empty($types = (array)$this->$field)){
            $endpointData['types'] = $types;
        }

        return $endpointData;
    }

    /**
     * get all endpoint data for this connection
     * @return array<string, mixed>
     */
    protected function getEndpointsData() : array {
        $endpointsData = [];

        if(!empty($endpointData = $this->getEndpointData('source'))){
            $endpointsData['source'] = $endpointData;
        }
        if(!empty($endpointData = $this->getEndpointData('target'))){
            $endpointsData['target'] = $endpointData;
        }

        return $endpointsData;
    }

    /**
     * get all signature data linked to this connection
     * @return array<string, mixed>
     */
    public function getSignaturesData() : array {
        $signaturesData = [];
        $signatures = $this->getSignatures();

        foreach($signatures as $signature){
            $signaturesData[] = $signature->getData();
        }

        return $signaturesData;
    }

    /**
     * get all connection log data linked to this connection
     * @return array<string, mixed>
     */
    public function getLogsData() : array {
        $logsData = [];
        $logs = $this->getLogs();

        foreach($logs as $log){
            $logsData[] = $log->getData();
        }

        return $logsData;
    }

    /**
     * get blank connectionLog model
     * @return ConnectionLogModel
     * @throws \Exception
     */
    public function getNewLog() : ConnectionLogModel {
        /**
         * @var ConnectionLogModel $log
         */
        $log = self::getNew('ConnectionLogModel');
        $log->connectionId = $this;
        return $log;
    }

    /**
     * Log mass for this connection (idempotent: same character + same jump = one record).
     * Goal: one jump recorded once regardless of browser/standalone path.
     * - Duplicate key on insert is treated as success (no-op), not error (no 500).
     * - Connection selection (searchConnection / parallel-hole policy) is unchanged.
     *
     * dedupeKey는 '점프 사건'을 식별해야 한다 (경로가 아니라).
     * 구 키(connectionId_characterId_from_to)에는 시간 성분이 없어 같은 웜홀을 같은
     * 방향으로 두 번째 통과하는 순간부터 UNIQUE 충돌로 영구히 조용히 버려졌다.
     * → 웜홀 롤링(질량 붕괴용 반복 통행)에서 누적 질량이 실제보다 과소 집계됨.
     * characterLog.updated는 값이 실제로 바뀔 때만 touch되므로(AbstractModel::set)
     * '현재 시스템에 진입한 시각' = 점프 사건의 안정적 식별자다. 같은 점프를 웹/데몬이
     * 동시에 처리하면 같은 row를 읽어 키가 일치(중복 차단), 재통행은 새 시각이라 기록된다.
     *
     * @param CharacterLogModel $characterLog
     * @param int $fromSystemId source system id (jump direction)
     * @param int $targetSystemId target system id (jump direction)
     * @return ConnectionModel
     */
    public function logMass(CharacterLogModel $characterLog, int $fromSystemId, int $targetSystemId) : self {
        if( $characterLog->dry() ){
            return $this;
        }

        $connectionId = (int)$this->_id;
        $characterId  = (int)$characterLog->characterId->_id;

        // 점프 사건 시각. 파싱 실패 시 time() 폴백 — 중복 1건이 누락 1건보다 낫다
        // (질량 집계는 과소 집계가 치명적, 과대 집계는 눈에 보임)
        $jumpAt = !empty($characterLog->updated) ? strtotime((string)$characterLog->updated) : 0;
        if(!$jumpAt){
            $jumpAt = time();
        }

        $dedupeKey    = $connectionId . '_' . $characterId . '_' . $fromSystemId . '_' . $targetSystemId . '_' . $jumpAt;

        $log = $this->getNewLog();
        $log->shipTypeId     = $characterLog->shipTypeId;
        $log->shipTypeName   = $characterLog->shipTypeName;
        $log->shipMass       = $characterLog->shipMass;
        $log->characterId    = $characterId;
        $log->characterName  = $characterLog->characterId->name;
        $log->sourceSystemId = $fromSystemId;
        $log->targetSystemId = $targetSystemId;
        $log->dedupeKey      = $dedupeKey;

        try {
            $log->save();
            \Exodus4D\Pathfinder\Lib\Metrics::counter('pf_connection_mass_log_total', ['result' => 'logged']);
        } catch (\Throwable $e) {
            $code = $e->getCode();
            $msg  = (string)$e->getMessage();
            $isDuplicate = ( (int)$code === 1062 || (string)$code === '23000' || (int)$code === 23000 )
                || stripos($msg, 'Duplicate entry') !== false
                || stripos($msg, 'duplicate key') !== false;
            if ( $isDuplicate ) {
                // 정상 동작: 같은 점프를 웹/데몬이 동시 처리한 경우.
                // 이 카운터가 logged 대비 비정상적으로 높으면 키 설계를 다시 봐야 한다
                \Exodus4D\Pathfinder\Lib\Metrics::counter('pf_connection_mass_log_total', ['result' => 'deduped']);
                return $this;
            }
            \Exodus4D\Pathfinder\Lib\Metrics::counter('pf_connection_mass_log_total', ['result' => 'error']);
            throw $e;
        }

        return $this;
    }

    /**
     * overwrites parent
     * @param null $db
     * @param null $table
     * @param null $fields
     * @return bool
     * @throws \Exception
     */
    public static function setup($db = null, $table = null, $fields = null){
        if($status = parent::setup($db, $table, $fields)){
            $status = parent::setMultiColumnIndex(['source', 'target', 'scope']);
        }
        return $status;
    }
} 