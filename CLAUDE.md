# SMS 4G — Instructions Claude Code

## Règle bloquante — Discussion et validation avant implémentation

- Quand un sujet est évoqué, c'est **d'abord pour en discuter** : analyser, challenger les choix (y compris ceux de l'utilisateur), proposer des alternatives et construire un plan. Ce n'est pas une demande implicite d'implémentation.
- **Aucune modification, aucun ajout ni aucune suppression de code** (dans `sms4g` comme dans `../Documentation`) sans **validation explicite** de l'utilisateur sur le plan proposé, même si la solution paraît évidente ou triviale.
- Déroulé attendu : exploration/lecture du code → plan détaillé (fichiers touchés, approche, points ouverts) → **attente de la confirmation** → implémentation.
- Une validation porte sur le plan présenté uniquement : tout changement de périmètre en cours de route (fichier supplémentaire, approche différente, refactoring annexe) doit être de nouveau soumis avant d'être codé.

## Revue des modifications de code (sur demande explicite)

- **Déclencheur** : uniquement quand l'utilisateur demande explicitement une revue des modifications de code (par exemple « fais la revue des modifications de code »). Jamais de sa propre initiative.
- **Périmètre** : les modifications non commitées de `sms4g` (`git diff` et fichiers non suivis), sauf si l'utilisateur précise un autre périmètre (un commit, une branche, un fichier).
- **Passes** : relire l'ensemble des modifications en passes successives, **15 au maximum**. S'arrêter plus tôt dès qu'une passe complète ne trouve plus rien de nouveau. Chaque passe vérifie :
  - la **cohérence** : avec le reste du code, les conventions de ce fichier, les helpers du Core, la documentation et les tests ;
  - la **robustesse** : entrées invalides ou absentes, erreurs et exceptions, modem déconnecté ou muet, cas limites ;
  - les **bugs** : logique, types, ordre des opérations, concurrence entre threads, chaînes de traduction, masquage des secrets ;
  - la **couverture de tous les cas** : chaque branche du code a un comportement voulu et, quand c'est possible, un test.
- **Vérifier avant d'affirmer** : lire le code concerné (et le Core au besoin) pour confirmer chaque constat ; distinguer un constat vérifié d'une hypothèse.
- **Restitution** : le nombre de passes effectuées, puis les constats classés du plus grave au moins grave, chacun avec `fichier:ligne`, le problème et la correction proposée. Aucune correction n'est appliquée sans validation (règle bloquante ci-dessus).

## Contexte du projet

`sms4g` est un plugin **Jeedom** pour l'envoi/réception de SMS via un modem GSM/4G (clé USB Huawei, modem SimCom type SIM7600G-H ou modem Quectel type BG96). Fork indépendant (non lié au dépôt communautaire officiel Jeedom), issu d'une réécriture du plugin SMS officiel, intégrant : conversion robuste des numéros, gestion des SMS rapprochés, réassemblage des SMS concaténés (y compris via les notifications temps réel `+CMTI` des modems SimCom/LTE), harmonisation des logs.

### Architecture

- **PHP** ([core/class/sms4g.class.php](core/class/sms4g.class.php) — étend `eqLogic`/`cmd`) : cycle de vie du démon (`deamon_info`/`deamon_start`/`deamon_stop`), configuration des contacts, envoi de SMS via socket TCP vers le démon.
- **Démon Python** ([resources/sms4gd/sms4gd.py](resources/sms4gd/sms4gd.py)) : à base de threads (pas d'asyncio), pilote le modem en commandes AT via port série, s'appuie sur la lib modem `wwanlib` ([resources/sms4gd/wwanlib/](resources/sms4gd/wwanlib/), réécriture terminée et mergée dans `dev` en octobre 2026 : historique et décisions dans `../Documentation/_docs/sms4g/rewrite/`) et sur la lib démon Jeedom ([resources/sms4gd/jeedom/jeedom.py](resources/sms4gd/jeedom/jeedom.py)) : copie **propre à ce plugin** (jamais re-synchronisée), nettoyée du code inutilisé et dont l'envoi vers Jeedom (`jeedom_publisher`, file ordonnée, lots, `id` / `time`) remplace `jeedom_com` (DEC-30). Le démon est monté en modules testables : `dispatcher.py` (messages de PHP), `atfilter.py` (filtre des commandes AT du mode diagnostic), `utils.py` (`Config`).
- **Callback HTTP** ([core/php/jeesms4g.php](core/php/jeesms4g.php)) : point d'entrée appelé par le démon pour remonter messages reçus, accusés de réception, état de connexion. Contrôle d'accès par `sms4g::checkCallbackApiKey()` (clé API dans l'en-tête `X-Api-Key`).
- **Ajax / UI** : [core/ajax/sms4g.ajax.php](core/ajax/sms4g.ajax.php), [desktop/php/sms4g.php](desktop/php/sms4g.php), [desktop/js/sms4g.js](desktop/js/sms4g.js), configuration plugin dans [plugin_info/configuration.php](plugin_info/configuration.php).
- **Communication** :
  - PHP → Python : socket TCP sur `127.0.0.1:<socketport>` (défaut `61115`), payload JSON contenant toujours `apikey` (vérifiée côté démon).
  - Python → PHP : POST HTTP vers `jeesms4g.php`, clé API dans l'en-tête `X-Api-Key`, jamais dans l'adresse (URL interne `http:127.0.0.1:port:comp`).

### Workspace de dév

Le workspace contient, à côté de ce dépôt, des dépôts voisins directement accessibles (chemins relatifs à la racine de `sms4g`) :

- **Core Jeedom** (`../Jeedom/core`) — référence en lecture seule : le consulter pour vérifier la signature/le comportement d'une méthode du Core (`eqLogic`, `cmd`, `config`, `log`, `jeedom`, `network`, `system`...) plutôt que de supposer. Ne jamais le modifier.
- **Documentation** (`../Documentation`) — doc utilisateur et changelogs du plugin (voir section dédiée ci-dessous), modifiable.
- **Autres plugins Jeedom du même auteur** — **références de style** en lecture seule (ne jamais les modifier depuis ce dépôt) :

  | Plugin | Chemin | À consulter en priorité pour |
  | --- | --- | --- |
  | TVRemote | `../TVRemote` | Démon Python (`tvremoted`, lib `jeedom/`) : chaîne pyenv/venv (`install_apt.sh`), `deamon_start`/`deamon_stop`, socket PHP↔Python, heartbeat, `getPythonVersion`/`getPyEnvVersion` |
  | TTSCast | `../TTSCast` | Démon Python (`ttscastd` + `utils.py`), même chaîne pyenv/venv, gestion de plusieurs `requirements*.txt`, imports optionnels en try/except |
  | NUT_Free | `../NUT_Free` | Démon Python récent (`nutfreed` + `utils.py`), supervision d'équipement, intégration SSH-Manager |
  | Monitoring | `../Monitoring` | PHP pur (pas de démon) : structure `eqLogic`/`cmd`, UI desktop, configuration, logs, CI PHP/JS |
  | SSH-Manager | `../SSH-Manager` | PHP pur : plugin passerelle utilisé par d'autres plugins, templates de commandes |
  | Discordlink | `../plugin-discordlink` | Démon **Node.js** (pas Python), envoi de messages, interactions Jeedom — utile pour le routage des messages reçus vers les interactions |
  | mcpIA | `../mcpIA` | Démon Python **asyncio** (MCP) : architecture différente, à ne pas prendre comme modèle de démon pour `sms4g` ; il a son propre `CLAUDE.md` |

  Règles d'usage :
  - avant d'écrire une fonctionnalité, vérifier si un équivalent existe dans l'un de ces plugins (en priorité ceux à démon Python classique : TVRemote, TTSCast, NUT_Free) et s'en inspirer ;
  - les workflows CI (`checkPHP.yml`, `checkPHPCompat.yml`, `checkPython.yml`, `js-check.yml`, `translations.yml`) sont communs à ces dépôts : s'y référer pour toute évolution de la CI de `sms4g` ;
  - reproduire dans le code **nouveau** de `sms4g` les habitudes de l'auteur (nommage, structure des méthodes, format des logs, gestion d'erreurs, commentaires) ; si les plugins divergent entre eux, privilégier le plus récent / le plus proche fonctionnellement ;
  - en cas de divergence avec le code existant de `sms4g`, garder la cohérence locale du fichier modifié (pas de reformatage massif) ; `wwanlib/pdu.py` conserve son style d'origine (repris de `python-gsmmodem`).

## Environnement de développement

- **OS dev** : Windows 11 + VS Code. Pour les commandes lancées **pour l'utilisateur** (instructions, exemples), utiliser **PowerShell** ; ne jamais proposer de commandes bash/Linux à exécuter sur le poste de dev.
- **OS cible** : Debian **12 (Bookworm) minimum** (via Jeedom), chaîne `pyenv` + `venv` réutilisée de TVRemote/TTSCast ([resources/install_apt.sh](resources/install_apt.sh), Python 3.12.x pinné, venv dans `resources/venv`). Les scripts shell du dépôt (`install_apt.sh`) sont exécutés sur la cible Linux : bash y est normal.
- Aucun environnement Jeedom local : le plugin ne peut pas être lancé sur le poste de dev. Valider via les linters (voir CI) et une relecture attentive ; signaler explicitement ce qui n'a pas pu être testé sur un vrai modem.

## Workflow Git et CI

- Branches : `dev` (travail courant) → PR vers `beta` → `master`/stable. Les branches `fix/*` partent de `dev`.
- La CI ([.github/workflows/](.github/workflows/)) tourne sur les **PR vers `beta`** :
  - PHP : lint PHP 8.4 + PHPStan niveau 0 en PHP 8.2 et 8.4 (avec le Core Jeedom en `scanDirectories`) sur `core/`, `desktop/`, `plugin_info/`.
  - Python : `ruff check resources/sms4gd/` (config [ruff.toml](ruff.toml), `py312`, règles `E`/`F`).
  - JS : `node --check` sur tous les `.js`.
- Traductions : générées automatiquement (workflow `translations.yml` sur push `beta`, DeepL) → **ne jamais éditer à la main** `core/i18n/*.json` ni les descriptions traduites de `plugin_info/info.json` ; seul le `fr_FR` est rédigé manuellement.
- **Commits** : faits exclusivement par l'utilisateur via GitHub Desktop, dans ce dépôt comme dans `../Documentation`. Ne jamais commiter, pousser ni fusionner soi-même. Une PR se crée (`gh pr create`) seulement à la demande de l'utilisateur, qui la relit et la fusionne : titre `vX.Y.Z` pour un plugin, description courte en français, sans mention d'IA ni donnée privée (nom de machine, adresse). En fin de tâche, lister les fichiers modifiés. Quand c'est utile pour garder des commits propres et séparés (par exemple avant d'enchaîner sur une autre tâche), signaler que c'est le bon moment pour committer, en précisant le périmètre du commit.
- Messages de commit (si l'utilisateur demande une proposition de message) : anglais, courts, à l'impératif (ex. `Restrict sms4g API mode to localhost`).

## Conventions de code

- Code (variables, clés JSON/config, logicalId) : anglais + camelCase, sauf conventions héritées du Core Jeedom (snake_case toléré, ex. `deamon_start`).
- Textes documentaires, logs, labels UI, commentaires : français accepté (c'est l'usage dans le code existant).
- Chaînes UI traduisibles : `__('...', __FILE__)` en PHP, `{{...}}` dans les templates `desktop/php`. Rédiger en français, les autres langues sont générées.
- Indentation : tabulations en PHP (style Core Jeedom), 4 espaces en Python.
- PHP **8.2 minimum, sans repli 7.4** (Debian 12 est la cible minimum supportée) ; le code doit aussi fonctionner en PHP 8.4 (Debian 13). Le poste de dev tourne en PHP 8.4 (dans WSL, Debian 13), la version la plus haute, pour faire apparaître les régressions et les `Deprecated` (installation : `../Documentation/_docs/dev-environment-wsl.md`). Les syntaxes 8.0+ (`match`, `str_contains`/`str_starts_with`, named arguments, `enum`, `readonly`, union types) sont utilisables librement, sans commentaire `// TODO: PHP X.Y`. Ne pas utiliser de syntaxe > 8.2 (la CI teste 8.2).
- Python : **3.12**, Ruff uniquement pour le lint, pas de flake8/black. Ne pas reformater massivement les fichiers existants.
- Tests du démon et de `wwanlib` (faux port série) : dans WSL (Debian 13, Python 3.12.16 par pyenv), comme sur une box ; mise en place : `../Documentation/_docs/dev-environment-wsl.md`. Depuis PowerShell, dans `resources/sms4gd` (WSL reprend le dossier courant) : `wsl -d Debian -- '$HOME/venvs/sms4g/bin/python' -m unittest discover -s tests -t .` (guillemets simples : `$HOME` est remplacé par bash, pas par PowerShell).
- Démarrage, arrêt et fichier PID du démon : modèle commun à tous les plugins (dépôt Documentation, `_docs/daemon-reference.md`) : port ouvert, Jeedom vérifié, fichier PID, puis le modem ; un démon qui ne démarre pas n'envoie aucun état du modem. `deamon_start()` appelle toujours `deamon_stop()`. Un port interne pris par un autre programme est signalé (`portConflict()`), jamais libéré de force ; le port USB du modem, dédié au plugin, l'est (`releaseModemPort()`, avertissement dans le log). Tests : `tests/test_daemonLifecycle.py` et `tests/php/check_daemon_lifecycle.php` (vrai démon, faux Jeedom, aucun modem).
- Nouveaux termes techniques (commandes AT, noms d'options) : les ajouter à `cSpell.words` dans [.vscode/settings.json](.vscode/settings.json) si besoin.
- JavaScript : écouteurs posés sur un élément qui survit à la navigation (`document`, `document.body`, `window`, une fenêtre `jeeDialog`) : mécanisme du Core, avec une fonction nommée préfixée par l'identifiant du plugin, `document.body.unRegisterEvent('click', 'sms4gPageClick').registerEvent('click', function sms4gPageClick(event) { … })`. Le Core les retire au changement de page, et le retrait par nom évite les doublons quand le script est réexécuté. Jamais de garde `window._…Attached`, ni de fonction rangée sur `window`. Pont jQuery : espace de noms, `$('body').off('evt.sms4gBridge').on('evt.sms4gBridge', …)`.

## Patterns Jeedom à respecter

- **Helpers du Core en priorité (règle systématique)** : le Core Jeedom fournit de nombreux helpers, et le plugin ne doit jamais réécrire ce qui existe déjà. Avant d'écrire une fonction utilitaire (PHP ou JS), **chercher d'abord dans `../Jeedom/core`** si un équivalent existe et l'utiliser. On ne code une implémentation propre que si rien n'existe, en le signalant explicitement dans le plan. Où chercher :
  - **PHP, classes du Core** (`core/class/`) : `log::add`, `config::byKey`/`config::save`, `eqLogic::byType` (pour parcourir les **équipements SMS** — ceux qui portent des numéros —, écarter le Modem par `getLogicalId() == 'modem'` : l'équipement virtuel « Modem » est un `eqLogic` de ce plugin, de `logicalId` `modem`, créé par `sms4g::manageModemEquipment()` comme les équipements virtuels de TTSCast), `cmd::byEqLogicIdAndLogicalId`, `jeedom::getApiKey`/`apiAccess`/`getTmpFolder`, `network::getNetworkAccess`, `system::fuserk`/`getCmdSudo`, `message::add`, `cache::set`/`byKey`...
  - **PHP, fonctions globales** ([core/php/utils.inc.php](../Jeedom/core/core/php/utils.inc.php)) : `init`, `sendVarToJS`, `include_file`, `is_json`, `secureXSS`, `sanitizeAccent`, `convertDuration`, `sizeFormat`, `date_fr`, `cleanPath`, `rrmdir`, `getClientIp`, `netMatch`...
  - **JS, manipulation du DOM** ([core/dom/dom.utils.js](../Jeedom/core/core/dom/dom.utils.js), `domUtils`) : sélection, événements, requêtes Ajax (`domUtils.ajax`), plutôt que du JS natif ad hoc.
  - **JS, UI** ([desktop/common/js/utils.js](../Jeedom/core/desktop/common/js/utils.js), `jeedomUtils`) : `showAlert`/`hideAlert`, `sanitizeHTML`, `linkify`, `readableFileSize`, `initTooltips`, `datePickerInit`, `checkPageModified`...
  - **JS, modales** : `jeeDialog` (alert/confirm/prompt/dialog), jamais `alert()`/`confirm()` natifs ni de modale maison.
  - **JS, API métier** ([core/js/*.class.js](../Jeedom/core/core/js/)) : `jeedom.cmd.*`, `jeedom.eqLogic.*`, `jeedom.config.*`, `jeedom.plugin.*`... pour les appels au Core plutôt que des requêtes Ajax écrites à la main.
  - En cas de doute sur la signature ou le comportement d'un helper, lire sa source dans le Core plutôt que de supposer. Les plugins voisins montrent comment l'auteur les utilise en pratique.
- `cmd::save()` n'appelle **pas** `postSave()` (contrairement à `eqLogic::save()`) — toute logique dépendant de l'état final des cmds doit passer par `postAjax()` ou une création à la demande, jamais par un hook `cmd::postSave()` seul en cas de dépendance à l'ordre de sauvegarde.
- **Nouvelle option de configuration du démon** — la chaîne complète doit être mise à jour :
  1. valeur par défaut dans [plugin_info/install.php](plugin_info/install.php), **dans `sms4g_install()` et `sms4g_update()`** (les deux blocs sont dupliqués) ;
  2. champ dans [plugin_info/configuration.php](plugin_info/configuration.php) ;
  3. `config::byKey(...)` → argument CLI dans `deamon_start()` ;
  4. `parser.add_argument(...)` + lecture de `args` dans `sms4gd.py`.
- Suivi de version : `sms4g::getPluginVersion()` (lit `plugin_info/info.json`), `sms4g::getPythonVersion()` et `sms4g::getPyEnvVersion()`, appelés depuis `install.php` et `deamon_start()`, affichés en lecture seule dans `configuration.php`. Un bump de version se fait dans `pluginVersion` de `info.json`.
- Dépendances Python : [resources/install_apt.sh](resources/install_apt.sh) (pyenv + venv) + [resources/requirements.txt](resources/requirements.txt) (versions pinnées) — pas de `plugin_info/packages.json`. Toute nouvelle dépendance Python va dans `requirements.txt` ; la regex de vérification (`pythonDepString`/`pythonDepNum`) est recalculée automatiquement par `sms4g::getPythonDepFromRequirements()`.
- **Propriétés des classes du plugin qui étendent `eqLogic` ou `cmd`** : leur nom commence toujours par `_`, statiques comprises. Le Core (`DB::getFields`) prend toute autre propriété pour une colonne de la table `eqLogic` ou `cmd`, et la sauvegarde d'un équipement ou d'une commande échoue (« Unknown column … »). Les variables locales et les constantes ne sont pas concernées.

## Sécurité et données sensibles

- **Logs** : ne jamais journaliser en clair l'apikey, le code PIN, les numéros de téléphone complets ni les adresses IP que l'opérateur attribue au modem.
  - Côté Python, le filtre `SecretMaskFilter` (`sms4gd.py`) masque apikey, `AT+CPIN`, numéros `+XXXXXXXX`, et les adresses des réponses `AT+CGCONTRDP` / `AT+CGDCONT?` (via `wwanlib.maskAddresses`) : toute nouvelle donnée sensible doit y être ajoutée (règle dans `_RULES`, ou fonction de `wwanlib` appelée par le filtre) plutôt que masquée au cas par cas.
  - Côté PHP, tout texte journalisé qui vient de l'extérieur (commande AT, réponse du modem, commande de lancement du démon) passe par `sms4g::maskSecrets()` avant `log::add`, sans altérer la commande réellement exécutée. Ses règles sont celles de `SecretMaskFilter`, dans le même ordre : une nouvelle donnée sensible s'ajoute dans les deux. Un numéro déjà isolé (expéditeur d'un SMS) passe par `maskNumber()`.
  - **Adresses IP : seules celles que le réseau attribue au modem sont concernées**, c'est-à-dire les champs d'adresse des lignes `+CGCONTRDP:` / `+CGDCONT:` (adresse obtenue, passerelle, DNS). Leur masquage garde la forme et le début (`10.x.x.x`, `2a01:x:x::x`), utiles au diagnostic. Les adresses techniques du plugin ne sont pas des données personnelles et ne se masquent pas : `127.0.0.1` du démon et du callback, ports, URL de Jeedom, adresses de la configuration. Ne jamais ajouter de règle qui masque toute adresse IP du log.
- **Accès API** : le mode API du plugin est forcé à `localhost` (`api::sms4g::mode` dans `install.php`) ; ne pas relâcher cette contrainte.
- Toute entrée provenant du socket ou du callback HTTP doit être authentifiée par l'apikey avant traitement.
- Les SMS reçus sont des entrées non fiables (routées vers le moteur d'interactions) : ne jamais les exécuter/interpoler sans contrôle.

## Documentation utilisateur (repo voisin `../Documentation`)

- Changelog stable : `../Documentation/fr_FR/sms4g/changelog.md`
- Changelog beta : `../Documentation/fr_FR/sms4g/beta/changelog.md`
- Doc utilisateur : `../Documentation/fr_FR/sms4g/index.md`
- Toujours rédigés pour utilisateurs finaux (pas de jargon technique), voir les instructions du repo `Documentation` pour le format exact (préfixes `[NEW]`/`[UPDATE]`/`[FIX]`/`[SECURITY]`, groupement par thème).
- Après une évolution fonctionnelle, mettre à jour le changelog beta (et la doc si besoin) directement dans `../Documentation` ; commits séparés de ceux de `sms4g`.
