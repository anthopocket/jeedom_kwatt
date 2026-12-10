# Plugin kWatt

Consommation **Aujourd'hui, Hier, Semaine, Mois et Année** à partir :

- d'un ou plusieurs **index** de compteur (kWh ou Wh) ;
- ou d'une ou plusieurs **puissances instantanées** (W).

Chaque source est **ajoutée (+) ou soustraite (−)**, ce qui évite de passer par des virtuels (exemple : Maison − PAC − Chauffe-eau).

Le plugin n'a ni démon ni table SQL : il s'appuie sur l'historique Jeedom.

## Configuration d'un équipement

| Champ | Rôle |
|---|---|
| Type de source | Index en kWh, index en Wh ou puissance en W |
| Sources | Une ou plusieurs commandes info numériques du même type, chacune avec + ou − (de préférence historisées) |
| Méthode de calcul | (mode puissance) trapèzes (défaut), gauche ou droite, comme Home Assistant |
| Valeurs négatives | (mode puissance) ignorer, inverser le signe ou garder |
| Auto-actualisation | Cron de mise à jour, `*/5 * * * *` par défaut |
| Unité affichée | `kWh` par défaut |

## Commandes

- Aujourd'hui, Hier, Semaine, Mois, Année
- Rafraîchir
- Recalculer depuis l'historique

## Fonctionnement

- **Index** : l'index au début de chaque période est mémorisé, et la conso = index actuel − index de début. Une remise à zéro du compteur (index divisé par 2 ou plus) est cumulée automatiquement. Une petite baisse ou une valeur 0 est ignorée (valeur parasite).
- **Puissance** : même calcul que l'intégration « Riemann sum integral » de Home Assistant.
  - À chaque nouvelle valeur (listener), l'aire entre la valeur précédente et la nouvelle est ajoutée :
    - trapèzes = (P1 + P2) / 2 × durée ;
    - gauche = P1 × durée ;
    - droite = P2 × durée.
  - Si la puissance ne change pas, le cron maintient la dernière valeur jusqu'à maintenant (rôle du `max_sub_interval` de HA).
  - Une valeur non numérique n'est pas intégrée, et un trou de plus de 6 h non plus.
  - La commande n'a pas besoin d'être historisée pour le calcul : l'historique ne sert qu'à l'initialisation.
- **Plusieurs sources** : chaque source est suivie séparément (remise à zéro, intégration, historique), puis on fait la somme signée. Une période dont le total est négatif affiche 0. Une source sans valeur est mise de côté (avertissement dans le log) ; quand elle revient, elle est comptée à partir de ce moment, sans saut.
- **Bascule** : au premier passage d'un nouveau jour (lundi pour la semaine, le 1er pour le mois et l'année). Gardez un cron qui passe par 00:00.
- **Initialisation** : à la création ou au changement de source, les valeurs sont reconstituées depuis l'historique de la commande source.
