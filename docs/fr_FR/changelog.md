# Changelog kWatt

## 1.5 (10/12/2026)
- Une source sans valeur (compteur qui ne communique pas) ne bloque plus l'équipement : elle est mise de côté et les autres sources restent comptées
- Quand elle obtient une valeur, elle est comptée à partir de ce moment, sans saut dans les totaux
- Avertissement dans le log une seule fois (et info quand la source revient), au lieu d'un message toutes les 5 min

## 1.4 (10/12/2026)
- Plusieurs sources par équipement, chacune ajoutée (+) ou soustraite (−) : évite de passer par des virtuels (ex. Maison − PAC)
- Chaque source est suivie séparément (remise à zéro, intégration, historique)
- Migration automatique des équipements existants (une source « + »)

## 1.3 (08/12/2026)
- Valeurs affichées avec 2 décimales (ex : 0,82 kWh)

## 1.2 (08/12/2026)
- Correction du recalcul depuis l'historique (mode index) : on prend la première valeur valide après le début de chaque période au lieu du minimum (une valeur parasite à 0 bloquait tout)
- Logs détaillés de la reconstitution (index de début de chaque période, hier, commande non historisée)

## 1.1 (08/12/2026)
- Mode puissance calculé comme l'intégration Riemann de Home Assistant : trapèzes / gauche / droite, calcul à chaque nouvelle valeur, cron en max_sub_interval, valeurs indisponibles non comptées

## 1.0 (08/12/2026)
- Première version : Aujourd'hui, Hier, Semaine, Mois et Année depuis un index (kWh/Wh) ou une puissance (W)
- Cron réglable par équipement (5 min par défaut)
- Initialisation depuis l'historique, gestion des remises à zéro du compteur
