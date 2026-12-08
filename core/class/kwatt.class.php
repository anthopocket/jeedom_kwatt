<?php

/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Jeedom is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 */

require_once __DIR__ . '/../../../../core/php/core.inc.php';

/**
 * kWatt : consommation Aujourd'hui / Hier / Semaine / Mois / Année
 * à partir d'un index (kWh ou Wh) ou d'une puissance instantanée (W).
 *
 * Principe : on mémorise l'index au début de chaque période (snapshot).
 * Conso de la période = index actuel - index de début de période.
 * En mode puissance, le plugin fabrique son propre index (Wh) en intégrant
 * la puissance moyenne temporelle entre deux passages du cron.
 */
class kwatt extends eqLogic {

	const CONSO = array(
		'jour'    => "Aujourd'hui",
		'hier'    => 'Hier',
		'semaine' => 'Semaine',
		'mois'    => 'Mois',
		'annee'   => 'Année',
	);


	/* Clés internes (état du calcul), stockées dans la configuration */
	const STATE_KEYS = array(
		'snap_jour', 'snap_semaine', 'snap_mois', 'snap_annee',
		'cur_jour', 'cur_semaine', 'cur_mois', 'cur_annee',
		'last_raw', 'offset', 'pw_last_ts', 'pw_index',
	);

	const DEFAULT_CRON = '*/5 * * * *';
	const MAX_GAP_POWER = 21600; // 6 h : au-delà, on n'intègre pas le trou

	/*     * ***********************Cron*************************** */

	public static function cron() {
		foreach (self::byType(__CLASS__, true) as $eqLogic) {
			$autorefresh = trim($eqLogic->getConfiguration('autorefresh', self::DEFAULT_CRON));
			if ($autorefresh == '') {
				$autorefresh = self::DEFAULT_CRON;
			}
			try {
				$c = new Cron\CronExpression(checkAndFixCron($autorefresh), new Cron\FieldFactory);
				if ($c->isDue()) {
					$eqLogic->compute();
				}
			} catch (Exception $e) {
				log::add(__CLASS__, 'error', $eqLogic->getHumanName() . ' : ' . __('Erreur cron', __FILE__) . ' (' . $autorefresh . ') : ' . $e->getMessage());
			}
		}
	}

	/*     * ***********************Périodes*************************** */

	private static function periodDefs() {
		return array(
			'jour'    => array('key' => date('Y-m-d'), 'start' => date('Y-m-d 00:00:00')),
			'semaine' => array('key' => date('o-W'),   'start' => date('Y-m-d 00:00:00', strtotime('monday this week'))),
			'mois'    => array('key' => date('Y-m'),   'start' => date('Y-m-01 00:00:00')),
			'annee'   => array('key' => date('Y'),     'start' => date('Y-01-01 00:00:00')),
		);
	}

	private static function isEmpty($_value) {
		return ($_value === '' || $_value === null);
	}

	/*     * ***********************Source*************************** */

	public function getSourceCmd() {
		$id = str_replace('#', '', trim($this->getConfiguration('source_cmd', '')));
		if (!is_numeric($id)) {
			return null;
		}
		$cmd = cmd::byId($id);
		if (!is_object($cmd) || $cmd->getType() != 'info') {
			return null;
		}
		return $cmd;
	}

	public function isPowerMode() {
		return ($this->getConfiguration('source_type', 'index_kwh') == 'power_w');
	}

	/* Coefficient pour passer de l'index interne à l'unité affichée (kWh) */
	private function getCoef() {
		return ($this->getConfiguration('source_type', 'index_kwh') == 'index_kwh') ? 1 : 0.001;
	}


	/* Traitement des puissances négatives (injection, pince montée à l'envers) */
	private function fixPower($_p) {
		switch ($this->getConfiguration('negative', 'ignore')) {
			case 'invert':
				return max(0, -$_p);
			case 'keep':
				return $_p;
			default:
				return max(0, $_p);
		}
	}

	/*     * ***********************Calcul*************************** */

	public function compute() {
		$src = $this->getSourceCmd();
		if ($src === null) {
			log::add(__CLASS__, 'warning', $this->getHumanName() . ' : ' . __('commande source introuvable', __FILE__));
			return;
		}

		$idx = $this->isPowerMode() ? $this->integratePower($src) : $this->readIndex($src);
		if ($idx === null) {
			return;
		}

		$coef = $this->getCoef();
		$first = self::isEmpty($this->getConfiguration('cur_jour', ''));

		if ($first) {
			$this->initHier($src, $coef);
		}

		foreach (self::periodDefs() as $p => $def) {
			$snap = $this->getConfiguration('snap_' . $p, '');
			if (self::isEmpty($snap)) {
				// Première fois : début de période reconstitué depuis l'historique
				$snap = $this->initSnap($src, $def['start'], $idx);
			} elseif ($this->getConfiguration('cur_' . $p) != $def['key']) {
				// Changement de période
				if ($p == 'jour') {
					$hier = round(max(0, $idx - floatval($snap)) * $coef, 3);
					$this->checkAndUpdateCmd('hier', $hier);
					log::add(__CLASS__, 'info', $this->getHumanName() . ' : ' . __('nouveau jour, hier =', __FILE__) . ' ' . $hier);
				}
				$snap = $idx;
			}
			$snap = floatval($snap);
			$this->setConfiguration('snap_' . $p, $snap);
			$this->setConfiguration('cur_' . $p, $def['key']);

			$value = round(max(0, $idx - $snap) * $coef, 3);
			$this->checkAndUpdateCmd($p, $value);
		}
		$this->save(true); // true = sans relancer preSave/postSave
		log::add(__CLASS__, 'debug', $this->getHumanName() . ' : index interne = ' . $idx);
	}

	/* Mode index : lecture + gestion remise à zéro / changement de compteur */
	private function readIndex($_src) {
		$raw = $_src->execCmd();
		if (!is_numeric($raw)) {
			return null;
		}
		$raw = floatval($raw);
		if ($raw == 0) {
			log::add(__CLASS__, 'debug', $this->getHumanName() . ' : ' . __('index à 0 ignoré', __FILE__));
			return null;
		}
		$last = $this->getConfiguration('last_raw', '');
		$offset = floatval($this->getConfiguration('offset', 0));
		if (!self::isEmpty($last) && $raw < floatval($last)) {
			if ($raw <= floatval($last) * 0.5) {
				// Vraie remise à zéro : on cumule l'ancien index
				$offset += floatval($last);
				$this->setConfiguration('offset', $offset);
				log::add(__CLASS__, 'info', $this->getHumanName() . ' : ' . __('remise à zéro du compteur détectée', __FILE__) . ' (' . $last . ' -> ' . $raw . ')');
			} else {
				// Petite baisse = valeur parasite, on garde la précédente
				log::add(__CLASS__, 'debug', $this->getHumanName() . ' : ' . __('baisse d\'index ignorée', __FILE__) . ' (' . $last . ' -> ' . $raw . ')');
				$raw = floatval($last);
			}
		}
		$this->setConfiguration('last_raw', $raw);
		return $raw + $offset;
	}

	/* Mode puissance : index virtuel (Wh) = intégrale de la puissance */
	private function integratePower($_src) {
		$now = time();
		$lastTs = intval($this->getConfiguration('pw_last_ts', 0));
		$energy = floatval($this->getConfiguration('pw_index', 0));

		if ($lastTs > 0 && $now > $lastTs) {
			$dt = $now - $lastTs;
			if ($dt <= self::MAX_GAP_POWER) {
				$p = $this->getAvgPower($_src, $lastTs, $now);
				if ($p === null) {
					$p = $_src->execCmd(); // repli : valeur instantanée
				}
				if (is_numeric($p)) {
					$energy += $this->fixPower(floatval($p)) * $dt / 3600;
				}
			} else {
				log::add(__CLASS__, 'warning', $this->getHumanName() . ' : ' . __('trou de', __FILE__) . ' ' . round($dt / 3600, 1) . ' h ' . __('non intégré', __FILE__));
			}
		}
		$this->setConfiguration('pw_last_ts', $now);
		$this->setConfiguration('pw_index', $energy);
		return $energy;
	}

	/* Puissance moyenne pondérée par le temps, depuis l'historique */
	private function getAvgPower($_src, $_fromTs, $_toTs) {
		if (!$_src->getIsHistorized()) {
			return null;
		}
		$from = date('Y-m-d H:i:s', $_fromTs);
		$to = date('Y-m-d H:i:s', $_toTs);
		try {
			if (method_exists('history', 'getTemporalAvg')) {
				$avg = history::getTemporalAvg($_src->getId(), $from, $to);
			} else {
				$stat = history::getStatistique($_src->getId(), $from, $to);
				$avg = isset($stat['avg']) ? $stat['avg'] : null;
			}
		} catch (Exception $e) {
			return null;
		}
		return is_numeric($avg) ? floatval($avg) : null;
	}

	/* Index au début de la période, reconstitué depuis l'historique */
	private function initSnap($_src, $_start, $_idx) {
		$startTs = strtotime($_start);
		if ($this->isPowerMode()) {
			$avg = $this->getAvgPower($_src, $startTs, time());
			if ($avg === null) {
				return $_idx;
			}
			return $_idx - $this->fixPower($avg) * (time() - $startTs) / 3600;
		}
		if (!$_src->getIsHistorized()) {
			return $_idx;
		}
		try {
			$stat = history::getStatistique($_src->getId(), $_start, date('Y-m-d H:i:s'));
		} catch (Exception $e) {
			return $_idx;
		}
		if (!isset($stat['min']) || !is_numeric($stat['min']) || floatval($stat['min']) <= 0) {
			return $_idx;
		}
		$snap = floatval($stat['min']) + floatval($this->getConfiguration('offset', 0));
		return min($snap, $_idx);
	}

	/* Valeur d'Hier dès la création (depuis l'historique) */
	private function initHier($_src, $_coef) {
		if (!$_src->getIsHistorized()) {
			return;
		}
		$startTs = strtotime(date('Y-m-d 00:00:00', strtotime('-1 day')));
		$endTs = strtotime(date('Y-m-d 00:00:00'));
		$hier = null;
		if ($this->isPowerMode()) {
			$avg = $this->getAvgPower($_src, $startTs, $endTs);
			if ($avg !== null) {
				$hier = $this->fixPower($avg) * 24;
			}
		} else {
			try {
				$stat = history::getStatistique($_src->getId(), date('Y-m-d H:i:s', $startTs), date('Y-m-d H:i:s', $endTs));
				if (isset($stat['min'], $stat['max']) && is_numeric($stat['min']) && is_numeric($stat['max'])) {
					$hier = max(0, floatval($stat['max']) - floatval($stat['min']));
				}
			} catch (Exception $e) {
			}
		}
		if ($hier !== null) {
			$hier = round($hier * $_coef, 3);
			$this->checkAndUpdateCmd('hier', $hier);
		}
	}

	public function resetState($_save = true) {
		foreach (self::STATE_KEYS as $key) {
			$this->setConfiguration($key, '');
		}
		if ($_save) {
			$this->save(true);
		}
		log::add(__CLASS__, 'info', $this->getHumanName() . ' : ' . __('recalcul depuis l\'historique', __FILE__));
	}

	/*     * *********************Méthodes d'instance************************* */

	public function preSave() {
		if ($this->getConfiguration('autorefresh', '') == '') {
			$this->setConfiguration('autorefresh', self::DEFAULT_CRON);
		}
		if ($this->getConfiguration('unite', '') == '') {
			$this->setConfiguration('unite', 'kWh');
		}
		// Source ou type changé : on repart de zéro (réinitialisé depuis l'historique)
		if ($this->getId() != '') {
			$old = self::byId($this->getId());
			if (is_object($old) && (
				$old->getConfiguration('source_cmd') != $this->getConfiguration('source_cmd') ||
				$old->getConfiguration('source_type') != $this->getConfiguration('source_type')
			)) {
				$this->resetState(false);
			}
		}
	}

	public function postSave() {
		$order = 0;
		$unit = $this->getConfiguration('unite', 'kWh');
		foreach (self::CONSO as $lid => $name) {
			$this->createInfo($lid, $name, $unit, $order++, in_array($lid, array('jour', 'hier')));
		}


		$this->createAction('refresh', __('Rafraîchir', __FILE__), $order++);
		$this->createAction('recalc', __('Recalculer depuis l\'historique', __FILE__), $order++);

		if ($this->getIsEnable() && $this->getSourceCmd() !== null) {
			$this->compute();
		}
	}

	private function createInfo($_lid, $_name, $_unit, $_order, $_historize) {
		$cmd = $this->getCmd(null, $_lid);
		if (!is_object($cmd)) {
			$cmd = new kwattCmd();
			$cmd->setLogicalId($_lid);
			$cmd->setName($_name);
			$cmd->setEqLogic_id($this->getId());
			$cmd->setType('info');
			$cmd->setSubType('numeric');
			$cmd->setUnite($_unit);
			$cmd->setOrder($_order);
			$cmd->setIsVisible(1);
			$cmd->setIsHistorized($_historize ? 1 : 0);
			$cmd->setTemplate('dashboard', 'tile');
			$cmd->setTemplate('mobile', 'tile');
			$cmd->save();
		} elseif ($cmd->getUnite() != $_unit) {
			$cmd->setUnite($_unit);
			$cmd->save();
		}
	}

	private function createAction($_lid, $_name, $_order) {
		$cmd = $this->getCmd(null, $_lid);
		if (!is_object($cmd)) {
			$cmd = new kwattCmd();
			$cmd->setLogicalId($_lid);
			$cmd->setName($_name);
			$cmd->setEqLogic_id($this->getId());
			$cmd->setType('action');
			$cmd->setSubType('other');
			$cmd->setOrder($_order);
			$cmd->setIsVisible($_lid == 'refresh' ? 1 : 0);
			$cmd->save();
		}
	}
}

class kwattCmd extends cmd {

	public function dontRemoveCmd() {
		return true;
	}

	public function execute($_options = array()) {
		$eqLogic = $this->getEqLogic();
		if (!is_object($eqLogic)) {
			return;
		}
		switch ($this->getLogicalId()) {
			case 'refresh':
				$eqLogic->compute();
				break;
			case 'recalc':
				$eqLogic->resetState(true);
				$eqLogic->compute();
				break;
		}
	}
}
