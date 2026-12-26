<?php
// Vrais deamon_info, deamon_start, deamon_stop, portConflict et releaseModemPort de sms4g.class.php, avec le vrai démon, un faux Jeedom et un
// fichier à la place du port du modem ; seule la commande de lancement est remplacée. Un cas par lancement, dans son propre dossier. Lancé par test_daemonLifecycle.py.
// Arguments : cas, dossier, adresse du faux Jeedom, clé API, Python, script du démon.
[, $scenario, $folder, $callback, $apiKey, $python, $daemon] = $argv;

class log {
    public static $lines = [];
    public static function add($log, $level, $message, $logicalId = '') {
        static::$lines[] = [$level, $message];
        if ($level === 'error') { message::$messages[$logicalId] = $message; }
    }
}
class message {
    public static $messages = [];
    public static function removeAll($plugin, $logicalId = '', $search = false) {
        foreach (array_keys(static::$messages) as $id) {
            if ($search ? strpos($id, $logicalId) !== false : $id === $logicalId) { unset(static::$messages[$id]); }
        }
    }
}
class config {
    public static $values = [];
    public static function byKey($key, $plugin = 'core', $default = '') { return static::$values[$key] ?? $default; }
    public static function save($key, $value, $plugin = 'core') { static::$values[$key] = $value; }
}
class jeedom {
    public static function getTmpFolder($plugin = '') { return $GLOBALS['folder']; }
    public static function apiAccess($key, $plugin) { return $key === $GLOBALS['apiKey'] && $plugin === 'sms4g'; }
    public static function getUsbMapping($port) { return $port; }
}
class system {
    public static function getCmdSudo() { return ''; }
    public static function fuserk($port) { exec('fuser -k ' . escapeshellarg($port) . ' > /dev/null 2>&1'); }
    // Par nom : limité aux démons de ce cas (leur commande contient son dossier)
    public static function kill($find, $kill9 = true) {
        foreach (is_numeric($find) ? [(int)$find] : daemons() as $pid) { posix_kill($pid, is_numeric($find) ? SIGTERM : SIGKILL); }
    }
}
function __($text, $file) { return $text; }

function daemons(): array {
    $found = [];
    foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
        $command = str_replace("\0", ' ', (string)@file_get_contents($file));
        if (strpos($command, $GLOBALS['folder'] . '/deamon.pid') !== false && strpos($command, 'sh -c') !== 0) {
            $found[] = (int)basename(dirname($file));
        }
    }
    return $found;
}
function freePort(): int {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    return (int)substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
}
function check(bool $ok, string $label): void {
    if (!$ok) {
        echo "KO $label\n" . json_encode([log::$lines, message::$messages], JSON_UNESCAPED_UNICODE) . "\n" . @file_get_contents($GLOBALS['folder'] . '/daemon.log');
        exit(1);
    }
}

$source = file_get_contents(__DIR__ . '/../../../../core/class/sms4g.class.php');
$methods = '';
foreach (['daemonPidFile', 'daemonPid', 'checkCallbackApiKey', 'deamon_info', 'fatalModemErrorText', 'deamon_start', 'portConflict', 'deamon_stop', 'releaseModemPort'] as $name) {
    if (!preg_match('/^\t(?:private|public) static function ' . $name . '\(.*?^\t}$/ms', $source, $match)) {
        echo "KO méthode introuvable : $name";
        exit(1);
    }
    $methods .= $match[0] . "\n";
}
preg_match_all('/^\t(?:private )?const (?:SOCKET_PORT|DAEMON_START_TIMEOUT) = .*$/m', $source, $consts);
eval('class sms4g { ' . implode("\n", $consts[0]) . "\n" . $methods . '
    private static function getPyEnvVersion() {}
    private static function getPythonVersion() {}
    private static function manageModemEquipment() {}
    private static function maskSecrets($text) { return $text; }
    private static function daemonCommand(): string {
        global $folder, $callback, $apiKey, $python, $daemon;
        return escapeshellarg($python) . " " . escapeshellarg($daemon) . " --socketport " . config::byKey("socketport") . " --callback " . escapeshellarg($callback)
            . " --apikey " . $apiKey . " --device " . $folder . "/modem --loglevel info --pid " . $folder . "/deamon.pid >> " . $folder . "/daemon.log 2>&1";
    }
}');

/** Démarrage en échec signalé vite, par un seul message, sans rien laisser ; puis démarrage réussi sur d'autres ports, message retiré */
function checkFailure(string $id, string $text): void {
    $started = microtime(true);
    check(sms4g::deamon_start() === false && microtime(true) - $started < 15, 'échec signalé vite');
    check(array_keys(message::$messages) === [$id] && strpos(message::$messages[$id], $text) !== false, "message attendu : $text");
    check(strpos(message::$messages[$id], 'motdepasse') === false, 'ligne de commande jamais affichée');
    check(daemons() === [] && !file_exists($GLOBALS['folder'] . '/deamon.pid'), 'rien ne reste');
}
function checkRestart(): void {
    config::$values['socketport'] = freePort();
    check(sms4g::deamon_start() === true && message::$messages === [], 'démarrage réussi ensuite, message retiré');
}

touch("$folder/modem");
config::$values = ['socketport' => $argv[7] ?? freePort(), 'port' => "$folder/modem"];
if ($scenario === 'start') {
    // Second processus PHP du cas « double »
    exit(sms4g::deamon_start() === true ? 0 : 1);
}
register_shutdown_function(function () { system::kill('sms4gd.py'); });
$program = null;

switch (explode(':', $scenario)[0]) {
    case 'startStop':
        check(sms4g::deamon_info()['state'] === 'nok', 'arrêté au départ');
        check(sms4g::deamon_start() === true && sms4g::deamon_info()['state'] === 'ok' && count(daemons()) === 1, 'démarré');
        sms4g::deamon_stop();
        check(daemons() === [] && sms4g::deamon_info()['state'] === 'nok' && !file_exists("$folder/deamon.pid"), 'arrêté');
        check(strpos(file_get_contents("$folder/daemon.log"), 'Exit 0') !== false, 'arrêt propre, sans SIGKILL');
        break;
    case 'forgotten':
        check(sms4g::deamon_start() === true, 'démarré');
        $forgotten = daemons();
        unlink("$folder/deamon.pid");
        check(sms4g::deamon_start() === true && count(daemons()) === 1 && daemons() !== $forgotten, 'démon oublié remplacé');
        break;
    case 'double':
        $arguments = array_merge([PHP_BINARY, __FILE__, 'start'], array_slice($argv, 2, 5), [config::$values['socketport']]);
        $other = proc_open($arguments, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        usleep((int)explode(':', $scenario)[1] * 1000);
        $started = sms4g::deamon_start();
        do { usleep(50000); $status = proc_get_status($other); } while ($status['running']);
        check($started === true && $status['exitcode'] === 0, 'deux démarrages annoncés réussis (second : ' . $status['exitcode'] . ')');
        check(count(daemons()) === 1 && trim(file_get_contents("$folder/deamon.pid")) === (string)daemons()[0], 'un seul démon, celui du fichier PID');
        break;
    case 'portUsed':
        $port = config::$values['socketport'];
        $program = proc_open([PHP_BINARY, '-d', 'user_agent=motdepasse', '-S', "127.0.0.1:$port"], [2 => ['file', '/dev/null', 'w']], $pipes);
        while (!@fsockopen('127.0.0.1', $port)) { usleep(50000); }
        $name = trim(file_get_contents('/proc/' . proc_get_status($program)['pid'] . '/comm'));
        checkFailure('unableStartDeamon::port', "Le port $port (Port socket interne) est déjà utilisé par le programme « $name » : changez le port de l'un des deux");
        check(proc_get_status($program)['running'], 'programme laissé en marche');
        checkRestart();
        break;
    case 'modemPortUsed':
        // Autre programme sur le port du modem : arrêté, son nom dans le log, puis démarrage
        $program = proc_open(['sleep', '60'], [3 => ['file', "$folder/modem", 'r']], $pipes);
        usleep(200000);
        check(sms4g::deamon_start() === true, 'démarré');
        check(!proc_get_status($program)['running'], 'autre programme arrêté');
        $warnings = array_values(array_filter(log::$lines, fn($line) => $line[0] === 'warning'));
        check(count($warnings) === 1 && strpos($warnings[0][1], '« sleep »') !== false, 'nom du programme dans le log');
        sms4g::deamon_stop();
        check(count(array_filter(log::$lines, fn($line) => $line[0] === 'warning')) === 1, 'arrêt du démon : aucun avertissement');
        break;
    case 'pluginOnPort':
        mkdir("$folder/plugins/autreplugin", 0777, true);
        file_put_contents("$folder/plugins/autreplugin/demon.php", '<?php');
        $port = config::$values['socketport'];
        $program = proc_open([PHP_BINARY, '-d', 'user_agent=motdepasse', '-S', "127.0.0.1:$port", "$folder/plugins/autreplugin/demon.php"], [2 => ['file', '/dev/null', 'w']], $pipes);
        while (!@fsockopen('127.0.0.1', $port)) { usleep(50000); }
        checkFailure('unableStartDeamon::port', 'par le plugin « autreplugin » : changez le port de l\'un des deux plugins');
        break;
    case 'outgoing':
        // Simple connexion sortante locale qui a reçu le numéro du port
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $client = stream_socket_client('tcp://' . stream_socket_get_name($server, false));
        config::$values['socketport'] = (int)substr(strrchr(stream_socket_get_name($client, false), ':'), 1);
        checkFailure('unableStartDeamon::port', 'par le programme « ');
        break;
    case 'refusedKey':
        $apiKey = 'AutreCle0000000000000000';
        checkFailure('unableStartDeamon', 'Impossible de lancer le démon, vérifiez le log');
        break;
    case 'callbackKey':
        $_GET = $_REQUEST = ['apikey' => $apiKey];
        check(sms4g::checkCallbackApiKey() === false, 'appel sans en-tête refusé, même avec la clé dans l\'adresse');
        $_SERVER['HTTP_X_API_KEY'] = 'AutreCle0000000000000000';
        check(sms4g::checkCallbackApiKey() === false, 'appel avec une autre clé refusé');
        $_SERVER['HTTP_X_API_KEY'] = $apiKey;
        check(sms4g::checkCallbackApiKey() === true, 'appel du démon accepté');
        break;
}
if ($program !== null) {
    proc_terminate($program, SIGKILL);
}
echo 'OK';
