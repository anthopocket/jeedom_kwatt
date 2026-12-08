# Changelog kWatt

## 1.1 (08/12/2026)
- Mode puissance calculé comme l'intégration Riemann de Home Assistant : trapèzes / gauche / droite, calcul à chaque nouvelle valeur, cron en max_sub_interval, valeurs indisponibles non comptées

## 1.0 (08/12/2026)
- Première version : Aujourd'hui, Hier, Semaine, Mois et Année depuis un index (kWh/Wh) ou une puissance (W)
- Cron réglable par équipement (5 min par défaut)
- Initialisation depuis l'historique, gestion des remises à zéro du compteur
