# Changelog Jeedom V4.7

## 4.7.0

>**IMPORTANT**
>
>Jeedom 4.7 fonctionne sous Debian 11, 12 et 13. Debian 10 n'est plus supportée. Le support LTS de Debian 11 étant terminé, une mise à jour vers Debian 12 ou 13 est recommandée.\
>Node.js 22 est désormais la version minimale. Une version plus récente déjà installée est conservée.

### Nouvelles fonctionnalités

- Nouvelle page de connexion ([Détails](https://github.com/jeedom/core/pull/3579){:target="_blank"})
- Procédure de mot de passe perdu ([Détails](https://github.com/jeedom/core/pull/3519){:target="_blank"})
- Journal d'audit ([Détails](https://github.com/jeedom/core/pull/3493){:target="_blank"})
- Gestion de la durée de vie des appareils enregistrés ([Détails](https://github.com/jeedom/core/pull/3511){:target="_blank"})
- Nouveaux réglages et contrôles de saisie dans Administration → Sécurité ([Détails](https://github.com/jeedom/core/pull/3517){:target="_blank"})
- Compatibilité Debian 13 *(Trixie)* ([Détails](https://github.com/jeedom/core/pull/3483){:target="_blank"})
- Mises à jour de sécurité Debian à la demande dans Administration → OS/DB ([Détails](https://github.com/jeedom/core/pull/3809){:target="_blank"})
- Contrôle de la branche du core dans la page Santé, avec alerte si elle n'existe plus ([Détails](https://github.com/jeedom/core/pull/3375){:target="_blank"})
- Mode de rétention de l'historique ([Détails](https://github.com/jeedom/core/pull/3401){:target="_blank"})
- Mise à jour de Highstock/Highcharts en version 12.6.0 ([Détails](https://github.com/jeedom/core/pull/3457){:target="_blank"})
- Refonte de la fenêtre d'ajout de plugin et harmonisation des demandes d'installation ([Détails](https://github.com/jeedom/core/pull/3428){:target="_blank"})
- Harmonisation des boutons et icônes de la page des mises à jour ([Détails](https://github.com/jeedom/core/pull/3426){:target="_blank"})
- Les plugins ne sont plus cochés par défaut lors d'une mise à jour ([Détails](https://github.com/jeedom/core/pull/3406){:target="_blank"})
- Message de mise à jour disponible actualisé après chaque action ([Détails](https://github.com/jeedom/core/pull/3410){:target="_blank"})
- Nouveaux logos Jeedom ([Détails](https://github.com/jeedom/core/pull/3392){:target="_blank"})
- [Avancé] Client FRP natif pour l'accès externe via le DNS Jeedom ([Détails](https://github.com/jeedom/core/pull/3611){:target="_blank"})
- [Avancé] Bouton « Débloquer APT » et attente des verrous APT pendant l'installation des dépendances ([Détails](https://github.com/jeedom/core/pull/3808){:target="_blank"})

### Changements importants

>**ATTENTION**
>
>Ces changements peuvent modifier l'affichage de certains widgets ou le fonctionnement de certains plugins. Vérifiez votre installation après la mise à jour.

- Le HTML est nettoyé à l'affichage des commandes info de type texte *(protection XSS)*. Un widget qui affichait du HTML peut changer d'aspect ([Détails](https://github.com/jeedom/core/pull/3797){:target="_blank"})
- Les fonctions `postConfig` des plugins ne sont plus appelées que si la valeur a réellement changé ([Détails](https://github.com/jeedom/core/pull/3806){:target="_blank"})
- Les échanges entre le core et le Market passent par une API REST ([Détails](https://github.com/jeedom/core/pull/3648){:target="_blank"})
- Contrôle des images des widgets bouton renforcé ([Détails](https://github.com/jeedom/core/pull/3583){:target="_blank"})
- Correction du contrôle des profils pour l'accès à l'API ([Détails](https://github.com/jeedom/core/pull/3580){:target="_blank"})
- Migration du stockage des mots de passe vers les fonctions natives de PHP ([Détails](https://github.com/jeedom/core/pull/3476){:target="_blank"})
- Node.js 22 minimum ([Détails](https://github.com/jeedom/core/pull/3512){:target="_blank"})
- Amélioration de la gestion et des messages de niveau de batterie ([Détails](https://github.com/jeedom/core/pull/3543){:target="_blank"})
- Correction des sessions *localOnly* ; la méthode `is_Connected` est dépréciée ([Détails](https://github.com/jeedom/core/pull/3520){:target="_blank"})
- Option pour éviter les boucles d'enregistrement infinies lors de l'import d'équipements ([Détails](https://github.com/jeedom/core/pull/3471){:target="_blank"})
- Confirmation de suppression des équipements centralisée, avec redirection après suppression ([Détails](https://github.com/jeedom/core/pull/3415){:target="_blank"})
- Correction des doublons de widgets et de leur position dans les zones de survol/clic des designs ([Détails](https://github.com/jeedom/core/pull/3572){:target="_blank"})
- Suppression de la mise à jour de l'OS et des paquets depuis Jeedom ([Détails](https://github.com/jeedom/core/pull/3514){:target="_blank"})
- Suppression de l'intégration InfluxDB ([Détails](https://github.com/jeedom/core/pull/3306){:target="_blank"})
- Suppression du paramètre « Nom à afficher » des objets ([Détails](https://github.com/jeedom/core/pull/3566){:target="_blank"})
- Suppression du support de nginx ([Détails](https://github.com/jeedom/core/pull/3376){:target="_blank"})
- [Avancé] Docker : les tags `latest` et standards incluent désormais MariaDB, les tags `http-` ne l'incluent plus ([Détails](https://github.com/jeedom/core/pull/3586){:target="_blank"})

### Correctifs

- Fiabilisation des mises à jour : redémarrage de Jeedom garanti en fin de mise à jour ([Détails](https://github.com/jeedom/core/pull/3807){:target="_blank"})
- Installation des dépendances : plus de conflit avec les mises à jour automatiques APT, plus de blocage quand un plugin en installe un autre, détection d'un service `atd` arrêté ([Détails](https://github.com/jeedom/core/pull/3817){:target="_blank"})
- Les délais invalides du bloc « Dans » sont ignorés au lieu de lancer les actions immédiatement ([Détails](https://github.com/jeedom/core/pull/3803){:target="_blank"})
- Correction des délais fractionnaires et des annulations de scénarios différés ([Détails](https://github.com/jeedom/core/pull/3617){:target="_blank"})
- Correction des déclencheurs de scénario contenant des espaces en fin de ligne ([Détails](https://github.com/jeedom/core/pull/3494){:target="_blank"})
- Correction des notifications de variables et des valeurs de résumés après l'enregistrement d'un objet ([Détails](https://github.com/jeedom/core/pull/3619){:target="_blank"})
- Nombreuses corrections des graphiques d'historique en temps réel *(zoom, échelle, transformations, camemberts)* ([Détails](https://github.com/jeedom/core/pull/3437){:target="_blank"})
- Les grandes sauvegardes Cloud utilisent le volume des sauvegardes locales ([Détails](https://github.com/jeedom/core/pull/3804){:target="_blank"})
- La sauvegarde du jour n'est plus supprimée quand la taille maximale est dépassée ([Détails](https://github.com/jeedom/core/pull/3542){:target="_blank"})
- Les plugins publiés uniquement en bêta sont trouvés dans la recherche du Market ([Détails](https://github.com/jeedom/core/pull/3799){:target="_blank"})
- Liste des ports série limitée aux périphériques présents dans `/dev/serial/by-id` ([Détails](https://github.com/jeedom/core/pull/3609){:target="_blank"})
- Correction de l'adresse externe affichant « http: » après l'activation du DNS Jeedom ([Détails](https://github.com/jeedom/core/pull/3573){:target="_blank"})
- Correction de l'affichage du QR code de double authentification sans imagick ([Détails](https://github.com/jeedom/core/pull/3533){:target="_blank"})
- Les tâches cron de Jeedom ne sont plus ignorées à cause de droits trop larges sur `cron.d` ([Détails](https://github.com/jeedom/core/pull/3537){:target="_blank"})
- Correction du démarrage quand la base de données n'est pas encore prête ([Détails](https://github.com/jeedom/core/pull/3536){:target="_blank"})
- Refonte des diagnostics de la page Santé ([Détails](https://github.com/jeedom/core/pull/3491){:target="_blank"})
- Détection du OOM killer dans les environnements cgroup v2 ([Détails](https://github.com/jeedom/core/pull/3595){:target="_blank"})
- Le sélecteur d'icônes liste toutes les icônes Font Awesome 5.15.4 et sa recherche est corrigée ([Détails](https://github.com/jeedom/core/pull/3545){:target="_blank"})
- Les noms de langues sont affichés dans leur propre langue, et les liens de documentation ouvrent la langue de l'utilisateur ([Détails](https://github.com/jeedom/core/pull/3561){:target="_blank"})
- Correction du décodage des apostrophes dans les messages ([Détails](https://github.com/jeedom/core/pull/3621){:target="_blank"})
- [Sécurité] Atténuation de failles PHP *(CVE)* sans changement de version de PHP ([Détails](https://github.com/jeedom/core/pull/3594){:target="_blank"})
- [Sécurité] Protection contre les injections de commandes lors de l'installation des paquets ([Détails](https://github.com/jeedom/core/pull/3574){:target="_blank"})
- [Sécurité] Lecture des clés de configuration sensibles réservée aux administrateurs ([Détails](https://github.com/jeedom/core/pull/3576){:target="_blank"})
- [Sécurité] Le hash des mots de passe et le secret de double authentification ne sont plus renvoyés dans les données utilisateur ([Détails](https://github.com/jeedom/core/pull/3482){:target="_blank"})
- [Sécurité] Correction des contrôles d'accès aux scénarios ([Détails](https://github.com/jeedom/core/pull/3584){:target="_blank"})
- [Sécurité] La fenêtre de configuration des widgets sur mobile est réservée aux administrateurs, comme sur ordinateur ([Détails](https://github.com/jeedom/core/pull/3538){:target="_blank"})
- [Avancé] Script d'installation utilisable sans redémarrage ([Détails](https://github.com/jeedom/core/pull/3544){:target="_blank"})
- [Avancé] Corrections de la base de données : clés primaires, valeurs par défaut du schéma, filtres ([Détails](https://github.com/jeedom/core/pull/3636){:target="_blank"})
- [Divers] Très nombreuses optimisations et corrections de code aussi bien au niveau de l'interface (`Javascript`) que du fonctionnement du core (`PHP`)

### Documentations

- Traduction et publication automatiques de la documentation ([Détails](https://github.com/jeedom/core/pull/3460){:target="_blank"})
- Refonte de la documentation : README bilingue, liens et images corrigés, suppression du portugais ([Détails](https://github.com/jeedom/core/pull/3515){:target="_blank"})
- [Développeurs] Guide de contribution pour les agents *(AGENTS.md)* ([Détails](https://github.com/jeedom/core/pull/3811){:target="_blank"})

>**INFORMATION**
>
>La liste complète des changements est disponible dans les [notes de version](https://github.com/jeedom/core/blob/master/docs/release-notes.md){:target="_blank"}.
