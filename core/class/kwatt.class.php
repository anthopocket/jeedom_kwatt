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
 * Mode index : on mémorise l'index au début de chaque période (snapshot).
 *   Conso de la période = index actuel - index de début de période
 *   (même principe que le « utility_meter » de Home Assistant).
 *
 * Mode puissance : même principe que l'intégration « Riemann sum integral »
 *   de Home Assistant :
 *   - à chaque nouvelle valeur de puissance (listener), on ajoute l'aire entre
 *     la valeur précédente et la nouvelle : méthode trapèzes (défaut),
 *     gauche ou droite ;
 *   - si la puissance ne change pas, le cron joue le rôle du « max_sub_interval » :
 *     il intègre la dernière valeur maintenue jusqu'à maintenant ;
 *   - une valeur non numérique (équipement indisponible) n'est pas intégrée.
 *   Cela donne un index virtuel en Wh, découpé ensuite par période.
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
		'last_raw', 'offset', 'pw_index',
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

	/*     * ***********************Listener (mode puissance)*************************** */

	/* Appelé par Jeedom à chaque nouvelle valeur de la commande puissance */
	public static function pullPower($_option) {
		$id = isset($_option['eqLogic_id']) ? $_option['eqLogic_id'] : 0;
		$value = isset($_option['value']) ? $_option['value'] : null;
		$ts = (isset($_option['datetime']) && strtotime($_option['datetime'])) ? strtotime($_option['datetime']) : time();
		$fp = self::lock($id);
		try {
			$eqLogic = self::byId($id);
			if (is_object($eqLogic) && $eqLogic->getIsEnable() && $eqLogic->isPowerMode()) {
				$eqLogic->integrateSample($value, $ts);
			}
		} catch (Exception $e) {
			log::add(__CLASS__, 'error', 'pullPower : ' . $e->getMessage());
		}
		self::unlock($fp);
	}

	private function getListener() {
		return listener::byClassAndFunction(__CLASS__, 'pullPower', array('eqLogic_id' => intval($this->getId())));
	}

	private function setListener() {
		$listener = $this->getListener();
		$src = $this->getSourceCmd();
		if (!$this->isPowerMode() || !$this->getIsEnable() || $src === null) {
			if (is_object($listener)) {
				$listener->remove();
			}
			return;
		}
		if (!is_object($listener)) {
			$listener = new listener();
			$listener->setClass(__CLASS__);
			$listener->setFunction('pullPower');
			$listener->setOption(array('eqLogic_id' => intval($this->getId())));
		}
		$listener->emptyEvent();
		$listener->addEvent($src->getId());
		$listener->save();
	}

	/* Verrou : le listener et le cron ne doivent pas écrire en même temps */
	private static function lock($_id) {
		$fp = @fopen(jeedom::getTmpFolder(__CLASS__) . '/lock_' . intval($_id), 'c');
		if ($fp) {
			flock($fp, LOCK_EX);
		}
		return $fp;
	}

	private static function unlock($_fp) {
		if ($_fp) {
			flock($_fp, LOCK_UN);
			fclose($_fp);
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

	/*     * ***********************Intégration (mode puissance)*************************** */

	/* Aire (Wh) entre deux points, comme l'intégration Riemann de Home Assistant */
	private function area($_prev, $_new, $_dt) {
		switch ($this->getConfiguration('method', 'trapezoidal')) {
			case 'left':
				$p = $_prev;
				break;
			case 'right':
				$p = $_new;
				break;
			default:
				$p = ($_prev + $_new) / 2;
		}
		return $p * $_dt / 3600;
	}

	/* État de l'intégration en cache (écrit souvent), sauvegardé en config par le cron */
	private function loadPowerState() {
		$st = $this->getCache('pw_state', '');
		if (!is_array($st)) {
			$st = array(
				'index' => floatval($this->getConfiguration('pw_index', 0)),
				'val'   => null,
				'ts'    => 0,
			);
		}
		return $st;
	}

	private function savePowerState($_st) {
		$this->setCache('pw_state', $_st);
	}

	/* Nouvelle valeur de puissance reçue */
	public function integrateSample($_value, $_ts) {
		$st = $this->loadPowerState();
		if (!is_numeric($_value)) {
			// Indisponible : on n'intègre pas cet intervalle (comme HA)
			$st['val'] = null;
			$st['ts'] = $_ts;
			$this->savePowerState($st);
			return;
		}
		$v = $this->fixPower(floatval($_value));
		if ($st['val'] !== null && $st['ts'] > 0) {
			$dt = $_ts - $st['ts'];
			if ($dt > 0 && $dt <= self::MAX_GAP_POWER) {
				$st['index'] += $this->area($st['val'], $v, $dt);
			} elseif ($dt > self::MAX_GAP_POWER) {
				log::add(__CLASS__, 'warning', $this->getHumanName() . ' : ' . __('trou de', __FILE__) . ' ' . round($dt / 3600, 1) . ' h ' . __('non intégré', __FILE__));
			}
		}
		if ($_ts >= $st['ts']) {
			$st['val'] = $v;
			$st['ts'] = $_ts;
		}
		$this->savePowerState($st);
	}

	/* Passage du cron : la dernière valeur est maintenue jusqu'à maintenant (max_sub_interval) */
	private function integrateHeld($_src) {
		$now = time();
		$st = $this->loadPowerState();
		if ($st['val'] === null || $st['ts'] <= 0) {
			// Pas encore de valeur connue : on part de la valeur actuelle
			$raw = $_src->execCmd();
			if (is_numeric($raw)) {
				$st['val'] = $this->fixPower(floatval($raw));
				$st['ts'] = $now;
			}
		} elseif ($now > $st['ts']) {
			$dt = $now - $st['ts'];
			if ($dt <= self::MAX_GAP_POWER) {
				$st['index'] += $this->area($st['val'], $st['val'], $dt);
			} else {
				log::add(__CLASS__, 'warning', $this->getHumanName() . ' : ' . __('trou de', __FILE__) . ' ' . round($dt / 3600, 1) . ' h ' . __('non intégré', __FILE__));
			}
			$st['ts'] = $now;
		}
		$this->savePowerState($st);
		$this->setConfiguration('pw_index', $st['index']); // sauvegarde si le cache est vidé
		return $st['index'];
	}

	/*     * ***********************Calcul des périodes*************************** */

	public function compute() {
		$fp = self::lock($this->getId());
		try {
			$eqLogic = self::byId($this->getId()); // version fraîche depuis la base
			if (is_object($eqLogic)) {
				$eqLogic->doCompute();
			}
		} catch (Exception $e) {
			log::add(__CLASS__, 'error', $this->getHumanName() . ' : ' . $e->getMessage());
		}
		self::unlock($fp);
	}

	private function doCompute() {
		$src = $this->getSourceCmd();
		if ($src === null) {
			log::add(__CLASS__, 'warning', $this->getHumanName() . ' : ' . __('commande source introuvable', __FILE__));
			return;
		}

		$idx = $this->isPowerMode() ? $this->integrateHeld($src) : $this->readIndex($src);
		if ($idx === null) {
			return;
		}

		$coef = $this->getCoef();
		if (self::isEmpty($this->getConfiguration('cur_jour', ''))) {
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
					$hier = round(max(0, $idx - floatval($snap)) * $coef, 2);
					$this->checkAndUpdateCmd('hier', $hier);
					log::add(__CLASS__, 'info', $this->getHumanName() . ' : ' . __('nouveau jour, hier =', __FILE__) . ' ' . $hier);
				}
				$snap = $idx;
			}
			$snap = floatval($snap);
			$this->setConfiguration('snap_' . $p, $snap);
			$this->setConfiguration('cur_' . $p, $def['key']);
			$this->checkAndUpdateCmd($p, round(max(0, $idx - $snap) * $coef, 2));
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

	/* Puissance moyenne pondérée par le temps, depuis l'historique (initialisation) */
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

	/*
	 * Index d'un compteur à un instant donné, lu dans l'historique :
	 * première valeur valide (> 0 et <= index actuel) à partir de cet instant.
	 * On ne prend pas le minimum : une seule valeur parasite à 0 le fausserait.
	 */
	private function historyIndexAt($_src, $_fromTs, $_maxRaw) {
		if (!$_src->getIsHistorized()) {
			return null;
		}
		$now = time();
		foreach (array($_fromTs + 86400, $now) as $toTs) {
			$toTs = min($toTs, $now);
			try {
				$rows = history::all($_src->getId(), date('Y-m-d H:i:s', $_fromTs), date('Y-m-d H:i:s', $toTs));
			} catch (Exception $e) {
				log::add(__CLASS__, 'warning', $this->getHumanName() . ' : ' . __('lecture historique impossible', __FILE__) . ' : ' . $e->getMessage());
				return null;
			}
			if (!is_array($rows) || count($rows) == 0) {
				continue;
			}
			usort($rows, function ($a, $b) {
				return strcmp($a->getDatetime(), $b->getDatetime());
			});
			foreach ($rows as $row) {
				$v = $row->getValue();
				if (is_numeric($v) && floatval($v) > 0 && floatval($v) <= $_maxRaw) {
					return floatval($v);
				}
			}
		}
		return null;
	}

	/* Index au début de la période, reconstitué depuis l'historique */
	private function initSnap($_src, $_start, $_idx) {
		$startTs = strtotime($_start);
		if ($this->isPowerMode()) {
			$avg = $this->getAvgPower($_src, $startTs, time());
			if ($avg === null) {
				log::add(__CLASS__, 'info', $this->getHumanName() . ' : ' . __('pas d\'historique de puissance depuis', __FILE__) . ' ' . $_start . ', ' . __('départ à maintenant', __FILE__));
				return $_idx;
			}
			$snap = $_idx - $this->fixPower($avg) * (time() - $startTs) / 3600;
			log::add(__CLASS__, 'debug', $this->getHumanName() . ' : ' . __('puissance moyenne depuis', __FILE__) . ' ' . $_start . ' = ' . round($avg, 1) . ' W');
			return $snap;
		}
		$offset = floatval($this->getConfiguration('offset', 0));
		$v = $this->historyIndexAt($_src, $startTs, $_idx - $offset);
		if ($v === null) {
			log::add(__CLASS__, 'info', $this->getHumanName() . ' : ' . __('pas d\'historique depuis', __FILE__) . ' ' . $_start . ', ' . __('départ à maintenant', __FILE__));
			return $_idx;
		}
		log::add(__CLASS__, 'debug', $this->getHumanName() . ' : ' . __('index au', __FILE__) . ' ' . $_start . ' = ' . $v);
		return min($v + $offset, $_idx);
	}

	/* Valeur d'Hier dès la création (depuis l'historique) */
	private function initHier($_src, $_coef) {
		if (!$_src->getIsHistorized()) {
			log::add(__CLASS__, 'warning', $this->getHumanName() . ' : ' . __('la commande source n\'est pas historisée : impossible de reconstituer les valeurs passées', __FILE__));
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
			$raw = $_src->execCmd();
			if (is_numeric($raw)) {
				$a = $this->historyIndexAt($_src, $startTs, floatval($raw));
				$b = $this->historyIndexAt($_src, $endTs, floatval($raw));
				if ($a !== null && $b !== null && $b >= $a) {
					$hier = $b - $a;
				}
			}
		}
		if ($hier !== null) {
			$this->checkAndUpdateCmd('hier', round($hier * $_coef, 2));
			log::add(__CLASS__, 'debug', $this->getHumanName() . ' : ' . __('hier reconstitué', __FILE__) . ' = ' . round($hier * $_coef, 2));
		}
	}

	public function resetState($_save = true) {
		foreach (self::STATE_KEYS as $key) {
			$this->setConfiguration($key, '');
		}
		if ($this->getId() != '') {
			$this->setCache('pw_state', '');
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

		$this->setListener();
		if ($this->getIsEnable() && $this->getSourceCmd() !== null) {
			$this->compute();
		}
	}

	public function preRemove() {
		$listener = $this->getListener();
		if (is_object($listener)) {
			$listener->remove();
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
