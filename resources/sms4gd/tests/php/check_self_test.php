<?php
// Vrai sms4g::onSelfTest, avec de faux objets Jeedom. Lancé par test_phpChecks.py.

class eqLogic {}
class cmd {}

class log {
    public static $lines = [];
    // Comme le Core avec l'option « ajouter un message à chaque erreur »
    public static function add($_log, $_level, $_message, $_logicalId = '') {
        self::$lines[] = [$_level, $_message];
        if ($_level == 'error') {
            message::add($_log, $_message, '', $_logicalId);
        }
    }
}

class message {
    public static $added = [];
    // Comme le Core : un message de même identifiant n'est pas recréé
    public static function add($_plugin, $_message, $_action = '', $_logicalId = '') {
        if ($_logicalId == '' || !in_array($_logicalId, array_column(self::$added, 1))) {
            self::$added[] = [$_message, $_logicalId];
        }
    }
    public static function removeByPluginLogicalId($_plugin, $_logicalId) {
        self::$added = array_values(array_filter(self::$added, fn($_added) => $_added[1] != $_logicalId));
    }
}

$translations = [];
function __($_text, $_file = '') {
    return $GLOBALS['translations'][$_text] ?? $_text;
}

function secureXSS($_text) {
    return htmlspecialchars($_text, ENT_QUOTES);
}

class fakeModem {
    public $values = [];
    public function checkAndUpdateCmd($_logicalId, $_value, $_time = null) {
        $this->values[$_logicalId] = $_value;
    }
}

function check(bool $ok, string $label, $actual = null) {
    if (!$ok) {
        echo "KO $label" . ($actual !== null ? ' : ' . json_encode($actual, JSON_UNESCAPED_UNICODE) : '') . PHP_EOL;
        exit(1);
    }
}

$source = preg_replace('/^<\?php/', '', file_get_contents(__DIR__ . '/../../../../core/class/sms4g.class.php'));
eval(preg_replace('/^[ \t]*require_once\b[^\r\n]*core\.inc\.php[^\r\n]*/m', '', $source));

/** Un résultat reçu du démon : valeur de la commande (null : inchangée), lignes de log, messages */
function receive($_status, $_reason = '', $_restarted = false) {
    log::$lines = [];
    message::$added = [];
    $modem = new fakeModem();
    sms4g::onSelfTest($modem, ['type' => 'selfTest', 'status' => $_status, 'reason' => $_reason, 'duration' => 1.0, 'restarted' => $_restarted], null);
    return [$modem->values['self_test_result'] ?? null, log::$lines, message::$added];
}

$again = ' (again after a restart: intervention needed)';
$lost = 'the SMS sent to the SIM did not come back';
$noReceipt = 'the SMS came back but its delivery report did not';
$failures = [
    // statut, raison du démon, modem redémarré, commande, détail
    ['noReception', $lost, false, 'Echec : SMS non reçu', "Echec : le SMS envoyé à la SIM n'est pas revenu"],
    ['noReception', $lost, true, 'Echec : SMS non reçu (redémarré)', "Echec : le SMS envoyé à la SIM n'est pas revenu, le modem a été redémarré"],
    ['noReception', $lost . $again, false, 'Echec : SMS non reçu (persistant)', "Echec : le SMS envoyé à la SIM n'est pas revenu, malgré un redémarrage du modem il y a moins d'une heure"],
    ['noReceipt', $noReceipt, false, 'Echec : accusé non reçu', 'Echec : le SMS est revenu, mais pas son accusé de réception'],
    ['noReceipt', $noReceipt, true, 'Echec : accusé non reçu (redémarré)', 'Echec : le SMS est revenu, mais pas son accusé de réception, le modem a été redémarré'],
    ['noReceipt', $noReceipt . $again, false, 'Echec : accusé non reçu (persistant)', "Echec : le SMS est revenu, mais pas son accusé de réception, malgré un redémarrage du modem il y a moins d'une heure"],
    ['skipped', 'the SMS could not be sent (CMS 38)', false, 'Echec : SMS non envoyé', "Echec : le SMS n'a pas été envoyé, erreur : CMS 38"],
    ['skipped', 'the SMS could not be queued (Modem stopped)', false, 'Echec : SMS non envoyé', "Echec : le SMS n'a pas été envoyé, erreur : Modem stopped"],
    ['skipped', 'the SMS stayed in the queue', false, 'Echec : SMS non envoyé', "Echec : le SMS n'a pas été envoyé, il est toujours en attente après une minute"],
    ['skipped', 'the SMS could not be queued (The queue of SMS is full (100))', false, 'Echec : SMS non envoyé', "Echec : le SMS n'a pas été envoyé, trop de SMS sont déjà en attente"],
    ['skipped', 'no number for the SIM', false, 'Echec : SMS non envoyé', "Echec : le SMS n'a pas été envoyé, le numéro de la SIM n'est pas renseigné"],
    ['skipped', 'modem not connected', false, 'Echec : SMS non envoyé', "Echec : le SMS n'a pas été envoyé, le modem n'est pas connecté"],
    // Erreur du modem : numéro masqué, balises sans effet, longueur sans effet sur la commande
    ['skipped', 'the SMS could not be sent (<b>+33612345678</b>)', false, 'Echec : SMS non envoyé', "Echec : le SMS n'a pas été envoyé, erreur : &lt;b&gt;+336XXXXXX78&lt;/b&gt;"],
    ['skipped', 'the SMS could not be sent (' . str_repeat('x', 300) . ')', false, 'Echec : SMS non envoyé', "Echec : le SMS n'a pas été envoyé, erreur : " . str_repeat('x', 300)],
];
foreach ($failures as [$status, $reason, $restarted, $result, $detail]) {
    [$value, $lines, $added] = receive($status, $reason, $restarted);
    check($value === $result, "$reason : commande", $value);
    check($lines === [['error', '[AUTOTEST] ' . $detail]], "$reason : log", $lines);
    check($added === [['Auto-test SMS - ' . $detail, 'sms4gSelfTest']], "$reason : un seul message", $added);
}

// Réussite : le message du dernier échec disparaît, les autres restent
message::$added = [['échec', 'sms4gSelfTest'], ['autre', 'sms4gSimMissing']];
log::$lines = [];
$modem = new fakeModem();
sms4g::onSelfTest($modem, ['status' => 'ok', 'reason' => '', 'restarted' => false], null);
check($modem->values === ['self_test_result' => 'OK'], 'réussite : commande', $modem->values);
check(log::$lines === [['info', '[AUTOTEST] OK']], 'réussite : log', log::$lines);
check(message::$added === [['autre', 'sms4gSimMissing']], 'réussite : message retiré', message::$added);

// Test déjà en cours et résultat inconnu : commande et messages inchangés
check(receive('skipped', 'a test is already running') === [null, [['warning', '[AUTOTEST] Un auto-test est déjà en cours']], []], 'test déjà en cours');
check(receive('other') === [null, [['warning', '[AUTOTEST] Résultat inconnu : other']], []], 'résultat inconnu');

// Historique du Core : 127 caractères au plus, dans chaque langue
foreach (glob(__DIR__ . '/../../../../core/i18n/*.json') as $file) {
    $translations = [];
    foreach (json_decode(file_get_contents($file), true) as $texts) {
        foreach ((array) $texts as $text => $translation) {
            $translations[stripslashes($text)] = $translation;
        }
    }
    foreach ($failures as [$status, $reason, $restarted]) {
        [$value] = receive($status, $reason, $restarted);
        check(mb_strlen($value) <= 127, basename($file) . " : $reason", $value);
    }
}

echo 'OK' . PHP_EOL;
