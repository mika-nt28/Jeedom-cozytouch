<?php
require_once dirname(__FILE__) . '/../../../../core/php/core.inc.php';

class cozytouch extends eqLogic {

    // Exécution automatique toutes les 15 minutes
    public static function cron15() {
        log::add('cozytouch', 'debug', '=== Début exécution cron15 ===');
        self::syncDevices();
    }

    // Récupération ou renouvellement du token OAuth Atlantic (mis en cache 50 min)
    public static function getAccessToken() {
        $cachedToken = cache::byKey('cozytouch::access_token')->getValue('');
        if (!empty($cachedToken)) {
            return $cachedToken;
        }

        $username = config::byKey('username', 'cozytouch');
        $password = config::byKey('password', 'cozytouch');

        if (empty($username) || empty($password)) {
            log::add('cozytouch', 'error', '[Auth] Identifiants Cozytouch non configurés');
            return false;
        }

        $authUrl = 'https://apis.groupe-atlantic.com';
        $ch = curl_init($authUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
            'grant_type' => 'password',
            'username'   => $username,
            'password'   => $password
        ]));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Basic czduc0RZZXdWbjVGbVV4UmlYN1pVSUM3ZFI4YTphSDEzOXZmbzA1ZGdqeDJkSFVSQkFTbmhCRW9h',
            'Content-Type: application/x-www-form-urlencoded'
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $data = json_decode($response, true);
        if ($httpCode === 200 && isset($data['access_token'])) {
            cache::set('cozytouch::access_token', $data['access_token'], 3000);
            log::add('cozytouch', 'debug', '[Auth] Authentification réussie, token mis en cache.');
            return $data['access_token'];
        }

        log::add('cozytouch', 'error', '[Auth] Échec authentification Atlantic (HTTP ' . $httpCode . ') : ' . $response);
        return false;
    }

    // Appel générique vers l'API Magellan Groupe Atlantic
    public static function callMagellan($endpoint, $method = 'GET', $payload = null) {
        $token = self::getAccessToken();
        if (!$token) {
            return false;
        }

        $url = 'https://apis.groupe-atlantic.com' . $endpoint;
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        $headers = [
            'Authorization: Bearer ' . $token,
            'Accept: application/json'
        ];

        if ($method === 'POST' || $method === 'PUT') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            $headers[] = 'Content-Type: application/json';
            if ($payload !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
            }
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode === 401) {
            cache::delete('cozytouch::access_token');
            log::add('cozytouch', 'warning', '[API] Token expiré (HTTP 401), cache réinitialisé.');
            return false;
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            log::add('cozytouch', 'error', '[API] Erreur HTTP ' . $httpCode . ' sur ' . $endpoint . ' : ' . $response);
            return false;
        }

        return json_decode($response, true);
    }

    // Synchronisation complète via /magellan/cozytouch/setupviewv2
    public static function syncDevices() {
        log::add('cozytouch', 'debug', '=== Démarrage synchronisation Magellan ===');
        $setups = self::callMagellan('/magellan/cozytouch/setupviewv2');

        if (!is_array($setups)) {
            log::add('cozytouch', 'error', '[Sync] Impossible de récupérer setupviewv2');
            return;
        }

        foreach ($setups as $setup) {
            if (!isset($setup['devices']) || !is_array($setup['devices'])) {
                continue;
            }

            foreach ($setup['devices'] as $device) {
                $deviceId = (string)($device['deviceId'] ?? '');
                if (empty($deviceId)) {
                    continue;
                }

                $eqLogic = self::byLogicalId($deviceId, 'cozytouch');

                // Création automatique de l'équipement s'il n'existe pas encore
                if (!is_object($eqLogic)) {
                    $deviceName = !empty($device['customName']) ? $device['customName'] : ($device['name'] ?? ('Appareil ' . $deviceId));
                    $eqLogic = new cozytouch();
                    $eqLogic->setName($deviceName);
                    $eqLogic->setLogicalId($deviceId);
                    $eqLogic->setEqType_name('cozytouch');
                    $eqLogic->setIsEnable(1);
                    $eqLogic->setIsVisible(1);
                    $eqLogic->setCategory('energy', 1);
                    $eqLogic->setConfiguration('modelId', $device['modelId'] ?? '');
                    $eqLogic->setConfiguration('gatewayId', $device['gatewayId'] ?? '');
                    $eqLogic->save();
                    log::add('cozytouch', 'info', '[Sync] Nouvel équipement créé : ' . $deviceName . ' (ID: ' . $deviceId . ')');
                }

                if (!$eqLogic->getIsEnable()) {
                    continue;
                }

                // Indexation des capabilities par capabilityId
                $caps = [];
                if (isset($device['capabilities']) && is_array($device['capabilities'])) {
                    foreach ($device['capabilities'] as $cap) {
                        if (isset($cap['capabilityId'])) {
                            $caps[(int)$cap['capabilityId']] = $cap['value'];
                        }
                    }
                }

                // Mise à jour des commandes Info Jeedom
                if (isset($caps[264])) {
                    $eqLogic->checkAndUpdateCmd('temp_haute', floatval($caps[264]));
                }
                if (isset($caps[265])) {
                    $eqLogic->checkAndUpdateCmd('temp_milieu', floatval($caps[265]));
                }
                if (isset($caps[266])) {
                    $eqLogic->checkAndUpdateCmd('temp_basse', floatval($caps[266]));
                }
                if (isset($caps[231])) {
                    $eqLogic->checkAndUpdateCmd('consigne_eco', floatval($caps[231]));
                }
                if (isset($caps[234])) {
                    $eqLogic->checkAndUpdateCmd('consigne_confort', floatval($caps[234]));
                }
                if (isset($caps[223])) {
                    $eqLogic->checkAndUpdateCmd('mode', (int)$caps[223]);
                }
                if (isset($caps[232])) {
                    $eqLogic->checkAndUpdateCmd('boost_state', ((int)$caps[232] > 0) ? 1 : 0);
                }
                if (isset($caps[59])) {
                    // Conversion Wh -> kWh
                    $eqLogic->checkAndUpdateCmd('conso_kwh', round(floatval($caps[59]) / 1000, 2));
                }
                if (isset($caps[179])) {
                    $eqLogic->checkAndUpdateCmd('rssi', intval($caps[179]));
                }

                log::add('cozytouch', 'debug', '[Sync] Mise à jour réussie pour ' . $eqLogic->getName());
            }
        }
        log::add('cozytouch', 'debug', '=== Fin synchronisation Magellan ===');
    }

    // Création automatique des commandes lors de la création/sauvegarde de l'équipement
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
            ['logicalId' => 'boost_off',        'name' => 'Désactiver Boost',       'type' => 'action', 'subType' => 'other',   'unite' => '']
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

        // Récupération des valeurs des commandes Info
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

        // Calcul du pourcentage de remplissage visuel (entre 20°C et 65°C)
        $percent = max(10, min(100, round((($tempHaute - 20) / (65 - 20)) * 100)));
        $replace['#water_percent#'] = $percent;

        // Libellé lisible du mode de fonctionnement
        $modesMap = [
            '0' => 'Arrêt',
            '1' => 'Absence',
            '2' => 'Manuel',
            '3' => 'Auto / Éco+',
            '4' => 'Boost'
        ];
        $modeCode = (string)($replace['#mode#'] ?? '');
        $replace['#mode_label#'] = $modesMap[$modeCode] ?? ('Mode ' . $modeCode);

        // État et style dynamique du bouton Boost
        $isBoost = ($replace['#boost_state#'] == '1');
        $replace['#boost_label#'] = $isBoost ? 'Boost ACTIF' : 'Boost OFF';
        $replace['#boost_btn_class#'] = $isBoost ? 'btn-danger' : 'btn-default';

        // IDs des commandes Action pour le JavaScript du widget
        $actionCmds = ['refresh', 'boost_on', 'boost_off'];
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
if (empty($deviceId)) {
return;
}
if ($logicalId === 'boost_on' || $logicalId === 'boost_off') {
$boostValue = ($logicalId === 'boost_on') ? '1' : '0';
$payload = [
'deviceId'     => (int)$deviceId,
'capabilityId' => 232,
'value'        => $boostValue
];
$res = cozytouch::callMagellan('/magellan/devices/commands', 'POST', $payload);
if ($res !== false) {
$eqLogic->checkAndUpdateCmd('boost_state', (int)$boostValue);
log::add('cozytouch', 'info', '[Cmd] Commande ' . $logicalId . ' envoyée à ' . $eqLogic->getName());
}
}
          if ($logicalId === 'refresh') {
            cozytouch::syncDevices();
            return;
        }
}
}