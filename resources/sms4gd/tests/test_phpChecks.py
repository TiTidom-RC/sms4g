""" Code PHP du plugin exécuté sans Jeedom, avec de faux objets Jeedom (scripts de tests/php). Ignorés si php n'est pas
installé. Run from resources/sms4gd:
python -m unittest discover -s tests -t . """

import os
import re
import shutil
import subprocess
import unittest

PHP_DIR = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'php')


@unittest.skipUnless(shutil.which('php'), 'php non installé')
class PhpChecksTest(unittest.TestCase):
    def assertScriptPasses(self, name):
        result = subprocess.run(['php', os.path.join(PHP_DIR, name)], capture_output=True, text=True, encoding='utf-8',
                                timeout=30, check=False)
        self.assertEqual((result.returncode, result.stdout.strip()), (0, 'OK'), result.stdout + result.stderr)

    def testInstallMessages(self):
        """ Messages d'activation et de mise à jour, sans effacer les autres messages du plugin """
        self.assertScriptPasses('check_install_messages.php')

    def testInstallCleanup(self):
        """ Mise à jour : fichiers de développement laissés par les anciennes versions supprimés """
        self.assertScriptPasses('check_install_cleanup.php')

    def testModemStateLogsTheCauseOfADisconnection(self):
        """ Déconnexion : cause et niveau du log (arrêt du démon, reconnexion abandonnée, erreur définitive), commandes inchangées """
        self.assertScriptPasses('check_modem_state.php')

    def testSelfTestResult(self):
        """ Auto-test : texte court dans la commande, détail dans le log et le centre de messages, un seul message par échec """
        self.assertScriptPasses('check_self_test.php')


class DefaultPortTest(unittest.TestCase):
    def read(self, relativePath):
        with open(os.path.join(PHP_DIR, '..', '..', '..', '..', relativePath), encoding='utf-8') as file:
            return file.read()

    def testDefaultPortIsTheSameEverywhere(self):
        self.assertIn("const SOCKET_PORT = '61115';", self.read('core/class/sms4g.class.php'))
        self.assertIn('data-l1key="socketport" placeholder="61115"', self.read('plugin_info/configuration.php'))

    def testInstallationOnlyFillsAnEmptyPort(self):
        """ Installation et mise à jour : un port déjà enregistré est gardé """
        install = self.read('plugin_info/install.php')
        writes = re.findall(r"if \(config::byKey\('socketport', 'sms4g'\) == ''\) \{\s+config::save\('socketport', sms4g::SOCKET_PORT, 'sms4g'\);", install)
        self.assertEqual((2, 2), (len(writes), install.count("config::save('socketport'")))


if __name__ == '__main__':
    unittest.main()
