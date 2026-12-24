# Plugin Cozytouch

Ce plugin permet de connecter et piloter vos chauffe-eau et équipements connectés du groupe Atlantic (**Sauter**, **Atlantic**, **Thermor**) dans Jeedom.

## Configuration du plugin

1. Installez et activez le plugin depuis le Market Jeedom.
2. Renseignez votre **Identifiant (e-mail)** et votre **Mot de passe** utilisés sur l'application mobile Cozytouch.
3. Sauvegardez la configuration.

## Synchronisation des équipements

1. Rendez-vous dans le menu **Plugins → Énergie → Cozytouch**.
2. Cliquez sur le bouton **Synchroniser**.
3. Vos équipements apparaissent automatiquement dans la liste. Activez-les et associez-les à un objet parent.

## Commandes disponibles

- **Température Eau** *(info / numérique)* : température actuelle relevée dans le ballon (°C).
- **Mode Actuel** *(info / autre)* : mode de fonctionnement actif (Auto, Manuel, Absence...).
- **État Boost** *(info / binaire)* : indique si la marche forcée est en cours.
- **Activer Boost / Désactiver Boost** *(action)* : lance ou arrête la chauffe rapide.