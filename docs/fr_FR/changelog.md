# Changelog Jeedom V4.7

## 4.7.0

>**IMPORTANT**
>
>Faites une sauvegarde avant de mettre à jour.\
>Jeedom 4.7 fonctionne sous Debian 11, 12 et 13. Debian 11 n'étant plus maintenue, nous vous recommandons de passer à Debian 12 ou 13.

### Nouveautés

- **Nouvelle page de connexion**, avec une procédure de **mot de passe oublié** : un lien de réinitialisation peut être demandé directement depuis la page de connexion
- **Journal d'audit** : un nouveau log enregistre les actions faites par et sur les utilisateurs *(connexions, déconnexions, changements de mot de passe ou de clé API, création et suppression d'utilisateurs…)*
- **Appareils enregistrés** : leur durée de validité est maintenant réglable
- **Mises à jour de sécurité Debian** : elles peuvent être installées automatiquement, depuis Réglages → Système → Configuration → OS/DB
- **Compatibilité Debian 13** *(Trixie)*
- **Historique** : un mode de rétention permet de réduire les valeurs conservées sur une commande *(par exemple ne garder que la dernière valeur du jour pour un compteur d’énergie, de gaz ou d’eau)*
- **Graphiques** : nouvelle version de la bibliothèque graphique, et mise à jour en temps réel plus fiable *(zoom conservé, échelle ajustée)*
- **Plugins** : nouvelle fenêtre d'ajout de plugin. Lors d'une mise à jour globale, les plugins ne sont plus cochés par défaut
- **Page des mises à jour** : boutons et icônes harmonisés, notification de mise à jour actualisée après chaque action
- **Page Santé** : diagnostics revus, et alerte si la version du core choisie n'existe plus
- **Dépendances des plugins** : Jeedom attend la fin des mises à jour automatiques du système au lieu d'échouer. Un bouton « Débloquer APT » est disponible dans Réglages → Système → Configuration → OS/DB en cas de blocage
- Nouveaux logos Jeedom

### À savoir avant de mettre à jour

- **Widgets info de type texte** : le code HTML qu'ils contiennent n'est plus interprété, pour des raisons de sécurité. Un widget qui affichait du texte mis en forme peut changer d'aspect
- **Widgets bouton avec image** : les images doivent être de vraies images, de 10 Mo maximum, et se trouver dans Jeedom ou sur une adresse web
- **API** : les droits du profil de l'utilisateur sont maintenant appliqués partout. Un accès API avec un profil limité peut être refusé là où il passait avant
- **Objets** : le paramètre « Nom à afficher » est supprimé
- **Designs** : correction des widgets en double dans les zones de survol et de clic. Vérifiez la position de vos widgets dans ces zones
- **Batterie** : les états et messages de niveau de batterie ont été revus
- **Supprimé** : la mise à jour du système et des paquets depuis Jeedom *(remplacée par les mises à jour de sécurité Debian)*, l'envoi des historiques vers InfluxDB, et le support du serveur web nginx
- **Node.js** : la version 22 minimum est installée automatiquement si besoin
- **Mots de passe** : leur stockage est renforcé. La conversion se fait automatiquement à la prochaine connexion, sans action de votre part
- [Docker] Les images `latest` et standards incluent désormais MariaDB, les images `http-` ne l'incluent plus

### Corrections

- **Mises à jour** : Jeedom redémarre toujours à la fin d'une mise à jour
- **Scénarios** : un délai invalide dans un bloc « Dans » n'exécute plus les actions immédiatement. Correction des délais à virgule, de l'annulation des actions programmées et des déclencheurs suivis d'un espace
- **Variables et résumés** : valeurs et notifications correctement mises à jour
- **Sauvegardes** : les grandes sauvegardes Cloud n'échouent plus faute de place, et la sauvegarde du jour n'est plus supprimée quand la taille maximale est atteinte
- **Market** : les plugins disponibles uniquement en bêta sont trouvés par la recherche
- **Dépendances des plugins** : plus de blocage quand un plugin en installe un autre, ou quand le planificateur du système est arrêté
- **Ports série** : seuls les périphériques réellement présents sont proposés
- **Accès externe** : l'adresse n'affiche plus « http: » après l'activation du DNS Jeedom
- **Double authentification** : le QR code s'affiche sur toutes les box
- **Tâches planifiées** : elles ne sont plus ignorées sur certaines installations
- **Démarrage** : Jeedom démarre correctement même si la base de données est lente à être prête
- **Interface** : sélecteur d'icônes complet avec une recherche corrigée, noms des langues dans leur propre langue, documentation ouverte dans votre langue, apostrophes correctement affichées dans les messages
- **Sécurité** : plusieurs failles corrigées *(accès aux scénarios et aux réglages sensibles, injections de commandes, données des utilisateurs, failles de PHP)*
- Très nombreuses autres corrections et optimisations

>**INFORMATION**
>
>La liste complète des changements, destinée aux développeurs, est disponible dans les [notes de version](https://github.com/jeedom/core/blob/master/docs/release-notes.md){:target="_blank"}.
