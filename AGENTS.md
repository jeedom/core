# Jeedom Core

Vérifier la branche, `core/config/version` et les modifications locales. Pour un diagnostic ou une proposition, rester en lecture seule. Pour une PR existante, relire les commentaires et reprendre sa branche.

## Périmètre

- Partir de `develop` et cibler `develop` par défaut. Réserver `release` à la stabilisation et `master` aux correctifs urgents de la stable. Reporter les correctifs sur les branches concernées.
- Pour l’interface historique, suivre `desktop/` ou `mobile/` → `core/js/` → `core/ajax/` → `core/class/`.
- Distinguer le client Market (`core/repo/market.repo.php`) du serveur REST (`core/api/rest/` sur `eval-api-rest`). Si le contrat change, mettre à jour `openapi.yaml` et vérifier les consommateurs.
- Garder le code propre à un plugin ou à l’interface Vue dans son dépôt. Séparer les PR par dépôt.

## Développement

- Corriger à la source, réutiliser l’existant et limiter le diff au sujet. Suivre `.editorconfig` et le style du fichier. Rester compatible avec PHP 7.4 sur le Core 4.x.
- Privilégier un code simple, lisible et facile à maintenir. Éviter les abstractions et les nouvelles dépendances inutiles.
- Garder la logique métier dans les classes. En AJAX et REST, valider les entrées et les droits sur chaque ressource. Exclure les secrets du code, des journaux et des PR.
- Vérifier les appels et les surcharges des plugins avant de modifier une signature. Préserver les noms publics historiques, les ID, les `logicalId`, les clés de configuration et les événements.
- Avant de modifier une méthode, vérifier aussi les appels indirects depuis les scénarios, les crons et les listeners.
- Distinguer clé absente, `null`, `false`, `0` et chaîne vide. Tenir compte des valeurs par défaut de `config::byKey()`. Tester un second enregistrement et le retour à la valeur par défaut.
- Pour les widgets, distinguer `value` (donnée brute) et `display_value` (affichage). Vérifier le rendu initial et les mises à jour en direct. Traduire les libellés avec `{{…}}` ou `__()`.
- Dans les modèles, préfixer les propriétés non persistées par `_`. `DB::getFields()` traite les autres propriétés comme des colonnes.
- Décrire le schéma dans `install/database.json`. Les migrations de `install/update/` précèdent `install/consistency.php`. Les rendre idempotentes et tester une installation neuve et une mise à jour depuis la stable.

## Vérifications et PR

- Rejouer le cas avant et après correction. Exécuter PHPUnit en environnement jetable car il charge le vrai Core.
- Lancer `git diff --check` puis, selon le diff, `php -l`, `node --check` ou `bash -n`. Suivre [la CI](.github/workflows/ci.yml) pour Composer et PHPStan.
- Rédiger les commits en anglais (`fix:`, `feat:`, `docs:`…) et les PR en français. Résumer le changement, les tests et leurs limites. Choisir un seul [label de changelog](.github/workflows/draft-release-notes.yml).
- Attendre une demande explicite pour un commit direct, une fusion ou une publication. Ne jamais déplacer un tag publié.
