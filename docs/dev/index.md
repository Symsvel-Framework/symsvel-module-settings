# Settings : contrat développeur

Module natif de stockage de paramètres applicatifs en base de données. Adaptation ciblée du module XCore Settings 1.1.35. Le module ne modifie ni le bootstrap Symfony, ni les fichiers `.env`, ni les transports de mails.

## Stockage et migrations

L'entité `SymSvel\Module\Settings\Entity\Setting` possède une clé unique (`setting_key`, 190 caractères) et une valeur texte nullable. La table `symsvel_settings` appartient exclusivement à ce module, conformément à `module.json`.

`Migration/Version20200101000400.php` utilise Doctrine Schema (aucun SQL spécifique MySQL). La compilation, l'ordonnancement et l'exécution relèvent de SymSvel Tooling. La version source Settings a été corrigée avant validation de son premier CT : l'ancien nom `Version20200101000000.php` entrait en collision avec la migration native Admins. Le nouveau nom `Version20200101000400.php` est unique parmi les migrations natives vérifiées (Admins, Roles, ACLs, Users, Settings). Une fois une migration intégrée à un projet, sa version et son contenu deviennent immuables ; ne pas renommer une source déjà appliquée.

## Convention architecturale des clés (ADR 0001)

La clé canonique est `module.parametre`. Le module consommateur peut déclarer `api_key` ; le registre la qualifie en `brevo.api_key` lorsque l'inventaire Composer vérifié associe son fournisseur au module `brevo`. Une clé déjà correctement qualifiée est conservée ; un préfixe étranger et les doublons après qualification sont rejetés. Le stockage conserve une seule colonne `setting_key` (190 caractères), sans nouvelle migration.

Le compiler pass `SettingProviderOwnershipPass` exploite `backend/.symsvel/modules.json` publié par Tooling, associe chaque service fournisseur à un seul chemin de module installé et injecte la carte des propriétaires dans `SettingRegistry`. Il ajoute l'attribut de tag `settings_provider_id` à chaque fournisseur, utilisé par `AutowireIterator(indexAttribute: 'settings_provider_id')` pour conserver les identifiants de services comme clés de l'itérateur. Cette association se fait lors de la compilation du conteneur, jamais par découverte de modules pendant une requête.

Sans inventaire, le registre conserve son comportement historique pour les tests isolés. Les clés historiques déjà persistées sans préfixe nécessitent une migration explicite, sans conversion silencieuse. Les tests du compiler pass et du registre vérifient les contrats séparément ; le test fonctionnel d'un fournisseur tiers dans un projet installé reste nécessaire avant clôture du chantier.


## Cycle de vie des paramètres (ADR 0002)

Le dictionnaire cible `backend/.symsvel/modules-params.json` est un inventaire de définitions synchronisées, sans valeurs. Le service pur `SettingInventoryDiff` compare deux états par module et produit les clés qualifiées ajoutées, supprimées ou dont les métadonnées changent. Il valide les identifiants et garantit un résultat déterministe et idempotent. **Ce comparateur n'écrit ni la BDD ni le JSON** : la synchronisation transactionnelle par Tooling, sa commande et le CT XT restent à implémenter et à valider.

`SettingInventory::fromRegistry()` projette les définitions qualifiées en structure `schema: 1` / `modules`, triée par module et clé, avec les métadonnées de présentation et de validation mais sans valeur persistée. Les deux services sont enregistrés par `SettingsBundle`. La projection refuse les clés sans propriétaire valide. Le fichier n'est pas encore publié automatiquement.

`SettingInventoryStore` lit et publie atomiquement `backend/.symsvel/modules-params.json` (écriture temporaire puis renommage), refuse les destinations symboliques et ne réécrit pas un contenu inchangé. L'absence de fichier représente un inventaire initial vide. **Le store n'est pas encore appelé par Tooling** : aucune synchronisation BDD ni coordination transactionnelle n'est activée à ce stade. Le fichier ne doit être publié qu'après synchronisation BDD réussie et selon la politique de reprise de l'ADR 0002.

## Synchronisation explicite (implémentation en cours)

La commande Symfony interne `symsvel:settings:sync` construit les définitions qualifiées du registre, compare l'inventaire précédent, crée les lignes manquantes avec valeur `NULL`, supprime les clés retirées et conserve les valeurs des clés inchangées. Une modification de `type` ou `secret` avec valeur déjà renseignée est refusée. Elle publie ensuite `backend/.symsvel/modules-params.json`. Cette commande est destinée à Tooling, pas aux développeurs finaux. La cohérence entre commit BDD et publication fichier, ainsi que le parcours de Setup initial, nécessitent encore validation et reprise robuste. Ne pas considérer le CT terminé sans réinstallation réelle du module Mails.

La synchronisation tente de restaurer le dictionnaire antérieur si le commit BDD échoue après publication, y compris en supprimant le fichier lorsqu'il n'existait pas. Une restauration incomplète est signalée explicitement. Ce mécanisme n'est pas une transaction atomique distribuée entre filesystem et SGBD : les interruptions brutales et les garanties de reprise du lanceur Composer restent à tester.

Les tests du stockage couvrent aussi la restauration d'un dictionnaire antérieur après publication et le refus d'un inventaire de version de schéma inconnue. Ces tests unitaires ne remplacent pas un test de transaction Composer avec SGBD réel.

Un test de régression du différentiel simule la suppression du module Mails puis sa réinstallation : seules ses trois clés sont retirées puis réintroduites, les clés d'un autre module restent intactes et une nouvelle synchronisation identique ne produit aucun changement. Il s'agit d'un test du différentiel, non d'une désinstallation Composer réelle.

### Visibilité des tests ignorés

La CI affiche les raisons des tests PHPUnit ignorés avec `--display-skipped` (directement ou via le script Composer QA). Un test ignoré ne devient pas bloquant pour autant : les motifs sont examinés pour distinguer prérequis absents et couverture manquante.

## API d'administration BO des Settings (16/11/2026)

L'API `GET /apibo/settings` et `PUT /apibo/settings/{key}` utilise les services existants `SettingPresentation`, `SettingRegistry` et `SettingManager` : seules les valeurs sont modifiables, jamais les définitions. L'autorisation est déléguée au contrat `Acls\Access\BoAccessGate` implémenté par Admins pour éviter une dépendance cyclique Settings/Auth/Admins. Permissions requises : `settings:list` et `settings:update`. Un secret défini ne ressort jamais dans l'API. Les erreurs 401/403/400/404 et toutes les réponses portent `Cache-Control: no-store`. Pas de changement des migrations ni de l'inventaire des modules. Tests, CI et crash-test XT requis.

### Interface BO Settings (16/11/2026)

`bo/src/routes/settings/+page.svelte` utilise `currentBo()` et `boApi()` depuis le BO hôte, présente la définition de chaque paramètre par groupe et permet d'enregistrer les valeurs via `PUT /apibo/settings/{key}`. Les champs changent selon le type (`email`, `url`, booléen, texte, secret) ; l'API masque les secrets et l'UI ne réaffiche jamais une ancienne valeur secrète. Les libellés FR/EN et le regroupement sont testés dans `bo/tests/settings.test.ts`. CI de l'intégration BO et CT navigateur à confirmer.

### Tests HTTP BO Settings (16/11/2026)

`BoSettingsControllerTest` assemble le vrai registre Settings, `SettingManager`, Doctrine ORM/SQLite et un faux `BoAccessGate` pour éprouver le contrôle d'ACL. Il valide l'écriture, la lecture, le masquage des secrets, les refus 403, les clés inconnues et la validation de type email. Ce test ne remplace pas le CT de l'interface assemblée et de la configuration Mailpit.

### CI de l'écran Settings assemblé (16/11/2026)

Le job `bo-integration` clone le BO hôte `dev`, copie la route Settings et ses helpers comme Tooling, installe npm et vérifie formatage, TypeScript/Svelte, ESLint, build statique et tests unitaires du module. Ce test ne fait aucun appel HTTP réel ni accès à la BDD XT ; les crash-tests navigateur et la vérification des paramètres Mails restent requis.

### Correctif du banc Svelte BO Settings (16/11/2026)

L'assemblage CI conserve désormais un test Vitest colocataire du helper `presentation.ts` dans `bo/src/lib/modules/settings/presentation.test.ts`. Il est copié naturellement par Tooling et résout ses imports de manière identique dans le module et dans le BO hôte. L'ancien test `bo/tests/settings.test.ts` reste dans le module pour sa validation unitaire historique ; il n'est plus copié sous `src/routes` du BO, où ses chemins relatifs étaient erronés. La CI assemblée vérifie TypeScript, lint, build et tests.

### Déclaration de navigation BO (16/11/2026)

Le module fournit `bo/src/lib/modules/settings/navigation.ts`, qui décrit sa page `/settings` avec libellés FR/EN et sa permission `settings:list`. Le dashboard du BO hôte importe les déclarations des modules effectivement installés ; il n'affiche cette entrée que si `GET /apibo/settings` réussit via `boApi`, ce qui vérifie le droit côté PHP avant toute navigation. Aucune route Symfony centrale ni règle d'accès Svelte parallèle n'est créée. Le test `bo/tests/settings.test.ts` valide la déclaration, et la CI de l'assemblage BO doit confirmer l'import. CT XT après mise à jour du BO et des modules.


## Interface BO : accordéons par groupe de module (16/11/2026)

L'écran Settings reprend la propriété métier `group` des définitions fournies
par chaque module. Chaque groupe est un élément HTML natif `details/summary`
avec `name` commun : une section s'ouvre à la fois. Le premier groupe est
ouvert à l'arrivée ; les autres sont repliés. Les valeurs restent modifiables
et enregistrées individuellement comme auparavant, et les secrets masqués
ne sont jamais préremplis. Aucune requête ni règle d'accès n'est déplacée
vers le composant de présentation.

Validation : QA module + assemblage BO et crash-test XT (navigation au clavier,
changement de groupe, sauvegarde et rafraîchissement des alertes).


### Correction de la portée des accordéons Settings (16/11/2026)

Les accordéons sont organisés par **module propriétaire**, établi par le
préfixe de la clé qualifiée `<module>.<setting>` (par exemple `auth.*`,
`mails.*`). La propriété `group` de `SettingDefinition` demeure un groupe
de présentation indépendant, pas une preuve d'appartenance. `groupSettings`
est conservé pour les usages existants ; `settingsByModule` prépare les
accordéons sans modifier ni le registre ni la réponse API. Le test assure
qu'un même module reste dans un unique accordéon malgré plusieurs groupes.


## Déclaration des permissions au registre ACLs (16/11/2026)

Le module fournit désormais `SettingsPermissionProvider` avec le tag
`symsvel.acls.permission_provider`. Le catalogue expose uniquement les
actions BO réelles, sans duplications dans le Core ou dans ACLs. Le runtime
conserve les contrôles `BoAccessGate` déjà en place ; la déclaration
n'accorde aucun droit automatiquement. Pas de migration ni de changement
sur les routes. CI et CT XT requis.


## Choix contraints de valeurs dans Settings (16/11/2026)

`SettingDefinition(type: 'choice', choices: ['slug' => 'Libellé'])` permet à
un module de proposer des valeurs contrôlées par son propre code, sans ajouter
de règle métier dans Settings. Le registre qualifie la clé normalement et
préserve les choix lors de `withKey()`. `SettingManager::set()` refuse
côté PHP toute valeur absente des choix déclarés, même si une requête
`PUT /apibo/settings/...` est forgée. La valeur `NULL` reste possible
pour un paramètre facultatif ; une liste vide n'autorise aucune nouvelle
valeur. La présentation BO n'envoie que les identifiants et libellés,
jamais un DSN ni un secret. L'inventaire de Tooling contient les choix
d'une définition `choice` sans valeurs persistées.

Le BO rend un `select` HTML natif pour ce type, tandis que les champs
existants gardent leur comportement. Ce contrat reste générique et permet
à Mails d'exposer uniquement les transports nommés disponibles depuis
ses providers. Tests : validation de choix côté PHP, persistance SQLite,
métadonnées et formulaire assemblé. CT XT requis.


## Paramètres non modifiables après le Setup (16/11/2026)

`SettingDefinition(editable: false)` est une métadonnée contrôlée
par le code du module et non par le navigateur. `SettingPresentation`
et l'inventaire la publient sans inclure de secret ; le BO affiche la
valeur en lecture seule et ne propose plus de bouton Enregistrer.
`BoSettingsController` rejette les écritures forcées avec HTTP 409
`read_only_setting`. Les commandes locales de Setup conservent la
possibilité de renseigner la valeur via `SettingManager`, qui reste
responsable de la persistance. Le contrôle métier de non-changement
après initialisation reste dans le module propriétaire, pas dans
Settings. Utilisé par `languages.primary_language`.

## Fallback des libellés BO (17/11/2026)

Les libellés français sont la valeur de repli lorsque la langue d'interface n'a pas encore de traduction disponible ; l'anglais reste servi pour `en`. Les codes ISO enregistrés en base ne changent pas. Cette correction ne crée pas d'éditeur de traductions ni de lecteur de fichiers dynamiques ; le déploiement d'un tel mécanisme relève du chantier i18n dédié. Tests FR, EN et locale non traduite ajoutés ; CI et crash-test local à confirmer.


## Traductions BO du module (18/11/2026)

`bo/src/lib/translations/<lang>.ts` fournit les valeurs de référence de Settings, destinées à `bo/src/lib/translations/settings/<lang>.ts` dans l'hôte installé. Languages persiste les clés `bo.settings.<clé>` après migrations et protège les personnalisations administrateur. Tests et CT XT requis.

## Branding et sécurité

Les écrans du module lisent le nom public via `getProjectBrand()` du BO et affichent `$brandName`. Le layout effectue la requête ; le module ne crée ni état ni requête indépendante. L'intégration est vérifiée par la QA ; le CT doit vérifier les titres avec un nom de projet personnalisé. La QA PHP exécute également `composer audit --locked` après installation, sans exclusion d'avis.

## Valeurs par défaut et valeurs imposées par un module (27/11/2026)

La définition peut déclarer deux métadonnées optionnelles, sans modifier les contrats existants :

~~~php
new SettingDefinition('mode', 'Mode', type: 'choice', required: true,
    choices: ['keep' => 'Conserver', 'delete' => 'Supprimer'], defaultValue: 'keep');
new SettingDefinition('mode', 'Mode', type: 'choice', required: true,
    choices: ['keep' => 'Conserver'], editable: false, forcedValue: 'keep');
~~~

La première déclaration initialise une valeur absente ou NULL et ne remplace jamais un choix existant. La seconde impose la valeur du module : get() retourne la valeur imposée même avant synchronisation, set() refuse une autre valeur, le BO la présente en lecture seule et l'API refuse toute écriture BO. La synchronisation transactionnelle persiste cette valeur à chaque cycle, y compris si les métadonnées n'ont pas changé. Quand la définition redevient éditable, la valeur persistée est conservée. Les valeurs sont validées au regard du type et des choix ; defaultValue exige required=true, forcedValue exige editable=false, aucune de ces options n'est admise sur un secret. Les autres paramètres gardent leur comportement. L'inventaire ne contient que les indicateurs has_default/forced et jamais les valeurs. Ne pas mettre d'informations sensibles dans une définition de module. Voir ADR 0002 pour les limites du cycle de vie. Le consommateur reste responsable de déterminer ses contraintes et de sécuriser les actions métier, notamment au moment de l'exécution. Tests et CT XT requis.

### Lecture persistante transactionnelle

`SettingManager::currentValues($keys, $lock = false)` lit un ensemble de clés déclarées directement via DBAL, sans l'identity map ORM ni les écritures non flushées. Valeurs imposées, défauts et déchiffrement suivent les définitions habituelles. Avec `lock=true`, le consommateur doit déjà posséder une transaction sur la connexion partagée ; toutes les lignes doivent être synchronisées, puis sont verrouillées (SQLite : écriture neutre avant lecture, autres SGBD : FOR UPDATE). Aucune transaction ni écriture de valeur implicite. Utile pour réévaluer une politique avant une mutation irréversible ; aucun métier GDPR dans Settings. Test SQLite de lecture fraîche et refus des contextes non synchronisés.

## Panneaux BO facultatifs (29/11/2026)

Un module peut exporter `settingsPanel` depuis son `bo/src/lib/modules/<module>/navigation.ts` : `{ id, title(locale), probe, component }`. Le composant accepte la prop facultative `embedded: boolean`; le probe GET `/apibo/...` doit être protégé par les ACL du module. Settings découvre ces exports via un glob eager des modules installés, vérifie le probe, puis rend le composant dans un accordéon natif fermé initialement. Aucun import statique vers un module optionnel, aucune migration ni modification de l'API Settings. Les opérations restent sous la responsabilité du module et de ses ACL serveur ; les panneaux refusés ne sont pas rendus. L'ouverture de Settings nécessite son droit habituel. Actualiser conserve l'état des accordéons autorisés. Les composants doivent supporter le montage en contexte BO et ne pas définir le titre de page en mode embedded.

## English interface fallback (2026-11-29)

Native French and English copy follows the requested normalized language, with English for unsupported locales. Module-owned dictionary keys and generated project overrides keep their existing priority. No account preference, API error code, permission or database value changes. Local CT is required.

### Snapshot de configuration révocable

`SettingManager::currentSnapshot(['module.enabled', 'module.secret'], true)` renvoie `values` et `revision` (opaque, 64 hex) dans la transaction existante du consommateur. Une ligne non synchronisée est refusée. Utiliser les valeurs ET la révision dans les empreintes de preuves temporaires : un retour A → B → A ne rétablit pas l'ancienne révision. Le contrat currentValues ne change pas. Ne jamais journaliser les valeurs secrètes, ni les modifier par SQL direct. Voir ADR 0002.

### CI isolée de la révision persistante

La branche `feat/persisted-setting-revisions` déclare temporairement son alias Composer `1.0.x-dev` pour satisfaire les dépendances transitives `^1.0` (Auth, Mails). La CI GoogleLogin conserve son alias racine `as dev-dev` pour Users. Les deux alias désignent la même branche, sans remplacement de package ni modification des contraintes des consommateurs. Retirer cet alias de branche de travail lors de l'intégration dans dev, ainsi que les alias racine de CI. La résolution complète est validée par la CI GoogleLogin.

## Internationalisation native des métadonnées Settings

Les clés de présentation dérivent de la clé canonique `module.parametre` (ADR 0001), sans changer le registre, le schéma de l'inventaire (ADR 0002) ni le contrat API. Le module propriétaire déclare dans ses dictionnaires BO FR/EN JSON-compatibles : `settingMetadata.title` pour le titre de son accordéon, `settingMetadata.parameters.<parametre>.label`, `.description` et `.choices.<valeur>` pour les métadonnées du paramètre. Le préfixe public est `bo.<module>.`. Les groupes techniques et les valeurs des choix restent inchangés ; le BO affiche les accordéons par propriétaire. Le résolveur natif applique langue courante, surcharges projet et fallback EN. Si une ancienne définition n'a pas encore de traduction, la chaîne API est conservée pour compatibilité. Chaque module natif doit fournir les deux dictionnaires et convertir ses anciennes chaînes de repli en anglais. La description absente reste absente. La projection Svelte est réactive et ne modifie ni les brouillons, ni les valeurs persistées, ni les secrets. Les alertes Settings réutilisent les mêmes clés de libellé et le message natif `bo.settings.requiredSetting`. La CI assemble un dictionnaire de fixture distinct des sources publiées ; les modules consommateurs doivent encore être qualifiés avec leurs vrais dictionnaires.

### Native setting metadata (EN)

The BO resolves module-owned `settingMetadata.title` and `settingMetadata.parameters.<parameter>.{label,description,choices.<value>}` through the existing generated translation resolver. Keys derive from canonical ownership, not display text. Project overrides and English fallback retain their native priority. Legacy API strings are retained only when no dictionary entry exists; framework-owned modules must supply FR/EN and use English legacy fallback. The API, inventory, technical groups, choice values, secrets and drafts are unchanged. Required-setting alerts use the same label resolver and native message template. The fixture qualifies the contract; actual module dictionaries and local CT remain required.

### Qualification BO / BO qualification

Le test des alertes vérifie également l'endpoint de lecture `/apibo/settings`, sans argument inutilisé. Le sélecteur `h2` obsolète est retiré ; aucun changement visuel ou fonctionnel. La QA complète reste obligatoire.

The alert test also checks the read endpoint; the obsolete `h2` selector is removed. No visual or functional behavior changes. Full QA remains required.

### Enregistrement natif de la maintenance / Native maintenance registration

FR : `SettingsBundle` enregistre explicitement `NativeSettingsProvider` avec le tag `symsvel.settings.definition_provider`, sans autoconfiguration supplémentaire du fournisseur. Le compiler pass conserve la validation du propriétaire `settings` à partir de l'inventaire réel ; aucune exception à la qualification des clés. Le test de régression compile les définitions du bundle et résout le registre réel avec son itérateur tagué. La déclaration d'un fournisseur dans un registre construit à la main ne suffisait pas à vérifier son enregistrement Symfony. Le test HTTP conjoint reste bloquant.

EN: `SettingsBundle` explicitly registers `NativeSettingsProvider` with the `symsvel.settings.definition_provider` tag, without additional provider autoconfiguration. The compiler pass still validates the `settings` owner against the real inventory; no key qualification exception. The regression test compiles bundle definitions and resolves the actual registry through its tagged iterator. A manually constructed registry did not prove Symfony registration. Joint HTTP qualification remains a blocking check.


## Bloc Maintenance / Maintenance block (04/12/2026)

FR : `settings.maintenance` conserve sa clé, son stockage, sa valeur et ses ACL. Sa métadonnée de groupe devient `maintenance`. Le BO l'affiche dans un accordéon autonome Maintenance, distinct des paramètres généraux ; les autres paramètres restent regroupés par propriétaire. En maintenance fonctionnelle, la liste authentifiée `GET /apibo/settings` projette exclusivement cette clé d'après l'état de requête établi par le subscriber, sans lire les autres valeurs. Le seul PUT autorisé reste celui du commutateur. Le BO masque aussi les panneaux facultatifs, ouvre le bloc de récupération et recharge la liste et les sondes de navigation après bascule ; une sonde de santé fraîche confirme la sortie. Les autres paramètres redeviennent disponibles selon les ACL. Pas de migration ni de modification de la maintenance technique. Tests SQLite, regroupement/traductions et navigateur assemblé ; CT local requis.

EN: `settings.maintenance` keeps its key, storage, value and ACLs. Its group metadata becomes `maintenance`. BO displays a dedicated Maintenance accordion, separate from general settings; other settings remain grouped by owner. During functional maintenance, authenticated `GET /apibo/settings` projects only that key using the subscriber's request state, without reading unrelated values. Only the switch PUT remains permitted. BO also hides optional panels, opens the recovery block and refreshes the list and navigation probes after toggling; a fresh health probe confirms recovery. Other settings return according to ACLs. No migration or technical maintenance change. SQLite, grouping/translation and assembled browser tests; local CT required.

## Paramètres administrés par leur module / Module-managed settings (14/12/2026)

FR : `SettingDefinition::moduleManaged` (false par défaut) déclare un paramètre dont l’administration relève exclusivement du module propriétaire. `editable:false`, `public:false` et `blocking:false` sont obligatoires. L’inventaire natif, la synchronisation, les valeurs par défaut et SettingManager restent inchangés ; l’inventaire ajoute `module_managed:true` seulement pour ces paramètres. La liste générique BO ne lit ni ne projette la valeur ou les métadonnées ; un PUT générique répond 404, même pour ROLE_DEV. Le module propriétaire doit appliquer ses propres ACL, validation et concurrence, ainsi que son panneau natif si nécessaire. Aucune migration, aucune modification du comportement des paramètres existants, aucune chaîne utilisateur supplémentaire. Les tests qualifient le refus des définitions incompatibles, la qualification du propriétaire, l’inventaire et les deux routes génériques. EN: `SettingDefinition::moduleManaged` (default false) declares a setting administered exclusively by its owning module. `editable:false`, `public:false` and `blocking:false` are mandatory. Native inventory, synchronization, defaults and SettingManager remain unchanged; inventory adds `module_managed:true` only for these settings. Generic BO listing neither reads nor projects their values or metadata; generic PUT returns 404 even for ROLE_DEV. The owning module must enforce its own ACLs, validation and concurrency and provide a native panel if needed. No migration, existing setting behaviour change or additional user-facing strings. Tests cover incompatible definitions, ownership qualification, inventory and both generic routes.

FR : correction syntaxique du test des définitions moduleManaged incompatibles : le dépliage des options précède l’argument nommé. Les assertions et le contrat fonctionnel restent inchangés. EN: syntax fix in the incompatible moduleManaged definition test: unpack options before the named argument. Assertions and functional contract are unchanged.

FR : `SettingManager::replaceModuleManaged` fournit au module propriétaire un remplacement indépendant de paramètre synchronisé, sous verrou natif et révision attendue. L’entité ORM ciblée est rafraîchie après le verrou avant écriture ; aucun appelant ne doit avoir d’écritures ORM/Settings préparées. Les conflits n’écrivent rien. Les droits et la validation métier restent au module. Test de retour à une valeur précédemment chargée après écriture concurrente et refus d’une révision périmée. EN: SettingManager::replaceModuleManaged provides independent replacement of a synchronized module-owned setting under the native lock and expected revision. The targeted ORM entity is refreshed after locking and before writing; callers must have no staged ORM/Settings writes. Conflicts write nothing. Authorization and domain validation remain with the owner. Tests cover restoring a previously loaded value after a concurrent write and stale revision rejection.

## Coordination synchrone des écritures / Synchronous write coordination

FR : SettingManager::flush identifie les clés effectivement passées à set (lignes nouvelles ou existantes), puis délègue éventuellement l'écriture à un SettingWriteParticipant tagué symsvel.settings.write_participant. Au plus un participant peut correspondre au lot. Le participant doit exécuter exactement une fois le callback synchrone ou refuser ; il possède la transaction/le verrou nécessaires. Sans participant le comportement est inchangé. En cas d'échec, les entités gérées et les clés en attente sont purgées de la mémoire, jamais rejouées implicitement. Une erreur post-commit ne signifie pas un rollback. Pas de dépendance vers Languages/Contents. Ce contrat couvre set/flush à l'exécution, pas les modifications SQL directes ni la synchronisation d'inventaire de maintenance ; les consommateurs doivent qualifier ces chemins séparément avant activation. Aucune nouvelle chaîne utilisateur.

EN: SettingManager::flush identifies keys passed to set (new or existing rows), then optionally delegates the write to a SettingWriteParticipant tagged symsvel.settings.write_participant. At most one participant may match a batch. It must invoke the synchronous callback exactly once or refuse; it owns the required transaction/lock. With no participant behavior is unchanged. On failure managed entities and staged keys are cleared, never implicitly replayed. A post-commit error does not imply rollback. No dependency on Languages/Contents. Contract covers runtime set/flush, not direct SQL or maintenance inventory synchronization; consumers must qualify those paths separately before activation. No new user-facing string.

FR : un participant peut signaler CommittedWriteIncomplete uniquement après confirmation du commit de la modification SQL, si une opération associée échoue ensuite. Le contrôleur renvoie HTTP 503 et le code stable committed_write_incomplete, sans cause technique ; le BO recharge les valeurs et avertit en FR/EN de ne pas rejouer sans récupération. Le cas d'un commit incertain n'est pas assimilé à un commit réussi. Le participant conserve les preuves et reste responsable de la récupération. Le test vérifie la valeur persistée malgré le 503 et l'absence de rejeu.

EN: a participant may report CommittedWriteIncomplete only after confirmed metadata commit if a subsequent required operation fails. The controller returns HTTP 503 and stable committed_write_incomplete without technical details; BO reloads values and warns in FR/EN against retry before recovery. An uncertain commit is not a successful commit. The participant retains evidence and owns recovery. The test verifies persisted value despite 503 and no replay.

## Design System BO (2026-12-29)

FR : Les groupes de réglages conservent leurs accordéons et leur grille métier responsive ; le panneau et la barre d'actions utilisent le Design System BO. Les contrôles texte utilisent les rayons, hauteurs et focus natifs. Utiliser le BO natif mis à jour avant la synchronisation du module (`symsvel update bo`, puis `symsvel update`). CI d'assemblage et CT visuels clair/sombre et responsive requis.

EN: Settings groups retain their accordions and responsive business grid; the panel and action bar use the BO Design System. Text controls use native radius, height and focus. Update the native BO before synchronizing the module (`symsvel update bo`, then `symsvel update`). Assembly CI and light/dark responsive visual crash tests are required.

## Design System BO — formulaires / forms (29/12/2026)

FR : Les paramètres textuels utilisent `bo-control` et `bo-label` ; la grille à trois colonnes et le composant Dropdown restent inchangés. Les styles génériques sont fournis par le BO `dev`. Aucun changement des API, de la logique métier ni des dictionnaires FR/EN.

EN: Text settings use `bo-control` and `bo-label`; the three-column grid and Dropdown component remain unchanged. The generic styles are supplied by the BO `dev` host. APIs, business logic and FR/EN dictionaries are unchanged.

## Design System BO — hiérarchie des pages / page hierarchy (29/12/2026)

FR : Les pages BO utilisent `bo-page`, `bo-page-heading`, `bo-page-title` et `bo-page-description` du BO natif. Les panneaux embarqués conservent leur largeur disponible et les accordéons leur structure. Mettre à jour le BO `dev` avant la synchronisation du module. Aucun changement de chaînes FR/EN, d’API ou d’ACL. CT visuel clair/sombre et responsive requis.

EN: BO pages use native BO `bo-page`, `bo-page-heading`, `bo-page-title` and `bo-page-description`. Embedded panels retain their available width and accordions retain their structure. Update the BO `dev` host before synchronizing the module. No FR/EN copy, API or ACL changes. Light/dark and responsive visual crash tests are required.
