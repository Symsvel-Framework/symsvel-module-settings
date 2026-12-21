# ADR 0002 : cycle de vie des paramètres de modules

- Statut : **accepté sur le principe, implémentation à réaliser**
- Date : 13 novembre 2026
- Portée : Settings, Tooling, modules consommateurs et BO
- Complète l'ADR 0001 sur la qualification des clés `module.parametre`.

## Contexte

Le registre Settings découvre les définitions PHP des modules installés, mais les lignes de `symsvel_settings` n'existent actuellement qu'après un appel à `SettingManager::set()`. Un module installé peut donc déclarer des paramètres sans qu'ils soient matérialisés en base. Le BO ne doit pas effectuer une synchronisation implicite à chaque consultation.

## Décision

1. Le code de chaque module est la source des **définitions souhaitées**. Les clés canoniques suivent l'ADR 0001.
2. Tooling synchronise les définitions pendant le cycle de vie des modules : installation, mise à jour et désinstallation, **après** disponibilité de la base et de la migration Settings.
3. `backend/.symsvel/modules-params.json` est le dictionnaire versionné par schéma de l'**état effectivement synchronisé**. Il répertorie par module les clés et les métadonnées utiles (`label`, `group`, `type`, `required`, `secret`, `public`, `blocking`, `description`). Il ne contient **aucune valeur** ni secret.
4. La table `symsvel_settings` reste propriétaire de Settings ; chaque paramètre installé possède une ligne, initialement `NULL`. Le BO modifie uniquement les valeurs, jamais les définitions, et ne propose aucune suppression de paramètre.
5. À la mise à jour d'un module, Tooling compare ses définitions souhaitées à son dernier état synchronisé. Il ajoute les clés nouvelles, conserve les valeurs existantes et supprime les clés explicitement retirées du code du module. La suppression ne concerne jamais les clés des autres modules.
6. Les modifications de métadonnées sont répercutées dans le dictionnaire. Une modification incompatible avec une valeur existante (notamment type ou confidentialité) doit être détectée et traitée explicitement avant validation, jamais corrigée silencieusement.
7. Une synchronisation répétée sans changement est idempotente. La publication du dictionnaire doit être cohérente avec la transaction BDD et les mécanismes de reprise existants ; une erreur ne doit pas annoncer un état synchronisé fictif.
8. Les définitions et leur provenance continuent d'utiliser les mécanismes de propriété déjà vérifiés. Ne pas déduire un propriétaire d'un namespace, ni scanner les modules lors des requêtes HTTP.
9. L'initialisation du projet doit traiter les modules natifs **après** les migrations, et les transactions de maintenance doivent intégrer la synchronisation et son rollback. Ne pas introduire de dépendance circulaire Tooling ↔ Settings.

## Validation exigée

- Tests automatisés : première installation, ajout, suppression, modification de métadonnées, réinstallation idempotente, conservation des valeurs, isolation entre modules, échec et reprise, secrets absents du dictionnaire.
- Test d'intégration réel avec Mails : `mails.sender_email`, `mails.sender_name` et `mails.transport` présents avec valeurs `NULL` dès installation ; mise à jour préserve les valeurs.
- CI vertes sur les dépôts modifiés et crash-tests locaux XT, y compris le parcours de mise à jour.
- Toute modification du code doit mettre à jour les documentations développeur et administrateur concernées.

## Limite de cette étape

Cette ADR formalise le contrat ; elle ne constitue **pas** une implémentation ni une validation du mécanisme.

## Couverture d'intégration de l'inventaire (14/11/2026)

`back/tests/Integration/SettingInventoryLifecycleTest.php` exerce `SettingInventorySynchronizer`, le registre, le dictionnaire sur disque et la vraie persistance Doctrine ORM sur SQLite en mémoire. Les scénarios couvrent la première matérialisation des clés Mails avec valeurs `NULL`, la répétition idempotente, la conservation d'une valeur lors d'une mise à jour, la suppression isolée des définitions retirées, la désinstallation et la réinstallation, ainsi que l'absence de valeurs dans `modules-params.json`.

Ce test utilise des définitions de fixture correspondant aux clés Mails : il **ne constitue pas encore** le test de bout en bout avec le véritable provider Mails, Composer, le conteneur Symfony et les migrations du projet hôte demandé dans la section Validation. CI et crash-test XT restent à valider.

## Correctif de compilation du conteneur (14/11/2026)

Le compiler pass de propriété transmet la carte des propriétaires vérifiés au second argument du constructeur `SettingRegistry` via `Definition::setArgument(1, $owners)`. La variante avec la clé `'$owners'` produisait dans le conteneur compilé un argument nommé PHP invalide (`$owners:`). L'injection positionnelle conserve le contrôle strict des propriétaires et évite cette erreur de syntaxe. Le test unitaire vérifie la position injectée ; la compilation Symfony réelle, la CI et le crash-test de réinstallation Mails restent à valider.


## Paramètres à choix limités (16/11/2026)

Un module peut déclarer un paramètre de type `choice`, avec une liste
`identifiant => libellé` contrôlée par son provider. Cette liste est une
métadonnée non secrète de définition : l'inventaire la conserve et peut
ainsi détecter les changements déclaratifs lors de l'installation ou
mise à jour d'un module. Aucun mécanisme de sélection n'est codé dans
Tooling, et les valeurs restent gérées exclusivement par Settings.
La validation se fait dans `SettingManager`, jamais uniquement dans
le navigateur. Le mécanisme est utilisé par `mails.transport`.

## Extension : valeurs déclaratives imposées et valeurs par défaut (27/11/2026)

Le besoin concret est le verrou d'effacement GDPR : un module consommateur doit pouvoir imposer une valeur de sécurité, l'afficher en lecture seule et la persister lors de la synchronisation existante afin qu'une ancienne valeur dangereuse ne réapparaisse pas après levée de la contrainte. Une simple restriction de choix ou un masquage Svelte ne suffit pas. La règle métier reste intégralement dans le module consommateur.

Exception explicite aux points 4 et 5 : les paramètres sans nouvelle métadonnée gardent exactement le cycle historique. Un provider peut déclarer une valeur par défaut non secrète pour un paramètre obligatoire, utilisée pour une ligne absente/NULL, ou une valeur imposée non secrète pour une définition en lecture seule. Une valeur imposée est prioritaire en lecture et dans les validations du manager, et écrase la valeur persistée lors de la synchronisation transactionnelle existante. Lorsque la contrainte disparaît, la dernière valeur persistée est conservée, pas l'ancienne valeur d'avant le verrouillage. Aucun hook, service métier ou scan runtime dans Settings. L'inventaire ne contient pas les valeurs déclarées ni les valeurs persistées : seulement les indicateurs de métadonnées has_default/forced. Le synchroniseur réévalue toujours les définitions, même si le diff des métadonnées est vide. La publication des valeurs imposées dépend du cycle de vie Tooling existant ; une modification de conteneur hors de ce cycle ne remplace pas la synchronisation. Aucun changement de schéma de BDD.

Validation : tests unitaires et SQLite réel (valeur initiale, choix explicite, verrou, écrasement, déverrouillage, lecture et refus API), CI, CT XT avec installation/retrait d'un module consommateur. Ne pas annoncer le verrou GDPR opérationnel avant son raccordement et ces validations.

## Lecture persistante pour décisions transactionnelles (28/11/2026)

Le manager expose currentValues pour lire les valeurs réellement persistées en contournant l'identity map ORM. Le consommateur peut demander un verrou sur les lignes dans sa transaction existante ; une définition absente ou une ligne non synchronisée bloque alors la décision. Les valeurs imposées et par défaut restent prioritaires selon leur contrat. Le consommateur définit la politique, Settings ne connaît aucune opération métier ni n'ouvre de transaction additionnelle. Le test couvre SQLite ; CT sur les quatre SGBD restent nécessaires.

## Révision des valeurs pour autorisations révocables (29/11/2026)

Le besoin concret est Google Login : une désactivation puis réactivation avec exactement les mêmes valeurs ne doit pas ressusciter une autorisation déjà émise. Settings conserve la responsabilité exclusive de ses valeurs. Une migration additive introduit value_revision (marqueur aléatoire de 128 bits, nullable pour les lignes historiques). Chaque nouvelle entité et chaque mutation effective de sa valeur persistée via Setting::setValue produit un nouveau marqueur ; la synchronisation sans modification ne le change pas. Les écritures de secrets rechiffrés renouvellent le marqueur même si le texte clair est identique. Le manager fournit currentSnapshot(keys, lock=false) : valeurs effectives et empreinte SHA-256 des identifiants et révisions des lignes, triées par clé, dans une seule lecture SQL ; aucune valeur ni secret dans l'empreinte. Toutes les lignes doivent être synchronisées, y compris sans verrou ; lock=true conserve exactement les verrous existants et exige la transaction du consommateur. Le consommateur combine l'empreinte et les valeurs effectives avec sa propre configuration. Aucun événement, hook métier, scan de modules ou nouvelle table. Les anciens appels currentValues gardent leur contrat. Les modifications SQL directes hors des services Settings ne sont pas un parcours supporté pour les décisions de sécurité. Le retour à une ancienne version du schéma est interdit pour éviter la perte des marqueurs. Validation : SQLite réel, changement A/B/A, écriture non flushée, idempotence, verrou et ligne historique ; CT multi-SGBD et intégration Google restent nécessaires.

## Paramètres administrés par leur module / Module-managed settings (14/12/2026)

FR : `SettingDefinition::moduleManaged` (false par défaut) déclare un paramètre dont l’administration relève exclusivement du module propriétaire. `editable:false`, `public:false` et `blocking:false` sont obligatoires. L’inventaire natif, la synchronisation, les valeurs par défaut et SettingManager restent inchangés ; l’inventaire ajoute `module_managed:true` seulement pour ces paramètres. La liste générique BO ne lit ni ne projette la valeur ou les métadonnées ; un PUT générique répond 404, même pour ROLE_DEV. Le module propriétaire doit appliquer ses propres ACL, validation et concurrence, ainsi que son panneau natif si nécessaire. Aucune migration, aucune modification du comportement des paramètres existants, aucune chaîne utilisateur supplémentaire. Les tests qualifient le refus des définitions incompatibles, la qualification du propriétaire, l’inventaire et les deux routes génériques. EN: `SettingDefinition::moduleManaged` (default false) declares a setting administered exclusively by its owning module. `editable:false`, `public:false` and `blocking:false` are mandatory. Native inventory, synchronization, defaults and SettingManager remain unchanged; inventory adds `module_managed:true` only for these settings. Generic BO listing neither reads nor projects their values or metadata; generic PUT returns 404 even for ROLE_DEV. The owning module must enforce its own ACLs, validation and concurrency and provide a native panel if needed. No migration, existing setting behaviour change or additional user-facing strings. Tests cover incompatible definitions, ownership qualification, inventory and both generic routes.

FR : `SettingManager::replaceModuleManaged` fournit au module propriétaire un remplacement indépendant de paramètre synchronisé, sous verrou natif et révision attendue. L’entité ORM ciblée est rafraîchie après le verrou avant écriture ; aucun appelant ne doit avoir d’écritures ORM/Settings préparées. Les conflits n’écrivent rien. Les droits et la validation métier restent au module. Test de retour à une valeur précédemment chargée après écriture concurrente et refus d’une révision périmée. EN: SettingManager::replaceModuleManaged provides independent replacement of a synchronized module-owned setting under the native lock and expected revision. The targeted ORM entity is refreshed after locking and before writing; callers must have no staged ORM/Settings writes. Conflicts write nothing. Authorization and domain validation remain with the owner. Tests cover restoring a previously loaded value after a concurrent write and stale revision rejection.

## Coordination synchrone des écritures / Synchronous write coordination

FR : SettingManager::flush identifie les clés effectivement passées à set (lignes nouvelles ou existantes), puis délègue éventuellement l'écriture à un SettingWriteParticipant tagué symsvel.settings.write_participant. Au plus un participant peut correspondre au lot. Le participant doit exécuter exactement une fois le callback synchrone ou refuser ; il possède la transaction/le verrou nécessaires. Sans participant le comportement est inchangé. En cas d'échec, les entités gérées et les clés en attente sont purgées de la mémoire, jamais rejouées implicitement. Une erreur post-commit ne signifie pas un rollback. Pas de dépendance vers Languages/Contents. Ce contrat couvre set/flush à l'exécution, pas les modifications SQL directes ni la synchronisation d'inventaire de maintenance ; les consommateurs doivent qualifier ces chemins séparément avant activation. Aucune nouvelle chaîne utilisateur.

EN: SettingManager::flush identifies keys passed to set (new or existing rows), then optionally delegates the write to a SettingWriteParticipant tagged symsvel.settings.write_participant. At most one participant may match a batch. It must invoke the synchronous callback exactly once or refuse; it owns the required transaction/lock. With no participant behavior is unchanged. On failure managed entities and staged keys are cleared, never implicitly replayed. A post-commit error does not imply rollback. No dependency on Languages/Contents. Contract covers runtime set/flush, not direct SQL or maintenance inventory synchronization; consumers must qualify those paths separately before activation. No new user-facing string.
