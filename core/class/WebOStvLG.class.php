<?php

/* This file is part of Jeedom.
*
* Jeedom is free software: you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation, either version 3 of the License, or
* (at your option) any later version.
*
* Jeedom is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
* GNU General Public License for more details.
*
* You should have received a copy of the GNU General Public License
* along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
*/

/* * ***************************Includes********************************* */
require_once dirname(__FILE__) . '/../../../../core/php/core.inc.php';
require_once dirname(__FILE__) . '/../../3rdparty/WebOStvLG_Ping.class.php';

/*
 * Refonte : la communication avec la TV passe par resources/lgtv_bridge.py, qui
 * s'appuie sur lgtvremote_cli (griches, MIT). Plus de venv, plus de sudo, plus de
 * shell_exec : chaque appel est lance sans shell, avec un delai maximum strict.
 */
class WebOStvLG extends eqLogic {
    const PYTHON_PATH = __DIR__ .'/../../resources/venv/bin/python3';
    const LGTV = __DIR__ . '/../../resources/venv/bin/lgtv';
    const DATA_DIR = __DIR__ . '/../../data';
    const LG_PATH = __DIR__ . '/../..';
    /* Anciens exemples de nom de TV conserves dans les commandes deja creees */
    const LEGACY_NAME = 'TV_LG';

    /*     * ***********************Methode static*************************** */

    public static function cron() {
        WebOStvLG::etattv();
    }

    /* ---------------------------- Dependances ---------------------------- */
    public static function dependancy_info() {
    
        $return = array();
        $return['log'] = log::getPathToLog(__CLASS__ . '_update');
        $return['progress_file'] = jeedom::getTmpFolder(__CLASS__) . '/dependance';
        $return['state'] = 'ok';
      
        if (file_exists(jeedom::getTmpFolder(__CLASS__) . '/dependance')) {
            $return['state'] = 'in_progress';
        } elseif (!file_exists(self::PYTHON_PATH)) {
            $return['state'] = 'nok';
        } elseif (!self::pythonRequirementsInstalled(self::PYTHON_PATH, __DIR__ . '/../../resources/requirements.txt')) {
            $return['state'] = 'nok';
        }
        
        return $return;
    }

    public static function dependancy_install()
    {
        log::remove(__CLASS__ . '_update');
        return array('script' => dirname(__FILE__) . '/../../resources/install_dep.sh ' . jeedom::getTmpFolder(__CLASS__) . '/dependance',
                     'log' => log::getPathToLog(__CLASS__ . '_update'));
    }

    private static function pythonRequirementsInstalled(string $pythonPath, string $requirementsPath) {
		if (!file_exists($pythonPath) || !file_exists($requirementsPath)) {
			return false;
		}
		exec("{$pythonPath} -m pip freeze", $packages_installed);
		$packages = join("||", $packages_installed);
		exec("cat {$requirementsPath}", $packages_needed);
		foreach ($packages_needed as $line) {
			if (preg_match('/([^\s]+)[\s]*([>=~]=)[\s]*([\d+\.?]+)$/', $line, $need) === 1) {
				if (preg_match('/' . $need[1] . '==([\d+\.?]+)/i', $packages, $install) === 1) {
					if ($need[2] == '==' && $need[3] != $install[1]) {
						return false;
					} elseif (version_compare($need[3], $install[1], '>')) {
						return false;
					}
				} else {
					return false;
				}
			}
		}
       
		return true;
	}

    /* ------------- Appel direct de la CLI (resources/venv/bin/lgtv) ------------- */

    /* La CLI range sa configuration (dont la cle d'appairage) dans $HOME/.config : on la redirige vers data/. */
    private static function homeDir() {
        return self::DATA_DIR . '/home';
    }

    private static function configFile() {
        return self::homeDir() . '/.config/lgtvremote/devices.json';
    }

    private static function prepareDataDir() {
        if (!is_dir(self::DATA_DIR)) {
            @mkdir(self::DATA_DIR, 0750, true);
        }
        self::protectDataDir();
        $dir = dirname(self::configFile());
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        // Reprise de la cle de la version avec pont (data/devices.json), meme format
        $previous = self::DATA_DIR . '/devices.json';
        if (!is_file(self::configFile()) && is_file($previous) && @copy($previous, self::configFile())) {
            @chmod(self::configFile(), 0600);
        }
    }

    private static function readConfig() {
        self::prepareDataDir();
        $cfg = is_file(self::configFile()) ? json_decode((string) @file_get_contents(self::configFile()), true) : null;
        return is_array($cfg) ? $cfg : array();
    }

    public static function storedKey($ip) {
        $cfg = self::readConfig();
        return isset($cfg['devices'][$ip]['client_key']) ? (string) $cfg['devices'][$ip]['client_key'] : '';
    }

    public static function storedMac($ip) {
        $cfg = self::readConfig();
        return isset($cfg['devices'][$ip]['mac']) ? (string) $cfg['devices'][$ip]['mac'] : '';
    }

    private static function isMac($mac) {
        return preg_match('/^([0-9A-Fa-f]{2}[:-]){5}[0-9A-Fa-f]{2}$/', (string) $mac) === 1;
    }

    /**
     * Lance la CLI sans shell, avec un delai maximum (le processus est tue au-dela).
     * Retourne array('code' => int, 'out' => string, 'err' => string). code 124 = delai depasse, -1 = lancement impossible.
     */
    private static function runCli(array $argv, $timeout) {
        $result = array('code' => -1, 'out' => '', 'err' => '');
        if (!is_file(self::PYTHON_PATH) || !is_file(self::LGTV)) {
            $result['err'] = 'CLI lgtv absente : relancez l\'installation des dependances du plugin.';
            return $result;
        }
        self::prepareDataDir();
        $cmd = array_merge(array(self::PYTHON_PATH, self::LGTV), $argv);
        $env = array_merge(is_array(getenv()) ? getenv() : array(), array(
            'HOME' => self::homeDir(), 'PYTHONUNBUFFERED' => '1', 'PYTHONUTF8' => '1', 'PYTHONIOENCODING' => 'utf-8'));
        $descriptors = array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
        if (PHP_VERSION_ID >= 70400) {
            // Forme tableau : aucun shell, aucun echappement, les accents passent tels quels.
            $command = $cmd;
        } else {
            // PHP < 7.4 : forme texte. escapeshellarg supprime les caracteres non ASCII en locale "C".
            setlocale(LC_CTYPE, 'C.UTF-8', 'en_US.UTF-8', 'fr_FR.UTF-8');
            $command = 'exec ' . implode(' ', array_map('escapeshellarg', $cmd));
        }
        $process = @proc_open($command, $descriptors, $pipes, self::DATA_DIR, $env);
        if (!is_resource($process)) {
            $result['err'] = 'proc_open impossible';
            return $result;
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $deadline = microtime(true) + $timeout;
        $exit = null;
        while (true) {
            $result['out'] .= stream_get_contents($pipes[1]);
            $result['err'] .= stream_get_contents($pipes[2]);
            $status = proc_get_status($process);
            if (!$status['running']) {
                $exit = $status['exitcode'];
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                $exit = 124;
                break;
            }
            usleep(40000);
        }
        $result['out'] .= stream_get_contents($pipes[1]);
        $result['err'] .= stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $result['code'] = (int) $exit;
        if (is_file(self::configFile())) {
            @chmod(self::configFile(), 0600);
        }
        return $result;
    }

    /* Traduit une ancienne commande du plugin ("sendButton pause", "setVolume 20"...) en appel de la CLI. */
    private static function translate(array $a) {
        $cmd = isset($a[0]) ? $a[0] : '';
        $p = array_slice($a, 1);
        $arg = function ($i) use ($p) {
            return isset($p[$i]) ? (string) $p[$i] : null;
        };
        $raw = function ($uri, $payload = null) {
            $argv = array('raw', $uri);
            if ($payload !== null) {
                $argv[] = '--payload=' . json_encode($payload, JSON_UNESCAPED_UNICODE);
            }
            return array('argv' => $argv, 'mode' => 'raw');
        };
        $text = function ($argv) {
            return array('argv' => $argv, 'mode' => 'text');
        };
        $need = function ($n) use ($p) {
            return count($p) >= $n;
        };

        switch ($cmd) {
            case 'off':            return $text(array('off'));
            case 'on':             return array('argv' => array('on'), 'mode' => 'wol', 'mac' => null);
            case 'wol':            return $need(1) && self::isMac($p[0]) ? array('argv' => array('on'), 'mode' => 'wol', 'mac' => $p[0]) : null;
            case 'volumeUp':       return $text(array('volume', 'up'));
            case 'volumeDown':     return $text(array('volume', 'down'));
            case 'mute':
                $on = !isset($p[0]) || !in_array(strtolower($p[0]), array('0', 'false', 'off', 'no'), true);
                return $text(array('volume', $on ? 'mute' : 'unmute'));
            case 'setVolume':
                return $need(1) && is_numeric($p[0]) ? $text(array('volume', 'set', (string) max(0, min(100, (int) $p[0])))) : null;
            case 'inputChannelUp': return $text(array('channel', 'up'));
            case 'inputChannelDown': return $text(array('channel', 'down'));
            case 'setTVChannel':   return $need(1) ? $raw('ssap://tv/openChannel', array('channelId' => $p[0])) : null;
            case 'getTVChannel':   return $raw('ssap://tv/getCurrentChannel');
            case 'listChannels':   return $raw('ssap://tv/getChannelList');
            case 'listInputs':     return $raw('ssap://tv/getExternalInputList');
            case 'setInput':       return $need(1) ? $raw('ssap://tv/switchInput', array('inputId' => $p[0])) : null;
            case 'swInfo':         return $raw('ssap://com.webos.service.update/getCurrentSWInformation');
            case 'listApps':       return $raw('ssap://com.webos.applicationManager/listApps');
            case 'listLaunchPoints': return $raw('ssap://com.webos.applicationManager/listLaunchPoints');
            case 'getForegroundAppInfo': return $raw('ssap://com.webos.applicationManager/getForegroundAppInfo');
            case 'startApp':       return $need(1) ? $raw('ssap://system.launcher/launch', array('id' => $p[0])) : null;
            case 'closeApp':       return $need(1) ? $raw('ssap://system.launcher/close', array('id' => $p[0])) : null;
            case 'openBrowserAt':  return $need(1) ? $raw('ssap://system.launcher/open', array('target' => $p[0])) : null;
            case 'notification':   return $need(1) ? $raw('ssap://system.notifications/createToast', array('message' => implode(' ', $p))) : null;
            case 'createAlert':
                return $need(1) ? $raw('ssap://system.notifications/createAlert',
                    array('message' => $p[0], 'buttons' => array(array('label' => isset($p[1]) ? $p[1] : 'OK')))) : null;
            case 'getPowerState':  return array('argv' => array('power-status'), 'mode' => 'power');
            case 'audioStatus':    $r = $raw('ssap://audio/getStatus'); $r['mode'] = 'volume'; return $r;
            case 'input3DOn':      return $raw('ssap://com.webos.service.tv.display/set3DOn');
            case 'input3DOff':     return $raw('ssap://com.webos.service.tv.display/set3DOff');
            case 'screenOff':      return $raw('ssap://com.webos.service.tvpower/power/turnOffScreen', array('standbyMode' => 'active'));
            case 'screenOn':       return $raw('ssap://com.webos.service.tvpower/power/turnOnScreen', array('standbyMode' => 'active'));
            case 'inputMediaPlay': return $text(array('play'));
            case 'inputMediaPause': return $text(array('pause'));
            case 'inputMediaStop': return $text(array('stop'));
            case 'inputMediaRewind': return $text(array('rewind'));
            case 'inputMediaFastForward': return $text(array('ff'));
            case 'sendButton':
                if (!$need(1)) {
                    return null;
                }
                $b = strtolower($p[0]);
                if (in_array($b, array('up', 'down', 'left', 'right', 'enter', 'ok', 'back', 'home', 'menu'), true)) {
                    return $text(array('nav', $b));
                }
                if (in_array($b, array('red', 'green', 'yellow', 'blue'), true)) {
                    return $text(array('color', $b));
                }
                $map = array('play' => array('play'), 'pause' => array('pause'), 'stop' => array('stop'),
                    'rewind' => array('rewind'), 'fast_forward' => array('ff'), 'fastforward' => array('ff'),
                    'channel_up' => array('channel', 'up'), 'channel_down' => array('channel', 'down'),
                    'volume_up' => array('volume', 'up'), 'volume_down' => array('volume', 'down'),
                    'mute' => array('volume', 'mute'));
                return isset($map[$b]) ? $text($map[$b]) : null;
            case 'raw':
                if (!$need(1) || strpos($p[0], 'ssap://') !== 0) {
                    return null;
                }
                $payload = null;
                if (isset($p[1])) {
                    $payload = json_decode($p[1], true);
                    if (!is_array($payload)) {
                        return null;
                    }
                }
                return $raw($p[0], $payload);
        }
        return null;
    }

    private static function failureCode($text) {
        if (preg_match('/NEEDS_PIN|requires pairing|Pair this TV|pairing required/i', $text)) {
            return 3;
        }
        if (preg_match('/rejected|refused registration|blacklist|not authorized|denied/i', $text)) {
            return 4;
        }
        if (preg_match('/connect|timed out|timeout|unreachable|No route|refused|reset|closed|unavailable|probe/i', $text)) {
            return 2;
        }
        return 6;
    }

    private static function failure($code, $message) {
        return array('code' => $code, 'json' => array('type' => 'error', 'error' => $message), 'out' => '', 'err' => $message);
    }

    /**
     * Envoie une commande (ancienne syntaxe : array('setVolume', '20')) a la TV via la CLI.
     * Retourne array('code' => int, 'json' => array|null, 'out' => string, 'err' => string).
     * code : 0 ok, 2 TV injoignable, 3 appairage requis, 4 appairage refuse,
     *        5 commande inconnue, 6 erreur TV, 124 delai depasse, -1 impossible de lancer.
     */
    public static function lgtv($ip, array $args, $timeout = 25, $extra = array()) {
        $ip = trim((string) $ip);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return self::failure(5, 'Adresse IP invalide');
        }
        $spec = self::translate($args);
        if ($spec === null) {
            return self::failure(5, 'Commande inconnue ou incomplete : ' . (isset($args[0]) ? $args[0] : ''));
        }

        if ($spec['mode'] === 'wol') {
            // Reveil par Wake-on-LAN : la CLI utilise la MAC enregistree, on l'y inscrit sans contacter la TV
            $mac = $spec['mac'] !== null ? $spec['mac'] : (!empty($extra['mac']) ? $extra['mac'] : '');
            if ($mac !== '' && self::isMac($mac) && strcasecmp(str_replace('-', ':', $mac), self::storedMac($ip)) !== 0) {
                self::runCli(array('--tv', $ip, 'add', $ip, '--name', '".$this->getName()."', '--mac', $mac, '--no-enrich'), 10);
            } elseif ($mac === '' && self::storedMac($ip) === '') {
                return self::failure(6, 'Aucune adresse MAC connue pour le reveil (Wake-on-LAN).');
            }
        } elseif (self::storedKey($ip) === '') {
            // Jamais de connexion sans cle : la TV afficherait une demande d'appairage a chaque appel (cron, scenario).
            return self::failure(3, 'TV non appairee');
        }

        $run = self::runCli(array_merge(array('--tv', $ip), $spec['argv']), $timeout);
        $result = array('code' => $run['code'], 'json' => null, 'out' => $run['out'], 'err' => $run['err']);
        $out = trim($run['out']);
        $text = trim($run['err'] . "\n" . $out);

        if ($spec['mode'] === 'power') {
            // power-status renvoie 1 quand la TV n'est pas allumee mais affiche tout de meme son etat en JSON
            $lines = preg_split('/\R/', $out);
            $status = json_decode((string) end($lines), true);
            if (is_array($status) && isset($status['power'])) {
                if ($status['power'] === 'off') {
                    return self::failure(2, 'TV eteinte ou injoignable');
                }
                $state = isset($status['state']) ? $status['state'] : ($status['power'] === 'standby' ? 'Standby' : 'Active');
                $result['code'] = 0;
                $result['json'] = array('type' => 'response', 'payload' => array('state' => $state, 'power' => $status['power']));
                return $result;
            }
        }

        if ($run['code'] !== 0) {
            $code = $run['code'] === 124 ? 124 : ($run['code'] === -1 ? -1 : self::failureCode($text));
            $message = $run['code'] === 124 ? 'delai depasse' : ($text !== '' ? $text : 'echec (code ' . $run['code'] . ')');
            $failure = self::failure($code, $message);
            $failure['out'] = $run['out'];
            return $failure;
        }

        if ($spec['mode'] === 'raw' || $spec['mode'] === 'volume') {
            $decoded = json_decode($out, true);
            if (is_array($decoded)) {
                if (isset($decoded['type']) && $decoded['type'] === 'error') {
                    $failure = self::failure(6, isset($decoded['error']) ? (string) $decoded['error'] : 'erreur TV');
                    $failure['out'] = $run['out'];
                    return $failure;
                }
                $payload = isset($decoded['payload']) && is_array($decoded['payload']) ? $decoded['payload'] : array();
                if (isset($payload['returnValue']) && $payload['returnValue'] === false) {
                    $failure = self::failure(6, isset($payload['errorText']) ? (string) $payload['errorText'] : 'erreur TV');
                    $failure['out'] = $run['out'];
                    return $failure;
                }
            } else {
                // "Command sent (no response received)." : la TV a accepte sans repondre
                $payload = array('returnValue' => true);
            }
            if ($spec['mode'] === 'volume') {
                // Format selon le firmware : payload.volume ou payload.volumeStatus.volume
                if (!isset($payload['volume']) && isset($payload['volumeStatus']['volume'])) {
                    $payload['volume'] = $payload['volumeStatus']['volume'];
                }
                if (!isset($payload['volume'])) {
                    // webOS 26 : getStatus ne donne pas toujours le volume, on interroge alors getVolume
                    $second = self::runCli(array('--tv', $ip, 'raw', 'ssap://audio/getVolume'), $timeout);
                    $decoded = $second['code'] === 0 ? json_decode(trim($second['out']), true) : null;
                    $payload = is_array($decoded) && isset($decoded['payload']) && is_array($decoded['payload']) ? $decoded['payload'] : array();
                    if (!isset($payload['volume']) && isset($payload['volumeStatus']['volume'])) {
                        $payload['volume'] = $payload['volumeStatus']['volume'];
                    }
                    if (!isset($payload['volume'])) {
                        return self::failure(6, 'Volume absent de la reponse de la TV');
                    }
                }
            }
            $result['json'] = array('type' => 'response', 'payload' => $payload);
            return $result;
        }

        $result['json'] = array('type' => 'response', 'payload' => array('returnValue' => true, 'message' => $out));
        return $result;
    }

    /* La cle d'appairage est stockee dans data/ : on interdit l'acces web. */
    private static function protectDataDir() {
        $htaccess = self::DATA_DIR . '/.htaccess';
        if (is_dir(self::DATA_DIR) && !file_exists($htaccess)) {
            @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
        }
    }

    public static function describeFailure($result) {
        $json = $result['json'];
        if (is_array($json) && isset($json['error'])) {
            return $json['error'];
        }
        if ($result['code'] === 124) {
            return 'delai depasse';
        }
        return trim($result['err']) !== '' ? trim($result['err']) : 'echec (code ' . $result['code'] . ')';
    }

    /* Decoupe une ancienne ligne de commande ("--name "TV_LG" --ssl sendButton pause") sans passer par un shell. */
    public static function splitRequest($request) {
        $tokens = array();
        if (preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"|\'([^\']*)\'|(\S+)/', (string) $request, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                if (count($m) === 2) {
                    $tokens[] = preg_replace('/\\\\(["\\\\])/', '$1', $m[1]);
                } elseif (count($m) === 3) {
                    $tokens[] = $m[2];
                } else {
                    $tokens[] = $m[3];
                }
            }
        }
        return $tokens;
    }

    /* Retire les options de l'ancienne syntaxe (--name X, --ssl) : on cible la TV par son IP. */
    public static function legacyArgs($request) {
        $tokens = self::splitRequest($request);
        $out = array();
        for ($i = 0; $i < count($tokens); $i++) {
            if ($tokens[$i] === '--name') {
                $i++;
                continue;
            }
            if ($tokens[$i] === '--ssl') {
                continue;
            }
            $out[] = $tokens[$i];
        }
        return $out;
    }

    /* ------------------------- Appairage (interface) ---------------------- */
    private function pairFile($kind) {
        return self::DATA_DIR . '/pair_' . (int) $this->getId() . '.' . $kind;
    }

    public function getIp() {
        $ip = trim((string) $this->getConfiguration('addr'));
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }

    public function isPaired() {
        $ip = $this->getIp();
        return $ip !== '' && self::storedKey($ip) !== '';
    }

    private function pairAlive() {
        $pid = (int) trim((string) @file_get_contents($this->pairFile('pid')));
        return $pid > 1 && is_dir('/proc/' . $pid);
    }

    private function pairCleanup() {
        foreach (array('fifo', 'pid', 'pinsent') as $kind) {
            @unlink($this->pairFile($kind));
        }
    }

    /* L'etat se deduit de ce que la CLI affiche : invite du PIN, "Paired successfully!" ou "Pairing failed". */
    public function pairingStatus() {
        $state = null;
        $message = '';
        $out = is_file($this->pairFile('out')) ? (string) @file_get_contents($this->pairFile('out')) : '';
        if ($out !== '') {
            $alive = $this->pairAlive();
            if (strpos($out, 'Paired successfully') !== false) {
                $state = 'paired';
            } elseif (preg_match('/Pairing failed:\s*(.*)/', $out, $m)) {
                $state = 'error';
                $message = trim($m[1]);
            } elseif ($alive) {
                if (is_file($this->pairFile('pinsent'))) {
                    $state = 'verifying';
                } elseif (strpos($out, 'Enter the PIN') !== false) {
                    $state = 'waiting_pin';
                } else {
                    $state = 'connecting';
                }
            } else {
                $state = 'error';
                $message = 'Appairage interrompu ou expire, recommencez.';
            }
            if ($state !== 'connecting' && $state !== 'waiting_pin' && $state !== 'verifying') {
                $this->pairCleanup();
            }
        }
        return array('state' => $state, 'message' => $message, 'paired' => $this->isPaired());
    }

    public function startPairing() {
        $ip = $this->getIp();
        if ($ip === '') {
            throw new Exception(__('Renseignez une adresse IP valide pour la TV, puis enregistrez l\'equipement.', __FILE__));
        }
        if (!is_file(self::PYTHON_PATH) || !is_file(self::LGTV)) {
            throw new Exception(__('La CLI lgtv est absente : installez les dependances du plugin.', __FILE__));
        }
        $current = $this->pairingStatus();
        if (in_array($current['state'], array('connecting', 'waiting_pin', 'verifying'), true)) {
            return $current;
        }
        self::prepareDataDir();
        foreach (array('out', 'fifo', 'pid', 'pinsent') as $kind) {
            @unlink($this->pairFile($kind));
        }
        // Tube nomme : la CLI y lira le PIN sur son entree standard (ouvert en lecture/ecriture pour ne pas bloquer)
        exec('mkfifo -m 600 ' . escapeshellarg($this->pairFile('fifo')));
        $limit = is_executable('/usr/bin/timeout') ? '/usr/bin/timeout 170 ' : '';
        $inner = 'exec 3<>' . escapeshellarg($this->pairFile('fifo')) . '; exec ' . $limit
            . escapeshellarg(self::PYTHON_PATH) . ' ' . escapeshellarg(self::LGTV) . ' --tv ' . escapeshellarg($ip) . ' pair <&3';
        $command = sprintf('HOME=%s PYTHONUNBUFFERED=1 PYTHONUTF8=1 nohup sh -c %s > %s 2>&1 < /dev/null & echo $!',
            escapeshellarg(self::homeDir()), escapeshellarg($inner), escapeshellarg($this->pairFile('out')));
        $pid = (int) trim((string) shell_exec($command));
        @file_put_contents($this->pairFile('pid'), (string) $pid);
        @chmod($this->pairFile('out'), 0600);
        log::add('WebOStvLG', 'info', 'Appairage lance pour ' . $ip . ' (pid ' . $pid . ')');
        usleep(300000);
        return $this->pairingStatus();
    }

    public function submitPin($pin) {
        $pin = trim((string) $pin);
        if (!preg_match('/^\d{8}$/', $pin)) {
            throw new Exception(__('Le code PIN comporte exactement 8 chiffres.', __FILE__));
        }
        if (!$this->pairAlive() || !file_exists($this->pairFile('fifo'))) {
            throw new Exception(__('Aucun appairage en cours : cliquez d\'abord sur « Appairer la TV ».', __FILE__));
        }
        // 'r+' = O_RDWR : ne bloque jamais, meme si la CLI vient de se terminer
        $fifo = @fopen($this->pairFile('fifo'), 'r+');
        if ($fifo === false || @fwrite($fifo, $pin . "\n") === false) {
            throw new Exception(__('Impossible de transmettre le code PIN a la CLI.', __FILE__));
        }
        fclose($fifo);
        @file_put_contents($this->pairFile('pinsent'), '1');
    }

    /* Recupere modele, version et MAC une fois la TV appairee. */
    public function refreshTvInfo() {
        $ip = $this->getIp();
        if ($ip === '') {
            return false;
        }
        $result = self::lgtv($ip, array('swInfo'), 20);
        if ($result['code'] !== 0 || !isset($result['json']['payload'])) {
            log::add('WebOStvLG', 'warning', 'Informations TV indisponibles : ' . self::describeFailure($result));
            return false;
        }
        $info = $result['json']['payload'];
        $map = array('versionos' => 'product_name', 'model' => 'model_name', 'majeur' => 'major_ver',
                     'mineur' => 'minor_ver', 'mac' => 'device_id');
        foreach ($map as $config => $field) {
            if (isset($info[$field])) {
                $this->setConfiguration($config, $info[$field]);
            }
        }
        // L'adresse MAC relevee par la CLI lors de l'appairage est la plus fiable pour le Wake-on-LAN
        $mac = self::storedMac($ip);
        if (self::isMac($mac)) {
            $this->setConfiguration('mac', $mac);
        }
        $this->setConfiguration('key', 'Appairee');
        $this->save(true);
        $this->refreshWidget();
        log::add('WebOStvLG', 'debug', 'Infos TV : ' . json_encode($info));
        return true;
    }

    /* ------------------------------ Etat TV ------------------------------ */
    public function etatVolume() {
        $ip = $this->getIp();
        if ($ip === '') {
            return;
        }
        $result = self::lgtv($ip, array('audioStatus'), 12);
        if ($result['code'] === 0 && isset($result['json']['payload']['volume'])) {
            $volume = $result['json']['payload']['volume'];
            $this->checkAndUpdateCmd('audioStatus', $volume);
            log::add('WebOStvLG', 'info', 'Etat Volume TV: ' . $volume);
        }
    }

    public static function ping($addr) {
        if (trim((string) $addr) === '') {
            return 1;
        }
        $ping = new WebOStvLG_Ping($addr);
        return $ping->ping($addr);
    }

    public static function etattv() {
        foreach (eqLogic::byType('WebOStvLG', true) as $eqLogic) {
            $ip = $eqLogic->getIp();
            if ($ip === '') {
                continue;
            }
            try {
                if ((int) $eqLogic->getConfiguration('statut') === 1) {
                    $result = self::lgtv($ip, array('getPowerState'), 12);
                    if ($result['code'] === 0 && isset($result['json']['payload']['state'])) {
                        $etat = $result['json']['payload']['state'];
                    } else {
                        $etat = 'Desactive';
                    }
                    log::add('WebOStvLG', 'info', 'Etat TV: ' . $etat);
                    $eqLogic->checkAndUpdateCmd('etat', $etat);
                } else {
                    if (self::ping($ip) == '0') {
                        log::add('WebOStvLG', 'info', 'Etat TV: 1');
                        $eqLogic->checkAndUpdateCmd('etat', 1);
                        $eqLogic->etatVolume();
                    } else {
                        log::add('WebOStvLG', 'info', 'Etat TV: 0');
                        $eqLogic->checkAndUpdateCmd('etat', 0);
                    }
                }
            } catch (Exception $e) {
                log::add('WebOStvLG', 'error', 'Erreur dans etattv : ' . $e->getMessage());
            }
        }
    }

    /*     * *********************Methode d'instance************************* */

    public function preUpdate() {
        if (trim((string) $this->getConfiguration('addr')) == '') {
            throw new Exception(__('Merci de renseigner IP de la TV', __FILE__));
        }
        if (!filter_var(trim((string) $this->getConfiguration('addr')), FILTER_VALIDATE_IP)) {
            throw new Exception(__('L\'adresse IP de la TV n\'est pas valide', __FILE__));
        }
    }

    public function getGroups() {
        return array('base', 'inputs', 'apps', 'channels', 'custom', 'medias', 'remote');
    }

    public function loadCmdFromConf($type, $data = false) {
        $filePath = __DIR__ . '/../config/commands/' . $type . '.json';
        if (!is_file($filePath)) {
            log::add('WebOStvLG', 'debug', 'Fichier introuvable : ' . $filePath);
            return;
        }

        $content = file_get_contents($filePath);
        if (!is_json($content)) {
            log::add('WebOStvLG', 'error', 'Contenu JSON invalide pour ' . $type);
            return;
        }

        $device = json_decode($content, true);
        if (!isset($device['commands']) || !is_array($device['commands'])) {
            log::add('WebOStvLG', 'error', 'Aucune commande trouvée dans ' . $type);
            return;
        }

        $mac = trim((string) $this->getConfiguration('mac'));

        // Calcule le champ request (la TV est ciblee par son IP au moment de l'execution)
        foreach ($device['commands'] as &$cmd) {
            if (!isset($cmd['configuration']) || !is_array($cmd['configuration'])) {
                continue;
            }
            $modif = isset($cmd['configuration']['modif']) ? $cmd['configuration']['modif'] : '';
            $modif1 = isset($cmd['configuration']['modif1']) ? $cmd['configuration']['modif1'] : '';
            if (isset($cmd['name']) && $cmd['name'] === 'Allumer') {
                // Reveil par Wake-on-LAN : l'adresse MAC de CETTE TV (jamais celle fournie dans le modele)
                if ((int) $this->getConfiguration('statut') === 0 && preg_match('/^([0-9A-Fa-f]{2}[:-]){5}[0-9A-Fa-f]{2}$/', $mac)) {
                    $cmd['configuration']['request'] = $mac;
                } else {
                    $cmd['configuration']['request'] = '--name "' . $this->getName() . '" --ssl on';
                }
            } elseif ($modif !== '') {
                $cmd['configuration']['request'] = $modif . '"' . $this->getName() . '" --ssl' . $modif1;
            }
        }
        unset($cmd);

        // --- Creation / MAJ des commandes Jeedom ---
        foreach ($device['commands'] as $command) {
            $logicalId = isset($command['logicalId']) ? $command['logicalId'] : (isset($command['name']) ? $command['name'] : null);
            if ($logicalId === null) {
                log::add('WebOStvLG', 'debug', 'Commande sans name/logicalId ignorée.');
                continue;
            }

            $webosTvCmd = $this->getCmd(null, $logicalId);
            if (!is_object($webosTvCmd)) {
                $webosTvCmd = new WebOStvLGCmd();
                $webosTvCmd->setEqLogic_id($this->getId());
                $webosTvCmd->setLogicalId($logicalId);
                $webosTvCmd->setName(isset($command['name']) ? $command['name'] : $logicalId);
                $webosTvCmd->setType(isset($command['type']) ? $command['type'] : 'action');
                $webosTvCmd->setSubType(isset($command['subtype']) ? $command['subtype'] : 'other');
                log::add('WebOStvLG', 'debug', 'Création commande : ' . $logicalId);
            } else {
                log::add('WebOStvLG', 'debug', 'Mise à jour commande : ' . $logicalId);
            }

            if (isset($command['configuration']) && is_array($command['configuration'])) {
                foreach ($command['configuration'] as $key => $value) {
                    $webosTvCmd->setConfiguration($key, $value);
                }
            }
            $webosTvCmd->save();
        }

        log::add('WebOStvLG', 'debug', 'loadCmdFromConf terminé pour ' . $type);
    }

    /* Appel de la TV pour les listes (applications, entrees, chaines). */
    private function tvPayload($command, $timeout = 20) {
        $ip = $this->getIp();
        if ($ip === '') {
            return null;
        }
        $result = self::lgtv($ip, array($command), $timeout);
        if ($result['code'] !== 0 || !isset($result['json']['payload'])) {
            log::add('WebOStvLG', 'warning', $command . ' : ' . self::describeFailure($result));
            return null;
        }
        return $result['json']['payload'];
    }

    public function addApps() {
        $payload = $this->tvPayload('listApps');
        if (!isset($payload['apps']) || !is_array($payload['apps'])) {
            return;
        }
        $excluded = array('Première utilisation', 'Configurer votre téléviseur pour Google Assistant', 'My Starter',
            'Magic Number', 'Google Assistant', 'HDMI4', 'HDMI3', 'HDMI2', 'HDMI1', 'Enyo (2.6) App Container',
            'Dangbei', 'Agent', 'Live TV', 'Mode Expo.', 'InputCommon', 'DvrPopup', 'Local Control Panel',
            'User Agreement', 'QML Factorywin', 'Publicité', 'Thirdparty Login', 'Viewer', 'Service clientèle',
            'Connected Red Button');

        foreach ($payload['apps'] as $inputs) {
            if (!isset($inputs['title']) || !isset($inputs['id'])) {
                continue;
            }
            $name = str_replace("LG ", "LG", $inputs["title"]);
            $name1 = str_replace(" ", "_", $name);
            $name2 = str_replace("'", "_", $name1);
            $name3 = str_replace("&", " ", $name2);
            $name4 = str_replace("\xc2\xa0", "_", $name3);
            if ($name == "") {
                continue;
            }
            if (strlen($inputs["title"]) >= 30) {
                $name4 = substr($inputs["title"], 0, 30);
            }
            log::add('WebOStvLG', 'debug', '| NEW APP FOUND:' . $name);

            if (in_array($name, $excluded, true) || substr($name, 0, 4) == "Live") {
                continue;
            }
            $webosTvCmd = $this->getCmd(null, $name);
            if (!is_object($webosTvCmd)) {
                $webosTvCmd = new WebOStvLGCmd();
                $webosTvCmd->setName(__($name, __FILE__));
                $webosTvCmd->setEqLogic_id($this->getId());
                $webosTvCmd->setLogicalId($name);
                $webosTvCmd->setType('action');
                $webosTvCmd->setSubType('other');
            } else {
                if ($webosTvCmd->getConfiguration('group') != "" && $webosTvCmd->getConfiguration('group') != 'apps') {
                    continue;
                }
            }
            $webosTvCmd->setConfiguration('dashicon', $name4);
            $webosTvCmd->setConfiguration('request', '--name "' . $this->getName() . '" --ssl startApp ' . $inputs["id"]);
            $webosTvCmd->setConfiguration('parameters', 'startApp ' . $inputs["id"]);
            $webosTvCmd->setConfiguration('group', 'apps');
            $webosTvCmd->save();
        }
    }

    public function addInputs() {
        $iconDir = self::LG_PATH . '/core/template/images/icons_inputs';
        if (!is_dir($iconDir)) {
            @mkdir($iconDir, 0755, true);
        }
        $payload = $this->tvPayload('listInputs');
        if (!isset($payload['devices']) || !is_array($payload['devices'])) {
            log::add('WebOStvLG', 'debug', '| Impossible de continuer la récupération ');
            return;
        }
        $ip = $this->getIp();
        $context = stream_context_create(array('http' => array('timeout' => 5)));

        foreach ($payload['devices'] as $inputs) {
            $imageName = '';
            if (!empty($inputs['icon'])) {
                // Les icones sont servies par la TV en http sur le port 3000
                $imageUrl = str_replace(array('https', '3001'), array('http', '3000'), $inputs['icon']);
                $host = parse_url($imageUrl, PHP_URL_HOST);
                $imageName = basename((string) parse_url($imageUrl, PHP_URL_PATH));
                if ($host === $ip && $imageName !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $imageName)) {
                    $imageData = @file_get_contents($imageUrl, false, $context);
                    if ($imageData !== false) {
                        @file_put_contents($iconDir . '/' . $imageName, $imageData);
                    }
                } else {
                    $imageName = '';
                }
            }

            if (array_key_exists('label', $inputs) && !empty(trim($inputs["label"])) && isset($inputs['id'])) {
                log::add('WebOStvLG', 'debug', '| NEW INPUT FOUND:' . $inputs["label"]);
                $webosTvCmd = $this->getCmd(null, $inputs["label"]);
                if (!is_object($webosTvCmd)) {
                    $webosTvCmd = new WebOStvLGCmd();
                    $webosTvCmd->setName(__($inputs["label"], __FILE__));
                    $webosTvCmd->setEqLogic_id($this->getId());
                    $webosTvCmd->setLogicalId($inputs["label"]);
                    $webosTvCmd->setType('action');
                    $webosTvCmd->setSubType('other');
                }
                if ($imageName !== '') {
                    $webosTvCmd->setConfiguration('dashicon', $imageName);
                }
                $webosTvCmd->setConfiguration('request', '--name "' . $this->getName() . '" --ssl setInput ' . $inputs["id"]);
                $webosTvCmd->setConfiguration('parameters', 'Passer sur l entree ' . $inputs["label"]);
                $webosTvCmd->setConfiguration('group', 'inputs');
                $webosTvCmd->save();
            }
        }
    }

    public function addChannels() {
        $payload = $this->tvPayload('listChannels');
        if (!isset($payload['channelList']) || !is_array($payload['channelList'])) {
            return;
        }
        foreach ($payload['channelList'] as $inputs) {
            if (empty($inputs["channelName"]) || !isset($inputs['channelId'])) {
                continue;
            }
            $WebOStvLGCmd = $this->getCmd(null, $inputs["channelName"]);
            if (!is_object($WebOStvLGCmd)) {
                $WebOStvLGCmd = new WebOStvLGCmd();
                $WebOStvLGCmd->setName(__($inputs["channelName"], __FILE__));
                $WebOStvLGCmd->setEqLogic_id($this->getId());
                $WebOStvLGCmd->setLogicalId($inputs["channelName"]);
                $WebOStvLGCmd->setType('action');
                $WebOStvLGCmd->setSubType('other');
            } else {
                if ($WebOStvLGCmd->getConfiguration('group') != "" && $WebOStvLGCmd->getConfiguration('group') != 'channels') {
                    continue;
                }
            }
            $chaine = str_replace("'", " ", $inputs["channelName"]);
            $chaines = str_replace(" ", "_", $chaine);
            if (substr($chaines, 0, 2) == "F3") {
                $WebOStvLGCmd->setConfiguration('dashicon', 'France_3');
            } else {
                $WebOStvLGCmd->setConfiguration('dashicon', $chaines);
            }
            $WebOStvLGCmd->setConfiguration('request', '--name "' . $this->getName() . '" --ssl setTVChannel ' . $inputs["channelId"]);
            $WebOStvLGCmd->setConfiguration('parameters', 'Mettre la chaine ' . (isset($inputs["channelNumber"]) ? $inputs["channelNumber"] : ''));
            $WebOStvLGCmd->setConfiguration('group', 'channels');
            $WebOStvLGCmd->save();
        }
    }

    public function postAjax() {
        if (!$this->getId())
            return;

        if ($this->getConfiguration('has_remote') == 1) {
            $this->loadCmdFromConf('remote');
        } else {
            foreach (cmd::searchConfigurationEqLogic($this->getId(), 'remote') as $cmd) {
                if (is_object($cmd)) {
                    $cmd->remove();
                }
            }
        }

        if ($this->getConfiguration('has_medias') == 1) {
            $this->loadCmdFromConf('medias');
        } else {
            foreach (cmd::searchConfigurationEqLogic($this->getId(), 'medias') as $cmd) {
                if (is_object($cmd)) {
                    $cmd->remove();
                }
            }
        }

        if ($this->getConfiguration('has_base') == 1) {
            $this->loadCmdFromConf('base');
        } else {
            foreach (cmd::searchConfigurationEqLogic($this->getId(), 'base') as $cmd) {
                if (is_object($cmd)) {
                    $cmd->remove();
                }
            }
        }

        /* Les listes viennent de la TV : on ne les interroge que si elle repond (TV eteinte ou non appairee = on saute). */
        $tvReady = false;
        $needsTv = ($this->getConfiguration('has_apps') == 1 || $this->getConfiguration('has_inputs') == 1 || $this->getConfiguration('has_channels') == 1);
        if ($needsTv && $this->getIp() !== '') {
            $probe = self::lgtv($this->getIp(), array('getPowerState'), 12);
            $tvReady = ($probe['code'] === 0);
            if (!$tvReady) {
                log::add('WebOStvLG', 'warning', 'TV non joignable pour lister applications/entrées/chaînes (' . self::describeFailure($probe) . '). Allumez la TV, vérifiez l\'appairage puis enregistrez à nouveau.');
            }
        }

        if ($this->getConfiguration('has_apps') == 1) {
            if ($tvReady) {
                $this->addApps();
            }
        } else {
            foreach (cmd::searchConfigurationEqLogic($this->getId(), 'apps') as $cmd) {
                if (is_object($cmd)) {
                    $cmd->remove();
                }
            }
        }

        if ($this->getConfiguration('has_inputs') == 1) {
            if ($tvReady) {
                $this->addInputs();
            }
        } else {
            foreach (cmd::searchConfigurationEqLogic($this->getId(), 'inputs') as $cmd) {
                if (is_object($cmd)) {
                    $cmd->remove();
                }
            }
        }

        if ($this->getConfiguration('has_channels') == 1) {
            if ($tvReady) {
                $this->addChannels();
            }
        } else {
            foreach (cmd::searchConfigurationEqLogic($this->getId(), 'channels') as $cmd) {
                if (is_object($cmd)) {
                    $cmd->remove();
                }
            }
        }

        $state = $this->getCmd(null, 'etat');
        if (!is_object($state)) {
            $state = new WebOStvLGCmd();
            $state->setLogicalId('etat');
            $state->setIsVisible(1);
            $state->setName(__('Etat', __FILE__));
        }
        $state->setType('info');
        $state->setSubType('string');
        $state->setIsHistorized(1);
        $state->setConfiguration('group', 'custom');
        $state->setTemplate('dashboard', 'defaut');
        $state->setTemplate('mobile', 'defaut');
        $state->setEqLogic_id($this->getId());
        $state->save();
    }

    public function preSave() {
    }

    public function postSave() {}

    public function postInsert() {}

    public function toHtml($_version = 'dashboard') {
        if ($this->getIsEnable() != 1) {
            return '';
        }
        if (!$this->hasRight('r')) {
            return '';
        }

        $replace = $this->preToHtml($_version);
        if (!is_array($replace)) {
            return $replace;
        }
        $_version = jeedom::versionAlias($_version);

        $groups_template = array();
        $group_names = $this->getGroups();
        foreach ($group_names as $group) {
            $groups_template[$group] = getTemplate('core', $_version, $group, 'WebOStvLG');
            $replace['#group_' . $group . '#'] = '';
        }
        $html_groups = array();
        if ($this->getIsEnable()) {
            foreach ($this->getCmd() as $cmd) {
                $cmd_html = ' ';
                $group = $cmd->getConfiguration('group');

                if ($cmd->getIsVisible()) {
                    if ($cmd->getType() == 'info') {
                        continue;
                    } else {
                        $cmd_template = getTemplate('core', $_version, $group . '_cmd', 'WebOStvLG');

                        ($cmd->getDisplay('icon') != '') ? $icon = $cmd->getDisplay('icon') : $icon = $cmd->getConfiguration('dashicon');

                        $cmd_replace = array(
                            '#id#' => $cmd->getId(),
                            '#name#' => $cmd->getName(),
                            '#dashicon#' => $icon,
                            '#Link#' => $cmd->getConfiguration('link'),
                        );

                        $cmd_html = template_replace($cmd_replace, $cmd_template);
                        if ($cmd->getSubType() == "slider") {
                            $audioStatus = $this->getCmd(null, 'audioStatus');
                            if (is_object($audioStatus)) {
                                $cmd->setConfiguration('lastCmdValue', $audioStatus->execCmd());

                                $this->save();
                            }
                            $cmd_html = $cmd->toHtml();
                        }
                    }
                    if (isset($html_groups[$group])) {
                        $html_groups[$group]++;
                        $html_groups[$group] .= $cmd_html;
                    } else {
                        $html_groups[$group] = $cmd_html;
                    }
                }
                $cmd_replace = array('#' . strtolower($cmd->getName()) . '#' => $cmd_html);
                $groups_template[$group] = template_replace($cmd_replace, $groups_template[$group]);
            }
        }
        $replace['#cmd#'] = "";
        $keys = array_keys($html_groups);
        foreach ($html_groups as $group => $html_cmd) {
            $group_template = $groups_template[$group];
            $group_replace = array(
                '#cmd#' => $html_cmd,
            );
            $replace['#group_' . $group . '#'] .= template_replace($group_replace, $group_template);
        }
        $parameters = $this->getDisplay('parameters');

        if (is_array($parameters)) {
            foreach ($parameters as $key => $value) {
                $replace['#' . $key . '#'] = $value;
            }
        }

        $state = $this->getCmd(null, 'etat');

        if (is_object($state)) {
            $replace['#state#'] = $state->execCmd();
        }

        return template_replace($replace, getTemplate('core', $_version, 'eqLogic', 'WebOStvLG'));
    }

    public static function event() {
        $cmd = WebOStvLGCmd::byId(init('id'));

        if (!is_object($cmd)) {
            throw new Exception('Commande ID virtuel inconnu : ' . init('id'));
        }

        $value = init('value');

        if ($cmd->getEqLogic()->getEqType_name() != 'WebOStvLG') {
            throw new Exception(__('La cible de la commande WebOStvLG n\'est pas un équipement de type WebOStvLG', __FILE__));
        }

        $cmd->event($value);

        $cmd->setConfiguration('valeur', $value);
        log::add('WebOStvLG', 'debug', 'set:' . $cmd->getName() . ' to ' . $value);
        $cmd->save();
    }
}

class WebOStvLGCmd extends cmd {

    public function execute($_options = null) {
        if ($this->getType() != 'action') {
            return;
        }
        $WebOStvLG = $this->getEqLogic();
        $ip = $WebOStvLG->getIp();
        if ($ip === '') {
            throw new Exception(__('Adresse IP de la TV absente ou invalide', __FILE__));
        }
        $mac = trim((string) $WebOStvLG->getConfiguration('mac'));
        $request = (string) $this->getConfiguration('request');

        // Reveil : la requete est l'adresse MAC de la TV
        if (preg_match('/^([0-9A-Fa-f]{2}[:-]){5}[0-9A-Fa-f]{2}$/', trim($request))) {
            $args = array('wol', trim($request));
        } else {
            $args = WebOStvLG::legacyArgs($request);
        }
        if (count($args) === 0) {
            log::add('WebOStvLG', 'warning', 'Commande "' . $this->getName() . '" sans requete.');
            return;
        }

        // Valeurs saisies par l'utilisateur : passees comme arguments, jamais interpretees par un shell
        $message = null;
        if ($this->getSubType() == 'message') {
            if ($this->getConfiguration('group') != 'custom') {
                if (!isset($_options['message']) || $_options['message'] === '' || $_options['message'] === null) {
                    log::add('WebOStvLG', 'debug', 'Message vide, rien a envoyer.');
                    return;
                }
                $message = (string) $_options['message'];
            }
        }
        $slider = null;
        if ($this->getSubType() == 'slider') {
            if (!isset($_options['slider'])) {
                return;
            }
            $slider = (string) (int) $_options['slider'];
        }
        foreach ($args as $i => $token) {
            if ($message !== null) {
                $token = str_replace('#message#', $message, $token);
            }
            if ($slider !== null) {
                $token = str_replace('#slider#', $slider, $token);
            }
            $args[$i] = $token;
        }

        $result = WebOStvLG::lgtv($ip, $args, 15, array('mac' => $mac));
        $label = implode(' ', array_slice($args, 0, 1));
        if ($result['code'] === 0) {
            log::add('WebOStvLG', 'debug',  $this->getName() . ' (' . $label . ') : ok');
        } elseif ($result['code'] === 3) {
            log::add('WebOStvLG', 'error', $this->getName() . ' : TV non appairée. Ouvrez la page de l\'équipement et cliquez sur « Appairer la TV ».');
        } else {
            // Une TV éteinte ne doit pas faire échouer un scénario : on journalise sans lever d'exception.
            log::add('WebOStvLG', 'warning', $this->getName() . ' (' . $label . ') : ' . WebOStvLG::describeFailure($result));
        }
    }
}
?>
