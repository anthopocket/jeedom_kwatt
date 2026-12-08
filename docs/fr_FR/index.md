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
| Valeurs négatives | (mode puissance) ignorer, inverser le signe ou garder |
| Auto-actualisation | Cron de mise à jour, `*/5 * * * *` par défaut |
| Unité affichée | `kWh` par défaut |

## Commandes

- Aujourd'hui, Hier, Semaine, Mois, Année
- Rafraîchir
- Recalculer depuis l'historique

## Fonctionnement

- **Index** : l'index au début de chaque période est mémorisé, et la conso = index actuel − index de début. Une remise à zéro du compteur (index divisé par 2 ou plus) est cumulée automatiquement. Une petite baisse ou une valeur 0 est ignorée (valeur parasite).
- **Puissance** : énergie += puissance moyenne temporelle × durée, entre deux passages du cron. Si la commande n'est pas historisée, c'est la valeur instantanée qui est utilisée (moins précis). Un trou de plus de 6 h n'est pas intégré.
- **Bascule** : au premier passage d'un nouveau jour (lundi pour la semaine, le 1er pour le mois et l'année). Gardez un cron qui passe par 00:00.
- **Initialisation** : à la création ou au changement de source, les valeurs sont reconstituées depuis l'historique de la commande source.
- En mode puissance, avec l'option « Ignorer », import et export qui se compensent dans un même intervalle sont nettés sur la moyenne.
