# Jeedom Core

Vérifier la branche, `core/config/version` et les modifications locales. Pour un diagnostic ou une proposition, rester en lecture seule. Pour une PR existante, relire les commentaires et reprendre sa branche.

## Périmètre

- Partir de `develop` et cibler `develop` par défaut. Réserver `release` à la stabilisation et `master` aux correctifs urgents de la stable.
- Reporter un correctif de `master` ou `release` par une PR distincte vers chaque branche concernée jusqu’à `develop` : partir de la branche cible et y appliquer le commit par `git cherry-pick`. Laisser aux mainteneurs les fusions entre branches.
- Pour l’interface historique, suivre `desktop/` ou `mobile/` → `core/js/` → `core/ajax/` → `core/class/`.
- Distinguer le client Market (`core/repo/market.repo.php`) du serveur REST `core/api/rest/`, qui n’existe que sur la branche `eval-api-rest` tant qu’elle n’est pas fusionnée. Si le contrat change, mettre à jour `core/api/rest/openapi.yaml` sur cette branche et vérifier les consommateurs.
- Garder le code propre à un plugin ou à l’interface Vue dans son dépôt. Séparer les PR par dépôt.

## Développement

- Corriger à la source, réutiliser l’existant et limiter le diff au sujet. Suivre `.editorconfig` et le style du fichier. Rester compatible avec PHP 7.4 sur le Core 4.x.
- Privilégier un code simple, lisible et facile à maintenir. Éviter les abstractions et les nouvelles dépendances inutiles.
- Garder la logique métier dans les classes. En AJAX et REST, valider les entrées et les droits sur chaque ressource. Exclure les secrets du code, des journaux et des PR.
- Vérifier les appels et les surcharges des plugins avant de modifier une signature. Préserver les noms publics historiques, les ID, les `logicalId`, les clés de configuration et les événements.
- Avant de modifier une méthode, vérifier aussi les appels indirects depuis les scénarios, les crons et les listeners.
- Distinguer clé absente, `null`, `false`, `0` et chaîne vide. Tenir compte des valeurs par défaut de `config::byKey()`. Tester un second enregistrement et le retour à la valeur par défaut.
- Pour les widgets, distinguer `value` (donnée brute) et `display_value` (affichage). Vérifier le rendu initial et les mises à jour en direct. Traduire les libellés avec `{{…}}` ou `__()`.
- Ne pas modifier à la main les fichiers générés : `core/i18n/` (traductions mises à jour par le workflow jeetranslate) et `docs/release-notes.md` (alimenté par la CI depuis les labels des PR).
- Dans les modèles, préfixer les propriétés non persistées par `_`. `DB::getFields()` traite les autres propriétés comme des colonnes.
- Décrire le schéma dans `install/database.json`. Les migrations de `install/update/` précèdent `install/consistency.php`. Les rendre idempotentes et tester une installation neuve et une mise à jour depuis la stable.

## Vérifications et PR

- Rejouer le cas avant et après correction.
- PHPUnit n’est pas fourni par Composer : utiliser un `phpunit.phar`. `tests/bootstrap.php` charge le vrai Core : il faut `core/config/common.config.php` (copié de `common.config.sample.php`) et une base MariaDB dédiée, par exemple dans un conteneur construit avec `docker build --build-arg DATABASE=1 .`. Jamais sur une installation réelle. Lancer `phpunit -c phpunit.xml.dist`, ou un seul fichier : `phpunit -c phpunit.xml.dist tests/configTest.php`.
- Lancer `git diff --check` puis, selon le diff, `php -l`, `node --check` ou `bash -n`. Suivre [la CI](.github/workflows/ci.yml) pour Composer et PHPStan.
- Rédiger les commits en anglais (`fix:`, `feat:`, `docs:`…) et les PR en français. Résumer le changement, les tests et leurs limites. Choisir un seul label de changelog : `changelog-feat`, `changelog-breaking`, `changelog-fix`, `changelog-other`, `changelog-docs` ou `changelog-dev`.
- Attendre une demande explicite pour un commit direct, une fusion ou une publication. Ne jamais déplacer un tag publié.
