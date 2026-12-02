# Settings

Module natif : il centralise les paramètres des modules et leurs valeurs. Les paramètres sont regroupés par module dans le BO.

## Utilisation

Dans Settings, ouvrez le groupe du module voulu et modifiez ses paramètres autorisés. Les champs sont adaptés à leur type (texte, booléen, adresse e-mail, URL, choix, secret). Les valeurs secrètes ne sont pas renvoyées dans les réponses BO ; ne les placez pas dans des variables publiques Svelte.

## Déclarer les paramètres de votre module

Implémentez SymSvel\Module\Settings\Service\SettingDefinitionProviderInterface :

~~~php
use SymSvel\Module\Settings\Service\SettingDefinition;
use SymSvel\Module\Settings\Service\SettingDefinitionProviderInterface;

final class CatalogueSettings implements SettingDefinitionProviderInterface
{
    public function definitions(): iterable
    {
        yield new SettingDefinition(
            key: 'contact_email',
            label: 'Adresse du catalogue',
            group: 'catalogue',
            type: 'email',
        );
    }
}
~~~

Enregistrez le fournisseur comme service Symfony autoconfiguré dans le module catalogue. Le registre qualifie la clé en catalogue.contact_email.

## Lire un paramètre

Injectez SymSvel\Module\Settings\Service\SettingManager :

~~~php
$email = $settings->get('catalogue.contact_email');
~~~

get retourne une chaîne ou null. Une clé inconnue est refusée. Pour écrire depuis un service autorisé, utilisez set puis flush ; les valeurs sont validées selon leur définition. Les opérations de cycle de vie du module synchronisent les définitions ; ne créez pas arbitrairement de lignes dans la table Settings.

## Maintenance fonctionnelle / Functional maintenance

FR : `NativeSettingsProvider` déclare `settings.maintenance` (booléen obligatoire avec défaut `0`, non public, non bloquant pour le Setup). `FunctionalMaintenance::active()` utilise `SettingManager::currentValues()` pour lire la valeur persistée sans identity map ORM ; une valeur invalide est refusée. Aucun accès au fichier de maintenance technique et aucune migration SQL supplémentaire. Le contrôle HTTP et les exceptions BO seront raccordés séparément conformément à l'ADR 0013 du Back.

EN: `NativeSettingsProvider` declares `settings.maintenance` (required boolean default `0`, non-public, non-blocking for Setup). `FunctionalMaintenance::active()` reads persisted state through `SettingManager::currentValues()`, bypassing the ORM identity map; invalid values are rejected. No technical marker access or additional SQL migration. HTTP enforcement and BO exceptions are integrated separately under Back ADR 0013.

FR : `FunctionalMaintenanceSubscriber` applique la politique après routage, avant les contrôleurs API. L'attribut interne `_symsvel_functional_maintenance` contient l'état constaté ; le contrôleur du réglage actualise cet attribut après écriture réussie. Les exceptions sont une liste fermée de routes/méthodes/chemins, sans contourner les ACL. HTTP 503 `maintenance_state_unavailable` signale une lecture impossible sans prétendre que la maintenance est active. Le futur décorateur Core et la qualification conjointe Back/Settings restent nécessaires.

EN: `FunctionalMaintenanceSubscriber` applies policy after routing and before API controllers. The internal `_symsvel_functional_maintenance` attribute records the observed state; successful toggle writes update it. Exceptions are a closed route/method/path list, never bypassing ACL. HTTP 503 `maintenance_state_unavailable` signals an unreadable state without claiming confirmed maintenance. Core response decoration and joint Back/Settings qualification remain pending.
