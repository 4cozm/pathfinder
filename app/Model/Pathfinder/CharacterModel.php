<?php
/**
 * Created by PhpStorm.
 * User: exodus4d
 * Date: 11.04.15
 * Time: 15:20
 */
namespace Exodus4D\Pathfinder\Model\Pathfinder;

use Exodus4D\Pathfinder\Controller\Ccp\Sso as Sso;
use Exodus4D\Pathfinder\Controller\Api\User as User;
use Exodus4D\Pathfinder\Lib\Config;
use Exodus4D\Pathfinder\Lib\TokenCipher;
use Exodus4D\Pathfinder\Model\Universe;
use DB\SQL\Schema;

/**
 * @property int $_id
 * @property string $name
 * @property string $ownerHash
 * @property mixed $esiAccessToken
 * @property mixed $esiAccessTokenExpires
 * @property string $esiRefreshToken
 * @property mixed $esiScopes
 * @property int|null $corporationId
 * @property int|null $allianceId
 * @property int $cloneLocationId
 * @property string $cloneLocationType
 * @property mixed $kicked
 * @property mixed $banned
 * @property bool $shared
 * @property bool $logLocation
 * @property bool $selectLocation
 * @property mixed $lastLogin
 * @property bool $active
 * @property mixed $authStatus
 * @property \Exodus4D\Pathfinder\Model\Pathfinder\RoleModel $roleId
 * @property \Exodus4D\Pathfinder\Model\Pathfinder\UserCharacterModel|null $userCharacter
 * @property \Exodus4D\Pathfinder\Model\Pathfinder\CharacterLogModel|null $characterLog
 * @property \DB\CortexCollection|null $characterMaps
 * @property \DB\CortexCollection|null $characterAuthentications
 * @property mixed $updated
 * @method mixed get(string $key, bool $raw = false)
 * @method bool dry()
 * @method mixed rel(string $key)
 * @method bool valid()
 * @method void copyfrom(array $var, array $keys = null)
 * @method void erase()
 * @method void clear(string $key)
 * @method self filter(string $key, $cond = null, array $options = null)
 * @method \DB\CortexCollection find(array $filter = null, array $options = null)
 */
class CharacterModel extends AbstractPathfinderModel {

    /**
     * @var string
     */
    protected $table                    = 'character';

    /**
     * cache key prefix for getData(); result WITH log data
     */
    const DATA_CACHE_KEY_LOG            = 'LOG';

    /**
     * log message for character access
     */
    const LOG_ACCESS                    = 'charId: [%20s], status: %s, charName: %s';

    /**
     * max count of historic character logs
     * -> this includes logs where just e.g. shipTypeId has changed but no systemId change!
     */
    const MAX_LOG_HISTORY_DATA          = 10;

    /**
     * TTL for historic character logs
     */
    const TTL_LOG_HISTORY               = 60 * 60 * 22;

    /**
     * cache key prefix historic character logs
     */
    const DATA_CACHE_KEY_LOG_HISTORY    = 'LOG_HISTORY';

    /**
     * ESI /characters/{id}/location/ is server-side cached for ~5s.
     * Re-polling within this window can only return the same (or an older, still-cached) snapshot,
     * so updateLog() skips the poll entirely if the log is fresher than this.
     */
    const ESI_LOCATION_CACHE_TTL        = 5;

    /**
     * fallback for PATHFINDER.CACHE.CHARACTER_LOG_INACTIVE (seconds)
     * -> keep in sync with Cron\CharacterUpdate::CHARACTER_LOG_INACTIVE
     */
    const CHARACTER_LOG_INACTIVE        = 180;

    /**
     * character authorization status
     * @var array<string, bool|string>
     */
    const AUTHORIZATION_STATUS = [
        'OK'            => true,                                        // success
        'UNKNOWN'       => 'error',                                     // general authorization error
        'CHARACTER'     => 'failed to match character allowlist',
        'CORPORATION'   => 'failed to match corporation allowlist',
        'ALLIANCE'      => 'failed to match alliance allowlist',
        'KICKED'        => 'character is kicked',
        'BANNED'        => 'character is banned'
    ];
    
    /**
     * enables change for "kicked" column
     * -> see kick();
     * @var bool
     */
    private $allowKickChange = false;

    /**
     * whether the last updateLog() call actually persisted something (save or erase).
     *
     * updateLog() bails out without touching the DB far more often than it runs:
     * freshness gate, GET_LOCK contention, backpressure throttle, ESI failure.
     * Callers that re-broadcast character data must check this — broadcasting after a
     * no-op push the *cached* (possibly older) log snapshot to every map client, which
     * is what made a stationary character bounce between two systems.
     * @var bool
     */
    private $logUpdatePersisted = false;

    /**
     * enables change for "banned" column
     * -> see ban();
     * @var bool
     */
    private $allowBanChange = false;

    /**
     * @var array<string, mixed>
     */
    protected $fieldConf = [
        'lastLogin' => [
            'type' => Schema::DT_TIMESTAMP,
            'index' => true
        ],
        'affiliationUpdated' => [
            'type' => Schema::DT_TIMESTAMP,
            'index' => true,
            'default' => null,
            'nullable' => true
        ],
        'active' => [
            'type' => Schema::DT_BOOL,
            'nullable' => false,
            'default' => 1,
            'index' => true
        ],
        'name' => [
            'type' => Schema::DT_VARCHAR128,
            'nullable' => false,
            'default' => ''
        ],
        'ownerHash' => [
            'type' => Schema::DT_VARCHAR128,
            'nullable' => false,
            'default' => ''
        ],
        'esiAccessToken' => [
            'type' => Schema::DT_TEXT
        ],
        'esiAccessTokenExpires' => [
            'type' => Schema::DT_TIMESTAMP,
            'default' => Schema::DF_CURRENT_TIMESTAMP,
            'index' => true
        ],
        'esiRefreshToken' => [
            'type' => Schema::DT_VARCHAR256
        ],
        'esiScopes' => [
            'type' => self::DT_JSON
        ],
        'corporationId' => [
            'type' => Schema::DT_INT,
            'index' => true,
            'belongs-to-one' => \Exodus4D\Pathfinder\Model\Pathfinder\CorporationModel::class,
            'constraint' => [
                [
                    'table' => 'corporation',
                    'on-delete' => 'SET NULL'
                ]
            ]
        ],
        'allianceId' => [
            'type' => Schema::DT_INT,
            'index' => true,
            'belongs-to-one' => \Exodus4D\Pathfinder\Model\Pathfinder\AllianceModel::class,
            'constraint' => [
                [
                    'table' => 'alliance',
                    'on-delete' => 'SET NULL'
                ]
            ]
        ],
        'roleId' => [
            'type' => Schema::DT_INT,
            'nullable' => false,
            'default' => 1,
            'index' => true,
            'belongs-to-one' => \Exodus4D\Pathfinder\Model\Pathfinder\RoleModel::class,
            'constraint' => [
                [
                    'table' => 'role',
                    'on-delete' => 'CASCADE'
                ]
            ],
        ],
        'cloneLocationId' => [
            'type' => Schema::DT_BIGINT,
            'index' => true,
            'activity-log' =>  true
        ],
        'cloneLocationType' => [
            'type' => Schema::DT_VARCHAR128,
            'nullable' => false,
            'default' => ''
        ],
        'kicked' => [
            'type' => Schema::DT_TIMESTAMP,
            'index' => true
        ],
        'banned' => [
            'type' => Schema::DT_TIMESTAMP,
            'index' => true
        ],
        'shared' => [
            'type' => Schema::DT_BOOL,
            'nullable' => false,
            'default' => 0
        ],
        'logLocation' => [
            'type' => Schema::DT_BOOL,
            'nullable' => false,
            'default' => 1
        ],
        'selectLocation' => [
            'type' => Schema::DT_BOOL,
            'nullable' => false,
            'default' => 0
        ],
        'securityStatus' => [
            'type' => Schema::DT_FLOAT,
            'nullable' => false,
            'default' => 0
        ],
        'userCharacter' => [
            'has-one' => [\Exodus4D\Pathfinder\Model\Pathfinder\UserCharacterModel::class, 'characterId']
        ],
        'characterLog' => [
            'has-one' => [\Exodus4D\Pathfinder\Model\Pathfinder\CharacterLogModel::class, 'characterId']
        ],
        'characterMaps' => [
            'has-many' => [\Exodus4D\Pathfinder\Model\Pathfinder\CharacterMapModel::class, 'characterId']
        ],
        'characterAuthentications' => [
            'has-many' => [\Exodus4D\Pathfinder\Model\Pathfinder\CharacterAuthenticationModel::class, 'characterId']
        ],
        'characterRights' => [
            'has-many' => [\Exodus4D\Pathfinder\Model\Pathfinder\CharacterRightModel::class, 'characterId']
        ],
        'adminMemo' => [
            'type' => Schema::DT_VARCHAR256,
            'nullable' => true,
            'default' => ''
        ]
    ];

    /**
     * get character data
     * @param bool $addLogData
     * @param bool $addLogHistoryData
     * @return mixed|object|null
     * @throws \Exception
     */
    public function getData($addLogData = false, $addLogHistoryData = false){
        // check for cached data
        if(is_null($characterData = $this->getCacheData())){
            // no cached character data found

            $characterData                      = (object) [];
            $characterData->id                  = $this->_id;
            $characterData->name                = $this->name;
            $characterData->role                = $this->roleId->getData();
            $characterData->shared              = $this->shared;
            $characterData->logLocation         = $this->logLocation;
            $characterData->selectLocation      = $this->selectLocation;
            $characterData->adminMemo           = $this->adminMemo;

            // check for corporation
            if($corporation = $this->getCorporation()){
                $characterData->corporation     = $corporation->getData();
            }

            // check for alliance
            if($alliance = $this->getAlliance()){
                $characterData->alliance        = $alliance->getData();
            }

            // max caching time for a system
            // cached date has to be cleared manually on any change
            // this applies to system, connection,... changes (+ all other dependencies)
            $this->updateCacheData($characterData);
        }

        if($addLogData){
            if(is_null($logData = $this->readLogCacheData())){
                if($logModel = $this->getLog()){
                    // writeLogCacheData() may hand back a *newer* snapshot that another
                    // process cached while we were reading this one -> always use its return
                    $logData = $this->writeLogCacheData($logModel->getData(), $logModel->updated);
                }
            }

            if($logData){
                $characterData->log             = $logData;
            }
        }

        if($addLogHistoryData && ($characterData->log ?? null)){
            $characterData->logHistory          = $this->getLogHistoryJumps($characterData->log->system->id);
        }

        // temp "authStatus" should not be cached
        if($this->authStatus){
            $characterData->authStatus          = $this->authStatus;
        }

        return $characterData;
    }

    /**
     * get "basic" character data
     * @return \stdClass
     * @throws \Exception
     */
    public function getBasicData() : \stdClass {
        $characterData = (object) [];
        $characterData->id = $this->_id;
        $characterData->name = $this->name;

        // check for corporation
        if($corporation = $this->getCorporation()){
            $characterData->corporation = $corporation->getData(false);
        }

        // check for alliance
        if($alliance = $this->getAlliance()){
            $characterData->alliance = $alliance->getData();
        }

        return $characterData;
    }

    /**
     * set corporation for this character
     * -> corp change resets admin actions (e.g. kick/ban)
     * @param CorporationModel|int $corporationId
     * @return mixed
     */
    public function set_corporationId(CorporationModel|int $corporationId){
        $currentCorporationId = (int)$this->get('corporationId', true);

        if($currentCorporationId !== $corporationId){
             $this->resetAdminColumns();
        }

        return $corporationId;
    }

    /**
     * set unique "ownerHash" for this character
     * -> Hash will change when  character is transferred (sold)
     * @param string $ownerHash
     * @return string
     */
    public function set_ownerHash($ownerHash){
        if( $this->ownerHash !== $ownerHash ){
            if( $this->hasUserCharacter() ){
                // reset admin actions (e.g. kick/ban)
                $this->resetAdminColumns();

                // new ownerHash -> new user (reset)
                $this->userCharacter->erase();
            }

            // delete all existing login-cookie data
            $this->logout();
        }

        return $ownerHash;
    }

    /**
     * setter for "kicked" until time
     * @param int|bool|null $minutes
     * @return mixed|null|string
     * @throws \Exception
     */
    public function set_kicked(int|bool|null $minutes){
        if($this->allowKickChange){
            // allowed to set/change -> reset "allowed" property
            $this->allowKickChange = false;
            $kicked = null;

            if($minutes){
                $seconds = $minutes * 60;
                $timezone = self::getF3()->get('getTimeZone')();
                $kickedUntil = new \DateTime('now', $timezone);

                // add cookie expire time
                $kickedUntil->add(new \DateInterval('PT' . $seconds . 'S'));
                $kicked = $kickedUntil->format('Y-m-d H:i:s');
            }
        }else{
            // not allowed to set/change -> keep current status
            $kicked = $this->kicked;
        }

        return $kicked;
    }

    /**
     * setter for "banned" status
     * @param bool|int $status
     * @return mixed|string|null
     * @throws \Exception
     */
    public function set_banned(bool|int $status){
        if($this->allowBanChange){
            // allowed to set/change -> reset "allowed" property
            $this->allowBanChange = false;
            $banned = null;

            if($status){
                $timezone = self::getF3()->get('getTimeZone')();
                $bannedSince = new \DateTime('now', $timezone);
                $banned = $bannedSince->format('Y-m-d H:i:s');
            }
        }else{
            // not allowed to set/change -> keep current status
            $banned = $this->banned;
        }

        return $banned;
    }

    /**
     * logLocation specifies whether the current system should be tracked or not
     * @param bool $logLocation
     * @return bool
     */
    public function set_logLocation(bool $logLocation){
        $logLocation = (bool)$logLocation;
        if(
            !$logLocation &&
            $logLocation !== $this->logLocation
        ){
            $this->deleteLog();
        }

        return $logLocation;
    }

    /**
     * Encrypt esiAccessToken at rest (F5).
     * Setter is invoked by Cortex on direct assignment and copyfrom(), so both
     * write paths (SSO callback + refresh) are covered transparently.
     */
    public function set_esiAccessToken(mixed $value): string {
        return TokenCipher::encrypt((string)$value);
    }

    /**
     * Encrypt esiRefreshToken at rest (F5). See set_esiAccessToken.
     */
    public function set_esiRefreshToken(mixed $value): string {
        return TokenCipher::encrypt((string)$value);
    }

    /**
     * kick character for $minutes
     * -> do NOT use $this->kicked!
     * -> this will not work (prevent abuse)
     * @param bool|int $minutes
     */
    public function kick($minutes = false): void{
        // enables "kicked" change for this model
        $this->allowKickChange = true;
        $this->kicked = $minutes;
    }

    /**
     * ban character
     * -> do NOT use $this->banned!
     * -> this will not work (prevent abuse)
     * @param bool|int $status
     */
    public function ban($status = false): void{
        // enables "banned" change for this model
        $this->allowBanChange = true;
        $this->banned = $status;
    }

    /**
     * Event "Hook" function
     * @param self $self
     * @param array<string, mixed> $pkeys
     */
    public function afterInsertEvent($self, $pkeys): void{
        $self->clearCacheData();
    }

    /**
     * Event "Hook" function
     * @param self $self
     * @param array<string, mixed> $pkeys
     */
    public function afterUpdateEvent($self, $pkeys): void{
        $self->clearCacheData();
    }

    /**
     * Event "Hook" function
     * @param self $self
     * @param array<string, mixed> $pkeys
     */
    public function afterEraseEvent($self, $pkeys): void{
        $self->clearCacheData();
    }

    /**
     * see parent
     */
    #[\Override]
    public function clearCacheData(): void{
        parent::clearCacheData();

        // clear data with "log" as well!
        parent::clearCacheDataWithPrefix(self::DATA_CACHE_KEY_LOG);
        $this->clearLogCacheData();
    }

    /**
     * cache key for the getData() log payload
     *
     * Deliberately NOT the AbstractModel getCacheKey()/getCacheData() path. Those go through
     * $f3->set()/$f3->exists(), and F3 writes the hive unconditionally (base.php:437) while
     * reading the hive *before* Cache (base.php:354). The hive copy carries no TTL, so in the
     * standalone daemon — one \Base::instance() held for the life of a while(true) process —
     * the entry never expires and is only ever invalidated by that same process. A location
     * written by a php-fpm worker therefore never reached the daemon, which kept re-broadcasting
     * its own months-old snapshot. Going straight to Cache makes Redis the single source of
     * truth, so a clear from any process is seen by all of them.
     * @return string|null
     */
    protected function getLogCacheKey() : ?string {
        return ($this->_id > 0) ? 'pf_character_log_data_' . (string)$this->_id : null;
    }

    /**
     * read the cached getData() log payload
     *
     * The entry is stored as ['stamp' => <unix ts of character_log.updated>, 'data' => <payload>]
     * so writes can be ordered — see writeLogCacheData(). Anything else (e.g. a bare payload
     * written by an older release into a now-unused key) counts as a miss.
     * @return mixed|null
     */
    protected function readLogCacheData(){
        if(is_null($cacheKey = $this->getLogCacheKey())){
            return null;
        }

        $cached = null;
        if(!\Cache::instance()->exists($cacheKey, $cached)){
            return null;
        }

        return (is_array($cached) && array_key_exists('data', $cached)) ? $cached['data'] : null;
    }

    /**
     * cache the getData() log payload, but never let an older snapshot replace a newer one.
     *
     * Without this guard the cache is a plain last-writer-wins slot: a process that read
     * character_log at t1 can overwrite the entry a process that read it at t2 > t1 already
     * stored, and the stale position is then re-broadcast to every map client. That is the
     * position "rollback" — the character snaps back to a system it left while standing still.
     *
     * @param mixed $logData  payload from CharacterLogModel::getData()
     * @param mixed $updated  character_log.updated of the row $logData was built from
     * @return mixed the snapshot that should actually be sent to clients (ours, or the newer cached one)
     */
    protected function writeLogCacheData($logData, $updated){
        if(is_null($cacheKey = $this->getLogCacheKey())){
            return $logData;
        }

        $stamp = strtotime((string)$updated);
        if($stamp === false){
            // unusable timestamp -> lose every comparison rather than win them all
            $stamp = 0;
        }

        $cache = \Cache::instance();
        $cached = null;
        if(
            $cache->exists($cacheKey, $cached) &&
            is_array($cached) &&
            array_key_exists('data', $cached) &&
            (int)($cached['stamp'] ?? 0) > $stamp
        ){
            // somebody cached a fresher snapshot while we were building ours -> theirs wins
            \Exodus4D\Pathfinder\Lib\Metrics::counter('pf_tracking_log_cache_regress_blocked_total');
            return $cached['data'];
        }

        $cache->set($cacheKey, ['stamp' => $stamp, 'data' => $logData], self::DEFAULT_CACHE_TTL);

        return $logData;
    }

    /**
     * drop the cached getData() log payload
     * -> public so CharacterLogModel's save/erase hooks can invalidate it
     */
    public function clearLogCacheData(){
        if(!is_null($cacheKey = $this->getLogCacheKey())){
            \Cache::instance()->clear($cacheKey);
        }
    }

    /**
     * whether the last updateLog() call actually wrote to (or erased) character_log
     * -> see $logUpdatePersisted
     * @return bool
     */
    public function logUpdatePersisted() : bool {
        return $this->logUpdatePersisted;
    }

    /**
     * resets some columns that could have changed by admins (e.g. kick/ban)
     */
    private function resetAdminColumns(): void{
        $this->kick();
        $this->ban();
    }

    /**
     * check whether this character has already a user assigned to it
     * @return bool
     */
    public function hasUserCharacter() : bool {
        return is_object($this->userCharacter);
    }

    /**
     * check whether this character has an active location log
     * @return bool
     */
    public function hasLog() : bool {
        return is_object($this->characterLog);
    }

    /**
     * check whether this character has a corporation
     * @return bool
     */
    public function hasCorporation() : bool {
        return is_object($this->corporationId);
    }

    /**
     * check whether this character has an alliance
     * @return bool
     */
    public function hasAlliance() : bool {
        return is_object($this->allianceId);
    }

    /**
     * @return UserModel|null
     */
    public function getUser() : ?UserModel {
        if (!$this->hasUserCharacter()) {
            return null;
        }
        /** @var object{userId:?\Exodus4D\Pathfinder\Model\Pathfinder\UserModel} $uc */
        $uc = $this->userCharacter;
        return $uc->userId ?? null;
    }

    /**
     * get the corporation from character
     * @return CorporationModel|null
     */
    public function getCorporation() : ?CorporationModel {
        return $this->corporationId;
    }

    /**
     * get the model that gets access to a new map of this type
     * -> private: this character, corporation: its corporation, alliance: its alliance
     * -> null if the character has no corporation/alliance for that type (or the type is unknown)
     * @param int $mapTypeId
     * @return CharacterModel|CorporationModel|AllianceModel|null
     */
    public function getMapOwner(int $mapTypeId) : CharacterModel|CorporationModel|AllianceModel|null {
        return match($mapTypeId){
            2 => $this,
            3 => $this->getCorporation(),
            4 => $this->getAlliance(),
            default => null
        };
    }

    /**
     * get the name of the character role (e.g. 'MEMBER', 'SUPER', 'CORPORATION')
     * @return string|null
     */
    public function getRoleName() : ?string {
        /** @var RoleModel|null $role */
        $role = $this->get('roleId', true) ? $this->roleId : null;
        return $role?->name;
    }

    /**
     * check if this (admin) character may kick or ban $character
     * -> SUPER admins: any other character
     * -> CORPORATION admins: other characters in their corporation without an admin role
     * @param CharacterModel $character
     * @return bool
     */
    public function canKickBan(CharacterModel $character) : bool {
        if((int)$character->_id === (int)$this->_id){
            return false;
        }
        switch($this->getRoleName()){
            case 'SUPER':
                return true;
            case 'CORPORATION':
                return !in_array($character->getRoleName(), ['SUPER', 'CORPORATION'], true) &&
                    $this->get('corporationId', true) &&
                    (int)$this->get('corporationId', true) === (int)$character->get('corporationId', true);
            default:
                return false;
        }
    }

    /**
     * check "edit" permission by ACL. Single source of truth for all edit actions on corporation/alliance maps
     * -> SUPER → character_acl (개인) → corp_acl (코퍼) → 기본 불가. (docs/CORP_ACL_DESIGN.md)
     * @return bool
     * @throws \Exception
     */
    public function hasEditAcl() : bool {
        if($this->isSuperAdmin()){
            return true;
        }

        $characterAcl = CharacterAclModel::getByCharacterId((int)$this->_id);
        if($characterAcl && !$characterAcl->isExpired()){
            return (bool)$characterAcl->canEdit;
        }

        if($this->hasCorporation()){
            $corpAcl = CorpAclModel::getByCorporationId((int)$this->get('corporationId', true));
            if($corpAcl && !$corpAcl->isExpired()){
                return (bool)$corpAcl->canEdit;
            }
        }

        return false;
    }

    /**
     * check if character has a map right (e.g. 'map_update') for a map type
     * -> upstream(v3) checks in-game based corporation_right roles here. This fork uses ACLs instead (see hasEditAcl())
     * -> no check against a specific map! Use MapModel->hasRight() if there is one
     * @param int    $mapTypeId
     * @param string $right
     * @return bool
     * @throws \Exception
     */
    public function hasMapRight(int $mapTypeId, string $right) : bool {
        switch($mapTypeId){
            case 2: // private
                return true;
            case 3: // corporation
                return $this->hasCorporation() && $this->hasEditAcl();
            case 4: // alliance
                return $this->hasAlliance() && $this->hasEditAcl();
            default:
                return false;
        }
    }

    /**
     * get the alliance from character
     * @return AllianceModel|null
     */
    public function getAlliance() : ?AllianceModel {
        return $this->allianceId;
    }

    /**
     * get ESI API "access_token" from OAuth
     * @return bool|string
     */
    public function getAccessToken(){
        $accessToken = false;
        $refreshToken = true;

        // decrypt at-rest tokens once (F5). Empty/legacy/corrupt all surface as ''.
        // missing/malformed TOKEN_ENCRYPTION_KEY throws -> fail closed, character must re-authenticate
        try{
            $accessPlain  = TokenCipher::decrypt((string)$this->esiAccessToken);
            $refreshPlain = TokenCipher::decrypt((string)$this->esiRefreshToken);
        }catch(\RuntimeException $e){
            return false;
        }

        try{
            $timezone = self::getF3()->get('getTimeZone')();
            $now = new \DateTime('now', $timezone);

            if(
                !empty($accessPlain) &&
                !empty($this->esiAccessTokenExpires)
            ){
                $expireTime = \DateTime::createFromFormat(
                    'Y-m-d H:i:s',
                    $this->esiAccessTokenExpires,
                    $timezone
                );

                // check if token is not expired
                if($expireTime && $expireTime->getTimestamp() > $now->getTimestamp()){
                    // token still valid
                    $accessToken = $accessPlain;

                    // check if token should be renewed (close to expire)
                    $timeBuffer = 2 * 60;
                    $expireTime->sub(new \DateInterval('PT' . $timeBuffer . 'S'));

                    if($expireTime->getTimestamp() > $now->getTimestamp()){
                        // token NOT close to expire
                        $refreshToken = false;
                    }
                }
            }
        }catch(\Exception $e){
            self::getF3()->error(500, $e->getMessage(), $e->getTrace());
        }

        // no valid "accessToken" found OR
        // existing token is close to expire
        // -> get a fresh one by an existing "refreshToken"
        // -> in case request for new token fails (e.g. timeout) and old token is still valid -> keep old token
        if(
            $refreshToken &&
            !empty($refreshPlain)
        ){
            $ssoController = new Sso();
            $accessData =  $ssoController->refreshAccessToken($refreshPlain);

            if(isset($accessData->accessToken, $accessData->esiAccessTokenExpires, $accessData->refreshToken)){
                // setters encrypt before persistence
                $this->esiAccessToken = $accessData->accessToken;
                $this->esiAccessTokenExpires = $accessData->esiAccessTokenExpires;
                $this->esiRefreshToken = $accessData->refreshToken;
                $this->save();

                // return plaintext directly — $this->esiAccessToken is now ciphertext
                $accessToken = $accessData->accessToken;
            }
        }

        return $accessToken;
    }

    /**
     * check if character  is currently kicked
     * @return bool
     */
    public function isKicked() : bool {
        $kicked = false;
        if( !is_null($this->kicked) ){
            try{
                $kickedUntil = new \DateTime();
                $kickedUntil->setTimestamp( (int)strtotime($this->kicked) );
                $now = new \DateTime();
                $kicked = ($kickedUntil > $now);
            }catch(\Exception $e){
                self::getF3()->error(500, $e->getMessage(), $e->getTrace());
            }
        }

        return $kicked;
    }

    /**
     * checks whether this character is currently logged in
     * @return bool
     */
    public function checkLoginTimer() : bool {
        $loginCheck = false;

        if( !$this->dry() && $this->lastLogin ){
            // get max login time (minutes) from config
            $maxLoginMinutes = (int)Config::getPathfinderData('timer.logged');
            if($maxLoginMinutes){
                $timezone = self::getF3()->get('getTimeZone')();
                try{
                    $now = new \DateTime('now', $timezone);
                    $logoutTime = new \DateTime($this->lastLogin, $timezone);
                    $logoutTime->add(new \DateInterval('PT' . $maxLoginMinutes . 'M'));
                    if($logoutTime->getTimestamp() > $now->getTimestamp()){
                        $loginCheck = true;
                    }
                }catch(\Exception $e){
                    self::getF3()->error(500, $e->getMessage(), $e->getTrace());
                }
            }else{
                // no "max login" timer configured -> character still logged in
                $loginCheck = true;
            }
        }

        return $loginCheck;
    }

    /**
     * checks whether this character is authorized to log in
     * -> 우선순위: SUPER/CORPORATION(ini) → character_acl(개인) → corp_acl(코퍼) → 기본 차단
     * -> 만료(expires) 미경과인 ACL만 권위를 가지며, 만료 시 다음 계층으로 fallback
     * @return string  AUTHORIZATION_STATUS 키 (OK / CHARACTER / CORPORATION / KICKED / BANNED ...)
     * @throws \Exception
     */
    public function isAuthorized() : string {
        $authStatus = 'UNKNOWN';

        // check whether character is banned or temp kicked
        if(is_null($this->banned)){
            if( !$this->isKicked() ){
                // SUPER / CORPORATION (pathfinder.ini [PATHFINDER.ROLES]) → 항상 로그인 허용 (부트스트랩 어드민)
                $role = $this->getRole();
                if($role && in_array($role->name, ['SUPER', 'CORPORATION'], true)){
                    return 'OK';
                }

                // [우선순위] 개인(character_acl) → 코퍼(corp_acl) → 기본 차단. (docs/CORP_ACL_DESIGN.md)
                // 개인 entry가 존재하고 미만료면 corp을 완전 오버라이드(허용/차단). 만료면 corp으로 fallback.
                $characterAcl = CharacterAclModel::getByCharacterId((int)$this->_id);
                if($characterAcl && !$characterAcl->isExpired()){
                    return $characterAcl->canLogin ? 'OK' : 'CHARACTER';
                }

                // 코퍼 계층
                if($this->hasCorporation()){
                    $corpAcl = CorpAclModel::getByCorporationId((int)$this->get('corporationId', true));
                    if($corpAcl && !$corpAcl->isExpired()){
                        return $corpAcl->canLogin ? 'OK' : 'CORPORATION';
                    }
                }

                // 기본 차단: 어떤 ACL에도 등록되지 않음.
                // (session_sharing 로그인 바이패스는 제거됨 — 모든 캐릭터는 명시적 승인이 있어야 한다.
                //  개별 승인이 필요하면 '개인 관리'(character_acl)에 등록한다.)
                $authStatus = 'CORPORATION';
            }else{
                $authStatus = 'KICKED';
            }
        }else{
            $authStatus = 'BANNED';
        }

        return $authStatus;
    }

    /**
     * 이 캐릭터가 SUPER(어드민)인지. pathfinder.ini [PATHFINDER.ROLES] 를 실시간 조회(getRole)하므로
     * DB 저장값(roleId)이 아닌 현재 설정 기준이다. isAuthorized / hasRight 가 동일 소스를 쓰도록 공개.
     * @return bool
     * @throws \Exception
     */
    public function isSuperAdmin() : bool {
        $role = $this->getRole();
        return $role && $role->name === 'SUPER';
    }

    /**
     * get Pathfinder role for character
     * @return RoleModel
     * @throws \Exception
     */
    protected function getRole() : RoleModel {
        $role = null;

        // check config files for hardcoded character roles
        if(self::getF3()->exists('PATHFINDER.ROLES.CHARACTER', $globalAdminData)){
            foreach((array)$globalAdminData as $adminData){
                if((int)$adminData['ID'] === (int)$this->_id){
                    switch($adminData['ROLE']){
                        case 'SUPER':
                            $role = RoleModel::getAdminRole();
                            break;
                        case 'CORPORATION':
                            $role = RoleModel::getCorporationManagerRole();
                            break;
                    }
                    break;
                }
            }
        }

        /*
        // SECURITY RISK: EVE 게임 내 직책(Director, Personnel Manager 등)이 있다고 해서 자동으로 어드민 권한을 부여하지 않습니다.
        // 이 로직이 활성화되면 동맹 코퍼레이션의 CEO가 접속 시 우리 사이트의 어드민 페이지에 접근할 수 있는 위험이 있습니다.
        // 어드민은 오직 환경 설정 파일(pathfinder.ini) 또는 DB를 통한 수동 지정으로만 가능해야 합니다.

        // check in-game roles
        if(
            is_null($role) &&
            !empty($rolesData = $this->requestRoles()) &&
            !empty($roles = $rolesData['roles'])
        ){
            // roles that grant admin access for this character
            $adminRoles = array_intersect(CorporationModel::ADMIN_ROLES, $roles);
            if(!empty($adminRoles)){
                $role = RoleModel::getCorporationManagerRole();
            }
        }
        */

        // default role
        if(is_null($role)){
            $role = RoleModel::getDefaultRole();
        }

        return $role;
    }

    /**
     * get all character roles grouped by 'role type'
     * -> 'role types' are 'roles', 'rolesAtBase', 'rolesAtHq', 'rolesAtOther'
     * @return array<string, mixed>
     */
    protected function requestRoles() : array {
        $rolesData = [];
        $response = self::getF3()->ccpClient()->send('getCharacterRoles', $this->_id, $this->getAccessToken());
        if(!empty($response) && !isset($response['error'])){
            $rolesData = $response;
        }
        return $rolesData;
    }

    /**
     * check whether this char has accepted all "basic" api scopes
     * @return bool
     */
    public function hasBasicScopes() : bool {
        return empty(array_diff(Sso::getScopesByAuthType(), (array)$this->esiScopes));
    }

    /**
     * check whether this char has accepted all admin api scopes
     * @return bool
     */
    public function hasAdminScopes() : bool {
        return empty(array_diff(Sso::getScopesByAuthType('admin'), (array)$this->esiScopes));
    }

    /**
     * update clone data
     */
    public function updateCloneData(): void{
        if($accessToken = $this->getAccessToken()){
            $clonesData = self::getF3()->ccpClient()->send('getCharacterClones', $this->_id, $accessToken);
            if(!isset($clonesData['error'])){
                if(!empty($homeLocationData = $clonesData['home']['location'] ?? null)){
                    // clone home location data
                    $this->cloneLocationId = (int)$homeLocationData['id'];
                    $this->cloneLocationType = (string)$homeLocationData['type'];
                }
            }
        }
    }

    /**
     * @throws \Exception
     */
    public function updateRoleData(): void{
        $this->roleId = $this->getRole();
    }

    /**
     * get online status data from ESI
     * @param string $accessToken
     * @return array<string, mixed>
     */
    protected function getOnlineData(string $accessToken) : array {
        return self::getF3()->ccpClient()->send('getCharacterOnline', $this->_id, $accessToken);
    }

    /**
     * check online state from ESI
     * -> treats an unusable ESI response as "offline". Only use where that is acceptable;
     *    anything that deletes data on "offline" must use getOnlineState() instead.
     * @param string $accessToken
     * @return bool
     */
    public function isOnline(string $accessToken) : bool {
        return $this->getOnlineState($accessToken) === true;
    }

    /**
     * online state from ESI, with "could not tell" kept distinct from "offline"
     *
     * /characters/{id}/online/ is by far our flakiest endpoint (logs/esi_requests.log:
     * ~6.4k 502s, and the top frame in php_slow.log is this very call retrying past 5s).
     * The ESI client maps any failed response to an empty array, so the old code read that
     * as "character is offline" and deleted the character log — the character silently
     * vanished from the map until the next successful poll.
     *
     * @param string $accessToken
     * @return bool|null true = online, false = confirmed offline, null = ESI did not answer
     */
    public function getOnlineState(string $accessToken) : ?bool {
        $onlineData = $this->getOnlineData($accessToken);

        if(!is_array($onlineData) || !array_key_exists('online', $onlineData)){
            \Exodus4D\Pathfinder\Lib\Metrics::counter('pf_tracking_online_unknown_total');
            return null;
        }

        return $onlineData['online'] === true;
    }

    /**
     * name of the per-character mutex that guards every write to this character's log/log-history
     * -> server-wide (MariaDB named lock), so php-fpm workers and the standalone daemon share it
     * @return string
     */
    protected function getLogLockName() : string {
        return 'pf_charlog_' . $this->_id;
    }

    /**
     * DB handle used for the named lock, or null if the pool is unavailable
     * -> callers must treat null as "no mutex available" and decide for themselves
     *    whether the unguarded path is safe
     * @return mixed|null
     */
    protected function getLogLockDb(){
        try{
            if(($dbPool = self::getF3()->get('DB')) && is_object($dbPool) && method_exists($dbPool, 'getDB')){
                return $dbPool->getDB('PF');
            }
        }catch(\Throwable $e){
            return null;
        }

        return null;
    }

    /**
     * update character log (active system, ...)
     * -> API request for character log data
     *
     * Location updates are triggered concurrently by web clients (updateUserData) and the
     * standalone daemon (updateStandaloneTrackedLogs). ESI /location/ is cached (~5s) and a
     * slow concurrent updater can persist its stale response *after* a fresher one was saved.
     * That regresses the log to a previously visited system; the next poll then re-interprets
     * the regression as a new jump and wires new wormholes to the wrong source system.
     * Two guards prevent this:
     *   1. freshness gate — skip the poll if the log is fresher than the ESI cache window
     *   2. per-character DB named lock — a second updater skips instead of racing the first
     *
     * Both guards return early *without* writing anything. Callers must therefore consult
     * logUpdatePersisted() before re-broadcasting character data — see $logUpdatePersisted.
     *
     * @param array $additionalOptions (optional) request options for cURL request
     * @return CharacterModel
     * @throws \Exception
     */
    public function updateLog( array $additionalOptions = []) : self {
        $this->logUpdatePersisted = false;

        // guards only apply when an ESI poll would actually happen
        // (otherwise updateLogUnsafe() must still run its deleteLog cleanup paths)
        if(
            $this->logLocation &&
            $this->hasBasicScopes()
        ){
            // 1) freshness gate
            if(
                ($currentLog = $this->getLog()) &&
                !empty($currentLog->updated) &&
                (time() - strtotime($currentLog->updated)) < self::ESI_LOCATION_CACHE_TTL
            ){
                return $this;
            }

            // 2) per-character mutex (MySQL/MariaDB named lock, non-blocking)
            //    -> lock is server-wide, works across php-fpm workers and the standalone daemon
            $lockDb = $this->getLogLockDb();
            $lockName = $this->getLogLockName();

            if($lockDb){
                $lockRes = $lockDb->exec('SELECT GET_LOCK(:lockName, 0) AS acquired', [':lockName' => $lockName]);
                if(empty($lockRes[0]['acquired'])){
                    // another process is updating this character right now
                    // -> its data is at least as fresh as ours would be
                    \Exodus4D\Pathfinder\Lib\Metrics::counter('pf_tracking_lock_busy_total');
                    return $this;
                }

                try{
                    return $this->updateLogUnsafe($additionalOptions);
                }finally{
                    $lockDb->exec('SELECT RELEASE_LOCK(:lockName)', [':lockName' => $lockName]);
                }
            }
        }

        return $this->updateLogUnsafe($additionalOptions);
    }

    /**
     * unguarded log update. Do not call directly — use updateLog()
     * @param array $additionalOptions (optional) request options for cURL request
     * @return CharacterModel
     * @throws \Exception
     */
    protected function updateLogUnsafe(array $additionalOptions = []) : self {
        $deleteLog = false;
        $invalidResponse = false;

        //check if log update is enabled for this character
        // check if character has accepted all scopes. (This fkt is called by cron as well)
        if(
            $this->logLocation &&
            $this->hasBasicScopes()
        ){
            // Backpressure check: skip update if systemic pressure is high
            // Deterministic sampling ensures fairness (same character consistently throttled in a window)
            if(
                \Exodus4D\Pathfinder\Lib\Api\BackpressureManager::instance()->shouldThrottle($this->_id) &&
                ($characterLog = $this->getLog())
            ){
                // Even with backpressure, we allow updates if it's been a long time (e.g. 5 minutes)
                // but if it was recent (within 60s), we skip to save ESI calls and workers
                $now = new \DateTime();
                $lastUpdate = new \DateTime($characterLog->updated);
                if($now->getTimestamp() - $lastUpdate->getTimestamp() < 60){
                    // 스로틀 스킵 = 트래킹 블라인드 스팟. 이 카운터가 높으면
                    // 커넥션 끊김의 1순위 용의자다 (backpressure 점수 확인할 것)
                    \Exodus4D\Pathfinder\Lib\Metrics::counter('pf_tracking_throttled_total');
                    return $this;
                }
            }
            // Try to pull data from API
            if($accessToken = $this->getAccessToken()){
                $onlineState = $this->getOnlineState($accessToken);

                if(is_null($onlineState)){
                    // ESI could not tell us. Do NOT fall through to the offline branch:
                    // deleting the log here makes the character disappear from the map on
                    // every /online/ 502, and the next poll puts it straight back.
                    return $this;
                }

                if($onlineState){
                    // location + ship 을 병렬(sendBatch) 요청.
                    // 순차 호출은 서울→ESI 왕복(각 0.4~0.8s)이 합산돼 폴링 지연의 주범이었다.
                    // online 게이트는 유지 — 오프라인 캐릭터에 불필요한 ESI 호출(rate limit 토큰)을
                    // 쓰지 않기 위함. ship 결과는 아래 ship 블록에서 사용한다.
                    $batchResults = self::getF3()->ccpClient()->sendBatch([
                        ['getCharacterLocation', $this->_id, $accessToken],
                        ['getCharacterShip', $this->_id, $accessToken],
                    ]);
                    $locationData = (array)($batchResults[0] ?? []);
                    $prefetchedShipData = (array)($batchResults[1] ?? []);

                    if(!empty($locationData['system']['id'])){
                        // character is currently in-game

                        // get current $characterLog or get new -------------------------------------------------------
                        if(!$characterLog = $this->getLog()){
                            // create new log
                            // -> new model: rel() is a shared (Registry) instance that may still hold another character's log (cron)
                            $characterLog = self::getNew('CharacterLogModel');

                            // Double check DB (direct hit) to avoid race conditions (Unique constraint violation)
                            // if getLog() (which uses cache) has a cache miss
                            $characterLog->load(['characterId = ?', $this->_id]);

                            if($characterLog->dry()){
                                // truly no log found -> reset to clean state for new insert
                                $characterLog->reset();
                            }
                        }

                        // zombie log guard ----------------------------------------------------------------------
                        // an existing log this old means the cleanup cron missed it (e.g. cron/worker died
                        // while the character was in-game offline) -> session continuity is broken.
                        // erase it (cascades to LOG_HISTORY cleanup) and start over with a fresh log,
                        // so the stale system -> current system change is not misread as a direct jump.
                        // threshold: 2x cleanup limit, because healthy rows can legitimately age up to
                        // ~CHARACTER_LOG_INACTIVE + cron latency before deleteLogData() touches them
                        if(!$characterLog->dry() && !empty($characterLog->updated)){
                            $logAge = time() - strtotime($characterLog->updated);
                            if($logAge > 2 * self::getLogInactiveTime()){
                                $characterLog->erase();
                                $characterLog = self::getNew('CharacterLogModel');
                                $characterLog->reset();
                            }
                        }

                        // get current log data and modify on change
                        $logData = $characterLog::toArray($characterLog->getData());

                        // check system and station data for changes --------------------------------------------------

                        // IDs for "systemId", "stationId" that require more data
                        $lookupUniverseIds = [];
                        if(
                            empty($logData['system']['name']) ||
                            $logData['system']['id'] !== $locationData['system']['id']
                        ){
                            // system changed -> request "system name" for current system
                            $lookupUniverseIds[] = $locationData['system']['id'];
                        }

                        $logData = array_replace_recursive($logData, $locationData);

                        // get "more" data for systemId ---------------------------------------------------------------
                        if(!empty($lookupUniverseIds)){
                            // get "more" information for some Ids (e.g. name)
                            $universeData = self::getF3()->ccpClient()->send('getUniverseNames', $lookupUniverseIds);

                            if(!empty($universeData) && !isset($universeData['error'])){
                                // We expect max ONE system AND/OR station data, not an array of e.g. systems
                                if(!empty($universeData['system'])){
                                    $universeData['system'] = reset($universeData['system']);
                                }

                                $logData = array_replace_recursive($logData, $universeData);
                            }else{
                                // this is important! universe data is a MUST HAVE!
                                $deleteLog = true;
                            }
                        }

                        // check station data for changes -------------------------------------------------------------
                        if(!$deleteLog){
                            // IDs for "stationId" that require more data
                            $lookupStationId = 0;
                            if(!empty($locationData['station']['id'])){
                                if(
                                    empty($logData['station']['name']) ||
                                    $logData['station']['id']  !== $locationData['station']['id']
                                ){
                                    // station changed -> request station data
                                    $lookupStationId = $locationData['station']['id'];
                                }
                            }else{
                                unset($logData['station']);
                            }

                            // get "more" data for stationId
                            if($lookupStationId > 0){
                                /**
                                 * @var Universe\StationModel $stationModel
                                 */
                                $stationModel = Universe\AbstractUniverseModel::getNew('StationModel');
                                $stationModel->loadById($lookupStationId, $accessToken, $additionalOptions);
                                if($stationModel->valid()){
                                    $stationData['station'] = $stationModel::toArray($stationModel->getData());
                                    $logData = array_replace_recursive($logData, $stationData);
                                }else{
                                    unset($logData['station']);
                                }
                            }
                        }

                        // check structure data for changes -----------------------------------------------------------
                        if(!$deleteLog){
                            // IDs for "structureId" that require more data
                            $lookupStructureId = 0;
                            if(!empty($locationData['structure']['id'])){
                                if(
                                    empty($logData['structure']['name']) ||
                                    $logData['structure']['id']  !== $locationData['structure']['id']
                                ){
                                    // structure changed -> request structure data
                                    $lookupStructureId = $locationData['structure']['id'];
                                }
                            }else{
                                unset($logData['structure']);
                            }

                            // get "more" data for structureId
                            if($lookupStructureId > 0){
                                /**
                                 * @var Universe\StructureModel $structureModel
                                 */
                                $structureModel = Universe\AbstractUniverseModel::getNew('StructureModel');
                                $structureModel->loadById($lookupStructureId, $accessToken, $additionalOptions);
                                if($structureModel->valid()){
                                    $structureData['structure'] = $structureModel::toArray($structureModel->getData());
                                    $logData = array_replace_recursive($logData, $structureData);
                                }else{
                                    unset($logData['structure']);
                                }
                            }
                        }

                        // check ship data for changes ----------------------------------------------------------------
                        if(!$deleteLog){
                            // location 과 함께 병렬로 미리 받아둔 응답 사용 (위 sendBatch 참고)
                            $shipData = $prefetchedShipData;

                            // IDs for "shipTypeId" that require more data
                            $lookupShipTypeId = 0;
                            if(!empty($shipData['ship']['typeId'])){
                                if(
                                    empty($logData['ship']['typeName']) ||
                                    $logData['ship']['typeId'] !== $shipData['ship']['typeId']
                                ){
                                    // ship changed -> request "station name" for current station
                                    $lookupShipTypeId = $shipData['ship']['typeId'];
                                }

                                // "shipName"/"shipId" could have changed...
                                $logData = array_replace_recursive($logData, $shipData);
                            }else{
                                // ship data should never be empty -> keep current one
                                //unset($logData['ship']);
                                $invalidResponse = 'ship';
                            }

                            // get "more" data for shipTypeId
                            if($lookupShipTypeId > 0){
                                /**
                                 * @var Universe\TypeModel $typeModel
                                 */
                                $typeModel = Universe\AbstractUniverseModel::getNew('TypeModel');
                                $typeModel->loadById($lookupShipTypeId, '', $additionalOptions);
                                if(!$typeModel->dry()){
                                    $shipData['ship'] = (array)$typeModel->getShipData();
                                    $logData = array_replace_recursive($logData, $shipData);
                                }else{
                                    // this is important! ship data is a MUST HAVE!
                                    $deleteLog = true;
                                }
                            }
                        }

                        if(!$deleteLog){
                            // mark log as "updated" even if no changes were made
                            if(($additionalOptions['markUpdated'] ?? false) === true){
                                $characterLog->touch('updated');
                            }

                            $characterLog->setData($logData);
                            $characterLog->characterId = $this->_id;
                            $characterLog->save();

                            $this->characterLog = $characterLog;
                            $this->logUpdatePersisted = true;

                            // belt and braces: the save hook only invalidates when it can see
                            // the write, and this process is about to broadcast. Never let a
                            // caller read a payload older than the row it just wrote.
                            $this->clearLogCacheData();
                        }
                    }else{
                        // systemId should always exists
                        $invalidResponse = 'location';
                    }
                }else{
                    // user is in-game offline
                    $deleteLog = true;
                }
            }else{
                // Access token request failed. getAccessToken() returns false both for a dead
                // refresh token *and* for a transient login.eveonline.com 5xx/timeout, and we
                // cannot tell them apart here. Deleting on the transient case is the same
                // map-vanish bug getOnlineState() fixes one branch up, so give the character a
                // grace period: only drop the log once it is stale enough that the cleanup cron
                // would have taken it anyway.
                $currentLog = $this->getLog();
                $logAge = ($currentLog && !empty($currentLog->updated)) ? (time() - strtotime($currentLog->updated)) : PHP_INT_MAX;

                if($logAge > self::getLogInactiveTime()){
                    $deleteLog = true;
                }else{
                    \Exodus4D\Pathfinder\Lib\Metrics::counter('pf_tracking_token_unavailable_total');
                }
            }
        }else{
            // character deactivated location logging
            $deleteLog = true;
        }

        if($invalidResponse !== false){
            // ESI answered, but with a body we cannot use (e.g. /ship/ 404, /location/ without a
            // system). We deliberately keep the previous log instead of guessing — this counter
            // exists so the rate is visible; it used to be assigned and never read.
            \Exodus4D\Pathfinder\Lib\Metrics::counter('pf_esi_invalid_response_total', ['field' => $invalidResponse]);
        }

        if($deleteLog){
            // only counts as "persisted" if there really was a log to erase — otherwise this
            // is a no-op and callers must not treat it as a change worth broadcasting
            if($this->deleteLog()){
                $this->logUpdatePersisted = true;
                $this->clearLogCacheData();
            }
        }

        return $this;
    }

    /**
     * get 'character log' history data. Filter all data that does not represent a 'jump' (systemId change)
     * -> e.g. If just 'shipTypeId' has changed, this entry is filtered
     * @param int $systemIdPrev
     * @return array<string, mixed>
     */
    protected function getLogHistoryJumps(int $systemIdPrev =  0) : array {
        return $this->filterLogsHistory(function(array $historyEntry) use (&$systemIdPrev) : bool {
            $addEntry = false;
            if(
                !empty($historySystemId = (int)$historyEntry['log']['system']['id']) &&
                $historySystemId !== $systemIdPrev
            ){
                $addEntry = true;
                $systemIdPrev = $historySystemId;
            }

            return $addEntry;
        });
    }

    /**
     * filter 'character log' history data by $callback
     * -> reindex array keys! Otherwise json_encode() on result would return object!
     * @param \Closure $callback
     * @return array<string, mixed>
     */
    protected function filterLogsHistory(\Closure $callback) : array {
        return array_values(array_filter($this->getLogsHistory() , $callback));
    }

    /**
     * @return array<string, mixed>
     */
    public function getLogsHistory() : array {
        if(!is_array($logHistoryData = $this->getCacheData(self::DATA_CACHE_KEY_LOG_HISTORY))){
            $logHistoryData = [];
        }
        return $logHistoryData;
    }

    /**
     * seconds after which a 'character log' counts as inactive
     * -> same threshold the cleanup cron (Cron\CharacterUpdate) uses for deleting logs
     * @return int
     */
    public static function getLogInactiveTime() : int {
        $inactiveTime = (int)self::getF3()->get('PATHFINDER.CACHE.CHARACTER_LOG_INACTIVE');
        return ($inactiveTime > 0) ? $inactiveTime : self::CHARACTER_LOG_INACTIVE;
    }

    /**
     * add new 'character log' history entry
     * @param CharacterLogModel $characterLog
     * @param string $action
     */
    public function updateLogsHistory(CharacterLogModel $characterLog, string $action = 'update') : void {
        if(
            $this->valid() &&
            $this->_id === $characterLog->get('characterId', true)
        ){
            $task = 'add';
            $mapIds = [];
            $gap = null;
            $historyLog = $characterLog::toArray($characterLog->getData());
            /** @var object{updated:mixed} $characterLog */
            $stamp = strtotime($characterLog->updated);

            if($logHistoryData = $this->getLogsHistory()){
                // skip logging if no relevant fields changed
                [$historyEntryPrev] = $logHistoryData;
                if($historyLogPrev = $historyEntryPrev['log']){
                    if(
                        ($historyLog['system']['id'] ?? null)        === ($historyLogPrev['system']['id'] ?? null) &&
                        ($historyLog['ship']['typeId'] ?? null)     === ($historyLogPrev['ship']['typeId'] ?? null) &&
                        ($historyLog['station']['id'] ?? null)      === ($historyLogPrev['station']['id'] ?? null) &&
                        ($historyLog['structure']['id'] ?? null)    === ($historyLogPrev['structure']['id'] ?? null)
                    ){
                        // no changes in 'relevant' fields -> just update timestamp
                        $task = 'update';
                        $mapIds = (array)$historyEntryPrev['mapIds'];
                        // keep 'gap' of the original state change ('stamp' refresh must not reset it)
                        $gap = isset($historyEntryPrev['gap']) ? $historyEntryPrev['gap'] : null;
                    }else{
                        // seconds of "polling blind spot" between the previous log state and this one.
                        // a large gap means the character was NOT tracked in between (e.g. cleanup/poll
                        // cron died, ESI outage) -> a systemId change across it is untrusted as a "jump"
                        $gap = $stamp - (int)$historyEntryPrev['stamp'];
                    }
                }
            }

            $historyEntry = [
                'stamp'     => $stamp,
                'action'    => $action,
                'mapIds'    => $mapIds,
                'gap'       => $gap,
                'log'       => $historyLog
            ];

            if($task == 'update'){
                $logHistoryData[0] = $historyEntry;
            }else{
                array_unshift($logHistoryData, $historyEntry);

                // limit max history data
                array_splice($logHistoryData, self::MAX_LOG_HISTORY_DATA);
            }

            $this->updateCacheData($logHistoryData, self::DATA_CACHE_KEY_LOG_HISTORY, self::TTL_LOG_HISTORY);
        }
    }

    /**
     * try to update existing 'character log' history entry (replace data)
     * -> matched by 'stamp' timestamp
     * @param  $historyEntry
     * @return bool
     */
    protected function updateLogHistoryEntry(array $historyEntry, int $seenNewestStamp = 0) : bool {
        $updated = false;

        if(!$this->valid()){
            return false;
        }

        // 이 함수는 LOG_HISTORY 전체 배열을 read-modify-write 한다(updateCacheData 는 CAS 없는 set).
        // 같은 키를 updateLogsHistory()도 쓰는데 그쪽은 updateLog()의 per-character 락 안에서 돈다.
        // 예전에는 이 함수만 락 밖이라 다음 순서로 점프가 통째로 사라졌다:
        //   1) 여기서 history [A(미표시)] 를 읽음
        //   2) 그 사이 다른 워커/데몬이 점프를 감지해 [B, A] 로 씀
        //   3) 여기서 자기 사본 [A(표시됨)] 를 덮어씀 → 새 엔트리 B 소멸 + A 는 소비 표시
        // B 가 다음 폴링에 다시 추가돼도 A 가 이미 표시돼 있어 getLogPrevSystem()이
        // 'checked_other_map'으로 빠지고, 그 점프는 영구히 그려지지 않는다.
        // (실측: updateUserData 요청의 6.4%가 같은 클라이언트의 직전 요청과 시간상 겹친다)
        $lockDb = $this->getLogLockDb();
        $lockName = $this->getLogLockName();
        $locked = false;

        if($lockDb){
            $lockRes = $lockDb->exec('SELECT GET_LOCK(:lockName, 0) AS acquired', [':lockName' => $lockName]);
            $locked = !empty($lockRes[0]['acquired']);

            if(!$locked){
                // 락을 못 잡았다 = 다른 쪽이 지금 이 캐릭터의 히스토리를 쓰고 있다.
                // 여기서 강행하면 그쪽이 방금 추가한 점프 엔트리를 지운다. 표시를 포기한다.
                // 표시가 밀리면 다음 폴링이 같은 점프를 다시 감지할 뿐이고(connection_exists 로 흡수),
                // 반대로 유실은 자가 회복 경로가 없다. 비대칭이므로 포기하는 쪽이 안전하다.
                //
                // 블로킹 대기를 쓰지 않는 이유: 이 락의 다른 보유자인 updateLog()는
                // ESI 왕복(~1s) 내내 락을 쥔다. 여기서 기다리면 워커가 그만큼 묶인다.
                \Exodus4D\Pathfinder\Lib\Metrics::counter('pf_tracking_history_race_total', ['result' => 'lock_busy']);

                return false;
            }
        }

        try{
            // 반드시 락 안에서 "다시" 읽는다. 호출자(getLogPrevSystem)가 들고 있는 사본은
            // 이미 낡았을 수 있고, 그 사본을 그대로 쓰는 것이 위 3)번 유실의 정체였다.
            if($logHistoryData = $this->getLogsHistory()){
                // 호출자가 읽은 시점 이후 히스토리가 바뀌었는지 = 예전 코드가 덮어썼을 창(window).
                // 이 카운터가 0 이 아니면 위 시나리오가 실제로 일어나고 있었다는 뜻이다.
                if(
                    $seenNewestStamp &&
                    (int)($logHistoryData[0]['stamp'] ?? 0) !== $seenNewestStamp
                ){
                    \Exodus4D\Pathfinder\Lib\Metrics::counter('pf_tracking_history_race_total', ['result' => 'raced']);
                }

                $map = function(array $entry) use ($historyEntry, &$updated) : array {
                    if($entry['stamp'] === $historyEntry['stamp']){
                        $updated = true;
                        $entry = $historyEntry;
                    }
                    return $entry;
                };

                $logHistoryData = array_map($map, $logHistoryData);

                if($updated){
                    $this->updateCacheData($logHistoryData, self::DATA_CACHE_KEY_LOG_HISTORY, self::TTL_LOG_HISTORY);
                }else{
                    // 표시하려던 엔트리가 재읽기 결과에 없다 = 히스토리가 교체/정리됨
                    \Exodus4D\Pathfinder\Lib\Metrics::counter('pf_tracking_history_race_total', ['result' => 'entry_gone']);
                }
            }
        }finally{
            if($locked){
                $lockDb->exec('SELECT RELEASE_LOCK(:lockName)', [':lockName' => $lockName]);
            }
        }

        return $updated;
    }

    /**
     * broadcast characterData
     */
    public function broadcastCharacterUpdate(): void{
        $characterData = $this->getData(true);

        self::getF3()->webSocket()->write('characterUpdate', $characterData);
    }

    /**
     * update character data from CCPs ESI API
     * @return array<int, string> (some status messages)
     * @throws \Exception
     */
    public function updateFromESI() : array {
        $status = [];

        if( $accessToken = $this->getAccessToken() ){
            // et basic character data
            // -> this is required for "ownerHash" hash check (e.g. character was sold,..)
            // -> the "id" check is just for security and should NEVER fail!
            $ssoController = new Sso();
            if(
                !empty( $verificationCharacterData = $ssoController->verifyCharacterData($accessToken) ) &&
                $verificationCharacterData->characterId === $this->_id
            ){
                // get character data from API
                $characterData = $ssoController->getCharacterData($this->_id);
                if( !empty($characterData->character) ){
                    $characterData->character['ownerHash'] = $verificationCharacterData->owner;
                    $characterData->character['esiScopes'] = $verificationCharacterData->scp;

                    $this->copyfrom($characterData->character, ['ownerHash', 'esiScopes', 'securityStatus']);
                    $this->save();
                }
            }else{
                $status[] = sprintf(Sso::ERROR_VERIFY_CHARACTER, $this->name);
            }
        }else{
            $status[] = sprintf(Sso::ERROR_ACCESS_TOKEN, $this->name);
        }

        return $status;
    }

    /**
     * Refresh corporation and alliance affiliation from ESI.
     * Skips if affiliationUpdated is less than 1 hour old.
     * Does not block login on ESI failure — returns false but lets caller proceed.
     * @return bool
     */
    public function updateAffiliation() : bool {
        if($this->affiliationUpdated){
            $timezone = self::getF3()->get('getTimeZone')();
            try{
                $lastUpdate = new \DateTime($this->affiliationUpdated, $timezone);
                $now = new \DateTime('now', $timezone);
                if(($now->getTimestamp() - $lastUpdate->getTimestamp()) < 3600){
                    return true;
                }
            }catch(\Exception){
                // fall through and refresh
            }
        }

        $affiliationData = self::getF3()->ccpClient()->send('getCharactersAffiliation', [$this->_id]);

        if(empty($affiliationData) || count($affiliationData) !== 1){
            Sso::getSSOLogger()->write(sprintf('updateAffiliation failed for character %d: empty or unexpected ESI response', $this->_id));
            return false;
        }

        $newCorpId = (int)($affiliationData[0]['corporation']['id'] ?? 0);
        $newAllianceId = (int)($affiliationData[0]['alliance']['id'] ?? 0);

        if(!$newCorpId){
            Sso::getSSOLogger()->write(sprintf('updateAffiliation failed for character %d: missing corporation_id in ESI response', $this->_id));
            return false;
        }

        /** @var CorporationModel $corporation */
        $corporation = self::getNew('CorporationModel');
        $corporation->getById($newCorpId, 0);
        if(!$corporation->valid()){
            Sso::getSSOLogger()->write(sprintf('updateAffiliation failed for character %d: could not load corporation %d', $this->_id, $newCorpId));
            return false;
        }

        $alliance = null;
        if($newAllianceId){
            /** @var AllianceModel $allianceModel */
            $allianceModel = self::getNew('AllianceModel');
            $allianceModel->getById($newAllianceId, 0);
            if($allianceModel->valid()){
                $alliance = $allianceModel;
            }
        }

        $timezone = self::getF3()->get('getTimeZone')();
        $this->corporationId = $corporation;
        $this->allianceId = $alliance;
        $this->affiliationUpdated = (new \DateTime('now', $timezone))->format('Y-m-d H:i:s');

        if(!$this->save()){
            Sso::getSSOLogger()->write(sprintf('updateAffiliation failed for character %d: save() returned false', $this->_id));
            return false;
        }

        return true;
    }

    /**
     * get a unique cookie name for this character
     * -> cookie name does not have to be "secure"
     * -> but is should be unique
     * @return string
     */
    public function getCookieName() : string {
        return md5($this->name);
    }

    /**
     * get the character log entry for this character
     * @return CharacterLogModel|null
     */
    public function getLog() : ?CharacterLogModel {
        return ($this->hasLog() && !$this->characterLog->dry()) ? $this->characterLog : null;
    }

    /**
     * get the first matched (most recent) log entry before $systemId.
     * -> The returned log entry *might* be previous system for this character
     * @param int $mapId
     * @param int $systemId
     * @return CharacterLogModel|null
     */
    public function getLogPrevSystem(int $mapId, int $systemId) : ?CharacterLogModel {
        $characterLog = null;

        if($mapId && $systemId){
            $skipRest = false;
            $checkedByOtherMap = false;
            $gapBlocked = false;
            // 필터가 처음 보는 엔트리가 곧 이 시점의 히스토리 최신값이다.
            // updateLogHistoryEntry()가 락 안에서 재읽기한 값과 비교해 경합을 계측한다.
            $seenNewestStamp = 0;
            $logHistoryData = $this->filterLogsHistory(function(array $historyEntry) use ($mapId, $systemId, &$skipRest, &$checkedByOtherMap, &$gapBlocked, &$seenNewestStamp) : bool {
                $addEntry = false;

                if(!$seenNewestStamp){
                    $seenNewestStamp = (int)$historyEntry['stamp'];
                }
                //if(in_array($mapId, (array)$historyEntry['mapIds'], true)){   // $historyEntry is checked by EACH map -> would auto add system on map switch! #827
                if(!empty((array)$historyEntry['mapIds'])){                     // if $historyEntry was already checked by ANY other map -> no further checks
                    $skipRest = true;
                    $checkedByOtherMap = true;
                }

                if(
                    !$skipRest &&
                    (int)$historyEntry['log']['system']['id'] === $systemId &&
                    isset($historyEntry['gap']) &&
                    (int)$historyEntry['gap'] > self::getLogInactiveTime()
                ){
                    // the state change INTO the current system crossed a polling blind spot larger
                    // than the log cleanup threshold (e.g. cleanup cron died and a stale log survived
                    // a session break). Whatever comes before it can not be trusted as jump source
                    // -> better miss one connection than draw a wrong one
                    $skipRest = true;
                    $gapBlocked = true;
                }

                if(
                    !$skipRest &&
                    !empty($historySystemId = (int)$historyEntry['log']['system']['id']) &&
                    $historySystemId !== $systemId
                ){
                    $addEntry = true;
                    $skipRest = true;
                }

                return $addEntry;
            });

            if(
                !empty($historyEntry = reset($logHistoryData)) &&
                is_array($historyEntry['mapIds'])
            ){
                /**
                 * @var CharacterLogModel $characterLog
                 */
                $characterLog = self::getNew('CharacterLogModel');
                $characterLog->setData($historyEntry['log']);

                // mark $historyEntry data as "checked" for $mapId
                array_push($historyEntry['mapIds'], $mapId);

                $this->updateLogHistoryEntry($historyEntry, $seenNewestStamp);
            }

            // 커넥션 소스 판정 관측 — 'gap_blocked'가 높으면 폴링 블라인드 스팟이
            // 커넥션 끊김으로 이어지고 있다는 뜻 (원인: 스로틀/ESI실패/탭 백그라운드)
            if($characterLog){
                $result = 'found';
            }elseif($gapBlocked){
                $result = 'gap_blocked';
            }elseif($checkedByOtherMap){
                $result = 'checked_other_map';
            }else{
                $result = 'none';
            }
            \Exodus4D\Pathfinder\Lib\Metrics::counter('pf_tracking_prev_system_total', ['result' => $result]);
        }

        return $characterLog;
    }

    /**
     * get mapModel by id and check if user has access
     * @param $mapId
     * @return MapModel|null
     * @throws \Exception
     */
    public function getMap(int $mapId) : ?MapModel {
        /**
         * @var MapModel $map
         */
        $map = self::getNew('MapModel');
        $map->getById($mapId);

        return $map->hasAccess($this) ? $map : null;
    }

    /**
     * get all accessible map models for this character
     * @return MapModel[]
     */
    public function getMaps() : array {
        if(Config::getPathfinderData('login.session_sharing') === 1){
            $maps = $this->getSessionCharacterMaps();
        }else{
            $maps = [];

            if($alliance = $this->getAlliance()){
                $maps = array_merge($maps, $alliance->getMaps());
            }

            if($corporation = $this->getCorporation()){
                $maps = array_merge($maps,  $corporation->getMaps());
            }

            $maps = array_merge($maps, $this->getPrivateMaps());
        }

        return $maps;
    }

    /**
     * get active private maps of this character, limited to 'max_count'
     * @return MapModel[]
     */
    public function getPrivateMaps() : array {
        $maps = [];

        if(is_object($this->characterMaps)){
            foreach($this->characterMaps as $characterMap){
                if(count($maps) >= Config::getMapsDefaultConfig('private')['max_count']){
                    break;
                }
                if($characterMap->mapId->isActive()){
                    $maps[] = $characterMap->mapId;
                }
            }
        }

        // 로그인한 모든 캐릭터에게 기본 맵(ID: 3)에 자동 접근 권한 부여
        /** @var MapModel $defaultMap */
        $defaultMap = self::getNew('MapModel');
        $defaultMap->getById(3);
        if($defaultMap->valid() && $defaultMap->isActive()){
            // 중복 추가 방지
            $alreadyHasDefault = false;
            foreach($maps as $m){
                if($m->_id === $defaultMap->_id){
                    $alreadyHasDefault = true;
                    break;
                }
            }
            if(!$alreadyHasDefault){
                $maps[] = $defaultMap;
            }
        }

        return $maps;
    }

    /**
     * get number of maps of a map type this character can still create,
     * before the owner (character, corporation, alliance) reaches 'max_count'
     * -> counts maps the same way getMaps() lists them
     * @param string $mapTypeName 'private', 'corporation' or 'alliance'
     * @return int
     */
    public function getFreeMapSlots(string $mapTypeName) : int {
        switch($mapTypeName){
            case 'private':
                $maps = $this->getPrivateMaps();
                break;
            case 'corporation':
                $maps = ($corporation = $this->getCorporation()) ? $corporation->getMaps() : [];
                break;
            case 'alliance':
                $maps = ($alliance = $this->getAlliance()) ? $alliance->getMaps() : [];
                break;
            default:
                return 0;
        }

        return max(0, (int)Config::getMapsDefaultConfig($mapTypeName)['max_count'] - count($maps));
    }

    /** 
     * get all accessible map models for all characters in session
     * using mapIds and characters index arrays to track what has already been processed
     * @return MapModel[]
     */
    public function getSessionCharacterMaps() : array {
        $maps = ["maps" => [], "mapIds" => []];
        
        // get all characters in session and iterate over them
        /**
         * @var CharacterModel $character
         */
        $sessionCharacters = (array)$this->getF3()->get(User::SESSION_KEY_CHARACTERS);
        foreach(static::getAll(array_column($sessionCharacters, 'ID')) as $character){
            if($alliance = $character->getAlliance()){
                foreach($alliance->getMaps() as $map){
                    if(!in_array($map->_id, $maps["mapIds"])){
                        array_push($maps["maps"], $map);
                        array_push($maps["mapIds"], $map->id);
                    }
                }
            }

            if($corporation = $character->getCorporation()){
                foreach($corporation->getMaps() as $map){
                    if(!in_array($map->_id, $maps["mapIds"])){
                        array_push($maps["maps"], $map);
                        array_push($maps["mapIds"], $map->id);
                    }
                }
            }

            foreach($character->getPrivateMaps() as $map){
                array_push($maps["maps"], $map);
            }
        }

        return $maps["maps"];
    }

    /**
     * delete current location
     */
    protected function deleteLog() : bool {
        if($characterLog = $this->getLog()){
            $characterLog->erase();
            return true;
        }

        return false;
    }

    /**
     * delete authentications data
     */
    protected function deleteAuthentications(): void {
        if(is_object($this->characterAuthentications)){
            foreach($this->characterAuthentications as $characterAuthentication){
                /**
                 * @var CharacterAuthenticationModel $characterAuthentication
                 */
                $characterAuthentication->erase();
            }
        }
    }
    /**
     * character logout
     * @param bool $deleteLog
     * @param bool $deleteSession
     * @param bool $deleteCookie
     */
    public function logout(bool $deleteSession = true, bool $deleteLog = true, bool $deleteCookie = false): void{
        // delete current session data --------------------------------------------------------------------------------
        if($deleteSession){
            $sessionCharacterData = (array)$this->getF3()->get(User::SESSION_KEY_CHARACTERS);
            $sessionCharacterData = array_filter($sessionCharacterData, fn($data) => $data['ID'] != $this->_id);

            if(empty($sessionCharacterData)){
                // no active characters logged in -> destroy session entirely
                // (session_unset + session_destroy + clear PHPSESSID cookie)
                $this->getF3()->clear('SESSION');
            }else{
                // update remaining active characters
                $this->getF3()->set(User::SESSION_KEY_CHARACTERS, $sessionCharacterData);
            }
        }

        // delete current location data -------------------------------------------------------------------------------
        if($deleteLog){
            $this->deleteLog();
        }

        // delete auth cookie data ------------------------------------------------------------------------------------
        if($deleteCookie){
            $this->deleteAuthentications();
        }
    }

    /**
     * @see parent
     */
    public function filterRel() : void {
        $this->filter('userCharacter', self::getFilter('active', true));
        $this->filter('corporationId', self::getFilter('active', true));
        $this->filter('allianceId', self::getFilter('active', true));
        $this->filter('characterMaps', self::getFilter('active', true), ['order' => 'created']);
    }

    /**
     * merges two multidimensional characterSession arrays by checking characterID
     * @param  $characterDataBase
     * @return array<string, mixed>
     */
    public static function mergeSessionCharacterData( array $characterDataBase = []) : array {
        $addData = [];
        // get current session characters to be merged with
        $characterData = (array)self::getF3()->get(User::SESSION_KEY_CHARACTERS);

        foreach($characterDataBase as $i => $baseData){
            foreach($characterData as $data){
                if((int)$baseData['ID'] === (int)$data['ID']){
                    // overwrite static data -> should NEVER change on merge!
                    $characterDataBase[$i]['NAME'] = $data['NAME'];
                    $characterDataBase[$i]['TIME'] = $data['TIME'];
                }else{
                    $addData[] = $data;
                }
            }
        }

        return array_merge($characterDataBase, $addData);
    }

    /**
     * get all characters
     * @param  $characterIds
     * @return \DB\CortexCollection
     */
    public static function getAll( array $characterIds = []){
        $query = [
            'active = :active AND id IN :characterIds',
            ':active' => 1,
            ':characterIds' => $characterIds
        ];

        return (new self())->find($query);
    }

    /**
     * get individual character map rights
     * mirrors CorporationModel::getRights() pattern
     * @param array|null $names   right names filter (e.g. ['map_delete']). null = all RIGHTS
     * @param array      $options ['addInactive' => bool]
     * @return CharacterRightModel[]
     * @throws \Exception
     */
    public function getRights($names = null, $options = []) : array {
        $characterRights = [];

        if(is_null($names)){
            $names = CorporationModel::RIGHTS;
        }

        /** @var RightModel $right */
        $right = self::getNew('RightModel');
        if($rights = $right->find(['active = ? AND name IN (?)', 1, $names])){
            // filter stored rights by active status unless addInactive requested
            if(empty($options['addInactive'])){
                $this->filter('characterRights', ['active = ?', 1]);
            }

            foreach($rights as $tempRight){
                $characterRight = false;
                if($this->characterRights){
                    foreach($this->characterRights as $tempCharacterRight){
                        if((int)$tempCharacterRight->get('rightId', true) === (int)$tempRight->_id){
                            $characterRight = $tempCharacterRight;
                            break;
                        }
                    }
                }

                if(!$characterRight){
                    /** @var CharacterRightModel $characterRight */
                    $characterRight = self::getNew('CharacterRightModel');
                    // Cortex ORM이 INSERT 시 FK를 올바르게 직렬화하도록 객체 대신 raw int 할당
                    $characterRight->characterId = (int)$this->_id;
                    $characterRight->rightId     = (int)$tempRight->_id;
                    $characterRight->active       = 0;
                }

                $characterRights[] = $characterRight;
            }
        }

        return $characterRights;
    }
}