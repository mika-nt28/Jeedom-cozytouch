<?php
require_once dirname(__FILE__) . '/../../../../core/php/core.inc.php';

class cozytouch extends eqLogic {

    // Exécution automatique toutes les 15 minutes
    public static function cron15() {
        log::add('cozytouch', 'debug', '=== Début exécution cron15 ===');
        self::syncDevices();
    }

    // 1. Authentification OAuth Atlantic (commune à Magellan et Overkiz)
    public static function getAccessToken() {
        $cachedToken = cache::byKey('cozytouch::access_token')->getValue('');
        if (!empty($cachedToken)) {
            log::add('cozytouch', 'debug', '[Auth] Token OAuth récupéré depuis le cache.');
            return $cachedToken;
        }

        $username = trim(config::byKey('username', 'cozytouch'));
        $password = config::byKey('password', 'cozytouch');

        if (empty($username) || empty($password)) {
            log::add('cozytouch', 'error', '[Auth] Identifiants Cozytouch non configurés dans la configuration du plugin.');
            return false;
        }

        $cleanUser = str_replace('GA-PRIVATEPERSON/', '', $username);
        $userFormats = [
            'GA-PRIVATEPERSON/' . $cleanUser,
            $cleanUser
        ];

        $authUrl = 'https://apis.groupe-atlantic.com/token';

        foreach ($userFormats as $index => $formattedUser) {
            log::add('cozytouch', 'debug', '[Auth] Tentative #' . ($index + 1) . ' vers ' . $authUrl . ' avec format : ' . $formattedUser);

            $ch = curl_init($authUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_TIMEOUT, 15);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
                'grant_type' => 'password',
                'username'   => $formattedUser,
                'password'   => $password
            ]));
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Authorization: Basic Q3RfMUpWeVRtSUxYOEllZkE3YVVOQmpGblpVYToyRWNORHpfZHkzNDJVSnFvMlo3cFNKTnZVdjBh',
                'Content-Type: application/x-www-form-urlencoded'
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErrNo = curl_errno($ch);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($curlErrNo !== 0) {
                log::add('cozytouch', 'error', '[Auth] Erreur réseau cURL (#' . $curlErrNo . ') : ' . $curlError);
                continue;
            }

            log::add('cozytouch', 'debug', '[Auth] Réponse HTTP ' . $httpCode . ' : ' . substr($response, 0, 300));

            $data = json_decode($response, true);
            if ($httpCode === 200 && isset($data['access_token'])) {
                $ttl = isset($data['expires_in']) ? max(60, (int)$data['expires_in'] - 120) : 3000;
                cache::set('cozytouch::access_token', $data['access_token'], $ttl);
                log::add('cozytouch', 'info', '[Auth] Authentification Atlantic réussie (expire dans ' . $ttl . 's).');
                return $data['access_token'];
            }
        }

        log::add('cozytouch', 'error', '[Auth] Échec définitif de l\'authentification Atlantic.');
        return false;
    }

    // 2. Appel API Magellan
    public static function callMagellan($endpoint, $method = 'GET', $payload = null, $retry = true) {
        $token = self::getAccessToken();
        if (!$token) {
            return false;
        }

        $url = 'https://apis.groupe-atlantic.com' . $endpoint;
        log::add('cozytouch', 'debug', '[Magellan] Requête ' . $method . ' -> ' . $url);

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);

        $headers = [
            'Authorization: Bearer ' . $token,
            'Accept: application/json'
        ];

        if ($method === 'POST' || $method === 'PUT') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            $headers[] = 'Content-Type: application/json';
            if ($payload !== null) {
                $jsonPayload = json_encode($payload);
                log::add('cozytouch', 'debug', '[Magellan] Payload envoyé : ' . $jsonPayload);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonPayload);
            }
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            log::add('cozytouch', 'error', '[Magellan] Erreur cURL sur ' . $endpoint . ' : ' . $curlError);
            return false;
        }

        log::add('cozytouch', 'debug', '[Magellan] HTTP ' . $httpCode . ' sur ' . $endpoint . ' -> ' . substr($response, 0, 500));

        if ($httpCode === 401 && $retry) {
            cache::delete('cozytouch::access_token');
            log::add('cozytouch', 'warning', '[Magellan] Token expiré (HTTP 401), renouvellement...');
            return self::callMagellan($endpoint, $method, $payload, false);
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            log::add('cozytouch', 'warning', '[Magellan] Rejet API HTTP ' . $httpCode . ' sur ' . $endpoint . ' : ' . $response);
            return false;
        }

        return ($response === '' || $response === null) ? true : json_decode($response, true);
    }

    // 3. Authentification Overkiz via JWT Atlantic
    public static function getOverkizSession() {
        $cachedCookie = cache::byKey('cozytouch::overkiz_cookie')->getValue('');
        if (!empty($cachedCookie)) {
            log::add('cozytouch', 'debug', '[Overkiz] Cookie JSESSIONID récupéré depuis le cache.');
            return $cachedCookie;
        }

        log::add('cozytouch', 'debug', '[Overkiz] Demande du jeton JWT à Magellan...');
        $jwtData = self::callMagellan('/magellan/accounts/jwt');
        $jwt = is_array($jwtData) ? ($jwtData['jwt'] ?? ($jwtData['token'] ?? '')) : trim((string)$jwtData, '"');

        if (empty($jwt)) {
            log::add('cozytouch', 'warning', '[Overkiz] Impossible d\'obtenir un JWT valide. Réponse brute : ' . json_encode($jwtData));
            return false;
        }

        log::add('cozytouch', 'debug', '[Overkiz] JWT obtenu (' . strlen($jwt) . ' caractères), connexion à Overkiz...');

        $loginUrl = 'https://overkiz.com';
        $ch = curl_init($loginUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query(['jwt' => $jwt]));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded']);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            log::add('cozytouch', 'error', '[Overkiz] Erreur cURL lors du login : ' . $curlError);
            return false;
        }

        if ($httpCode === 200 && preg_match('/Set-Cookie:\s*(JSESSIONID=[^;]+)/i', $response, $matches)) {
            $cookie = $matches[1];
            cache::set('cozytouch::overkiz_cookie', $cookie, 1800);
            log::add('cozytouch', 'info', '[Overkiz] Session ouverte avec succès.');
            return $cookie;
        }

        log::add('cozytouch', 'warning', '[Overkiz] Échec login Overkiz (HTTP ' . $httpCode . ') : ' . substr($response, 0, 400));
        return false;
    }

    // 4. Appel API Overkiz
    public static function callOverkiz($endpoint, $method = 'GET', $payload = null, $retry = true) {
        $cookie = self::getOverkizSession();
        if (!$cookie) {
            return false;
        }

        $url = 'https://overkiz.com' . $endpoint;
        log::add('cozytouch', 'debug', '[Overkiz] Requête ' . $method . ' -> ' . $url);

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);

        $headers = [
            'Cookie: ' . $cookie,
            'Accept: application/json'
        ];

        if ($method === 'POST' || $method === 'PUT') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            $headers[] = 'Content-Type: application/json';
            if ($payload !== null) {
                $jsonPayload = json_encode($payload);
                log::add('cozytouch', 'debug', '[Overkiz] Payload envoyé : ' . $jsonPayload);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonPayload);
            }
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            log::add('cozytouch', 'error', '[Overkiz] Erreur cURL sur ' . $endpoint . ' : ' . $curlError);
            return false;
        }

        log::add('cozytouch', 'debug', '[Overkiz] HTTP ' . $httpCode . ' sur ' . $endpoint . ' -> ' . substr($response, 0, 500));

        if ($httpCode === 401 && $retry) {
            cache::delete('cozytouch::overkiz_cookie');
            log::add('cozytouch', 'warning', '[Overkiz] Session expirée (HTTP 401), renouvellement...');
            return self::callOverkiz($endpoint, $method, $payload, false);
        }

if ($httpCode < 200 || $httpCode >= 300) {
log::add('cozytouch', 'warning', '[Overkiz] Rejet API HTTP ' . $httpCode . ' sur ' . $endpoint . ' : ' . $response);
return false;
}
return ($response === '' || $response === null) ? true : json_decode($response, true);
}
// 5. Synchronisation hybride (Magellan + Overkiz)
public static function syncDevices() {
log::add('cozytouch', 'debug', '=== Démarrage synchronisation Hybride (Magellan + Overkiz) ===');
$foundCount = 0;
// --- PARTIE A : APPAREILS MAGELLAN ---
log::add('cozytouch', 'debug', '[Sync] Recherche des équipements sur Magellan...');
$setups = self::callMagellan('/magellan/cozytouch/setupviewv2');
if (is_array($setups)) {
log::add('cozytouch', 'debug', '[Magellan] ' . count($setups) . ' installation(s) trouvée(s).');
foreach ($setups as $setup) {
if (!isset($setup['devices']) || !is_array($setup['devices'])) {
continue;
}
foreach ($setup['devices'] as $device) {
$deviceId = (string)($device['deviceId'] ?? '');
if (empty($deviceId)) {
continue;
}
$foundCount++;
$deviceName = !empty($device['customName']) ? $device['customName'] : ($device['name'] ?? ('Appareil ' . $deviceId));
$eqLogic = self::getOrCreateEqLogic($deviceId, $deviceName, 'magellan', $device['modelId'] ?? '', $device['gatewayId'] ?? '');
if (!$eqLogic->getIsEnable()) {
log::add('cozytouch', 'debug', '[Magellan] Équipement désactivé ignoré : ' . $deviceName);
continue;
}
$caps = [];
foreach (($device['capabilities'] ?? []) as $cap) {
if (isset($cap['capabilityId'])) {
$caps[(int)$cap['capabilityId']] = $cap['value'];
}
}
log::add('cozytouch', 'debug', '[Magellan] Capabilities reçues pour ' . $deviceName . ' : ' . json_encode($caps));
if (isset($caps[264])) $eqLogic->checkAndUpdateCmd('temp_haute', floatval($caps[264]));
if (isset($caps[265])) $eqLogic->checkAndUpdateCmd('temp_milieu', floatval($caps[265]));
if (isset($caps[266])) $eqLogic->checkAndUpdateCmd('temp_basse', floatval($caps[266]));
if (isset($caps[231])) $eqLogic->checkAndUpdateCmd('consigne_eco', floatval($caps[231]));
if (isset($caps[234])) $eqLogic->checkAndUpdateCmd('consigne_confort', floatval($caps[234]));
if (isset($caps[223])) $eqLogic->checkAndUpdateCmd('mode', (int)$caps[223]);
if (isset($caps[232])) $eqLogic->checkAndUpdateCmd('boost_state', ((int)$caps[232] > 0) ? 1 : 0);
if (isset($caps[59]))  $eqLogic->checkAndUpdateCmd('conso_kwh', round(floatval($caps[59]) / 1000, 2));
if (isset($caps[179])) $eqLogic->checkAndUpdateCmd('rssi', intval($caps[179]));
log::add('cozytouch', 'info', '[Magellan] Mise à jour terminée pour : ' . $eqLogic->getName());
}
}
}
// --- PARTIE B : APPAREILS OVERKIZ ---
log::add('cozytouch', 'debug', '[Sync] Recherche des équipements sur Overkiz...');
$okzDevices = self::callOverkiz('/setup/devices');
if (is_array($okzDevices)) {
log::add('cozytouch', 'debug', '[Overkiz] ' . count($okzDevices) . ' objet(s) brut(s) retourné(s).');
foreach ($okzDevices as $device) {
$deviceURL = (string)($device['deviceURL'] ?? '');
$controllable = (string)($device['controllableName'] ?? '');
$label = (string)($device['label'] ?? '');
log::add('cozytouch', 'debug', '[Overkiz] Analyse objet : label="' . $label . '", controllable="' . $controllable . '", URL="' . $deviceURL . '"');
if (empty($deviceURL) || strpos($controllable, 'ProtocolGateway') !== false) {
log::add('cozytouch', 'debug', '[Overkiz] Objet ignoré (passerelle/bridge).');
continue;
}
$foundCount++;
$deviceName = !empty($label) ? $label : ('Overkiz ' . basename($deviceURL));
$eqLogic = self::getOrCreateEqLogic($deviceURL, $deviceName, 'overkiz', $controllable, '');
if (!$eqLogic->getIsEnable()) {
log::add('cozytouch', 'debug', '[Overkiz] Équipement désactivé ignoré : ' . $deviceName);
continue;
}
$states = [];
foreach (($device['states'] ?? []) as $st) {
if (isset($st['name'])) {
$states[$st['name']] = $st['value'];
}
}
log::add('cozytouch', 'debug', '[Overkiz] États reçus pour ' . $deviceName . ' : ' . json_encode($states));
if (isset($states['core:WaterTemperatureState'])) {
$eqLogic->checkAndUpdateCmd('temp_haute', floatval($states['core:WaterTemperatureState']));
} elseif (isset($states['core:TemperatureState'])) {
$eqLogic->checkAndUpdateCmd('temp_haute', floatval($states['core:TemperatureState']));
}
if (isset($states['modbuslink:MiddleWaterTemperatureState'])) {
$eqLogic->checkAndUpdateCmd('temp_milieu', floatval($states['modbuslink:MiddleWaterTemperatureState']));
}
if (isset($states['modbuslink:BottomWaterTemperatureState'])) {
$eqLogic->checkAndUpdateCmd('temp_basse', floatval($states['modbuslink:BottomWaterTemperatureState']));
}
if (isset($states['core:EcoTargetTemperatureState'])) {
$eqLogic->checkAndUpdateCmd('consigne_eco', floatval($states['core:EcoTargetTemperatureState']));
}
if (isset($states['core:ComfortTargetTemperatureState'])) {
$eqLogic->checkAndUpdateCmd('consigne_confort', floatval($states['core:ComfortTargetTemperatureState']));
}
if (isset($states['core:TargetTemperatureState']) && !isset($states['core:ComfortTargetTemperatureState'])) {
$eqLogic->checkAndUpdateCmd('consigne_confort', floatval($states['core:TargetTemperatureState']));
}
if (isset($states['core:BoostModeDurationState'])) {
$eqLogic->checkAndUpdateCmd('boost_state', ((int)$states['core:BoostModeDurationState'] > 0) ? 1 : 0);
} elseif (isset($states['io:DHWBoostModeState'])) {
$eqLogic->checkAndUpdateCmd('boost_state', ($states['io:DHWBoostModeState'] === 'on') ? 1 : 0);
}
if (isset($states['core:ElectricEnergyConsumptionState'])) {
$eqLogic->checkAndUpdateCmd('conso_kwh', round(floatval($states['core:ElectricEnergyConsumptionState']) / 1000, 2));
}
if (isset($states['core:RSSILevelState'])) {
$eqLogic->checkAndUpdateCmd('rssi', intval($states['core:RSSILevelState']));
}
if (isset($states['io:DHWModeState'])) {
$okzModes = ['off' => 0, 'away' => 1, 'manualEcoInactive' => 2, 'manualEcoActive' => 2, 'autoMode' => 3, 'boost' => 4];
$eqLogic->checkAndUpdateCmd('mode', $okzModes[$states['io:DHWModeState']] ?? 3);
}
log::add('cozytouch', 'info', '[Overkiz] Mise à jour terminée pour : ' . $eqLogic->getName());
}
}
if ($foundCount === 0) {
log::add('cozytouch', 'warning', '[Sync] Aucun équipement trouvé sur Magellan ni sur Overkiz.');
}
log::add('cozytouch', 'debug', '=== Fin synchronisation Hybride (Total équipements : ' . $foundCount . ') ===');
}
// Helper de création/récupération d'équipement
private static function getOrCreateEqLogic($logicalId, $name, $backend, $modelId = '', $gatewayId = '') {
$eqLogic = self::byLogicalId($logicalId, 'cozytouch');
if (!is_object($eqLogic)) {
$eqLogic = new cozytouch();
$eqLogic->setName($name);
$eqLogic->setLogicalId($logicalId);
$eqLogic->setEqType_name('cozytouch');
$eqLogic->setIsEnable(1);
$eqLogic->setIsVisible(1);
$eqLogic->setCategory('energy', 1);
$eqLogic->setConfiguration('backend', $backend);
$eqLogic->setConfiguration('modelId', $modelId);
$eqLogic->setConfiguration('gatewayId', $gatewayId);
$eqLogic->save();
log::add('cozytouch', 'info', '[Sync] Nouvel équipement (' . strtoupper($backend) . ') créé : ' . $name);
} elseif ($eqLogic->getConfiguration('backend') !== $backend) {
$eqLogic->setConfiguration('backend', $backend);
$eqLogic->save();
}
return $eqLogic;
}
// Création automatique des commandes
public function postSave() {
$cmds = [
['logicalId' => 'refresh',          'name' => 'Rafraîchir',             'type' => 'action', 'subType' => 'other',   'unite' => ''],
['logicalId' => 'temp_haute',       'name' => 'Température Eau Haute',  'type' => 'info',   'subType' => 'numeric', 'unite' => '°C'],
['logicalId' => 'temp_milieu',      'name' => 'Température Eau Milieu', 'type' => 'info',   'subType' => 'numeric', 'unite' => '°C'],
['logicalId' => 'temp_basse',       'name' => 'Température Eau Basse',  'type' => 'info',   'subType' => 'numeric', 'unite' => '°C'],
['logicalId' => 'consigne_eco',     'name' => 'Consigne Éco',           'type' => 'info',   'subType' => 'numeric', 'unite' => '°C'],
['logicalId' => 'consigne_confort', 'name' => 'Consigne Confort',       'type' => 'info',   'subType' => 'numeric', 'unite' => '°C'],
['logicalId' => 'mode',             'name' => 'Mode Actuel',            'type' => 'info',   'subType' => 'numeric', 'unite' => ''],
['logicalId' => 'boost_state',      'name' => 'État Boost',             'type' => 'info',   'subType' => 'binary',  'unite' => ''],
['logicalId' => 'conso_kwh',        'name' => 'Consommation Cumulée',   'type' => 'info',   'subType' => 'numeric', 'unite' => 'kWh'],
['logicalId' => 'rssi',             'name' => 'Signal Wi-Fi',           'type' => 'info',   'subType' => 'numeric', 'unite' => 'dBm'],
['logicalId' => 'boost_on',         'name' => 'Activer Boost',          'type' => 'action', 'subType' => 'other',   'unite' => ''],
['logicalId' => 'boost_off',        'name' => 'Désactiver Boost',       'type' => 'action', 'subType' => 'other',   'unite' => ''],
['logicalId' => 'set_mode',         'name' => 'Changer Mode',           'type' => 'action', 'subType' => 'select',  'unite' => '', 'listValue' => '0|Arrêt;1|Absence;2|Manuel;3|Auto / Éco+']

];
foreach ($cmds as $cmdData) {
$cmd = $this->getCmd(null, $cmdData['logicalId']);
if (!is_object($cmd)) {
$cmd = new cozytouchCmd();
$cmd->setName(__($cmdData['name'], __FILE__));
$cmd->setLogicalId($cmdData['logicalId']);
$cmd->setEqLogic_id($this->getId());
$cmd->setType($cmdData['type']);
$cmd->setSubType($cmdData['subType']);
if (!empty($cmdData['unite'])) {
$cmd->setUnite($cmdData['unite']);
}
$cmd->save();
}
}
}
// Rendu du widget personnalisé sur le Dashboard Jeedom
public function toHtml($_version = 'dashboard') {
$replace = $this->preToHtml($_version);
if (!is_array($replace)) {
return $replace;
}
$version = jeedom::versionAlias($_version);
$tempHaute = 0;
$infoCmds = ['temp_haute', 'temp_milieu', 'temp_basse', 'consigne_eco', 'consigne_confort', 'conso_kwh', 'rssi', 'mode', 'boost_state'];
foreach ($infoCmds as $logicalId) {
$cmd = $this->getCmd('info', $logicalId);
$val = is_object($cmd) ? $cmd->execCmd() : '';
$replace['#' . $logicalId . '#'] = ($val !== '') ? $val : '--';
if ($logicalId === 'temp_haute' && is_numeric($val)) {
$tempHaute = floatval($val);
}
}
$percent = max(10, min(100, round((($tempHaute - 20) / (65 - 20)) * 100)));
$replace['#water_percent#'] = $percent;
$modesMap = [
'0' => 'Arrêt',
'1' => 'Absence',
'2' => 'Manuel',
'3' => 'Auto / Éco+',
'4' => 'Boost'
];
$modeCode = (string)($replace['#mode#'] ?? '');
$replace['#mode_label#'] = $modesMap[$modeCode] ?? ('Mode ' . $modeCode);
$isBoost = ($replace['#boost_state#'] == '1');
$replace['#boost_label#'] = $isBoost ? 'Boost ACTIF' : 'Boost OFF';
$replace['#boost_btn_class#'] = $isBoost ? 'btn-danger' : 'btn-default';
$actionCmds = ['refresh', 'boost_on', 'boost_off', 'set_mode'];

foreach ($actionCmds as $logicalId) {
$cmd = $this->getCmd('action', $logicalId);
$replace['#' . $logicalId . '_id#'] = is_object($cmd) ? $cmd->getId() : '';
}
return $this->postToHtml($_version, template_replace($replace, getTemplate('core', $version, 'cozytouch', 'cozytouch')));
}
}
class cozytouchCmd extends cmd {
public function execute($_options = array()) {
$eqLogic = $this->getEqLogic();
$logicalId = $this->getLogicalId();
$deviceId = $eqLogic->getLogicalId();
$backend = $eqLogic->getConfiguration('backend', 'magellan');
if (empty($deviceId)) {
return;
}
if ($logicalId === 'refresh') {
cozytouch::syncDevices();
return;
}
if ($logicalId === 'boost_on' || $logicalId === 'boost_off') {
$isBoostOn = ($logicalId === 'boost_on');
if ($backend === 'overkiz') {
$payload = [
'label'   => 'Jeedom Cozytouch - ' . $logicalId,
'actions' => [
[
'deviceURL' => $deviceId,
'commands'  => [
[
'name'       => 'setBoostModeDuration',
'parameters' => [$isBoostOn ? 1 : 0]
]
]
]
]
];
$res = cozytouch::callOverkiz('/exec/apply', 'POST', $payload);
} else {
$payload = [
'deviceId'     => (int)$deviceId,
'capabilityId' => 232,
'value'        => $isBoostOn ? 1 : 0
];
$res = cozytouch::callMagellan('/magellan/devices/commands', 'POST', $payload);
}
if ($res !== false) {
$eqLogic->checkAndUpdateCmd('boost_state', $isBoostOn ? 1 : 0);
log::add('cozytouch', 'info', '[Cmd][' . strtoupper($backend) . '] Commande ' . $logicalId . ' envoyée à ' . $eqLogic->getName());
}
}
          if ($logicalId === 'set_mode') {
            $modeCode = isset($_options['select']) ? (int)$_options['select'] : 3;

            if ($backend === 'overkiz') {
                $okzModeMap = [
                    0 => 'off',
                    1 => 'away',
                    2 => 'manualEcoActive',
                    3 => 'autoMode'
                ];
                $targetMode = $okzModeMap[$modeCode] ?? 'autoMode';
                $payload = [
                    'label'   => 'Jeedom Cozytouch - Mode ' . $targetMode,
                    'actions' => [
                        [
                            'deviceURL' => $deviceId,
                            'commands'  => [
                                [
                                    'name'       => 'setDHWMode',
                                    'parameters' => [$targetMode]
                                ]
                            ]
                        ]
                    ]
                ];
                $res = cozytouch::callOverkiz('/exec/apply', 'POST', $payload);
            } else {
                // Capability 223 sur Magellan
                $payload = [
                    'deviceId'     => (int)$deviceId,
                    'capabilityId' => 223,
                    'value'        => $modeCode
                ];
                $res = cozytouch::callMagellan('/magellan/devices/commands', 'POST', $payload);
            }

            if ($res !== false) {
                $eqLogic->checkAndUpdateCmd('mode', $modeCode);
                log::add('cozytouch', 'info', '[Cmd][' . strtoupper($backend) . '] Changement de mode (' . $modeCode . ') envoyé à ' . $eqLogic->getName());
            }
            return;
        }

}
}