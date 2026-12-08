# Plugin kWatt

Consommation **Aujourd'hui, Hier, Semaine, Mois et Année** à partir :

- d'un **index** de compteur (kWh ou Wh) ;
- ou d'une **puissance instantanée** (W).

Le plugin n'a ni démon ni table SQL : il s'appuie sur l'historique Jeedom.

## Configuration d'un équipement

| Champ | Rôle |
|---|---|
| Type de source | Index en kWh, index en Wh ou puissance en W |
| Commande source | Commande info numérique (de préférence historisée) |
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
- **Bascule** : au premier passage d'un nouveau jour (lundi pour la semaine, le 1er pour le mois et l'année). Gardez un cron qui passe par 00:00.
- **Initialisation** : à la création ou au changement de source, les valeurs sont reconstituées depuis l'historique de la commande source.
