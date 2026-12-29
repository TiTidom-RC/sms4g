# This file is part of Jeedom.
#
# Jeedom is free software: you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by
# the Free Software Foundation, either version 3 of the License, or
# (at your option) any later version.
#
# Jeedom is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with Jeedom. If not, see <http://www.gnu.org/licenses/>.

# Daemon of the sms4g plugin: glue between Jeedom and the wwanlib library, which owns the modem.
#
#   Jeedom (PHP) --socket--> Dispatcher --> wwanlib.Modem --events--> jeedom_publisher --HTTP--> jeesms4g.php
#
# Milestone J6: the modem can be restarted from Jeedom, the self-test (the modem sends an SMS to its own SIM) is relayed.
# Milestone J5: connection state, signal and network are published to Jeedom, the AT commands sent from Jeedom are
# run in diagnostic mode, the SMS are sent (queue, retries and expiry are in the library; Jeedom learns what became
# of each one from a `smsStatus` message, up to "delivered" when the delivery reports are asked for) and the SMS received
# are handed over (`smsReceived`, long ones put back together by the library; `smsIncomplete` when one was given up).

import logging
import os
import re
import signal
import sys
import threading
import traceback
from typing import Optional

from dispatcher import Dispatcher, notificationPortMessage, selfTestMessage, smsInboxMessage, smsStatusMessage
from utils import Config
from wwanlib import (ConnectionState, Modem, ModemIdentified, ModemOptions, NetworkChanged, Registration, SignalChanged,
                     StateChanged, WwanException, describeReading, maskAddresses, maskNumber, maskPduNumbers)

try:
    from jeedom.jeedom import jeedom_publisher, jeedom_socket, jeedom_utils, JEEDOM_SOCKET_MESSAGE
except ImportError as e:
    print("Error: importing module from jeedom folder: %s", e)
    sys.exit(1)

# PARAMETERS #

config: Config
modem: Optional[Modem] = None
publisher: Optional[jeedom_publisher] = None
dispatcher: Optional[Dispatcher] = None
socketServer: Optional[jeedom_socket] = None
_stopEvent = threading.Event()
_finalStatePublished = False  # la lib a déjà publié disconnected (avec sa cause) : ne pas la remplacer à l'arrêt
_identity: Optional[ModemIdentified] = None
_DIAGNOSTIC_COMMANDS = ('AT+CSQ', 'AT+CESQ', 'AT+CREG?', 'AT+CEREG?', 'AT+COPS?', 'AT+CSCA?', 'AT+CSMP?', 'AT+CPMS?', 'AT+CNMI?',
                        'AT+CSMS?', 'AT+CNMI=?', 'AT+CPMS=?')


class SecretMaskFilter(logging.Filter):
    """Masque en direct les valeurs sensibles pouvant apparaître dans les logs de bibliothèques
    tierces (ex: requests/urllib3 loguant l'URL complète d'une requête) ou du démon lui-même."""

    @staticmethod
    def _maskPhone(m: 're.Match') -> str:
        number = m.group(0)
        prefix, suffix = number[:4], number[-2:]
        return prefix + ('X' * (len(number) - len(prefix) - len(suffix))) + suffix

    _RULES = [
        (re.compile(r'(["\']?apikey["\']?\s*[:=]\s*["\']?)[^"\'&\s]+', re.IGNORECASE), r'\1sEcReT'),
        # Code PIN (et PUK) d'une commande AT+CPIN=, avec ou sans guillemets ni espaces ; jamais la lecture AT+CPIN? / AT+CPIN=?
        # Même règle que sms4g::maskSecrets (PHP). Le reste de la commande est masqué : il n'y a que des codes après le "="
        (re.compile(r'(AT\s*\+\s*CPIN\s*=)(?!\s*\?)[^\'|\]\r\n]+', re.IGNORECASE), r'\1****'),
        (re.compile(r'\+\d{6,15}'), _maskPhone),
        # Sans le "+" : format national (0377324755, 03 77 32 47 55), préfixe 00 et chiffres internationaux seuls. Jamais
        # au milieu d'un mot, d'un nombre décimal ou d'un chemin : les identifiants, les heures et les numéros de série restent lisibles.
        (re.compile(r'(?<![\w.+])0\d{8,14}(?!\w)'), _maskPhone),
        (re.compile(r'(?<![\w.+])0\d(?:[ .-]\d{2}){4}(?!\w)'), _maskPhone),
        (re.compile(r'(?<![\w.+])33[1-9]\d{8}(?!\w)'), _maskPhone),
    ]
    # Les commandes, les réponses et les notifications portent le PDU du SMS, et le numéro avec (voir l'option maskPdu)
    _PDU_LINE = re.compile(r'^(?:write|response): |^Notification: ')
    _HEX_RUN = re.compile(r'(?<![0-9A-Za-z])[0-9A-Fa-f]{24,}(?![0-9A-Za-z])')
    # Le centre SMS est celui de l'opérateur, pas un numéro personnel : il reste lisible dans le diagnostic de connexion
    _SMSC_LINE = 'Diagnostic AT+CSCA? : '

    def __init__(self, maskPdu: bool = False):
        super().__init__()
        self._maskPdu = maskPdu

    def filter(self, record: logging.LogRecord) -> bool:
        message = record.getMessage()
        if message.startswith(self._SMSC_LINE):
            return True
        # Adresses IP des réponses AT+CGCONTRDP / AT+CGDCONT? (debug) : la forme et le début restent, pas de quoi retrouver la ligne
        redacted = maskAddresses(message)
        for pattern, repl in self._RULES:
            redacted = pattern.sub(repl, redacted)
        if self._maskPdu and self._PDU_LINE.match(redacted):
            redacted = self._HEX_RUN.sub(lambda m: maskPduNumbers(m.group(0)), redacted)
        if redacted != message:
            record.msg = redacted
            record.args = ()
        return True


def runDiagnostic():
    """Journalise l'état du modem à chaque connexion (identité, signal, réseau, mémoire SMS, notifications).
    Sert notamment à analyser l'erreur 322 : valeurs de CNMI / CSMS et remplissage de la mémoire (CPMS)."""
    if modem is None:
        return
    if _identity:
        logging.info("Diagnostic : profile=%s, manufacturer=%s, model=%s, revision=%s", _identity.profile, _identity.manufacturer, _identity.model, _identity.revision)
    for command in _DIAGNOSTIC_COMMANDS + modem.profile.diagnosticCommands:
        try:
            lines = modem.command(command, timeout=15).result()
        except WwanException as e:
            logging.warning("Diagnostic %s failed : %s", command, e)
            if modem.state not in (ConnectionState.CONNECTED, ConnectionState.SEARCHING):
                return
            continue
        logging.info("Diagnostic %s : %s", command, ' | '.join(lines[:-1]))
    logApn()


def logApn():
    """Journalise les contextes du modem (mémoire, et ce que le réseau a attribué aux connexions actives), dans le même
    ordre que la page de configuration. Un résumé, jamais les réponses brutes de AT+CGDCONT? et AT+CGCONTRDP, qui
    contiennent des adresses IP."""
    if modem is None:
        return
    try:
        reading = modem.readApn().result(45)
    except (WwanException, TimeoutError) as e:
        logging.warning("Diagnostic APN failed : %s", e)
        return
    logging.info("Diagnostic APN : %s", describeReading(reading))


def publishState(state: str, **details):
    """Publie l'état de connexion (regroupé : seul le dernier part si Jeedom est lent)"""
    if publisher:
        publisher.state('modemState', {'type': 'modemState', 'state': state, **details})


def onModemEvent(event):
    """Callback des événements de wwanlib (thread dédié de la lib) : publie vers Jeedom et journalise"""
    global _identity, _finalStatePublished
    if isinstance(event, ModemIdentified):
        _identity = event
    elif isinstance(event, StateChanged):
        publishState(event.state, **event.details)
        if event.state == ConnectionState.CONNECTING:
            logging.info("Connecting to the modem...")
        elif event.state == ConnectionState.CONNECTED:
            logging.info("Modem connected")
            runDiagnostic()
        elif event.state == ConnectionState.SEARCHING:
            logging.warning("Modem not registered on the mobile network, searching")
        elif event.state == ConnectionState.RESTARTING:
            logging.warning("Modem restarting (%s)", event.details.get('reason'))
        elif event.state == ConnectionState.DISCONNECTED:
            _finalStatePublished = True
            logging.error("Modem disconnected for good (%s), stopping the daemon", event.details.get('reason'))
            # Jeedom relancera le démon (gestion automatique)
            _stopEvent.set()
    elif isinstance(event, SignalChanged):
        logging.info("Signal : %s", event.value)
        if publisher:
            publisher.state('signal', {'type': 'signal', 'value': event.value})
    elif isinstance(event, NetworkChanged):
        logging.info("Network : %s, operator : %s", event.registration, event.operator)
        if publisher:
            publisher.state('network', {'type': 'network', 'registration': event.registration, 'operator': event.operator})
    else:
        smsMessage = smsStatusMessage(event) or smsInboxMessage(event) or selfTestMessage(event) or notificationPortMessage(event)
        if smsMessage is not None and publisher:
            publisher.event(smsMessage)


def handler(signum=None, frame=None):
    logging.info("Signal %i caught, exiting...", signum)
    _stopEvent.set()


def shutdown(exitCode=0):
    logging.info("Shutting down daemon, cleaning up before exit")
    try:
        if dispatcher:
            dispatcher.stop()
        if modem:
            modem.stop()
    except Exception as e:
        logging.error("Error while stopping the modem : %s", e)
    if publisher:
        # Le modem est arrêté : plus aucun événement de la lib ne peut repasser devant ces états finaux
        if not _finalStatePublished:
            publishState(ConnectionState.DISCONNECTED, reason='daemon stopped', fatal=False)
        publisher.state('signal', {'type': 'signal', 'value': -1})
        publisher.state('network', {'type': 'network', 'registration': Registration.UNKNOWN, 'operator': None})
        publisher.flush(2.0)
        publisher.stop()
    logging.debug("Removing PID file %s", config.pidFile)
    try:
        # Fichier d'un autre démon (démarrage refusé, port déjà pris) : laissé, sinon Jeedom croirait l'autre arrêté
        with open(config.pidFile, encoding='ascii') as pidFile:
            owner = pidFile.read().strip()
        if owner == str(os.getpid()):
            os.remove(config.pidFile)
    except Exception:
        pass
    try:
        if socketServer:
            socketServer.close()
    except Exception:
        pass
    logging.info("Exit %d", exitCode)
    sys.stdout.flush()
    os._exit(exitCode)

# ----------------------------------------------------------------------------


def main():
    global config, modem, publisher, dispatcher, socketServer

    config = Config.fromArgs()
    jeedom_utils.set_log_level(config.logLevel)

    secretFilter = SecretMaskFilter(config.maskPdu)
    for logHandler in logging.root.handlers:
        logHandler.addFilter(secretFilter)

    logging.info('Start sms4gd')
    logging.info('Log level : %s', config.logLevel)
    logging.info('Socket port : %s', config.socketPort)
    logging.info('Socket host : %s', config.socketHost)
    logging.info('PID file : %s', config.pidFile)
    logging.info('Device : %s', config.device)
    logging.info('Callback : %s', config.callback)
    logging.info('Cycle (signal and network) : %s', config.cycle)
    logging.info('Serial rate : %s', config.serialRate)
    logging.info('Pin : %s', '****' if config.pin else None)
    logging.info('SMSC : %s', config.smsc)
    logging.info('Force 4G only : %s', config.force4g)
    logging.info('Delivery report : %s', config.deliveryReport)
    logging.info('Reconnect base delay : %s', config.reconnectBaseDelay)
    logging.info('Reconnect max delay : %s', config.reconnectMaxDelay)
    logging.info('Reconnect max attempts : %s', config.reconnectMaxAttempts)
    logging.info('Concat parts TTL : %s s', config.concatPartsTtl)
    logging.info('SMS lifetime in the queue : %s s', config.smsTtl)
    logging.info('Diagnostic mode (AT commands from Jeedom) : %s', config.diagnostic)
    logging.info('Middle digits of the numbers set to zero in the raw PDU : %s', config.maskPdu)
    logging.info('Pause between two SMS : %s s', config.messagePause)
    logging.info('Delay before a reply : %s s', config.replyDelay)
    logging.info('Self-test every : %s h (0 = none)', config.selfTestInterval / 3600)
    if 0 < config.selfTest < config.MIN_SELF_TEST_HOURS:
        logging.warning('Self-test interval raised to the minimum of %s h', config.MIN_SELF_TEST_HOURS)
    logging.info('SIM number for the self-test : %s', maskNumber(config.ownNumber) if config.ownNumber else None)
    logging.info('Restart the modem when the self-test fails : %s', config.autoRestart)

    if config.device is None:
        logging.error('No device found')
        shutdown(1)

    signal.signal(signal.SIGINT, handler)
    signal.signal(signal.SIGTERM, handler)

    exitCode = 0
    try:
        # Ordre commun aux démons des plugins : port ouvert (déjà pris : exception), Jeedom vérifié, fichier PID écrit (Jeedom voit alors le
        # démon démarré), puis le modem. publisher n'est défini qu'ensuite : un démon qui ne démarre pas n'envoie aucun état du modem, qu'un
        # autre démon peut utiliser
        socketServer = jeedom_socket(port=config.socketPort, address=config.socketHost)
        socketServer.open()
        candidate = jeedom_publisher(config.callback, config.apikey)
        if not candidate.test():
            logging.error('Network communication issues. Please fix your Jeedom network configuration.')
            candidate.stop()
            shutdown(1)
        jeedom_utils.write_pid(str(config.pidFile))
        publisher = candidate
        publisher.start()
        logging.info("Daemon started, socket ready to receive commands from Jeedom")
        modem = Modem(
            str(config.device), config.serialRate, pin=config.pin,
            options=ModemOptions(
                deliveryReport=config.deliveryReport,
                smsc=config.smsc,
                force4g=config.force4g,
                reconnectBaseDelay=config.reconnectBaseDelay,
                reconnectMaxDelay=config.reconnectMaxDelay,
                reconnectMaxAttempts=config.reconnectMaxAttempts,
                monitorInterval=config.cycle,
                smsTtl=config.smsTtl,
                concatPartsTtl=config.concatPartsTtl,
                messagePause=config.messagePause,
                replyDelay=config.replyDelay,
                selfTestInterval=config.selfTestInterval,
                ownNumber=config.ownNumber,
                selfTestRestart=config.autoRestart,
            ),
        )
        dispatcher = Dispatcher(JEEDOM_SOCKET_MESSAGE, modem, publisher, config.apikey, config.diagnostic, config.pin is not None)
        dispatcher.start()
        modem.onEvent(onModemEvent)
        modem.start()
        # Attente par tranches : un signal est traité à la tranche suivante au plus tard, aussi sous Windows
        while not _stopEvent.wait(0.5):
            pass
    except Exception as e:
        logging.error('Fatal error : %s', e)
        logging.debug(traceback.format_exc())
        exitCode = 1
    shutdown(exitCode)


if __name__ == '__main__':
    main()
