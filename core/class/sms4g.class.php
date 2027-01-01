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
require_once __DIR__  . '/../../../../core/php/core.inc.php';

class sms4g extends eqLogic {
	/*     * ***********************Méthode static*************************** */

	const PYTHON3_PATH = __DIR__ . '/../../resources/venv/bin/python3';
	const PYENV_PATH = '/opt/pyenv/bin/pyenv';
	/** Port du démon par défaut (ordres de Jeedom) */
	const SOCKET_PORT = '61115';
	/** Limite d'attente du démarrage du démon, en secondes */
	private const DAEMON_START_TIMEOUT = 30;
	// Ce qu'un APN peut contenir (lettres, chiffres, points et tirets) ; vide = fourni par l'opérateur. Rien d'autre ne doit
	// atteindre la commande AT, où l'APN est écrit entre guillemets (le démon applique la même règle)
	const APN_PATTERN = '/^[A-Za-z0-9.-]{0,100}$/';

	public static $_encryptConfigKey = array('pin');

	public static function backupExclude() {
		return [
			'resources/venv'
		];
	}

	public static function getPluginVersion() {
		$pluginVersion = '0.0.0';
		$infoFile = dirname(__FILE__) . '/../../plugin_info/info.json';
		if (!file_exists($infoFile)) {
			log::add('sms4g', 'warning', '[Plugin-Version] fichier info.json manquant');
			return $pluginVersion;
		}
		$data = json_decode(file_get_contents($infoFile), true);
		if (is_array($data) && isset($data['pluginVersion'])) {
			$pluginVersion = $data['pluginVersion'];
		}
		return $pluginVersion;
	}

	public static function getPythonVersion() {
		$pythonVersion = '0.0.0';
		try {
			if (file_exists(self::PYTHON3_PATH)) {
				$pythonVersion = exec(system::getCmdSudo() . self::PYTHON3_PATH . " --version 2>&1 | awk '{ print $2 }'");
				config::save('pythonVersion', $pythonVersion, 'sms4g');
			} else {
				log::add('sms4g', 'error', '[Python-Version] Python File :: KO');
			}
		} catch (\Exception $e) {
			log::add('sms4g', 'error', '[Python-Version] Erreur : ' . $e->getMessage());
		}
		log::add('sms4g', 'info', '[Python-Version] PythonVersion :: ' . $pythonVersion);
		return $pythonVersion;
	}

	public static function getPyEnvVersion() {
		$pyenvVersion = '0.0.0';
		try {
			if (file_exists(self::PYENV_PATH)) {
				$pyenvVersion = exec(system::getCmdSudo() . self::PYENV_PATH . " --version | awk '{ print $2 }'");
				config::save('pyenvVersion', $pyenvVersion, 'sms4g');
			} elseif (file_exists(self::PYTHON3_PATH)) {
				$pythonPyEnvInUse = (exec(system::getCmdSudo() . 'dirname $(readlink ' . self::PYTHON3_PATH . ') | grep -Ewc "opt/pyenv"') == 1) ? true : false;
				if (!$pythonPyEnvInUse) {
					$pyenvVersion = "-";
					config::save('pyenvVersion', $pyenvVersion, 'sms4g');
				}
			} else {
				log::add('sms4g', 'error', '[PyEnv-Version] PyEnv File :: KO');
			}
		} catch (\Exception $e) {
			log::add('sms4g', 'error', '[PyEnv-Version] Erreur : ' . $e->getMessage());
		}
		log::add('sms4g', 'info', '[PyEnv-Version] PyEnvVersion :: ' . $pyenvVersion);
		return $pyenvVersion;
	}

	/**
	 * Vérifie l'état de ModemManager (service système de gestion des modems pour l'accès Internet,
	 * sans rapport avec l'envoi/réception de SMS, mais qui peut
	 * entrer en conflit avec l'accès au port série du modem lors d'un (re)branchement USB).
	 *
	 * @return array{installed: bool, active: bool, enabled: bool}
	 */
	public static function checkModemManagerStatus() {
		$result = array('installed' => false, 'active' => false, 'enabled' => false);
		$unitFiles = exec(system::getCmdSudo() . 'systemctl list-unit-files ModemManager.service 2>/dev/null | grep -c ModemManager');
		$result['installed'] = (trim((string) $unitFiles) !== '0' && $unitFiles !== false);
		if (!$result['installed']) {
			return $result;
		}
		$activeState = trim((string) exec(system::getCmdSudo() . 'systemctl is-active ModemManager 2>/dev/null'));
		$result['active'] = ($activeState === 'active');
		$enabledState = trim((string) exec(system::getCmdSudo() . 'systemctl is-enabled ModemManager 2>/dev/null'));
		$result['enabled'] = ($enabledState === 'enabled');
		return $result;
	}

	/**
	 * Désactive et arrête ModemManager (systemctl disable --now).
	 *
	 * @return bool true si la commande s'est terminée avec succès
	 */
	public static function disableModemManager() {
		exec(system::getCmdSudo() . 'systemctl disable --now ModemManager 2>&1', $output, $returnVar);
		log::add('sms4g', 'info', '[ModemManager][Désactivation] ' . implode(' | ', $output));
		return $returnVar === 0;
	}

	public static function getPythonDepFromRequirements() {
		$pythonDepString = '';
		$pythonDepNum = 0;
		try {
			if (!file_exists(dirname(__FILE__) . '/../../resources/requirements.txt')) {
				log::add('sms4g', 'error', '[Python-Dep] Fichier requirements.txt manquant');
				config::save('pythonDepString', $pythonDepString, 'sms4g');
				config::save('pythonDepNum', $pythonDepNum, 'sms4g');
				return false;
			}
			$data = file_get_contents(dirname(__FILE__) . '/../../resources/requirements.txt');
			if (!is_string($data)) {
				log::add('sms4g', 'error', '[Python-Dep] Impossible de lire le fichier requirements.txt');
				config::save('pythonDepString', $pythonDepString, 'sms4g');
				config::save('pythonDepNum', $pythonDepNum, 'sms4g');
				return false;
			}
			$lines = explode("\n", $data);
			$packages = array();
			foreach ($lines as $line) {
				$line = trim($line);
				if ($line === '' || str_starts_with($line, '#')) {
					continue; // Ignore les lignes vides et les commentaires
				}
				// Retire les extras [async], [dev], etc.
				$line = preg_replace('/\[[^\]]*\]/', '', $line);
				// Normalise le nom du package pour regex : remplace - ou _ par [-_] (pour supporter les incohérences pip)
				if (preg_match('/^([a-zA-Z0-9_-]+)(.*)$/', $line, $matches)) {
					$packageName = preg_replace('/[-_]/', '[-_]', $matches[1]);
					$versionPart = $matches[2]; // ==0.4.4, >=1.0, etc.
					$packages[] = $packageName . $versionPart;
				}
			}
			$packages = array_unique($packages);
			$pythonDepString = join("|", $packages);
			$pythonDepNum = count($packages);

			if (config::byKey('pythonDepString', 'sms4g') != $pythonDepString) {
				config::save('pythonDepString', $pythonDepString, 'sms4g');
			}
			if (config::byKey('pythonDepNum', 'sms4g', 0) != $pythonDepNum) {
				config::save('pythonDepNum', $pythonDepNum, 'sms4g');
			}
		} catch (\Exception $e) {
			log::add('sms4g', 'debug', '[Python-Dep] Get requirements.txt ERROR :: ' . $e->getMessage());
			return false;
		}
		log::add('sms4g', 'debug', '[Python-Dep] Validated dependencies regex : ' . $pythonDepString . " / Expected packages count : " . $pythonDepNum);

		return true;
	}

	public static function dependancy_install() {
		log::remove(__CLASS__ . '_update');

		$script_sysUpdates = 0;
		$script_restorePyEnv = 0;
		$script_restoreVenv = 0;

		if (config::byKey('debugInstallUpdates', 'sms4g') === '1') {
			$script_sysUpdates = 1;
			config::save('debugInstallUpdates', '0', 'sms4g');
		}
		if (config::byKey('debugRestorePyEnv', 'sms4g') === '1') {
			$script_restorePyEnv = 1;
			config::save('debugRestorePyEnv', '0', 'sms4g');
		}
		if (config::byKey('debugRestoreVenv', 'sms4g') === '1') {
			$script_restoreVenv = 1;
			config::save('debugRestoreVenv', '0', 'sms4g');
		}

		return array('script' => __DIR__ . '/../../resources/install_#stype#.sh ' . jeedom::getTmpFolder(__CLASS__) . '/dependency' . ' ' . $script_sysUpdates . ' ' . $script_restorePyEnv . ' ' . $script_restoreVenv, 'log' => log::getPathToLog(__CLASS__ . '_update'));
	}

	public static function dependancy_info() {
		$return = array();
		$return['log'] = log::getPathToLog(__CLASS__ . '_update');
		$return['progress_file'] = jeedom::getTmpFolder(__CLASS__) . '/dependency';

		if (file_exists(jeedom::getTmpFolder(__CLASS__) . '/dependency')) {
			$return['state'] = 'in_progress';
		} else {
			if (exec(system::getCmdSudo() . system::get('cmd_check') . '-Ec "python3\-requests|python3\-setuptools|python3\-dev|python3\-venv"') < 4) {
				$return['state'] = 'nok';
				log::add(__CLASS__, 'debug', '[Python-Dep] System packages missing (python3-requests, python3-setuptools, python3-dev, or python3-venv)');
			} elseif (!file_exists(self::PYTHON3_PATH)) {
				$return['state'] = 'nok';
				log::add(__CLASS__, 'debug', '[Python-Dep] Python venv executable not found at: ' . self::PYTHON3_PATH);
			} else {
				$expectedCount = config::byKey('pythonDepNum', 'sms4g', 0, true);
				$pythonDepString = config::byKey('pythonDepString', 'sms4g', '', true);

				$cmd = self::PYTHON3_PATH . ' -m pip --no-cache-dir freeze | grep -Ewci "' . $pythonDepString . '"';
				$foundCount = exec($cmd);

				if ($foundCount < $expectedCount) {
					$return['state'] = 'nok';
					log::add(__CLASS__, 'debug', '[Python-Dep] Missing Dependencies. Found: ' . $foundCount . ' / Expected: ' . $expectedCount);
					log::add(__CLASS__, 'debug', '[Python-Dep] Regex used: ' . $pythonDepString);
					$pipFreeze = shell_exec(self::PYTHON3_PATH . ' -m pip --no-cache-dir freeze');
					log::add(__CLASS__, 'debug', '[Python-Dep] Pip Freeze Output: ' . str_replace(PHP_EOL, ' | ', trim($pipFreeze)));
				} else {
					$return['state'] = 'ok';
					log::add(__CLASS__, 'debug', '[Python-Dep] Dependencies installed. State : OK');
				}
			}
		}
		return $return;
	}

	private static function daemonPidFile(): string {
		return jeedom::getTmpFolder('sms4g') . '/deamon.pid'; // ne PAS modifier
	}

	/**
	 * Numéro du démon démarré (son fichier PID est écrit une fois le démarrage réussi), 0 s'il ne tourne pas.
	 */
	private static function daemonPid(): int {
		$pid = (int)@file_get_contents(self::daemonPidFile());
		return $pid > 0 && @posix_getsid($pid) !== false ? $pid : 0;
	}

	/**
	 * Clé API du plugin envoyée par le démon dans l'en-tête X-Api-Key.
	 */
	public static function checkCallbackApiKey(): bool {
		return jeedom::apiAccess($_SERVER['HTTP_X_API_KEY'] ?? '', __CLASS__);
	}

	public static function deamon_info() {
		$return = array();
		$return['log'] = 'sms4g';
		$return['state'] = self::daemonPid() > 0 ? 'ok' : 'nok';
		$return['launchable'] = 'ok';
		$port = config::byKey('port', 'sms4g');
		if ($port == 'none' || $port == '') {
			$return['launchable'] = 'nok';
			$return['launchable_message'] = __("Le port n'est pas configuré", __FILE__);
		} else {
			// Chemin réel du port choisi, vide s'il est introuvable (modem débranché, port renommé)
			$port = jeedom::getUsbMapping($port);
			if (!file_exists($port)) {
				$return['launchable'] = 'nok';
				$return['launchable_message'] = __('Port du modem introuvable : vérifiez que le modem est branché', __FILE__);
			} elseif (!is_readable($port) || !is_writable($port)) {
				// Compte de Jeedom hors du groupe dialout (installation non standard) : il devient propriétaire du port, et lui
				// seul obtient l'accès (moindre droit). Rien n'est lancé quand l'accès existe déjà
				$account = posix_getpwuid(posix_geteuid());
				if (is_array($account)) {
					exec(system::getCmdSudo() . 'chown ' . escapeshellarg($account['name']) . ' ' . escapeshellarg($port) . ' > /dev/null 2>&1');
					clearstatcache(true, $port);
				}
				if (!is_readable($port) || !is_writable($port)) {
					$return['launchable'] = 'nok';
					$return['launchable_message'] = __("Jeedom n'a pas accès au port du modem", __FILE__);
				}
			}
		}
		// Erreur définitive du modem (PIN, PUK, mode PDU) : pas de relance tant que la configuration n'est pas enregistrée
		// (postConfig_pin). La gestion automatique du démon n'est jamais désactivée
		if ($return['launchable'] == 'ok') {
			$fatalError = self::fatalModemErrorText(config::byKey('fatalModemError', 'sms4g', ''));
			if ($fatalError !== null) {
				$return['launchable'] = 'nok';
				$return['launchable_message'] = $fatalError;
			}
		}
		return $return;
	}

	/**
	 * Erreur définitive du modem (aucune nouvelle tentative ne la corrige, un PIN refusé répété bloque même la SIM) :
	 * la cause et ce qu'il faut faire, ou null pour toute autre erreur.
	 *
	 * @param mixed $_errorType nom de l'exception du démon (errorType)
	 * @return string|null
	 */
	private static function fatalModemErrorText($_errorType) {
		return match ($_errorType) {
			'IncorrectPinError' => __('Code PIN refusé par la carte SIM : corrigez-le dans la configuration, puis enregistrez', __FILE__),
			'PinRequiredError' => __('La carte SIM demande un code PIN : renseignez-le dans la configuration, puis enregistrez', __FILE__),
			'PukRequiredError' => __('Carte SIM bloquée (code PUK requis) : débloquez-la dans un téléphone, puis enregistrez la configuration', __FILE__),
			'PduModeNotSupportedError' => __('Modem incompatible (mode PDU non pris en charge) : changez de modem, puis enregistrez la configuration', __FILE__),
			default => null,
		};
	}

	/**
	 * Enregistrement de la configuration (appelé par le Core à chaque enregistrement, même sans changement du PIN) :
	 * lève le blocage d'une erreur définitive du modem, le démon peut de nouveau être lancé.
	 */
	public static function postConfig_pin($_value) {
		config::remove('fatalModemError', 'sms4g');
		message::removeByPluginLogicalId('sms4g', 'sms4gFatalModemError');
	}

	public static function deamon_start() {
		// Toujours, même si le démon est vu arrêté : un démon sans fichier PID garderait le port, et aucun autre ne pourrait démarrer
		self::deamon_stop();
		self::getPyEnvVersion();
		self::getPythonVersion();
		$deamon_info = self::deamon_info();
		if ($deamon_info['launchable'] != 'ok') {
			throw new Exception(__('Veuillez vérifier la configuration', __FILE__));
		}
		try {
			self::manageModemEquipment();
		} catch (\Exception $e) {
			log::add('sms4g', 'error', '[MODEM] Création de l\'équipement virtuel Modem impossible : ' . $e->getMessage());
		}
		$cmd = self::daemonCommand();
		// Masque apikey, PIN et numéro uniquement dans le log (la commande exécutée ci-dessous garde les vraies valeurs)
		log::add('sms4g', 'info', 'Lancement démon sms4g : ' . self::maskSecrets($cmd));
		$launched = (int)exec($cmd . ' & echo $!');
		$deadline = microtime(true) + self::DAEMON_START_TIMEOUT;
		while (self::daemonPid() === 0) {
			// Démon déjà terminé : échec, ou port pris par un autre lancé au même moment, qui finit de démarrer
			if (@posix_getsid($launched) === false) {
				$deadline = min($deadline, microtime(true) + 5);
			}
			if (microtime(true) >= $deadline) {
				$conflict = self::portConflict();
				log::add('sms4g', 'error', $conflict ?? __('Impossible de lancer le démon, vérifiez le log', __FILE__),
					$conflict === null ? 'unableStartDeamon' : 'unableStartDeamon::port');
				return false;
			}
			usleep(200000);
		}
		message::removeAll('sms4g', 'unableStartDeamon', true);
		return true;
	}

	/**
	 * Port du démon déjà pris par un autre plugin ou un autre programme : message qui donne son nom, jamais sa ligne de commande, qui peut
	 * contenir un secret. null si le port n'est pas en cause.
	 */
	private static function portConflict(): ?string {
		$port = (int)config::byKey('socketport', 'sms4g', self::SOCKET_PORT);
		// Même ouverture que celle du démon
		$socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
		if ($socket === false) {
			return null;
		}
		socket_set_option($socket, SOL_SOCKET, SO_REUSEADDR, 1);
		$inUse = !@socket_bind($socket, '127.0.0.1', $port) && socket_last_error($socket) === SOCKET_EADDRINUSE;
		socket_close($socket);
		if (!$inUse) {
			return null;
		}
		// Seuls les numéros des processus sont écrits sur la sortie, le premier suffit
		$pid = (int)exec(system::getCmdSudo() . 'fuser ' . $port . '/tcp 2>/dev/null');
		if (preg_match('~/plugins/([\w-]+)/~', (string)@file_get_contents('/proc/' . $pid . '/cmdline'), $match) === 1) {
			if ($match[1] === 'sms4g') {
				return null; // démon lancé au même moment, encore en cours de démarrage
			}
			return sprintf(__("Le port %s (Port socket interne) est déjà utilisé par le plugin « %s » : changez le port de l'un des deux plugins", __FILE__), $port, $match[1]);
		}
		$program = trim((string)@file_get_contents('/proc/' . $pid . '/comm'));
		if ($program !== '') {
			return sprintf(__("Le port %s (Port socket interne) est déjà utilisé par le programme « %s » : changez le port de l'un des deux", __FILE__), $port, $program);
		}
		return sprintf(__("Le port %s (Port socket interne) est déjà utilisé par un autre programme : changez le port de l'un des deux", __FILE__), $port);
	}

	/**
	 * Commande de lancement du démon, sa sortie écrite dans son log. Contient des secrets : jamais journalisée sans maskSecrets().
	 */
	private static function daemonCommand(): string {
		$port = config::byKey('port', 'sms4g');
		$port = jeedom::getUsbMapping($port);
		$sms_path = realpath(__DIR__ . '/../../resources/sms4gd');
		$cmd = self::PYTHON3_PATH . " {$sms_path}/sms4gd.py";
		$cmd .= ' --device ' . $port;
		$cmd .= ' --loglevel ' . log::convertLogLevel(log::getLogLevel('sms4g'));
		$cmd .= ' --socketport ' . config::byKey('socketport', 'sms4g', self::SOCKET_PORT);
		$cmd .= ' --serialrate ' . config::byKey('serialRate', 'sms4g');
		$cmd .= ' --pin ' . config::byKey('pin', 'sms4g', 'None');
		$cmd .= ' --smsc ' . config::byKey('smsc', 'sms4g', 'None');
		$cmd .= ' --force4g ' . ((config::byKey('force4gOnly', 'sms4g') == 1) ? 'yes' : 'no');
		$cmd .= ' --diagnostic ' . ((config::byKey('diagMode', 'sms4g', 0) == 1) ? 'yes' : 'no');
		$cmd .= ' --maskpdu ' . ((config::byKey('maskPdu', 'sms4g', 0) == 1) ? 'yes' : 'no');
		$cmd .= ' --cycle ' . config::byKey('cycle', 'sms4g');
		$cmd .= ' --deliveryreport ' . ((config::byKey('deliveryReport', 'sms4g', 0) == 1) ? 'yes' : 'no');
		$cmd .= ' --reconnectbasedelay ' . config::byKey('reconnectBaseDelay', 'sms4g', 5);
		$cmd .= ' --reconnectmaxdelay ' . config::byKey('reconnectMaxDelay', 'sms4g', 300);
		$cmd .= ' --reconnectmaxattempts ' . config::byKey('reconnectMaxAttempts', 'sms4g', 10);
		$cmd .= ' --concatpartsttl ' . config::byKey('concatPartsTtl', 'sms4g', 300);
		// Durée de vie d'un SMS en file : réglée en minutes (1 au minimum), donnée au démon en secondes
		$cmd .= ' --smsttl ' . (max(1, (int) config::byKey('smsTtl', 'sms4g', 60)) * 60);
		$cmd .= ' --messagepause ' . self::numericSetting('messagePause');
		$cmd .= ' --replydelay ' . self::numericSetting('replyDelay');
		// Auto-test (heures, 0 = aucun ; le démon relève une valeur trop basse à 1 h) ; le numéro de la SIM est nettoyé : il finit dans une commande shell
		$cmd .= ' --selftest ' . self::numericSetting('selfTestHours');
		$ownNumber = preg_replace('/[^0-9+]/', '', (string) config::byKey('ownNumber', 'sms4g', ''));
		$cmd .= ' --ownnumber ' . (($ownNumber != '') ? $ownNumber : 'None');
		$cmd .= ' --autorestart ' . ((config::byKey('selfTestRestart', 'sms4g', 0) == 1) ? 'yes' : 'no');
		$cmd .= ' --callback ' . network::getNetworkAccess('internal', 'http:127.0.0.1:port:comp') . '/plugins/sms4g/core/php/jeesms4g.php';
		$cmd .= ' --apikey ' . jeedom::getApiKey('sms4g');
		$cmd .= ' --pid ' . self::daemonPidFile();
		return $cmd . ' >> ' . log::getPathToLog('sms4gd') . ' 2>&1';
	}

	/**
	 * Réglage numérique donné au démon : nombre positif ou nul, point décimal (jamais la virgule d'une saisie
	 * française ni celle d'une locale), 0 si la valeur n'est pas un nombre.
	 *
	 * @param string $_key clé de configuration du plugin
	 * @return string
	 */
	private static function numericSetting($_key) {
		$value = str_replace(',', '.', trim((string) config::byKey($_key, 'sms4g', '0')));
		if (!is_numeric($value) || (float) $value <= 0) {
			return '0';
		}
		return rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.');
	}

	public static function deamon_stop() {
		$pid = self::daemonPid();
		if ($pid > 0) {
			system::kill($pid, false); // SIGTERM seul, sans SIGKILL immédiat : le démon s'arrête proprement
			for ($i = 0; $i < 30 && @posix_getsid($pid) !== false; $i++) {
				usleep(100000); // Attend max 3s que le processus meure
			}
		}
		@unlink(self::daemonPidFile());
		system::kill('sms4gd.py'); // Démon bloqué, en cours de démarrage ou sans fichier PID
		self::releaseModemPort();
	}

	/**
	 * Modem dédié au plugin : un autre programme qui utilise son port est arrêté, et son nom écrit dans le log. Un port série n'est pas un
	 * verrou : le démon démarrerait, mais ses échanges avec le modem se mélangeraient à ceux de l'autre programme.
	 */
	private static function releaseModemPort(): void {
		$port = config::byKey('port', 'sms4g');
		if ($port == 'none' || $port == '') {
			return;
		}
		$device = jeedom::getUsbMapping($port);
		if (!file_exists($device)) {
			return;
		}
		// Seuls les numéros des processus sont écrits sur la sortie
		$pids = preg_split('/\s+/', (string)exec(system::getCmdSudo() . 'fuser ' . escapeshellarg($device) . ' 2>/dev/null'), -1, PREG_SPLIT_NO_EMPTY);
		foreach ($pids as $pid) {
			$program = trim((string)@file_get_contents('/proc/' . (int)$pid . '/comm'));
			$command = (string)@file_get_contents('/proc/' . (int)$pid . '/cmdline');
			if ($program !== '' && !str_contains($command, 'sms4gd.py')) {
				log::add('sms4g', 'warning', '[MODEM] Programme « ' . $program . ' » arrêté : il utilisait le port du modem');
			}
		}
		system::fuserk($device);
	}

	/**
	 * Équipement virtuel « Modem » : crée l'équipement s'il n'existe pas, puis ses commandes manquantes
	 * (installation, mise à jour, démarrage du démon). Le Modem n'est pas un équipement SMS : il n'a ni numéros ni
	 * interactions, ses commandes sont toutes créées ici.
	 */
	public static function manageModemEquipment() {
		$modem = self::byLogicalId('modem', 'sms4g');
		if (!is_object($modem)) {
			log::add('sms4g', 'info', '[MODEM] Création de l\'équipement virtuel Modem');
			$modem = new sms4g();
			$modem->setLogicalId('modem');
			$modem->setName('Modem');
			$modem->setEqType_name('sms4g');
			$modem->setIsEnable(1);
			$modem->setIsVisible(1);
			$modem->save();
		}

		$orderCmd = 1;

		// online (info/binary) : 1 seulement quand le modem est connecté et enregistré sur le réseau
		$cmd = $modem->getCmd(null, 'online');
		if (!is_object($cmd)) {
			$cmd = new sms4gCmd();
			$cmd->setName(__('En Ligne', __FILE__));
			$cmd->setEqLogic_id($modem->getId());
			$cmd->setLogicalId('online');
			$cmd->setType('info');
			$cmd->setSubType('binary');
			$cmd->setIsVisible(1);
			$cmd->setIsHistorized(1);
			$cmd->setConfiguration('repeatEventManagement', 'always');
			$cmd->setOrder($orderCmd++);
			$cmd->save();
		} else {
			$orderCmd++;
		}

		// signal (info/numeric)
		$cmd = $modem->getCmd(null, 'signal');
		if (!is_object($cmd)) {
			$cmd = new sms4gCmd();
			$cmd->setName(__('Signal', __FILE__));
			$cmd->setEqLogic_id($modem->getId());
			$cmd->setLogicalId('signal');
			$cmd->setType('info');
			$cmd->setSubType('numeric');
			$cmd->setIsVisible(1);
			$cmd->setConfiguration('minValue', -1);
			$cmd->setConfiguration('maxValue', 31);
			$cmd->setTemplate('dashboard', 'core::tile');
			$cmd->setTemplate('mobile', 'core::tile');
			$cmd->setOrder($orderCmd++);
			$cmd->save();
		} else {
			$orderCmd++;
		}

		// signal_quality (info/string) : description du signal (excellent, bon, moyen, faible, aucun signal)
		$cmd = $modem->getCmd(null, 'signal_quality');
		if (!is_object($cmd)) {
			$cmd = new sms4gCmd();
			$cmd->setName(__('Qualité du signal', __FILE__));
			$cmd->setEqLogic_id($modem->getId());
			$cmd->setLogicalId('signal_quality');
			$cmd->setType('info');
			$cmd->setSubType('string');
			$cmd->setIsVisible(1);
			$cmd->setTemplate('dashboard', 'core::tile');
			$cmd->setTemplate('mobile', 'core::tile');
			$cmd->setOrder($orderCmd++);
			$cmd->save();
		} else {
			$orderCmd++;
		}

		// connection (info/string)
		$cmd = $modem->getCmd(null, 'connection');
		if (!is_object($cmd)) {
			$cmd = new sms4gCmd();
			$cmd->setName(__('Connexion', __FILE__));
			$cmd->setEqLogic_id($modem->getId());
			$cmd->setLogicalId('connection');
			$cmd->setType('info');
			$cmd->setSubType('string');
			$cmd->setIsVisible(1);
			$cmd->setTemplate('dashboard', 'core::line');
			$cmd->setTemplate('mobile', 'core::line');
			$cmd->setDisplay('forceReturnLineBefore', 1);
			$cmd->setDisplay('forceReturnLineAfter', 1);
			$cmd->setOrder($orderCmd++);
			$cmd->save();
		} else {
			$orderCmd++;
		}

		// operator (info/string)
		$cmd = $modem->getCmd(null, 'operator');
		if (!is_object($cmd)) {
			$cmd = new sms4gCmd();
			$cmd->setName(__('Opérateur', __FILE__));
			$cmd->setEqLogic_id($modem->getId());
			$cmd->setLogicalId('operator');
			$cmd->setType('info');
			$cmd->setSubType('string');
			$cmd->setIsVisible(0);
			$cmd->setTemplate('dashboard', 'core::line');
			$cmd->setTemplate('mobile', 'core::line');
			$cmd->setDisplay('forceReturnLineBefore', 1);
			$cmd->setDisplay('forceReturnLineAfter', 1);
			$cmd->setOrder($orderCmd++);
			$cmd->save();
		} else {
			$orderCmd++;
		}

		// connection_state (info/numeric) : 0 déconnecté, 1 reconnexion, 2 recherche opérateur, 3 connexion, 4 connecté
		$cmd = $modem->getCmd(null, 'connection_state');
		if (!is_object($cmd)) {
			$cmd = new sms4gCmd();
			$cmd->setName(__('Connexion (Code)', __FILE__));
			$cmd->setEqLogic_id($modem->getId());
			$cmd->setLogicalId('connection_state');
			$cmd->setType('info');
			$cmd->setSubType('numeric');
			$cmd->setIsVisible(0);
			$cmd->setIsHistorized(1);
			// Chaque changement d'état est historisé, même à valeur identique (plusieurs tentatives de reconnexion)
			$cmd->setConfiguration('repeatEventManagement', 'always');
			$cmd->setConfiguration('minValue', 0);
			$cmd->setConfiguration('maxValue', 4);
			$cmd->setTemplate('dashboard', 'core::tile');
			$cmd->setTemplate('mobile', 'core::tile');
			$cmd->setOrder($orderCmd++);
			$cmd->save();
		} else {
			$orderCmd++;
		}

		// at_command (action/message) : le message est la commande AT, le titre est le délai en secondes (facultatif)
		$cmd = $modem->getCmd(null, 'at_command');
		if (!is_object($cmd)) {
			$cmd = new sms4gCmd();
			$cmd->setName(__('Commande AT', __FILE__));
			$cmd->setEqLogic_id($modem->getId());
			$cmd->setLogicalId('at_command');
			$cmd->setType('action');
			$cmd->setSubType('message');
			$cmd->setIsVisible(0);
			$cmd->setConfiguration('interact::auto::disable', 1);
			$cmd->setDisplay('title_placeholder', __('Délai en secondes (facultatif)', __FILE__));
			$cmd->setDisplay('message_placeholder', __('Commande AT', __FILE__));
			$cmd->setOrder($orderCmd++);
			$cmd->save();
		} else {
			$orderCmd++;
		}

		// restart_modem (action/other) : redémarre le modem (commande propre au fabricant, AT+CFUN=1,1 en repli) ; masquée par défaut, avec confirmation dans l'interface
		$cmd = $modem->getCmd(null, 'restart_modem');
		if (!is_object($cmd)) {
			$cmd = new sms4gCmd();
			$cmd->setName(__('Redémarrer le modem', __FILE__));
			$cmd->setEqLogic_id($modem->getId());
			$cmd->setLogicalId('restart_modem');
			$cmd->setType('action');
			$cmd->setSubType('other');
			$cmd->setIsVisible(0);
			$cmd->setConfiguration('actionConfirm', 1);
			$cmd->setConfiguration('interact::auto::disable', 1);
			$cmd->setOrder($orderCmd++);
			$cmd->save();
		} else {
			$orderCmd++;
		}

		// self_test (action/other) : lance l'auto-test tout de suite (le résultat arrive dans « Dernier auto-test »)
		$cmd = $modem->getCmd(null, 'self_test');
		if (!is_object($cmd)) {
			$cmd = new sms4gCmd();
			$cmd->setName(__('Auto-test', __FILE__));
			$cmd->setEqLogic_id($modem->getId());
			$cmd->setLogicalId('self_test');
			$cmd->setType('action');
			$cmd->setSubType('other');
			$cmd->setIsVisible(0);
			$cmd->setConfiguration('interact::auto::disable', 1);
			$cmd->setOrder($orderCmd++);
			$cmd->save();
		} else {
			$orderCmd++;
		}

		// self_test_result (info/string) : résultat du dernier auto-test, toujours notifié même identique
		$cmd = $modem->getCmd(null, 'self_test_result');
		if (!is_object($cmd)) {
			$cmd = new sms4gCmd();
			$cmd->setName(__('Dernier auto-test', __FILE__));
			$cmd->setEqLogic_id($modem->getId());
			$cmd->setLogicalId('self_test_result');
			$cmd->setType('info');
			$cmd->setSubType('string');
			$cmd->setIsVisible(0);
			$cmd->setIsHistorized(1);
			$cmd->setConfiguration('repeatEventManagement', 'always');
			$cmd->setConfiguration('interact::auto::disable', 1);
			$cmd->setDisplay('forceReturnLineBefore', 1);
			$cmd->setDisplay('forceReturnLineAfter', 1);
			$cmd->setOrder($orderCmd++);
			$cmd->save();
		} else {
			$orderCmd++;
		}

		// at_status (info/string) : commande et code de fin de la console de diagnostic AT, toujours notifié même identique
		$cmd = $modem->getCmd(null, 'at_status');
		if (!is_object($cmd)) {
			$cmd = new sms4gCmd();
			$cmd->setName(__('Statut AT', __FILE__));
			$cmd->setEqLogic_id($modem->getId());
			$cmd->setLogicalId('at_status');
			$cmd->setType('info');
			$cmd->setSubType('string');
			$cmd->setIsVisible(0);
			$cmd->setConfiguration('repeatEventManagement', 'always');
			$cmd->setConfiguration('interact::auto::disable', 1);
			$cmd->setDisplay('forceReturnLineBefore', 1);
			$cmd->setDisplay('forceReturnLineAfter', 1);
			$cmd->setOrder($orderCmd++);
			$cmd->save();
		} else {
			$orderCmd++;
		}
		// at_response (info/string) : lignes d'information de la réponse du modem (sans le code de fin), toujours notifiées même identiques
		$cmd = $modem->getCmd(null, 'at_response');
		if (!is_object($cmd)) {
			$cmd = new sms4gCmd();
			$cmd->setName(__('Réponse AT', __FILE__));
			$cmd->setEqLogic_id($modem->getId());
			$cmd->setLogicalId('at_response');
			$cmd->setType('info');
			$cmd->setSubType('string');
			$cmd->setIsVisible(0);
			$cmd->setConfiguration('repeatEventManagement', 'always');
			$cmd->setConfiguration('interact::auto::disable', 1);
			$cmd->setDisplay('forceReturnLineBefore', 1);
			$cmd->setDisplay('forceReturnLineAfter', 1);
			$cmd->setOrder($orderCmd++);
			$cmd->save();
		} else {
			$orderCmd++;
		}
	}

	/**
	 * Qualité du signal en toutes lettres, à partir de la valeur CSQ (0 à 31, -1 si aucun signal) :
	 * seuils usuels des fabricants de modems.
	 */
	public static function getSignalQuality($_csq) {
		if ($_csq < 0 || $_csq > 31) {
			return __('aucun signal', __FILE__);
		}
		if ($_csq >= 20) {
			return __('excellent', __FILE__);
		}
		if ($_csq >= 15) {
			return __('bon', __FILE__);
		}
		if ($_csq >= 10) {
			return __('moyen', __FILE__);
		}
		return __('faible', __FILE__);
	}

	/**
	 * Résumé de l'état du modem pour le bouton « Vérifier » de la page de configuration : connexion, enregistrement
	 * sur le réseau et qualité du signal, à partir des commandes de l'équipement virtuel Modem (tenues à jour par le
	 * démon : pas d'interrogation du modem).
	 *
	 * @return array{level: string, message: string, network: array, signal: array} niveau d'alerte Jeedom (info,
	 *         warning, danger), message, et un indicateur (status ok / warn / ko / unknown, label) pour le réseau
	 *         et pour le signal
	 */
	public static function getModemStatus() {
		$network = array('status' => 'unknown', 'label' => __('Réseau', __FILE__));
		$signal = array('status' => 'unknown', 'label' => __('Signal', __FILE__));
		$deamonInfo = self::deamon_info();
		if ($deamonInfo['state'] != 'ok') {
			$message = __('Le démon n\'est pas démarré', __FILE__);
			return array('level' => 'danger', 'message' => $message, 'network' => array('status' => 'ko', 'label' => $message), 'signal' => $signal);
		}
		$modem = self::byLogicalId('modem', 'sms4g');
		if (!is_object($modem)) {
			$message = __('Équipement Modem introuvable : relancez le démon', __FILE__);
			return array('level' => 'danger', 'message' => $message, 'network' => array('status' => 'ko', 'label' => $message), 'signal' => $signal);
		}
		// Ces valeurs viennent du modem et de l'opérateur : elles sont affichées en HTML par la page
		$flags = ENT_QUOTES | ENT_SUBSTITUTE;
		$state = (int) $modem->getCmd(null, 'connection_state')->execCmd();
		$connection = htmlspecialchars((string) $modem->getCmd(null, 'connection')->execCmd(), $flags, 'UTF-8');
		$operator = htmlspecialchars((string) $modem->getCmd(null, 'operator')->execCmd(), $flags, 'UTF-8');
		$csq = (int) $modem->getCmd(null, 'signal')->execCmd();

		// connection_state : 0 déconnecté, 1 reconnexion, 2 recherche d'un opérateur, 3 connexion, 4 connecté
		if ($state == 0) {
			$message = __('Modem déconnecté', __FILE__);
			return array('level' => 'danger', 'message' => $message, 'network' => array('status' => 'ko', 'label' => $message), 'signal' => $signal);
		}
		if ($state == 1 || $state == 3) {
			$message = __('Modem non disponible pour le moment', __FILE__) . ' : ' . $connection;
			return array('level' => 'warning', 'message' => $message, 'network' => array('status' => 'warn', 'label' => $connection), 'signal' => $signal);
		}
		// Signal : CSQ de 0 à 31, -113 dBm + 2 dBm par point (norme GSM)
		$level = 'info';
		if ($csq < 0 || $csq > 31) {
			$signal = array('status' => 'warn', 'label' => __('Aucun signal', __FILE__));
			$signalMessage = $signal['label'];
			$level = 'warning';
		} else {
			$quality = self::getSignalQuality($csq);
			$detail = $csq . '/31 (' . (-113 + 2 * $csq) . ' dBm, ' . $quality . ')';
			$signalMessage = __('Signal', __FILE__) . ' : ' . $detail;
			$signal = array('status' => ($csq >= 10) ? 'ok' : 'warn', 'label' => $detail);
			if ($csq < 10) {
				$level = 'warning';
			}
		}
		if ($state == 2) {
			$message = __('Modem connecté mais non enregistré sur le réseau mobile (recherche d\'un opérateur)', __FILE__);
			return array('level' => 'warning', 'message' => $message . '. ' . $signalMessage, 'network' => array('status' => 'warn', 'label' => __('Recherche d\'un opérateur', __FILE__)), 'signal' => $signal);
		}
		$message = __('Modem connecté et enregistré sur le réseau mobile', __FILE__);
		$label = __('Enregistré sur le réseau', __FILE__);
		if ($operator != '') {
			$message .= ' (' . $operator . ')';
			$label .= ' (' . $operator . ')';
		}
		return array('level' => $level, 'message' => $message . '. ' . $signalMessage, 'network' => array('status' => 'ok', 'label' => $label), 'signal' => $signal);
	}
	/**
	 * Envoie un message au démon par sa socket (protocole : apikey + cmd + paramètres).
	 *
	 * @param array $_payload
	 * @return bool false si le démon n'a pas pu être joint
	 */
	public static function sendToDaemon($_payload) {
		try {
			$_payload['apikey'] = jeedom::getApiKey('sms4g');
			$value = json_encode($_payload);
			$socket = socket_create(AF_INET, SOCK_STREAM, 0);
			if (@socket_connect($socket, '127.0.0.1', config::byKey('socketport', 'sms4g', self::SOCKET_PORT)) === false) {
				throw new Exception('socket_connect (démon arrêté ?) :: ' . socket_strerror(socket_last_error($socket)));
			}
			if (@socket_write($socket, $value, strlen($value)) === false) {
				throw new Exception('socket_write :: ' . socket_strerror(socket_last_error($socket)));
			}
			socket_close($socket);
			return true;
		} catch (\Exception $e) {
			log::add('sms4g', 'error', '[SOCKET][SendToDaemon] Exception :: ' . $e->getMessage());
			return false;
		}
	}

	/**
	 * Envoie un SMS à chaque numéro. Le démon met chaque SMS en file puis renvoie ce qu'il est devenu (`smsStatus`,
	 * voir onSmsStatus). Le découpage en parties/groupes SMS (encodage GSM-7 ou UCS-2, limite de parties liées) est
	 * entièrement géré côté démon Python, seul à connaître l'encodage réel du message : on lui transmet juste le
	 * texte complet.
	 *
	 * Chaque appel est un « lot » (`batch` dans le code) : le `ref` envoyé au démon est `<commande>:<lot>` et l'état de chaque numéro du lot
	 * est gardé en cache (voir setSmsStatus) : une commande à plusieurs numéros a un statut qui les résume tous, et
	 * deux envois successifs de la même commande ne se mélangent pas.
	 *
	 * @param string[] $_phonenumbers
	 * @param string $_message
	 * @param int|string|null $_ref identifiant de la commande Jeedom : il permet de mettre à jour ses commandes
	 *        « Statut » et « Remis »
	 * @return bool false si un envoi au démon a échoué
	 */
	public static function sendSms($_phonenumbers, $_message, $_ref = null) {
		$message = trim($_message);
		$phonenumbers = array_values(array_unique(array_filter(array_map('trim', $_phonenumbers), 'strlen')));
		if (count($phonenumbers) == 0 || $message == '') {
			log::add('sms4g', 'warning', '[SMS] Envoi ignoré : numéro ou message vide');
			return false;
		}
		$maxPartsPerGroup = (int) config::byKey('maxSmsPartsPerGroup', 'sms4g');
		$ref = null;
		if ($_ref !== null) {
			$batch = bin2hex(random_bytes(4));
			$ref = (string) $_ref . ':' . $batch;
			$numbers = array();
			foreach ($phonenumbers as $phonenumber) {
				$numbers[$phonenumber] = array('state' => 'waiting', 'reason' => '');
			}
			self::saveBatch($batch, array('numbers' => $numbers, 'deliverySuccess' => null));
		}
		foreach ($phonenumbers as $index => $phonenumber) {
			$payload = array('cmd' => 'sendSms', 'number' => $phonenumber, 'message' => $message, 'maxPartsPerGroup' => $maxPartsPerGroup);
			if ($ref !== null) {
				$payload['ref'] = $ref;
			}
			if (!self::sendToDaemon($payload)) {
				// Le démon ne répond pas : ce numéro et ceux qui suivent ne partiront pas
				foreach (array_slice($phonenumbers, $index) as $failedNumber) {
					self::setSmsStatus($ref, $failedNumber, 'failed', 'daemon not reachable');
				}
				return false;
			}
		}
		return true;
	}

	/**
	 * Écrit ce qu'est devenu un SMS dans les commandes « Statut » (texte) et « Remis » de la commande qui l'a envoyé.
	 *
	 * « Statut » : un numéro seul, `<état> : <numéro> - <raison> (<date>)` ; plusieurs numéros, un résumé du lot,
	 * `Livré 2/3 : <numéro> ✓, <numéro> ✓, <numéro> (envoyé) (<date>)`.
	 *
	 * « Remis » : 1 seulement quand **tous** les numéros ont reçu le SMS (« Livré ») ; 0 dès le premier échec
	 * définitif d'un numéro (« Non remis », « Échec d'envoi », « Expiré »), pour que l'alerte parte tout de suite ;
	 * inchangé tant que des accusés manquent (jamais de 0 pendant « Envoyé » ou « Retardé » : il déclencherait des
	 * scénarios à tort). Un état n'est modifié que s'il avance (en attente, envoyé, retardé, puis un état final) : un
	 * « Envoyé » tardif n'écrase jamais « Livré ».
	 *
	 * Un échec ou un « Non remis » est un log d'erreur, que Jeedom fait aussi remonter dans le centre de messages.
	 *
	 * @param int|string|null $_ref `<commande>:<lot>`, ou seulement l'identifiant de la commande (SMS envoyé avant
	 *        l'arrivée des lots, ou lot disparu du cache : le statut ne résume alors que ce numéro)
	 * @param string $_number numéro tel qu'il a été envoyé
	 * @param string $_status queued (en file, nouvel essai plus tard), sent, pending (retardé), delivered,
	 *        undelivered (non remis), failed (échec d'envoi), expired ou unknown
	 * @param string $_reason raison technique courte (jamais le texte du SMS)
	 * @param string|null $_time date du fait, Y-m-d H:i:s (maintenant par défaut)
	 */
	public static function setSmsStatus($_ref, $_number, $_status, $_reason = '', $_time = null) {
		$labels = self::smsStateLabels();
		if (!isset($labels[$_status])) {
			log::add('sms4g', 'warning', '[SMS] Statut inconnu : ' . secureXSS($_status));
			return;
		}
		$timestamp = ($_time !== null) ? strtotime($_time) : false;
		$date = date('d/m/Y H:i:s', ($timestamp !== false) ? $timestamp : time());
		// Le numéro est celui saisi par l'utilisateur, la raison vient du démon : affichés en HTML par les widgets
		$flags = ENT_QUOTES | ENT_SUBSTITUTE;
		$number = htmlspecialchars((string) $_number, $flags, 'UTF-8');
		$reason = htmlspecialchars((string) $_reason, $flags, 'UTF-8');

		$levels = array('queued' => 'warning', 'sent' => 'info', 'pending' => 'warning', 'delivered' => 'info', 'undelivered' => 'error', 'failed' => 'error', 'expired' => 'error', 'unknown' => 'warning');
		log::add('sms4g', $levels[$_status], '[SMS] ' . $labels[$_status] . ' : ' . secureXSS(self::maskNumber($_number)) . (($reason != '') ? ' - ' . $reason : ''));

		if ($_ref === null || preg_match('/^(\d+)(?::([0-9a-f]+))?$/', (string) $_ref, $matches) !== 1) {
			log::add('sms4g', 'debug', '[SMS] Statut sans référence de commande : non rattaché');
			return;
		}
		$cmd = cmd::byId((int) $matches[1]);
		if (!is_object($cmd) || $cmd->getEqType() != 'sms4g') {
			log::add('sms4g', 'debug', '[SMS] Commande ' . (int) $matches[1] . ' introuvable (supprimée ?) : statut non rattaché');
			return;
		}
		$eqLogic = $cmd->getEqLogic();
		$text = $labels[$_status] . ' : ' . $number . (($reason != '') ? ' - ' . $reason : '') . ' (' . $date . ')';
		$deliverySuccess = null;
		if ($_status == 'delivered') {
			$deliverySuccess = 1;
		} elseif (in_array($_status, array('undelivered', 'failed', 'expired'))) {
			$deliverySuccess = 0;
		}

		$batch = isset($matches[2]) ? self::getBatch($matches[2]) : null;
		if ($batch !== null) {
			$update = self::updateBatch($batch, (string) $_number, $_status, (string) $_reason);
			if (!$update['applied']) {
				// Un état qui ne fait pas avancer le SMS (un « Envoyé » tardif après « Livré »...) ne change rien
				log::add('sms4g', 'debug', '[SMS] État ' . $_status . ' ignoré : le SMS est déjà passé à un état plus avancé');
				return;
			}
			$batch = $update['batch'];
			$states = array();
			foreach ($batch['numbers'] as $item) {
				$states[] = $item['state'];
			}
			// Un lot d'un seul numéro garde le texte de cet événement ; sinon, le résumé de tous les numéros
			if (count($states) > 1) {
				$text = self::batchSummary($batch, $labels, $date);
			}
			if (count(array_intersect($states, array('undelivered', 'failed', 'expired'))) > 0) {
				$deliverySuccess = 0;
			} elseif (count(array_diff($states, array('delivered'))) == 0) {
				$deliverySuccess = 1;
			} else {
				$deliverySuccess = null;
			}
			// « Remis » n'est écrit que quand il change (il génère un événement à chaque écriture)
			if ($deliverySuccess !== null && $batch['deliverySuccess'] === $deliverySuccess) {
				$deliverySuccess = null;
			} elseif ($deliverySuccess !== null) {
				$batch['deliverySuccess'] = $deliverySuccess;
			}
			self::saveBatch($matches[2], $batch);
		}
		$eqLogic->checkAndUpdateCmd('delivery_status_' . $cmd->getId(), $text, $_time);
		if ($deliverySuccess !== null) {
			$eqLogic->checkAndUpdateCmd('delivery_success_' . $cmd->getId(), $deliverySuccess, $_time);
		}
	}

	/**
	 * Libellés des états d'un SMS (voir setSmsStatus) ; `waiting` n'existe que dans un lot, avant le premier événement.
	 *
	 * @return array
	 */
	private static function smsStateLabels() {
		return array(
			'waiting' => __('En attente', __FILE__),
			'queued' => __('En attente d\'envoi', __FILE__),
			'sent' => __('Envoyé', __FILE__),
			'pending' => __('Retardé', __FILE__),
			'delivered' => __('Livré', __FILE__),
			'undelivered' => __('Non remis', __FILE__),
			'failed' => __('Échec d\'envoi', __FILE__),
			'expired' => __('Expiré', __FILE__),
			'unknown' => __('Inconnu', __FILE__),
		);
	}

	/**
	 * Rang d'un état : un état n'en remplace un autre que s'il fait avancer le SMS, et un état final (livré, non
	 * remis, échec d'envoi, expiré, inconnu) n'est jamais remplacé.
	 */
	private static function smsStateRank($_state) {
		$ranks = array('waiting' => 0, 'queued' => 1, 'sent' => 2, 'pending' => 3);
		return isset($ranks[$_state]) ? $ranks[$_state] : 4;
	}

	/**
	 * Lot d'un envoi (états des numéros), gardé en cache 26 heures (24 h de validité demandée au centre SMS, plus une marge).
	 *
	 * @return array|null null si le lot n'existe plus
	 */
	private static function getBatch($_batch) {
		$value = cache::byKey('sms4g::batch::' . $_batch)->getValue(null);
		$batch = is_string($value) ? json_decode($value, true) : null;
		return (is_array($batch) && isset($batch['numbers']) && is_array($batch['numbers'])) ? $batch : null;
	}

	private static function saveBatch($_batch, $_data) {
		cache::set('sms4g::batch::' . $_batch, json_encode($_data), 26 * 3600);
	}

	/**
	 * Applique un état au numéro du lot s'il fait avancer son SMS.
	 *
	 * @return array `batch` (le lot mis à jour) et `applied` (false si l'état ne fait pas avancer le SMS : rien n'a changé)
	 */
	private static function updateBatch($_batch, $_number, $_status, $_reason) {
		$current = isset($_batch['numbers'][$_number]) ? $_batch['numbers'][$_number]['state'] : 'waiting';
		$applied = self::smsStateRank($current) < 4 && self::smsStateRank($_status) >= self::smsStateRank($current);
		if ($applied) {
			$_batch['numbers'][$_number] = array('state' => $_status, 'reason' => $_reason);
		}
		return array('batch' => $_batch, 'applied' => $applied);
	}

	/**
	 * Résumé d'un lot sur une ligne : `Livré 2/3 : <numéro> ✓, <numéro> ✓, <numéro> (envoyé) (<date>)`.
	 */
	private static function batchSummary($_batch, $_labels, $_date) {
		$flags = ENT_QUOTES | ENT_SUBSTITUTE;
		$delivered = 0;
		$items = array();
		foreach ($_batch['numbers'] as $number => $item) {
			$shown = htmlspecialchars((string) $number, $flags, 'UTF-8');
			if ($item['state'] == 'delivered') {
				$delivered++;
				$items[] = $shown . ' ✓';
			} else {
				$items[] = $shown . ' (' . mb_strtolower($_labels[$item['state']]) . ')';
			}
		}
		return $_labels['delivered'] . ' ' . $delivered . '/' . count($_batch['numbers']) . ' : ' . implode(', ', $items) . ' (' . $_date . ')';
	}
	/**
	 * Redémarre le modem (action « Redémarrer le modem »). Rend la main aussitôt : le démon répond par `restartResult`
	 * (onRestartResult) et l'état de connexion passe à « Redémarrage du modem ».
	 *
	 * @return bool false si le démon n'a pas pu être joint
	 */
	public static function restartModem() {
		log::add('sms4g', 'info', '[MODEM] Redémarrage du modem demandé');
		if (!self::sendToDaemon(array('cmd' => 'restartModem'))) {
			message::add('sms4g', __('Redémarrage du modem impossible', __FILE__) . ' : ' . __('le démon ne répond pas', __FILE__), '', 'sms4gRestart');
			return false;
		}
		return true;
	}

	/**
	 * Lance l'auto-test tout de suite (action « Auto-test ») : le résultat arrive dans « Dernier auto-test » (onSelfTest).
	 *
	 * @return bool false si le démon n'a pas pu être joint
	 */
	public static function runSelfTest() {
		log::add('sms4g', 'info', '[AUTOTEST] Auto-test demandé');
		return self::sendToDaemon(array('cmd' => 'selfTest'));
	}

	/**
	 * Demande au démon le numéro que la carte SIM connaît pour elle-même (bouton « Détecter » de la configuration).
	 * La réponse arrive plus tard (onOwnNumber) et est poussée à la page par l'événement `sms4g::ownNumber`.
	 *
	 * @return bool false si le démon n'a pas pu être joint
	 */
	public static function detectOwnNumber() {
		return self::sendToDaemon(array('cmd' => 'readOwnNumber'));
	}

	/**
	 * Sauvegarde de l'APN personnalisé : seuls les espaces autour sont retirés. Une valeur invalide n'est pas refusée
	 * ici, une exception interromprait la sauvegarde native de la page en plein milieu : c'est « Appliquer » qui la
	 * refuse (applyApn), et le démon aussi.
	 */
	public static function preConfig_apnCustom($_value) {
		return trim((string) $_value);
	}

	/**
	 * Demande au démon l'APN du modem (bouton « Vérifier » de la configuration) : celui de sa mémoire et celui attribué
	 * par le réseau. La réponse arrive plus tard (onApn) et est poussée à la page par l'événement `sms4g::apn`. Un démon
	 * arrêté est signalé à la page sans passer par la socket (pas d'erreur dans le log pour un démon simplement arrêté).
	 *
	 * @return array{sent: bool, level: string, message: string} demande partie ou non, et le message à afficher sinon
	 */
	public static function readApn() {
		$deamonInfo = self::deamon_info();
		if ($deamonInfo['state'] != 'ok' || !self::sendToDaemon(array('cmd' => 'readApn'))) {
			return array('sent' => false, 'level' => 'danger', 'message' => __('Le démon n\'est pas démarré', __FILE__));
		}
		return array('sent' => true, 'level' => 'info', 'message' => '');
	}

	/**
	 * Écrit dans le modem l'APN **sauvegardé** dans la configuration (bouton « Appliquer »). Les valeurs affichées par la
	 * page servent seulement à vérifier qu'il ne reste pas de modification non sauvegardée : ce qui part au modem est
	 * toujours la valeur en base. La réponse du démon arrive plus tard (onApn, événement `sms4g::apn`).
	 *
	 * @param string $_mode choix affiché (auto / custom)
	 * @param string $_custom APN personnalisé affiché
	 * @param bool $_check contrôles seuls, rien n'est envoyé au modem : la page les fait avant de demander confirmation
	 * @return array{sent: bool, level: string, message: string, ready?: bool, apn?: string} demande partie ou non, et le
	 *         message à afficher (refus) ; en mode contrôle, ready (contrôles passés) et apn (l'APN qui sera écrit, protégé
	 *         des balises HTML comme les messages)
	 */
	public static function applyApn($_mode, $_custom, $_check = false) {
		$savedMode = (string) config::byKey('apnMode', 'sms4g', 'auto');
		$savedCustom = trim((string) config::byKey('apnCustom', 'sms4g', ''));
		$mode = trim((string) $_mode);
		// En mode automatique, le champ personnalisé n'est pas utilisé : sa modification ne bloque rien
		if ($mode !== $savedMode || ($mode === 'custom' && trim((string) $_custom) !== $savedCustom)) {
			return array('sent' => false, 'level' => 'warning', 'message' => __('Sauvegardez la configuration avant d\'appliquer l\'APN', __FILE__));
		}
		$deamonInfo = self::deamon_info();
		if ($deamonInfo['state'] != 'ok') {
			return array('sent' => false, 'level' => 'danger', 'message' => __('Le démon n\'est pas démarré', __FILE__));
		}
		$apn = ($savedMode === 'custom') ? $savedCustom : '';
		if ($savedMode === 'custom' && $apn === '') {
			return array('sent' => false, 'level' => 'warning', 'message' => __('Saisissez un APN, ou choisissez « Automatique »', __FILE__));
		}
		if (preg_match(self::APN_PATTERN, $apn) !== 1) {
			log::add('sms4g', 'warning', '[APN] Changement refusé : APN invalide');
			return array('sent' => false, 'level' => 'danger', 'message' => __('APN invalide : lettres, chiffres, points et tirets uniquement (100 caractères au plus)', __FILE__));
		}
		$shown = ($apn === '') ? __('automatique', __FILE__) : $apn;
		if ($_check) {
			return array('sent' => false, 'ready' => true, 'apn' => htmlspecialchars($shown, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 'level' => 'info', 'message' => '');
		}
		log::add('sms4g', 'info', '[APN] Changement demandé : ' . $shown);
		if (!self::sendToDaemon(array('cmd' => 'setApn', 'apn' => $apn))) {
			return array('sent' => false, 'level' => 'danger', 'message' => __('Le démon n\'est pas démarré', __FILE__));
		}
		return array('sent' => true, 'level' => 'info', 'message' => __('Changement de l\'APN demandé', __FILE__) . ' (' . htmlspecialchars($shown, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ')');
	}

	/**
	 * Raison donnée par le démon (anglais, courte) en français ; une raison inconnue (texte du modem...) est affichée
	 * telle quelle, protégée des balises HTML.
	 */
	private static function translateReason($_reason) {
		$reason = (string) $_reason;
		$known = array(
			'Modem not connected' => __('le modem n\'est pas connecté', __FILE__),
			'modem not connected' => __('le modem n\'est pas connecté', __FILE__),
			'The modem is already restarting' => __('le modem redémarre déjà', __FILE__),
			'the SIM does not know its number' => __('la carte SIM ne connaît pas son numéro', __FILE__),
			'the modem did not answer' => __('le modem n\'a pas répondu', __FILE__),
			'invalid APN' => __('APN invalide', __FILE__),
		);
		foreach ($known as $text => $translation) {
			if (strpos($reason, $text) === 0) {
				return $translation;
			}
		}
		if (preg_match('/^the modem has no working restart command \((.*)\)$/', $reason, $match)) {
			return __('ce modem n\'accepte aucune commande de redémarrage', __FILE__) . ' (' . secureXSS($match[1]) . ')';
		}
		// APN accepté par le modem mais pas conservé (le démon préfixe la raison du type de l'erreur)
		if (preg_match('/^(?:\w+: )?the modem accepted the APN but still reports: (.*)$/', $reason, $match)) {
			return __('le modem a accepté l\'APN mais indique toujours', __FILE__) . ' : ' . secureXSS($match[1]);
		}
		if (preg_match('/^the modem refused the command \((.*)\)$/', $reason, $match)) {
			return __('le modem a refusé la commande', __FILE__) . ' (' . secureXSS($match[1]) . ')';
		}
		return secureXSS($reason);
	}

	/**
	 * Réponse du démon à la demande de redémarrage : seule une réponse refusée est signalée (message Jeedom).
	 */
	public static function onRestartResult($_message) {
		if (isset($_message['status']) && $_message['status'] == 'ok') {
			log::add('sms4g', 'info', '[MODEM] Redémarrage du modem accepté');
			return;
		}
		$reason = self::translateReason(isset($_message['reason']) ? $_message['reason'] : '');
		log::add('sms4g', 'warning', '[MODEM] Redémarrage du modem refusé : ' . $reason);
		message::add('sms4g', __('Redémarrage du modem impossible', __FILE__) . ' : ' . $reason, '', 'sms4gRestart');
	}

	/**
	 * Cause d'un auto-test dont le SMS n'est pas parti, donnée par le démon (anglais, courte) ; une erreur du modem est
	 * affichée telle quelle, masquée et protégée des balises HTML.
	 */
	private static function selfTestCause($_reason) {
		if ($_reason == 'no number for the SIM') {
			return __('le numéro de la SIM n\'est pas renseigné', __FILE__);
		}
		if ($_reason == 'the SMS stayed in the queue') {
			return __('il est toujours en attente après une minute', __FILE__);
		}
		if (str_starts_with($_reason, 'the SMS could not be queued (The queue of SMS is full')) {
			return __('trop de SMS sont déjà en attente', __FILE__);
		}
		if (preg_match('/^the SMS could not be (?:sent|queued) \((.*)\)$/s', $_reason, $match)) {
			return __('erreur', __FILE__) . ' : ' . secureXSS(self::maskSecrets($match[1]));
		}
		return self::translateReason($_reason);
	}

	/**
	 * Résultat d'un auto-test (le modem s'est envoyé un SMS). « Dernier auto-test » reçoit un texte court, qui tient dans
	 * l'historique du Core (127 caractères) ; le log et, pour un échec, le centre de messages donnent le détail.
	 */
	public static function onSelfTest($_modem, $_message, $_time) {
		$status = isset($_message['status']) ? $_message['status'] : '';
		$reason = isset($_message['reason']) ? (string) $_message['reason'] : '';
		switch ($status) {
			case 'ok':
				$_modem->checkAndUpdateCmd('self_test_result', __('OK', __FILE__), $_time);
				log::add('sms4g', 'info', '[AUTOTEST] ' . __('OK', __FILE__));
				message::removeByPluginLogicalId('sms4g', 'sms4gSelfTest');
				return;
			case 'noReception':
				$result = __('Echec : SMS non reçu', __FILE__);
				$detail = __('Echec : le SMS envoyé à la SIM n\'est pas revenu', __FILE__);
				break;
			case 'noReceipt':
				$result = __('Echec : accusé non reçu', __FILE__);
				$detail = __('Echec : le SMS est revenu, mais pas son accusé de réception', __FILE__);
				break;
			case 'skipped':
				// Le résultat du test en cours arrive ensuite : celui-ci n'en est pas un
				if ($reason == 'a test is already running') {
					log::add('sms4g', 'warning', '[AUTOTEST] ' . __('Un auto-test est déjà en cours', __FILE__));
					return;
				}
				$result = __('Echec : SMS non envoyé', __FILE__);
				$detail = __('Echec : le SMS n\'a pas été envoyé', __FILE__) . ', ' . self::selfTestCause($reason);
				break;
			default:
				log::add('sms4g', 'warning', '[AUTOTEST] Résultat inconnu : ' . secureXSS($status));
				return;
		}
		if (!empty($_message['restarted'])) {
			$result .= ' (' . __('redémarré', __FILE__) . ')';
			$detail .= ', ' . __('le modem a été redémarré', __FILE__);
		} elseif (strpos($reason, 'intervention needed') !== false) {
			$result .= ' (' . __('persistant', __FILE__) . ')';
			$detail .= ', ' . __('malgré un redémarrage du modem il y a moins d\'une heure', __FILE__);
		}
		$_modem->checkAndUpdateCmd('self_test_result', $result, $_time);
		// Le message d'abord, puis la ligne d'erreur avec le même identifiant : un seul message, même si le Core en crée un
		// pour chaque erreur (option de Jeedom)
		message::add('sms4g', __('Auto-test SMS', __FILE__) . ' - ' . $detail, '', 'sms4gSelfTest');
		log::add('sms4g', 'error', '[AUTOTEST] ' . $detail, 'sms4gSelfTest');
	}

	/**
	 * Port des notifications d'un modem qui ne les envoie que sur un de ses ports (Quectel), comparé au port du plugin, à
	 * chaque connexion. Un écart est signalé dans le centre de messages, avec la fin du nom du port à choisir ; le
	 * message disparaît dès que le port est le bon.
	 */
	public static function onNotificationPort($_message) {
		if (!empty($_message['matches'])) {
			if (count(message::byPluginLogicalId('sms4g', 'sms4gNotificationPort')) > 0) {
				log::add('sms4g', 'info', '[MODEM] Port des notifications du modem : correct');
				message::removeByPluginLogicalId('sms4g', 'sms4gNotificationPort');
			}
			return;
		}
		$advisedInterface = (isset($_message['advisedInterface']) && is_numeric($_message['advisedInterface'])) ? (int) $_message['advisedInterface'] : 2;
		$suffix = sprintf('-if%02x-port0', $advisedInterface);
		$modemPort = secureXSS(isset($_message['modemPort']) ? (string) $_message['modemPort'] : '');
		log::add('sms4g', 'warning', '[MODEM] Le modem envoie ses notifications sur son port ' . $modemPort . ' et non sur celui du plugin : choisir le port qui se termine par ' . $suffix);
		// Un seul message par logicalId : le Core met à jour la date et le nombre d'occurrences d'un message déjà présent
		$text = __('Le modem signale les SMS reçus et les accusés de réception sur un autre port que celui du plugin : les SMS reçus risquent d\'arriver en retard et les accusés de réception d\'être perdus.', __FILE__)
			. ' ' . sprintf(__('Dans « Port SMS », choisissez le port finissant par %s, sauvegardez puis redémarrez le démon.', __FILE__), $suffix);
		message::add('sms4g', $text, '', 'sms4gNotificationPort');
	}

	/**
	 * Numéro de la SIM lu par le démon : poussé à la page de configuration (`sms4g::ownNumber`) qui remplit son champ.
	 */
	public static function onOwnNumber($_message) {
		$status = isset($_message['status']) ? (string) $_message['status'] : '';
		$number = (isset($_message['number']) && preg_match('/^\+?[0-9]{3,20}$/', (string) $_message['number'])) ? $_message['number'] : '';
		// Seul le statut `error` porte un message d'erreur : une SIM qui ne connaît pas son numéro (`unknown`) n'en est pas une
		$reason = ($number == '' && $status == 'error') ? self::translateReason(isset($_message['reason']) ? $_message['reason'] : '') : '';
		event::add('sms4g::ownNumber', array('number' => $number, 'reason' => $reason));
	}

	/**
	 * APN lu ou écrit par le démon : poussé à la page de configuration (`sms4g::apn`). Les textes sont préparés ici
	 * (traduits, protégés des balises HTML : ils viennent du modem et du réseau) ; la page n'a qu'à les afficher.
	 *
	 * Envoyé à la page : `action` (read / apply), `message` et `level` (message à afficher, vide si aucun) ; pour read,
	 * `contexts` (une ligne par contexte, voir apnRows) et `connectionsRead` (false : le modem n'a pas répondu pour les
	 * connexions). Le détail de la lecture est déjà dans le log du démon (`Diagnostic APN : …`).
	 */
	public static function onApn($_message) {
		$action = (isset($_message['action']) && $_message['action'] == 'apply') ? 'apply' : 'read';
		$status = isset($_message['status']) ? (string) $_message['status'] : '';
		$configured = (isset($_message['configured']) && is_array($_message['configured'])) ? $_message['configured'] : null;
		$configuredApn = ($configured !== null && isset($configured['apn'])) ? (string) $configured['apn'] : null;
		$flags = ENT_QUOTES | ENT_SUBSTITUTE;
		$data = array('action' => $action, 'message' => '', 'level' => 'info');

		if ($status == 'error') {
			$reason = self::translateReason(isset($_message['reason']) ? $_message['reason'] : '');
			$data['level'] = 'danger';
			$data['message'] = (($action == 'apply') ? __('Changement de l\'APN impossible', __FILE__) : __('Lecture de l\'APN impossible', __FILE__)) . ' : ' . $reason;
			log::add('sms4g', 'warning', '[APN] ' . $data['message']);
			event::add('sms4g::apn', $data);
			return;
		}

		if ($action == 'apply') {
			$shown = ($configuredApn === null || $configuredApn === '') ? __('automatique', __FILE__) : htmlspecialchars($configuredApn, $flags, 'UTF-8');
			$radio = isset($_message['radio']) ? (string) $_message['radio'] : '';
			if ($status == 'unchanged') {
				$data['message'] = __('Le modem utilisait déjà cet APN', __FILE__) . ' (' . $shown . ')';
			} elseif ($radio == 'failed') {
				$data['level'] = 'warning';
				$data['message'] = __('APN enregistré dans le modem', __FILE__) . ' (' . $shown . '), ' . __('mais il n\'a pas pu se reconnecter au réseau : redémarrez le modem', __FILE__);
			} else {
				$data['level'] = 'success';
				$wait = ($radio == 'restart') ? __('le modem redémarre (environ 30 secondes)', __FILE__) : __('le modem se reconnecte au réseau', __FILE__);
				$data['message'] = __('APN enregistré dans le modem', __FILE__) . ' (' . $shown . ') : ' . $wait . '. ' . __('Attendez quelques secondes, puis cliquez sur « Vérifier »', __FILE__);
			}
			log::add('sms4g', ($data['level'] == 'warning') ? 'warning' : 'info', '[APN] ' . strip_tags($data['message']));
			event::add('sms4g::apn', $data);
			return;
		}

		// Une ligne par contexte (mémoire et connexion réunies par numéro), toutes les informations visibles pour qu'une
		// capture d'écran suffise au diagnostic. Les valeurs restent brutes : la page les affiche en texte (textContent).
		$data['contexts'] = self::apnRows(isset($_message['contexts']) && is_array($_message['contexts']) ? $_message['contexts'] : array());
		$data['connectionsRead'] = !isset($_message['connectionsRead']) || $_message['connectionsRead'] !== false;
		event::add('sms4g::apn', $data);
	}

	/**
	 * Lignes des contextes pour la page de configuration. `state` : `active` (connexion active), `mainInactive` (contexte 1
	 * inactif : celui de l'enregistrement en 4G et du réglage de l'APN), `inactive` (autre contexte inactif), `unknown`
	 * (connexions non lues : le modem n'a pas répondu).
	 *
	 * @param array $_contexts entrées `contexts` du message `apn` du démon
	 * @return array<int, array{cid: int, state: string, pdpType: string, memoryApn: ?string, networkApn: ?string, families: string, bearer: ?int}>
	 */
	private static function apnRows($_contexts) {
		$text = function ($_value) {
			return ($_value === null) ? null : mb_substr((string) $_value, 0, 100);
		};
		$rows = array();
		foreach ($_contexts as $context) {
			if (!is_array($context) || !isset($context['cid']) || !is_numeric($context['cid'])) {
				continue;
			}
			$cid = (int) $context['cid'];
			$active = array_key_exists('active', $context) ? $context['active'] : null;
			if ($active === true) {
				$state = 'active';
			} elseif ($active === false) {
				$state = ($cid == 1) ? 'mainInactive' : 'inactive';
			} else {
				$state = 'unknown';
			}
			$rows[] = array(
				'cid' => $cid,
				'state' => $state,
				'pdpType' => (string) $text(isset($context['pdpType']) ? $context['pdpType'] : ''),
				'memoryApn' => (isset($context['apn']) && $context['apn'] !== null) ? $text($context['apn']) : null,
				'networkApn' => ($state == 'active' && isset($context['networkApn'])) ? $text($context['networkApn']) : null,
				'families' => ($state == 'active' && isset($context['families'])) ? (string) $text($context['families']) : '',
				'bearer' => ($state == 'active' && isset($context['bearer']) && is_numeric($context['bearer'])) ? (int) $context['bearer'] : null,
			);
		}
		return $rows;
	}

	/**
	 * Commande AT du mode diagnostic. Rend la main aussitôt : le résultat arrive plus tard dans les commandes
	 * « Statut AT » et « Réponse AT » (onAtResponse). Ici seul le mode diagnostic est contrôlé : le format et le
	 * filtre des commandes autorisées sont ceux du démon, qui fait foi (son refus arrive dans « Statut AT »).
	 *
	 * @param string $_command commande AT
	 * @param mixed $_timeout délai en secondes (facultatif, le démon le borne)
	 * @return bool
	 */
	public static function sendAtCommand($_command, $_timeout = '') {
		$modem = self::byLogicalId('modem', 'sms4g');
		if (!is_object($modem)) {
			log::add('sms4g', 'debug', '[AT] Équipement virtuel Modem non trouvé');
			return false;
		}
		$command = trim((string) $_command);
		if (config::byKey('diagMode', 'sms4g', 0) != 1) {
			log::add('sms4g', 'warning', '[AT] Commande refusée : le mode diagnostic est désactivé');
			self::setAtResult($modem, $command, 'refused', 'diagnostic mode is disabled', '');
			return false;
		}
		$payload = array('cmd' => 'atCommand', 'id' => bin2hex(random_bytes(8)), 'command' => $command);
		if (is_numeric($_timeout) && $_timeout > 0) {
			$payload['timeout'] = (float) $_timeout;
		}
		log::add('sms4g', 'info', '[AT] Commande envoyée au démon : ' . self::maskSecrets($command));
		if (!self::sendToDaemon($payload)) {
			self::setAtResult($modem, $command, 'notConnected', 'daemon not reachable', '');
			return false;
		}
		return true;
	}

	/**
	 * Écrit « Réponse AT » puis « Statut AT » (commande, flèche, code de fin en majuscules, détail éventuel entre
	 * parenthèses). La réponse passe en premier : un scénario déclenché par le statut trouve toujours une réponse
	 * complète. Les textes sont protégés des balises HTML : ils peuvent venir du modem, ou d'une commande saisie par
	 * une IA ; les guillemets restent lisibles (+COPS: 0,0,"Free Free",7). La commande rappelée dans le statut est
	 * masquée (maskSecrets) : un code PIN saisi, même refusé, peut être le bon. La réponse du modem reste complète.
	 */
	private static function setAtResult($_modem, $_command, $_status, $_detail, $_response, $_time = null) {
		$labels = array('ok' => 'OK', 'error' => 'ERROR', 'timeout' => 'TIMEOUT', 'refused' => 'REFUSED', 'notConnected' => 'NOT CONNECTED');
		$label = isset($labels[$_status]) ? $labels[$_status] : strtoupper($_status);
		$status = self::maskSecrets($_command) . ' → ' . $label;
		if ($_detail != '') {
			$status .= ' (' . $_detail . ')';
		}
		// Jamais vide : sans ligne du modem (refus, démon arrêté, délai dépassé sans réponse), la réponse porte le code de fin
		if ($_response === '') {
			$_response = $label;
		}
		$_modem->checkAndUpdateCmd('at_response', htmlspecialchars($_response, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), $_time);
		$_modem->checkAndUpdateCmd('at_status', htmlspecialchars($status, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), $_time);
	}

	/**
	 * @param mixed $_id identifiant du message
	 * @return bool true si ce message a déjà été traité. Il est marqué dès maintenant (et non après son traitement) :
	 *              un renvoi qui arrive pendant que le premier tourne encore est ignoré lui aussi.
	 */
	public static function isDuplicateMessage($_id) {
		if (!is_scalar($_id) || $_id === '') {
			return false;
		}
		$key = 'sms4g::message::' . preg_replace('/[^0-9a-zA-Z]/', '', (string) $_id);
		if (cache::byKey($key)->getValue(null) !== null) {
			return true;
		}
		// Mémorise l'identifiant 10 minutes pour détecter les renvois du démon
		cache::set($key, 1, 600);
		return false;
	}

	/**
	 * Handlers des messages du démon (aiguillés par jeesms4g.php) : chacun met à jour l'équipement virtuel Modem.
	 * $_time : date du message côté démon (pour l'historique), ou null.
	 */
	public static function onModemState($_modem, $_message, $_time) {
		$state = isset($_message['state']) ? $_message['state'] : '';
		$attempt = isset($_message['attempt']) ? (int) $_message['attempt'] : 0;
		$maxAttempts = isset($_message['maxAttempts']) ? (int) $_message['maxAttempts'] : 0;
		// connection_state : échelle de 0 (déconnecté) à 4 (connecté) ; online = 1 seulement quand le modem est connecté et enregistré
		switch ($state) {
			case 'connecting':
				$text = __('Connexion en cours', __FILE__);
				$code = 3;
				$online = 0;
				break;
			case 'connected':
				$text = __('Connecté', __FILE__);
				$code = 4;
				$online = 1;
				break;
			case 'searching':
				$text = __('Recherche opérateur', __FILE__);
				$code = 2;
				$online = 0;
				break;
			case 'reconnecting':
				// Deux états par tentative : l'annonce (avec le délai d'attente), puis la tentative elle-même
				if (isset($_message['retryIn'])) {
					$text = __('Reconnexion dans', __FILE__) . ' ' . (int) round($_message['retryIn']) . ' s (' . $attempt . '/' . $maxAttempts . ')';
				} else {
					$text = __('Reconnexion', __FILE__) . ' ' . $attempt . '/' . $maxAttempts;
				}
				$code = 1;
				$online = 0;
				break;
			case 'restarting':
				// Redémarrage voulu du modem : la perte de la connexion est attendue, la reconnexion suit
				$text = __('Redémarrage du modem', __FILE__);
				if (isset($_message['reason']) && $_message['reason'] == 'selfTest') {
					$text .= ' (' . __('auto-test', __FILE__) . ')';
				}
				$code = 1;
				$online = 0;
				break;
			case 'disconnected':
				$text = __('Déconnecté', __FILE__);
				$code = 0;
				$online = 0;
				break;
			default:
				log::add('sms4g', 'warning', '[CALLBACK] État du modem inconnu : ' . secureXSS($state));
				return;
		}
		// Carte SIM absente : le démon continue d'essayer (elle peut être en retard après un redémarrage du modem, ou être
		// insérée entre-temps) ; l'utilisateur est prévenu dès la première tentative ratée. À l'abandon (« Déconnecté »), le
		// démon s'arrête et la gestion automatique de Jeedom le relance : les essais reprennent.
		$simMissing = in_array($state, array('reconnecting', 'restarting', 'disconnected')) && isset($_message['errorType']) && $_message['errorType'] == 'SimNotInsertedError';
		if ($simMissing) {
			$text .= ' : ' . __('carte SIM absente', __FILE__);
		}
		// Déconnexion : la cause va dans le log, pas dans la commande. Seul l'abandon de la reconnexion est une erreur :
		// l'erreur définitive (PIN...) a sa propre ligne plus bas
		$level = 'info';
		$logText = $text;
		if ($state == 'disconnected') {
			$reason = (isset($_message['reason']) && is_scalar($_message['reason'])) ? (string) $_message['reason'] : '';
			if ($reason == 'daemon stopped') {
				$logText .= ' (arrêt du démon)';
			} else {
				if ($reason != '') {
					$logText .= ' (' . self::maskSecrets($reason) . ')';
				}
				if (empty($_message['fatal'])) {
					$level = 'error';
				}
			}
		}
		log::add('sms4g', $level, '[MODEM] ' . $logText);
		$_modem->checkAndUpdateCmd('connection', $text, $_time);
		$_modem->checkAndUpdateCmd('connection_state', $code, $_time);
		$_modem->checkAndUpdateCmd('online', $online, $_time);

		// Passage à « carte absente » : log d'erreur et message une seule fois par absence (le démon réessaie à chaque changement d'état)
		// Le message d'abord, puis la ligne d'erreur avec le même identifiant : si le Core crée un message pour chaque erreur
		// (option de Jeedom), il compte une occurrence de plus au lieu d'un second message, et le texte du plugin reste affiché
		if ($simMissing && count(message::byPluginLogicalId('sms4g', 'sms4gSimMissing')) == 0) {
			message::add('sms4g', __('Carte SIM absente ou mal insérée : insérez-la (modem débranché), puis rebranchez le modem. Le plugin réessaie de s\'y connecter tant que la carte est absente (si la gestion automatique du démon est désactivée, redémarrez le démon).', __FILE__), '', 'sms4gSimMissing');
			log::add('sms4g', 'error', '[MODEM] Carte SIM absente ou mal insérée', 'sms4gSimMissing');
		} elseif ($state == 'connected' && count(message::byPluginLogicalId('sms4g', 'sms4gSimMissing')) > 0) {
			message::removeByPluginLogicalId('sms4g', 'sms4gSimMissing');
		}

		if ($state == 'disconnected' && !empty($_message['fatal'])) {
			$errorType = isset($_message['errorType']) ? $_message['errorType'] : '';
			$fatalError = self::fatalModemErrorText($errorType);
			if ($fatalError !== null) {
				// Le démon n'est plus relancé (deamon_info) jusqu'au prochain enregistrement de la configuration
				config::save('fatalModemError', $errorType, 'sms4g');
				// Même ordre et même identifiant que pour la carte SIM absente (voir plus haut)
				message::add('sms4g', $fatalError, '', 'sms4gFatalModemError');
				log::add('sms4g', 'error', '[MODEM] ' . $fatalError . ' (relance du démon bloquée)', 'sms4gFatalModemError');
			} else {
				$reason = isset($_message['reason']) ? secureXSS($_message['reason']) : '';
				message::add('sms4g', __('Erreur du modem', __FILE__) . ' : ' . $reason, '', 'sms4gFatalModemError');
			}
		}
	}

	public static function onSignal($_modem, $_message, $_time) {
		$value = isset($_message['value']) ? (int) $_message['value'] : -1;
		$_modem->checkAndUpdateCmd('signal', $value, $_time);
		$quality = self::getSignalQuality($value);
		$_modem->checkAndUpdateCmd('signal_quality', mb_strtoupper(mb_substr($quality, 0, 1)) . mb_substr($quality, 1), $_time);
	}

	public static function onNetwork($_modem, $_message, $_time) {
		$operator = (isset($_message['operator']) && $_message['operator'] !== null) ? (string) $_message['operator'] : '';
		$_modem->checkAndUpdateCmd('operator', $operator, $_time);
	}

	public static function onAtResponse($_modem, $_message, $_time) {
		$command = isset($_message['command']) ? (string) $_message['command'] : '';
		$status = isset($_message['status']) ? (string) $_message['status'] : 'error';
		$lines = (isset($_message['lines']) && is_array($_message['lines'])) ? $_message['lines'] : array();
		$detail = ($status != 'ok' && !empty($_message['error'])) ? (string) $_message['error'] : '';
		$truncated = !empty($_message['truncated']);
		log::add('sms4g', 'info', '[AT] ' . self::maskSecrets($command) . ' → ' . $status);
		log::add('sms4g', 'debug', '[AT] Réponse : ' . self::maskSecrets(implode(' | ', $lines)));
		// Délai dépassé : les lignes reçues sont incomplètes, elles restent dans le log (la réponse portera TIMEOUT)
		if ($status == 'timeout') {
			$lines = array();
			$truncated = false;
		}
		// Le code de fin du modem (OK, +CME ERROR…) est dans le statut : la réponse ne le répète que s'il est seul
		if (!$truncated && in_array($status, array('ok', 'error')) && count($lines) > 1) {
			array_pop($lines);
		}
		$response = implode("\n", $lines);
		if ($truncated) {
			$response = trim($response . "\n[…]");
		}
		self::setAtResult($_modem, $command, $status, $detail, $response, $_time);
	}

	/**
	 * Ce qu'est devenu un SMS envoyé (message `smsStatus` du démon, voir setSmsStatus).
	 *
	 * @param array $_message ref (identifiant de la commande), number, status, reason
	 * @param string|null $_time
	 */
	public static function onSmsStatus($_message, $_time) {
		self::setSmsStatus(
			isset($_message['ref']) ? $_message['ref'] : null,
			isset($_message['number']) ? $_message['number'] : '',
			isset($_message['status']) ? (string) $_message['status'] : '',
			isset($_message['reason']) ? $_message['reason'] : '',
			$_time
		);
	}

	/**
	 * Un SMS reçu (message `smsReceived` du démon, un SMS long arrive déjà réassemblé) : l'expéditeur est cherché
	 * parmi les numéros des commandes des équipements SMS (comparaison de numéros exacts, après normalisation).
	 * Expéditeur connu : réponse à une question en attente (askResponse), sinon interaction, puis mise à jour des
	 * commandes « Message » et « Expéditeur ». Expéditeur inconnu : refusé, sauf si l'équipement autorise les numéros
	 * inconnus (avec ou sans création automatique de la commande). Un SMS plus vieux que le réglage smsMaxAge (reçu
	 * avec du retard : démon arrêté, modem débranché) n'est plus une commande : ni askResponse ni interaction, mais
	 * « Message » et « Expéditeur » sont mis à jour, pour que l'on voie qu'il est bien arrivé.
	 *
	 * @param array $_message number (expéditeur), message (texte complet), parts, sent
	 * @param string|null $_time
	 */
	public static function onSmsReceived($_message, $_time) {
		$number = isset($_message['number']) ? trim((string) $_message['number']) : '';
		$message = isset($_message['message']) ? trim((string) $_message['message']) : '';
		if ($number == '' || $message == '') {
			log::add('sms4g', 'debug', '[SMS] Message reçu sans expéditeur ou sans texte : ignoré');
			return;
		}
		// L'équipement virtuel Modem n'a pas de contact : il ne reçoit jamais de message
		$eqLogics = array();
		foreach (eqLogic::byType('sms4g', true) as $eqLogic) {
			if ($eqLogic->getLogicalId() != 'modem') {
				$eqLogics[] = $eqLogic;
			}
		}
		$shown = secureXSS(self::maskNumber($number));
		if (count($eqLogics) == 0) {
			log::add('sms4g', 'debug', '[SMS] Message reçu de ' . $shown . ' : aucun équipement SMS activé');
			return;
		}
		// Le texte est dans le log (info) : si quelque chose se passe mal ensuite, on peut toujours le retrouver
		log::add('sms4g', 'info', '[SMS] Message reçu de ' . $shown . ' : ' . self::loggableText($message));

		$sender = self::normalizePhoneNumber($number);
		$tooOld = self::isTooOld($_message);
		if ($tooOld !== false) {
			log::add('sms4g', 'warning', '[SMS] Message de ' . $shown . ' reçu avec ' . $tooOld . ' de retard : ni interaction ni réponse à une question, seulement enregistré');
		}
		$known = false;
		foreach ($eqLogics as $eqLogic) {
			$cmd = self::findCommandByNumber($eqLogic, $sender);
			if (!is_object($cmd)) {
				continue;
			}
			$known = true;
			if ($tooOld === false && $cmd->askResponse($message)) {
				return;
			}
			self::handleReceivedMessage($cmd, $number, $message, $_message, $tooOld !== false);
		}
		if ($known) {
			return;
		}
		$allowed = false;
		foreach ($eqLogics as $eqLogic) {
			if ($eqLogic->getConfiguration('allowUnknownOrigin', 0) != 1) {
				continue;
			}
			$allowed = true;
			if ($eqLogic->getConfiguration('autoAddNewNumber', 0) == 1) {
				log::add('sms4g', 'info', '[SMS] Numéro inconnu ' . $shown . ' : création de la commande');
				$newCmd = new sms4gCmd();
				$newCmd->setType('action');
				$newCmd->setSubType('message');
				$newCmd->setEqLogic_id($eqLogic->getId());
				$newCmd->setName($number);
				$newCmd->setConfiguration('phonenumber', $number);
				$newCmd->save();
				self::handleReceivedMessage($newCmd, $number, $message, $_message, $tooOld !== false);
			} else {
				log::add('sms4g', 'info', '[SMS] Numéro inconnu ' . $shown . ' mais les numéros inconnus sont autorisés');
				self::updateReceivedCommands($eqLogic, $message, $number, $_message);
			}
		}
		if (!$allowed) {
			log::add('sms4g', 'info', '[SMS] Message d\'un numéro non autorisé : ' . $shown);
		}
	}

	/**
	 * Un SMS long abandonné avant d'être complet (message `smsIncomplete` du démon). Le texte n'est pas transmis : un
	 * texte à trous tromperait. Le log d'erreur est aussi remonté par Jeedom dans le centre de messages.
	 *
	 * @param array $_message number, received (parties reçues), expected (parties attendues), reason (timeout ou overflow)
	 * @param string|null $_time
	 */
	public static function onSmsIncomplete($_message, $_time) {
		$number = isset($_message['number']) ? (string) $_message['number'] : '';
		$reason = (isset($_message['reason']) && $_message['reason'] == 'overflow') ? 'trop de messages incomplets en attente' : 'délai dépassé';
		log::add('sms4g', 'error', '[SMS] SMS incomplet de ' . secureXSS(self::maskNumber($number)) . ' : '
			. (isset($_message['received']) ? (int) $_message['received'] : 0) . ' partie(s) sur '
			. (isset($_message['expected']) ? (int) $_message['expected'] : 0) . ' reçue(s), abandonné (' . $reason . ')');
	}

	/**
	 * Dit si un SMS reçu est trop ancien pour qu'on agisse dessus (réglage smsMaxAge, en minutes, 10 par défaut,
	 * 0 pour ne jamais ignorer). L'âge est celui de la date du centre SMS (`sent`, secondes depuis 1970) : sans date
	 * lisible, ou dans le futur (horloge de Jeedom en retard), le SMS n'est pas considéré comme ancien.
	 *
	 * @param array $_message message `smsReceived` du démon
	 * @return string|false false si le SMS n'est pas trop ancien, sinon son âge lisible (« 12 min », « 3 h »…)
	 */
	private static function isTooOld($_message) {
		$maxAge = config::byKey('smsMaxAge', 'sms4g', 10);
		$maxAge = is_numeric($maxAge) ? max(0, (int) $maxAge) * 60 : 600;
		if ($maxAge == 0 || !isset($_message['sent']) || !is_numeric($_message['sent'])) {
			return false;
		}
		$age = time() - (int) $_message['sent'];
		if ($age <= $maxAge) {
			return false;
		}
		if ($age < 7200) {
			return round($age / 60) . ' min';
		}
		return ($age < 172800) ? round($age / 3600) . ' h' : round($age / 86400) . ' j';
	}

	/**
	 * Numéro de téléphone sous une forme comparable : séparateurs saisis à la main retirés ; un numéro français
	 * (+33, 0033, 33 ou 0 national suivi de 9 chiffres) devient +33 suivi de 9 chiffres. Tout autre numéro (étranger,
	 * numéro court, nom d'expéditeur alphanumérique) est renvoyé tel quel : il n'a pas de forme alternative, et on
	 * évite ainsi toute conversion hasardeuse.
	 *
	 * @param string $_number
	 * @return string
	 */
	public static function normalizePhoneNumber($_number) {
		$number = preg_replace('/[\s.\-()]/', '', (string) $_number);
		if (preg_match('/^(?:\+|00)?33([0-9]{9})$/', $number, $matches) === 1) {
			return '+33' . $matches[1];
		}
		if (preg_match('/^0([0-9]{9})$/', $number, $matches) === 1) {
			return '+33' . $matches[1];
		}
		return $number;
	}

	/**
	 * Première commande d'envoi de l'équipement dont un des numéros (séparés par ;) est l'expéditeur. La comparaison
	 * est exacte : un numéro partiel ou plus court ne correspond jamais.
	 *
	 * @param sms4g $_eqLogic
	 * @param string $_sender numéro de l'expéditeur, déjà normalisé
	 * @return sms4gCmd|null
	 */
	private static function findCommandByNumber($_eqLogic, $_sender) {
		foreach ($_eqLogic->getCmd('action') as $cmd) {
			if ($cmd->getSubType() != 'message') {
				continue;
			}
			foreach (explode(';', (string) $cmd->getConfiguration('phonenumber')) as $phonenumber) {
				if (trim($phonenumber) != '' && self::normalizePhoneNumber($phonenumber) === $_sender) {
					return $cmd;
				}
			}
		}
		return null;
	}

	/**
	 * Traite un message d'un expéditeur reconnu (ou créé) : interaction (sauf si désactivée sur l'équipement), réponse
	 * envoyée à l'expéditeur, puis commandes « Message » et « Expéditeur » de l'équipement.
	 *
	 * @param sms4gCmd $_cmd commande de l'expéditeur
	 * @param string $_number numéro tel que reçu (celui auquel on répond)
	 * @param string $_message
	 * @param array $_received message smsReceived du démon (pour la date)
	 * @param bool $_tooOld SMS reçu avec trop de retard : pas d'interaction
	 */
	private static function handleReceivedMessage($_cmd, $_number, $_message, $_received, $_tooOld = false) {
		$eqLogic = $_cmd->getEqLogic();
		if ($_tooOld) {
			log::add('sms4g', 'debug', '[SMS] Message trop ancien : interaction ignorée');
		} elseif ($eqLogic->getConfiguration('disableInteract', '0') == '0') {
			$params = array('plugin' => 'sms4g', 'reply_cmd' => $_cmd);
			if ($_cmd->getConfiguration('user') != '') {
				$user = user::byId($_cmd->getConfiguration('user'));
				if (is_object($user)) {
					$params['profile'] = $user->getLogin();
				}
			}
			$reply = interactQuery::tryToReply($_message, $params);
			if (is_array($reply) && isset($reply['reply']) && trim($reply['reply']) != '') {
				log::add('sms4g', 'info', '[SMS] Réponse à ' . secureXSS(self::maskNumber($_number)) . ' : ' . self::loggableText($reply['reply']));
				$_cmd->execute(array('title' => $reply['reply'], 'message' => '', 'number' => $_number));
			}
		} else {
			log::add('sms4g', 'debug', '[SMS] Interaction désactivée');
		}
		self::updateReceivedCommands($eqLogic, $_message, $_cmd->getName(), $_received);
	}

	/**
	 * Met à jour « Reçu le » (date donnée par le centre SMS, ou maintenant si elle est illisible), puis « Message » et
	 * « Expéditeur » : dans cet ordre, pour qu'un scénario déclenché par « Message » lise déjà la bonne date.
	 *
	 * @param sms4g $_eqLogic
	 * @param string $_message
	 * @param string $_sender ce qu'affiche « Expéditeur » (nom de la commande, ou numéro d'un inconnu)
	 * @param array $_received message smsReceived du démon (sent : secondes depuis 1970)
	 */
	private static function updateReceivedCommands($_eqLogic, $_message, $_sender, $_received) {
		$sent = (isset($_received['sent']) && is_numeric($_received['sent'])) ? (int) $_received['sent'] : time();
		$_eqLogic->checkAndUpdateCmd('received', date('d/m/Y H:i:s', $sent));
		$_eqLogic->checkAndUpdateCmd('sms', $_message);
		$_eqLogic->checkAndUpdateCmd('sender', $_sender);
	}
	/**
	 * Texte d'un SMS écrit dans un log : entre guillemets, une seule ligne (un retour à la ligne devient \n : un
	 * expéditeur ne peut pas fabriquer de fausses lignes de log), sans autre transformation (accents, apostrophes, emoji
	 * et balises restent tels quels : le visualiseur de logs du Core échappe lui-même le HTML). Comme repr() dans le
	 * log du démon. Ne pas utiliser pour une valeur affichée dans une page (widget, message) : secureXSS.
	 *
	 * @param string $_text
	 * @return string
	 */
	private static function loggableText($_text) {
		return json_encode((string) $_text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
	}

	/**
	 * Masque un numéro de téléphone pour les logs (même règle que le démon : 4 premiers et 2 derniers caractères).
	 */
	private static function maskNumber($_number) {
		$number = (string) $_number;
		return (strlen($number) > 6) ? substr($number, 0, 4) . str_repeat('X', strlen($number) - 6) . substr($number, -2) : $number;
	}
	/**
	 * Masque les données sensibles d'un texte avant log::add. Tout texte journalisé qui vient de l'extérieur (commande AT,
	 * réponse du modem, ligne de commande du démon) passe par ici. Mêmes règles, dans le même ordre, que le filtre du log du
	 * démon (SecretMaskFilter, sms4gd.py) : une nouvelle donnée sensible s'ajoute dans les deux. Pour un numéro déjà isolé
	 * (expéditeur d'un SMS...), maskNumber.
	 */
	public static function maskSecrets($_text) {
		$maskPhone = function ($_match) {
			return substr($_match[0], 0, 4) . str_repeat('X', strlen($_match[0]) - 6) . substr($_match[0], -2);
		};
		$maskAddresses = function ($_match) {
			return $_match[1] . preg_replace_callback('/(?<![0-9A-Za-z.:])[0-9A-Fa-f.:]*[.:][0-9A-Fa-f.:]*(?![0-9A-Za-z.:])/', function ($_address) {
				return self::maskModemAddress($_address[0]);
			}, $_match[2]);
		};
		// Un champ entre guillemets doubles ou non, selon le modem ; une ligne s'arrête à un guillemet simple, un crochet ou un
		// « | » (liste, ou lignes jointes)
		$field = '(?:"[^"]*"|[^,\'"|\]\r\n]*)';
		$rules = array(
			// Adresses IP que le réseau attribue au modem (réponses AT+CGCONTRDP / AT+CGDCONT?) : forme et début conservés.
			// Une ligne mal formée est masquée aussi (le premier champ n'a pas besoin d'être un nombre)
			array('/(\+CGCONTRDP:\s*' . $field . ',' . $field . ',' . $field . ')([^\'|\]\r\n]*)/', $maskAddresses),
			array('/(\+CGDCONT:\s*' . $field . ',' . $field . ',' . $field . ',)(' . $field . ')/', $maskAddresses),
			array('/(["\']?apikey["\']?\s*[:=]\s*["\']?)[^"\'&\s]+/i', '$1sEcReT'),
			// Code PIN (et PUK) d'une commande AT+CPIN=, avec ou sans guillemets ni espaces ; jamais la lecture AT+CPIN? / AT+CPIN=?
			array('/(AT\s*\+\s*CPIN\s*=)(?!\s*\?)[^\'|\]\r\n]+/i', '$1****'),
			// Arguments de la commande du démon (deamon_start), la commande exécutée n'est pas modifiée
			array('/(--apikey|--pin|--ownnumber)\s+\S+/', '$1 ***'),
			// Numéros : avec "+", format national (avec ou sans séparateurs), chiffres internationaux sans "+" ; jamais au milieu d'un mot
			array('/\+\d{6,15}/', $maskPhone),
			array('/(?<![\w.+])0\d{8,14}(?!\w)/', $maskPhone),
			array('/(?<![\w.+])0\d(?:[ .-]\d{2}){4}(?!\w)/', $maskPhone),
			array('/(?<![\w.+])33[1-9]\d{8}(?!\w)/', $maskPhone),
		);
		$text = (string) $_text;
		foreach ($rules as $rule) {
			$text = ($rule[1] instanceof Closure) ? preg_replace_callback($rule[0], $rule[1], $text) : preg_replace($rule[0], $rule[1], $text);
		}
		return $text;
	}

	/**
	 * Une adresse IP attribuée par le réseau, masquée : sa forme et son début restent (10.x.x.x, 2a01:x:x::x, 253.222.x...
	 * pour une IPv6 écrite en 16 nombres), le masque qui la suit (8 ou 32 nombres) et 0.0.0.0 aussi. Même règle que le démon
	 * (wwanlib/apn.py, maskAddresses).
	 */
	private static function maskModemAddress($_address) {
		if (strpos($_address, ':') !== false) {
			$groups = explode(':', $_address);
			$first = null;
			foreach ($groups as $index => $group) {
				if ($group !== '' && $first === null) {
					$first = $index;
				} elseif ($group !== '') {
					$groups[$index] = 'x';
				}
			}
			return implode(':', $groups);
		}
		$parts = explode('.', $_address);
		foreach ($parts as $part) {
			if (!ctype_digit($part)) {
				return preg_replace('/[0-9A-Fa-f]/', 'x', $_address);
			}
		}
		if (count(array_filter($parts, fn($_part) => (int) $_part != 0)) == 0) {
			return $_address;
		}
		$kept = in_array(count($parts), array(16, 32)) ? 2 : 1;
		$length = (count($parts) == 8) ? 4 : ((count($parts) == 32) ? 16 : count($parts)); // ce qui suit est le masque
		foreach ($parts as $index => $part) {
			if ($index >= $kept && $index < $length) {
				$parts[$index] = 'x';
			}
		}
		return implode('.', $parts);
	}

	/*     * *********************Méthode d'instance************************* */
	public function preSave() {
		if ($this->getConfiguration('allowUnknownOrigin', 0) == 0) {
			$this->setConfiguration('autoAddNewNumber', 0);
		}
	}

	public function postSave() {
		// Équipement virtuel Modem : ses commandes sont gérées par manageModemEquipment()
		if ($this->getLogicalId() == 'modem') {
			return;
		}
		$sms = $this->getCmd(null, 'sms');
		if (!is_object($sms)) {
			$sms = new sms4gCmd();
			$sms->setEqLogic_id($this->getId());
			$sms->setLogicalId('sms');
			$sms->setIsVisible(0);
			$sms->setName(__('Message', __FILE__));
			$sms->setTemplate('dashboard', 'core::line');
			$sms->setTemplate('mobile', 'core::line');
			$sms->setDisplay('forceReturnLineBefore', 1);
			$sms->setDisplay('forceReturnLineAfter', 1);
		}
		$sms->setType('info');
		$sms->setSubType('string');
		$sms->save();

		$received = $this->getCmd(null, 'received');
		if (!is_object($received)) {
			$received = new sms4gCmd();
			$received->setEqLogic_id($this->getId());
			$received->setLogicalId('received');
			$received->setIsVisible(0);
			$received->setName(__('Reçu le', __FILE__));
			$received->setTemplate('dashboard', 'core::line');
			$received->setTemplate('mobile', 'core::line');
			$received->setDisplay('forceReturnLineBefore', 1);
			$received->setDisplay('forceReturnLineAfter', 1);
		}
		$received->setType('info');
		$received->setSubType('string');
		$received->save();

		$sender = $this->getCmd(null, 'sender');
		if (!is_object($sender)) {
			$sender = new sms4gCmd();
			$sender->setEqLogic_id($this->getId());
			$sender->setLogicalId('sender');
			$sender->setIsVisible(0);
			$sender->setName(__('Expéditeur', __FILE__));
			$sender->setTemplate('dashboard', 'core::line');
			$sender->setTemplate('mobile', 'core::line');
			$sender->setDisplay('forceReturnLineBefore', 1);
			$sender->setDisplay('forceReturnLineAfter', 1);
		}
		$sender->setType('info');
		$sender->setSubType('string');
		$sender->save();

		$customNumber = $this->getCmd(null, 'send_to_custom_number');
		if (!is_object($customNumber)) {
			$customNumber = new sms4gCmd();
			$customNumber->setEqLogic_id($this->getId());
			$customNumber->setLogicalId('send_to_custom_number');
			$customNumber->setIsVisible(0);
			$customNumber->setName(__('Envoyer message à', __FILE__));
			$customNumber->setType('action');
			$customNumber->setSubType('message');
			$customNumber->setDisplay('title_placeholder', __('Numéro', __FILE__));
			$customNumber->save();
		}
	}
}

class sms4gCmd extends cmd {
	/*     * *************************Attributs****************************** */

	/*     * ***********************Méthode static*************************** */

	/*     * *********************Méthode d'instance************************* */

	public function dontRemoveCmd() {
		// Équipement virtuel Modem : seules les commandes créées par le plugin sont protégées (les anciennes
		// commandes signal / connexion des équipements SMS se suppriment à la main)
		$eqLogic = $this->getEqLogic();
		if (is_object($eqLogic) && $eqLogic->getLogicalId() == 'modem') {
			return in_array($this->getLogicalId(), array('signal', 'signal_quality', 'operator', 'connection', 'connection_state', 'online', 'at_status', 'at_response', 'at_command', 'restart_modem', 'self_test', 'self_test_result'));
		}
		if (str_starts_with($this->getLogicalId(), 'delivery_status_') || str_starts_with($this->getLogicalId(), 'delivery_success_')) {
			return true;
		}
		return false;
	}

	/**
	 * Crée les commandes compagnon de cette commande d'action de type message, si elles n'existent
	 * pas déjà : "Statut" (texte, pour affichage) et "Remis" (binaire 1/0, pour condition de scénario).
	 *
	 * @return void
	 */
	public function postSave() {
		if ($this->getType() != 'action' || $this->getSubType() != 'message' || $this->getLogicalId() == 'at_command') {
			return;
		}
		$eqLogic = $this->getEqLogic();
		// send_to_custom_number n'a pas de destinataire fixe : la destination réelle est
		// affichée dans la valeur des commandes (cf jeesms4g.php), pas dans leur nom
		$label = ($this->getLogicalId() == 'send_to_custom_number') ? 'Custom' : $this->getName();

		$statusLogicalId = 'delivery_status_' . $this->getId();
		if (!is_object($eqLogic->getCmd(null, $statusLogicalId))) {
			$deliveryStatus = new sms4gCmd();
			$deliveryStatus->setEqLogic_id($this->getEqLogic_id());
			$deliveryStatus->setLogicalId($statusLogicalId);
			$deliveryStatus->setIsVisible(0);
			$deliveryStatus->setType('info');
			$deliveryStatus->setSubType('string');
			$deliveryStatus->setName(__('Statut', __FILE__) . ' - ' . $label);
			$deliveryStatus->setTemplate('dashboard', 'core::line');
			$deliveryStatus->setTemplate('mobile', 'core::line');
			$deliveryStatus->setDisplay('forceReturnLineBefore', 1);
			$deliveryStatus->setDisplay('forceReturnLineAfter', 1);
			$deliveryStatus->save();
		}

		$successLogicalId = 'delivery_success_' . $this->getId();
		if (!is_object($eqLogic->getCmd(null, $successLogicalId))) {
			$deliverySuccess = new sms4gCmd();
			$deliverySuccess->setEqLogic_id($this->getEqLogic_id());
			$deliverySuccess->setLogicalId($successLogicalId);
			$deliverySuccess->setIsVisible(0);
			$deliverySuccess->setType('info');
			$deliverySuccess->setSubType('binary');
			$deliverySuccess->setName(__('Remis', __FILE__) . ' - ' . $label);
			$deliverySuccess->setTemplate('dashboard', 'core::icon');
			$deliverySuccess->setTemplate('mobile', 'core::icon');
			// Sans ça, un envoi qui repasse à la même valeur (souvent 1) ne génère pas d'événement
			$deliverySuccess->setConfiguration('repeatEventManagement', 'always');
			$deliverySuccess->save();
		}
	}

	/**
	 * Supprime la commande compagnon "accusé de réception" lorsque cette commande d'action
	 * de type message est supprimée. Utilise preRemove() (et non postRemove()) car DB::remove()
	 * réinitialise l'id de l'objet à null avant d'appeler postRemove().
	 *
	 * @return void
	 */
	public function preRemove() {
		if ($this->getType() != 'action' || $this->getSubType() != 'message' || $this->getLogicalId() == 'at_command') {
			return;
		}
		$eqLogic = $this->getEqLogic();
		foreach (array('delivery_status_', 'delivery_success_') as $prefix) {
			$companion = $eqLogic->getCmd(null, $prefix . $this->getId());
			if (is_object($companion)) {
				$companion->remove();
			}
		}
	}

	public function preSave() {
		if ($this->getSubtype() == 'message' && !in_array($this->getLogicalId(), array('send_to_custom_number', 'at_command'))) {
			$this->setDisplay('title_disable', 1);
		}
	}

	public function execute($_options = null) {
		if ($this->getLogicalId() == 'restart_modem') {
			return sms4g::restartModem();
		}
		if ($this->getLogicalId() == 'self_test') {
			return sms4g::runSelfTest();
		}
		if ($this->getLogicalId() == 'at_command') {
			// Commande AT du mode diagnostic : la commande est le message, le délai (facultatif) est le titre
			return sms4g::sendAtCommand(isset($_options['message']) ? $_options['message'] : '', isset($_options['title']) ? $_options['title'] : '');
		}
		$title = isset($_options['title']) ? $_options['title'] : '';
		$message = isset($_options['message']) ? $_options['message'] : '';
		if (isset($_options['answer'])) {
			$message .= ' (' . implode(';', $_options['answer']) . ')';
		}
		$isCustomNumber = ($this->getLogicalId() == 'send_to_custom_number');
		if (isset($_options['number'])) {
			// Réponse à une interaction : le numéro de l'expéditeur
			$phonenumbers = array($_options['number']);
		} elseif ($isCustomNumber) {
			// "Envoyer message à" : le ou les numéros (séparés par ;) sont le titre, le texte est le message
			$phonenumbers = explode(';', $title);
		} else {
			$phonenumbers = explode(';', $this->getConfiguration('phonenumber'));
		}
		$message = trim($message);
		if ($message == '' && !$isCustomNumber) {
			$message = trim($title);
		}
		return sms4g::sendSms($phonenumbers, $message, $this->getId());
	}
}
