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

require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';

/**
 * Accès à l'API du plugin limité au serveur local (mode de l'API dans la configuration de Jeedom) : seul le démon
 * l'utilise, par 127.0.0.1. Réappliqué à chaque mise à jour, journalisé quand il change.
 */
function sms4g_restrictApiToLocalhost() {
	$apiMode = config::byKey('api::sms4g::mode');
	if ($apiMode != 'localhost') {
		config::save('api::sms4g::mode', 'localhost');
		log::add('sms4g', 'info', '[API] Accès à l\'API du plugin limité au serveur local (était : ' . ($apiMode == '' ? 'enable' : $apiMode) . ')');
	}
}

/**
 * Ménage dans les répertoires du plugin : fichiers d'anciennes versions, que la mise à jour du Core ne supprime pas.
 *
 * Appelée par le Core après chaque installation ou mise à jour du plugin, même désactivé, avant sms4g_install ou
 * sms4g_update. N'utilise pas la classe sms4g : le Core ne la charge pas quand le plugin est désactivé.
 */
function sms4g_post_plugin_install(): void {
	$pluginDir = dirname(__DIR__);
	try {
		$pathsToRemove = array(
			// Accepte fichiers ET répertoires (rm -rf) — ajouter ici les chemins à supprimer à chaque mise à jour
			// Fichiers de développement livrés par d'anciennes versions (exclus de l'archive)
			$pluginDir . '/.github',
			$pluginDir . '/.vscode',
			$pluginDir . '/tests',
			$pluginDir . '/.gitattributes',
			$pluginDir . '/.gitignore',
			$pluginDir . '/CLAUDE.md',
			$pluginDir . '/README.md',
			$pluginDir . '/phpstan.neon.dist',
			$pluginDir . '/.flake8',
			$pluginDir . '/ruff.toml',
			$pluginDir . '/resources/sms4gd/tests',
		);
		$cleanupRemoved = 0;
		$cleanupErrors = 0;
		foreach ($pathsToRemove as $path) {
			if (file_exists($path)) {
				$output = array();
				$returnVar = 0;
				exec('rm -rf ' . escapeshellarg($path) . ' 2>&1', $output, $returnVar);
				if ($returnVar !== 0) {
					$cleanupErrors++;
					log::add('sms4g', 'warning', '[CLEANUP_KO] Echec suppression "' . $path . '" (Code: ' . $returnVar . ') : ' . implode(' ', $output));
				} else {
					$cleanupRemoved++;
					log::add('sms4g', 'info', '[CLEANUP_OK] Chemin supprimé : ' . $path);
				}
			}
		}
		$cleanupSummary = count($pathsToRemove) . ' chemin(s) vérifié(s), ' . $cleanupRemoved . ' supprimé(s)';
		if ($cleanupErrors > 0) {
			$cleanupSummary .= ', ' . $cleanupErrors . ' erreur(s)';
		}
		log::add('sms4g', 'debug', '[CLEANUP] ' . $cleanupSummary);
	} catch (Exception $e) {
		log::add('sms4g', 'warning', '[CLEANUP_KO] Erreur lors du nettoyage : ' . $e->getMessage());
	}
}

function sms4g_install() {
	$pluginVersion = sms4g::getPluginVersion();
	config::save('pluginVersion', $pluginVersion, 'sms4g');
	message::removeAll('sms4g', 'install');
	message::add('sms4g', sprintf(__('Activation du plugin SMS 4G (version %s)', __FILE__), $pluginVersion), '', 'install');

	sms4g::getPythonDepFromRequirements();

	sms4g_restrictApiToLocalhost();
	if (config::byKey('pythonVersion', 'sms4g') == '') {
		config::save('pythonVersion', '?.?.?', 'sms4g');
	}
	if (config::byKey('pyenvVersion', 'sms4g') == '') {
		config::save('pyenvVersion', '?.?.?', 'sms4g');
	}
	if (config::byKey('port', 'sms4g') == '') {
		config::save('port', 'none', 'sms4g');
	}
	if (config::byKey('socketport', 'sms4g') == '') {
		config::save('socketport', sms4g::SOCKET_PORT, 'sms4g');
	}
	if (config::byKey('serialRate', 'sms4g') == '') {
		config::save('serialRate', '115200', 'sms4g');
	}
	if (config::byKey('cycle', 'sms4g') == '') {
		config::save('cycle', '30', 'sms4g');
	}
	if (config::byKey('maxSmsPartsPerGroup', 'sms4g') == '') {
		config::save('maxSmsPartsPerGroup', '0', 'sms4g');
	}
	if (config::byKey('smsTtl', 'sms4g') == '') {
		config::save('smsTtl', '60', 'sms4g');
	}
	if (config::byKey('concatPartsTtl', 'sms4g') == '') {
		config::save('concatPartsTtl', '300', 'sms4g');
	}
	if (config::byKey('smsMaxAge', 'sms4g') == '') {
		config::save('smsMaxAge', '10', 'sms4g');
	}
	if (config::byKey('reconnectBaseDelay', 'sms4g') == '') {
		config::save('reconnectBaseDelay', '5', 'sms4g');
	}
	if (config::byKey('reconnectMaxDelay', 'sms4g') == '') {
		config::save('reconnectMaxDelay', '300', 'sms4g');
	}
	if (config::byKey('reconnectMaxAttempts', 'sms4g') == '') {
		config::save('reconnectMaxAttempts', '10', 'sms4g');
	}
	if (config::byKey('debugInstallUpdates', 'sms4g') == '') {
		config::save('debugInstallUpdates', '0', 'sms4g');
	}
	if (config::byKey('debugRestorePyEnv', 'sms4g') == '') {
		config::save('debugRestorePyEnv', '0', 'sms4g');
	}
	if (config::byKey('debugRestoreVenv', 'sms4g') == '') {
		config::save('debugRestoreVenv', '0', 'sms4g');
	}
	if (config::byKey('disableUpdateMsg', 'sms4g') == '') {
		config::save('disableUpdateMsg', '0', 'sms4g');
	}
	if (config::byKey('diagMode', 'sms4g') == '') {
		config::save('diagMode', '0', 'sms4g');
	}
	if (config::byKey('messagePause', 'sms4g') == '') {
		config::save('messagePause', '5', 'sms4g');
	}
	if (config::byKey('replyDelay', 'sms4g') == '') {
		config::save('replyDelay', '3', 'sms4g');
	}
	if (config::byKey('selfTestHours', 'sms4g') == '') {
		config::save('selfTestHours', '0', 'sms4g');
	}
	if (config::byKey('selfTestRestart', 'sms4g') == '') {
		config::save('selfTestRestart', '0', 'sms4g');
	}
	if (config::byKey('maskPdu', 'sms4g') == '') {
		config::save('maskPdu', '0', 'sms4g');
	}
	// APN : un choix de l'utilisateur, écrit dans le modem seulement par le bouton « Appliquer » (apnCustom vide par défaut)
	if (config::byKey('apnMode', 'sms4g') == '') {
		config::save('apnMode', 'auto', 'sms4g');
	}

	// Équipement virtuel Modem (connexion, signal, réseau, commande AT de diagnostic)
	try {
		sms4g::manageModemEquipment();
	} catch (\Exception $e) {
		log::add('sms4g', 'error', '[MODEM] Création de l\'équipement virtuel Modem impossible : ' . $e->getMessage());
	}

	$dependencyInfo = sms4g::dependancy_info();
	if (!isset($dependencyInfo['state'])) {
		message::add('sms4g', __('Veuillez vérifier les dépendances', __FILE__));
	} elseif ($dependencyInfo['state'] === 'nok') {
		try {
			$plugin = plugin::byId('sms4g');
			$plugin->dependancy_install();
		} catch (\Throwable $th) {
			message::add('sms4g', __('Une erreur est survenue à l\'installation automatique des dépendances. Vérifiez les logs et relancez les dépendances manuellement', __FILE__));
		}
	}
}

function sms4g_update() {
	$pluginVersion = sms4g::getPluginVersion();
	config::save('pluginVersion', $pluginVersion, 'sms4g');
	if (config::byKey('disableUpdateMsg', 'sms4g', '0') === '0') {
		message::removeAll('sms4g', 'update');
		message::add('sms4g', sprintf(__('Mise à jour du plugin SMS 4G (version %s)', __FILE__), $pluginVersion), '', 'update');
	}

	sms4g::getPythonDepFromRequirements();

	sms4g_restrictApiToLocalhost();
	if (config::byKey('pythonVersion', 'sms4g') == '') {
		config::save('pythonVersion', '?.?.?', 'sms4g');
	}
	if (config::byKey('pyenvVersion', 'sms4g') == '') {
		config::save('pyenvVersion', '?.?.?', 'sms4g');
	}
	if (config::byKey('port', 'sms4g') == '') {
		config::save('port', 'none', 'sms4g');
	}
	if (config::byKey('socketport', 'sms4g') == '') {
		config::save('socketport', sms4g::SOCKET_PORT, 'sms4g');
	}
	if (config::byKey('serialRate', 'sms4g') == '') {
		config::save('serialRate', '115200', 'sms4g');
	}
	if (config::byKey('cycle', 'sms4g') == '') {
		config::save('cycle', '30', 'sms4g');
	}
	if (config::byKey('maxSmsPartsPerGroup', 'sms4g') == '') {
		config::save('maxSmsPartsPerGroup', '0', 'sms4g');
	}
	if (config::byKey('smsTtl', 'sms4g') == '') {
		config::save('smsTtl', '60', 'sms4g');
	}
	if (config::byKey('concatPartsTtl', 'sms4g') == '') {
		config::save('concatPartsTtl', '300', 'sms4g');
	}
	if (config::byKey('smsMaxAge', 'sms4g') == '') {
		config::save('smsMaxAge', '10', 'sms4g');
	}
	if (config::byKey('reconnectBaseDelay', 'sms4g') == '') {
		config::save('reconnectBaseDelay', '5', 'sms4g');
	}
	if (config::byKey('reconnectMaxDelay', 'sms4g') == '') {
		config::save('reconnectMaxDelay', '300', 'sms4g');
	}
	if (config::byKey('reconnectMaxAttempts', 'sms4g') == '') {
		config::save('reconnectMaxAttempts', '10', 'sms4g');
	}
	if (config::byKey('debugInstallUpdates', 'sms4g') == '') {
		config::save('debugInstallUpdates', '0', 'sms4g');
	}
	if (config::byKey('debugRestorePyEnv', 'sms4g') == '') {
		config::save('debugRestorePyEnv', '0', 'sms4g');
	}
	if (config::byKey('debugRestoreVenv', 'sms4g') == '') {
		config::save('debugRestoreVenv', '0', 'sms4g');
	}
	if (config::byKey('disableUpdateMsg', 'sms4g') == '') {
		config::save('disableUpdateMsg', '0', 'sms4g');
	}
	if (config::byKey('diagMode', 'sms4g') == '') {
		config::save('diagMode', '0', 'sms4g');
	}
	if (config::byKey('messagePause', 'sms4g') == '') {
		config::save('messagePause', '5', 'sms4g');
	}
	if (config::byKey('replyDelay', 'sms4g') == '') {
		config::save('replyDelay', '3', 'sms4g');
	}
	if (config::byKey('selfTestHours', 'sms4g') == '') {
		config::save('selfTestHours', '0', 'sms4g');
	}
	if (config::byKey('selfTestRestart', 'sms4g') == '') {
		config::save('selfTestRestart', '0', 'sms4g');
	}
	if (config::byKey('maskPdu', 'sms4g') == '') {
		config::save('maskPdu', '0', 'sms4g');
	}
	// APN : un choix de l'utilisateur, écrit dans le modem seulement par le bouton « Appliquer » (apnCustom vide par défaut)
	if (config::byKey('apnMode', 'sms4g') == '') {
		config::save('apnMode', 'auto', 'sms4g');
	}

	// Le mode texte n'existe plus : les SMS sont toujours envoyés et reçus en PDU
	config::remove('textMode', 'sms4g');
	// Le signal et le réseau ne sont plus recopiés dans la configuration : ils sont sur l'équipement Modem
	config::remove('signalStrength', 'sms4g');
	config::remove('networkName', 'sms4g');

	// Équipement virtuel Modem (connexion, signal, réseau, commande AT de diagnostic)
	try {
		sms4g::manageModemEquipment();
	} catch (\Exception $e) {
		log::add('sms4g', 'error', '[MODEM] Création de l\'équipement virtuel Modem impossible : ' . $e->getMessage());
	}

	$dependencyInfo = sms4g::dependancy_info();
	if (!isset($dependencyInfo['state'])) {
		message::add('sms4g', __('Veuillez vérifier les dépendances', __FILE__));
	} elseif ($dependencyInfo['state'] === 'nok') {
		try {
			$plugin = plugin::byId('sms4g');
			$plugin->dependancy_install();
		} catch (\Throwable $th) {
			message::add('sms4g', __('Une erreur est survenue à la mise à jour automatique des dépendances. Vérifiez les logs et relancez les dépendances manuellement', __FILE__));
		}
	}

	// Crée les commandes compagnon manquantes sur les équipements SMS créés avant l'ajout de cette fonctionnalité
	foreach (eqLogic::byType('sms4g') as $eqLogic) {
		if ($eqLogic->getLogicalId() == 'modem') {
			continue;
		}
		foreach ($eqLogic->getCmd('action') as $cmd) {
			if ($cmd->getSubType() == 'message' && (!is_object($eqLogic->getCmd(null, 'delivery_status_' . $cmd->getId())) || !is_object($eqLogic->getCmd(null, 'delivery_success_' . $cmd->getId())))) {
				$cmd->save();
			}
		}
		// Commande « Reçu le » (date du dernier message reçu) : créée par l'enregistrement de l'équipement
		if (!is_object($eqLogic->getCmd(null, 'received'))) {
			$eqLogic->save();
		}
	}
	$paths = array(
		'resources/sms4gd/gsmmodem/compat.py',
	);
	foreach ($paths as $path) {
		$file = dirname(__FILE__) . '/../' . $path;
		if (file_exists($file)) {
			if (is_dir($file)) {
				exec('rm -rf ' . escapeshellarg($file), $output, $return_var);
				if ($return_var != 0) {
					log::add('sms4g', 'error', 'Failed to remove ' . $file . ' (return code: ' . $return_var . ')');
				}
			} else {
				if (!unlink($file)) {
					log::add('sms4g', 'error', 'Failed to remove ' . $file);
				}
			}
		}
	}
}

function sms4g_remove() {

}

?>
