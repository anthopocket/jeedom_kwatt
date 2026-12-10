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
 * à partir d'un ou plusieurs index (kWh ou Wh) ou puissances instantanées (W),
 * chacun ajouté (+) ou soustrait (-).
 *
 * Chaque source est suivie séparément (index propre, remise à zéro, intégration),
 * puis on fait la somme signée : c'est l'index total.
 *
 * Mode index : on mémorise l'index total au début de chaque période (snapshot).
 *   Conso de la période = index total actuel - index total de début de période
 *   (même principe que le « utility_meter » de Home Assistant).
 *
 * Mode puissance : même principe que l'intégration « Riemann sum integral »
 *   de Home Assistant, pour chaque source :
 *   - à chaque nouvelle valeur (listener), on ajoute l'aire entre la valeur
 *     précédente et la nouvelle : méthode trapèzes (défaut), gauche ou droite ;
 *   - si la puissance ne change pas, le cron joue le rôle du « max_sub_interval » ;
 *   - une valeur non numérique (équipement indisponible) n'est pas intégrée.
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
		'src_state', 'pw_index', 'active_src', 'missing_src',
		// anciennes clés (versions <= 1.3)
		'last_raw', 'offset',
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

	/* Appelé par Jeedom à chaque nouvelle valeur d'une des commandes puissance */
	public static function pullPower($_option) {
		$id = isset($_option['eqLogic_id']) ? $_option['eqLogic_id'] : 0;
		$value = isset($_option['value']) ? $_option['value'] : null;
		$ts = (isset($_option['datetime']) && strtotime($_option['datetime'])) ? strtotime($_option['datetime']) : time();
		$fp = self::lock($id);
		try {
			$eqLogic = self::byId($id);
			if (is_object($eqLogic) && $eqLogic->getIsEnable() && $eqLogic->isPowerMode()) {
				$sources = $eqLogic->getSources();
				$cmdId = isset($_option['event_id']) ? intval(str_replace('#', '', $_option['event_id'])) : 0;
				if ($cmdId == 0 && count($sources) == 1) {
					$cmdId = $sources[0]['id'];
				}
				foreach ($sources as $src) {
					if ($src['id'] == $cmdId) {
						$eqLogic->integrateSample($cmdId, $value, $ts);
						break;
					}
				}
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
		$sources = $this->getSources();
		if (!$this->isPowerMode() || !$this->getIsEnable() || count($sources) == 0) {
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
		foreach ($sources as $src) {
			$listener->addEvent($src['id']);
		}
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

	/*     * ***********************Sources*************************** */

	/* Liste brute des sources : [['cmd' => '#12#', 'sign' => '+'], ...] */
	private function getRawSources() {
		$list = $this->getConfiguration('sources', '');
		if (!is_array($list)) {
			$list = array();
		}
		$list = array_values($list);
		// Compatibilité versions <= 1.3 : une seule commande source
		if (count($list) == 0 && trim($this->getConfiguration('source_cmd', '')) != '') {
			$list[] = array('cmd' => $this->getConfiguration('source_cmd'), 'sign' => '+');
		}
		return $list;
	}

	/* Sources valides : [['id' => 12, 'cmd' => cmd, 'sign' => 1 | -1], ...] */
	public function getSources() {
		$return = array();
		foreach ($this->getRawSources() as $row) {
			if (!is_array($row) || !isset($row['cmd']) || trim($row['cmd']) == '') {
				continue;
			}
			$cmd = null;
			$str = trim($row['cmd']);
			$id = str_replace('#', '', $str);
			if (is_numeric($id)) {
				$cmd = cmd::byId($id);
			} else {
				try {
					$cmd = cmd::byString($str);
				} catch (Exception $e) {
					$cmd = null;
				}
			}
			if (!is_object($cmd) || $cmd->getType() != 'info') {
				log::add(__CLASS__, 'warning', $this->getHumanName() . ' : ' . __('source introuvable', __FILE__) . ' ' . $str);
				continue;
			}
			$return[] = array(
				'id'   => intval($cmd->getId()),
				'cmd'  => $cmd,
				'sign' => (isset($row['sign']) && $row['sign'] == '-') ? -1 : 1,
			);
		}
		return $return;
	}

	/* Signature des sources, pour détecter un changement de configuration */
	private function sourcesSignature() {
		$sig = array();
		foreach ($this->getRawSources() as $row) {
			if (is_array($row) && isset($row['cmd']) && trim($row['cmd']) != '') {
				$sig[] = ((isset($row['sign']) && $row['sign'] == '-') ? '-' : '+') . trim($row['cmd']);
			}
		}
		return implode('|', $sig);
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

	/* État de l'intégration d'une source, en cache (écrit souvent), sauvegardé en config par le cron */
	private function loadPowerState($_cmdId) {
		$all = $this->getCache('pw_state', '');
		if (is_array($all) && isset($all[$_cmdId]) && is_array($all[$_cmdId])) {
			return $all[$_cmdId];
		}
		$saved = $this->getConfiguration('pw_index', '');
		$index = (is_array($saved) && isset($saved[$_cmdId])) ? floatval($saved[$_cmdId]) : 0;
		return array('index' => $index, 'val' => null, 'ts' => 0);
	}

	private function savePowerState($_cmdId, $_st) {
		$all = $this->getCache('pw_state', '');
		if (!is_array($all)) {
			$all = array();
		}
		$all[$_cmdId] = $_st;
		$this->setCache('pw_state', $all);
	}

	/* Nouvelle valeur de puissance reçue pour une source */
	public function integrateSample($_cmdId, $_value, $_ts) {
		$st = $this->loadPowerState($_cmdId);
		if (!is_numeric($_value)) {
			// Indisponible : on n'intègre pas cet intervalle (comme HA)
			$st['val'] = null;
			$st['ts'] = $_ts;
			$this->savePowerState($_cmdId, $st);
			return;
		}
		$v = $this->fixPower(floatval($_value));
		if ($st['val'] !== null && $st['ts'] > 0) {
			$dt = $_ts - $st['ts'];
			if ($dt > 0 && $dt <= self::MAX_GAP_POWER) {
				$st['index'] += $this->area($st['val'], $v, $dt);
			} elseif ($dt > self::MAX_GAP_POWER) {
				log::add(__CLASS__, 'warning', $this->getHumanName() . ' : ' . __('trou de', __FILE__) . ' ' . round($dt / 3600, 1) . ' h ' . __('non intégré', __FILE__) . ' (#' . $_cmdId . '#)');
			}
		}
		if ($_ts >= $st['ts']) {
			$st['val'] = $v;
			$st['ts'] = $_ts;
		}
		$this->savePowerState($_cmdId, $st);
	}

	/* Passage du cron : la dernière valeur est maintenue jusqu'à maintenant (max_sub_interval) */
	private function integrateHeld($_src) {
		$now = time();
		$id = $_src['id'];
		$st = $this->loadPowerState($id);
		if ($st['val'] === null || $st['ts'] <= 0) {
			// Pas encore de valeur connue : on part de la valeur actuelle
			$raw = $_src['cmd']->execCmd();
			if (is_numeric($raw)) {
				$st['val'] = $this->fixPower(floatval($raw));
				$st['ts'] = $now;
			}
		} elseif ($now > $st['ts']) {
			$dt = $now - $st['ts'];
			if ($dt <= self::MAX_GAP_POWER) {
				$st['index'] += $this->area($st['val'], $st['val'], $dt);
			} else {
				log::add(__CLASS__, 'warning', $this->getHumanName() . ' : ' . __('trou de', __FILE__) . ' ' . round($dt / 3600, 1) . ' h ' . __('non intégré', __FILE__) . ' (#' . $id . '#)');
			}
			$st['ts'] = $now;
		}
		$this->savePowerState($id, $st);
		// Sauvegarde en configuration si le cache est vidé
		$saved = $this->getConfiguration('pw_index', '');
		if (!is_array($saved)) {
			$saved = array();
		}
		$saved[$id] = $st['index'];
		$this->setConfiguration('pw_index', $saved);
		return $st['index'];
	}

	/*     * ***********************Mode index*************************** */

	private function getSrcState($_cmdId) {
		$all = $this->getConfiguration('src_state', '');
		if (is_array($all) && isset($all[$_cmdId]) && is_array($all[$_cmdId])) {
			return $all[$_cmdId];
		}
		return array('last_raw' => '', 'offset' => 0);
	}

	private function setSrcState($_cmdId, $_st) {
		$all = $this->getConfiguration('src_state', '');
		if (!is_array($all)) {
			$all = array();
		}
		$all[$_cmdId] = $_st;
		$this->setConfiguration('src_state', $all);
	}

	/* Lecture d'un index + gestion remise à zéro / changement de compteur.
	   Valeur invalide : on reprend la dernière valeur connue. */
	private function readIndex($_src) {
		$id = $_src['id'];
		$st = $this->getSrcState($id);
		$last = $st['last_raw'];
		$offset = floatval($st['offset']);
		$raw = $_src['cmd']->execCmd();

		if (!is_numeric($raw) || floatval($raw) == 0) {
			log::add(__CLASS__, 'debug', $this->getHumanName() . ' : ' . __('valeur invalide ignorée', __FILE__) . ' (#' . $id . '# = ' . $raw . ')');
			return self::isEmpty($last) ? null : floatval($last) + $offset;
		}
		$raw = floatval($raw);
		if (!self::isEmpty($last) && $raw < floatval($last)) {
			if ($raw <= floatval($last) * 0.5) {
				// Vraie remise à zéro : on cumule l'ancien index
				$offset += floatval($last);
				log::add(__CLASS__, 'info', $this->getHumanName() . ' : ' . __('remise à zéro du compteur détectée', __FILE__) . ' (#' . $id . '# : ' . $last . ' -> ' . $raw . ')');
			} else {
				// Petite baisse = valeur parasite, on garde la précédente
				log::add(__CLASS__, 'debug', $this->getHumanName() . ' : ' . __('baisse d\'index ignorée', __FILE__) . ' (#' . $id . '# : ' . $last . ' -> ' . $raw . ')');
				$raw = floatval($last);
			}
		}
		$this->setSrcState($id, array('last_raw' => $raw, 'offset' => $offset));
		return $raw + $offset;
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

	/* Avertit une seule fois quand une source n'a pas de valeur, puis quand elle revient */
	private function logMissing($_missing) {
		$before = $this->getConfiguration('missing_src', '');
		if (!is_array($before)) {
			$before = array();
		}
		foreach ($_missing as $id) {
			if (!in_array($id, $before)) {
				log::add(__CLASS__, 'warning', $this->getHumanName() . ' : #' . $id . '# ' . __('n\'a pas de valeur : source mise de côté, les autres sources restent comptées', __FILE__));
			} else {
				log::add(__CLASS__, 'debug', $this->getHumanName() . ' : #' . $id . '# ' . __('toujours sans valeur', __FILE__));
			}
		}
		foreach ($before as $id) {
			if (!in_array($id, $_missing)) {
				log::add(__CLASS__, 'info', $this->getHumanName() . ' : #' . $id . '# ' . __('a de nouveau une valeur', __FILE__));
			}
		}
		$this->setConfiguration('missing_src', array_values($_missing));
	}

	private function doCompute() {
		$sources = $this->getSources();
		if (count($sources) == 0) {
			log::add(__CLASS__, 'warning', $this->getHumanName() . ' : ' . __('aucune source valide', __FILE__));
			return;
		}

		// Index de chaque source. Une source sans valeur est mise de côté :
		// les autres continuent d'être comptées.
		$avail = array();
		$values = array();
		$missing = array();
		foreach ($sources as $src) {
			$v = $this->isPowerMode() ? $this->integrateHeld($src) : $this->readIndex($src);
			if ($v === null) {
				$missing[] = $src['id'];
				continue;
			}
			$avail[] = $src;
			$values[] = $v;
		}
		$this->logMissing($missing);
		if (count($avail) == 0) {
			log::add(__CLASS__, 'debug', $this->getHumanName() . ' : ' . __('aucune source n\'a de valeur, calcul en attente', __FILE__));
			$this->save(true);
			return;
		}

		// Une source qui arrive après coup est comptée à partir de maintenant :
		// on décale les débuts de période de sa valeur actuelle (pas de saut).
		$initialized = !self::isEmpty($this->getConfiguration('cur_jour', ''));
		$active = $this->getConfiguration('active_src', '');
		if ($initialized && is_array($active)) {
			foreach ($avail as $k => $src) {
				if (in_array($src['id'], $active)) {
					continue;
				}
				foreach (array_keys(self::periodDefs()) as $p) {
					$snap = $this->getConfiguration('snap_' . $p, '');
					if (!self::isEmpty($snap)) {
						$this->setConfiguration('snap_' . $p, floatval($snap) + $src['sign'] * $values[$k]);
					}
				}
				$active[] = $src['id'];
				log::add(__CLASS__, 'info', $this->getHumanName() . ' : #' . $src['id'] . '# ' . __('a maintenant une valeur : comptée à partir de maintenant', __FILE__));
			}
		} else {
			$active = array();
			foreach ($avail as $src) {
				$active[] = $src['id'];
			}
		}
		$this->setConfiguration('active_src', array_values(array_unique($active)));

		$idx = 0;
		foreach ($avail as $k => $src) {
			$idx += $src['sign'] * $values[$k];
		}

		$coef = $this->getCoef();
		if (self::isEmpty($this->getConfiguration('cur_jour', ''))) {
			$this->initHier($avail, $coef);
		}

		foreach (self::periodDefs() as $p => $def) {
			$snap = $this->getConfiguration('snap_' . $p, '');
			if (self::isEmpty($snap)) {
				// Première fois : début de période reconstitué depuis l'historique
				$snap = $this->initSnap($avail, $values, $def['start']);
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
		log::add(__CLASS__, 'debug', $this->getHumanName() . ' : index total = ' . $idx);
	}

	/*     * ***********************Historique*************************** */

	/* Puissance moyenne pondérée par le temps, depuis l'historique (initialisation) */
	private function getAvgPower($_cmd, $_fromTs, $_toTs) {
		if (!$_cmd->getIsHistorized()) {
			return null;
		}
		$from = date('Y-m-d H:i:s', $_fromTs);
		$to = date('Y-m-d H:i:s', $_toTs);
		try {
			if (method_exists('history', 'getTemporalAvg')) {
				$avg = history::getTemporalAvg($_cmd->getId(), $from, $to);
			} else {
				$stat = history::getStatistique($_cmd->getId(), $from, $to);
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
	private function historyIndexAt($_cmd, $_fromTs, $_maxRaw) {
		if (!$_cmd->getIsHistorized()) {
			return null;
		}
		$now = time();
		foreach (array($_fromTs + 86400, $now) as $toTs) {
			$toTs = min($toTs, $now);
			try {
				$rows = history::all($_cmd->getId(), date('Y-m-d H:i:s', $_fromTs), date('Y-m-d H:i:s', $toTs));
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

	/* Index total au début de la période, reconstitué source par source */
	private function initSnap($_sources, $_values, $_start) {
		$startTs = strtotime($_start);
		$snap = 0;
		foreach ($_sources as $k => $src) {
			$v = $_values[$k];
			$start = null;
			if ($this->isPowerMode()) {
				$avg = $this->getAvgPower($src['cmd'], $startTs, time());
				if ($avg !== null) {
					$start = $v - $this->fixPower($avg) * (time() - $startTs) / 3600;
				}
			} else {
				$offset = floatval($this->getSrcState($src['id'])['offset']);
				$h = $this->historyIndexAt($src['cmd'], $startTs, $v - $offset);
				if ($h !== null) {
					$start = min($h + $offset, $v);
				}
			}
			if ($start === null) {
				log::add(__CLASS__, 'info', $this->getHumanName() . ' : #' . $src['id'] . '# ' . __('pas d\'historique depuis', __FILE__) . ' ' . $_start . ', ' . __('départ à maintenant', __FILE__));
				$start = $v;
			} else {
				log::add(__CLASS__, 'debug', $this->getHumanName() . ' : #' . $src['id'] . '# ' . __('au', __FILE__) . ' ' . $_start . ' = ' . round($start, 3));
			}
			$snap += $src['sign'] * $start;
		}
		return $snap;
	}

	/* Valeur d'Hier dès la création (depuis l'historique), toutes sources ou rien */
	private function initHier($_sources, $_coef) {
		$startTs = strtotime(date('Y-m-d 00:00:00', strtotime('-1 day')));
		$endTs = strtotime(date('Y-m-d 00:00:00'));
		$total = 0;
		foreach ($_sources as $src) {
			if (!$src['cmd']->getIsHistorized()) {
				log::add(__CLASS__, 'warning', $this->getHumanName() . ' : #' . $src['id'] . '# ' . __('n\'est pas historisée : impossible de reconstituer les valeurs passées', __FILE__));
				return;
			}
			$hier = null;
			if ($this->isPowerMode()) {
				$avg = $this->getAvgPower($src['cmd'], $startTs, $endTs);
				if ($avg !== null) {
					$hier = $this->fixPower($avg) * 24;
				}
			} else {
				$raw = $src['cmd']->execCmd();
				if (is_numeric($raw)) {
					$a = $this->historyIndexAt($src['cmd'], $startTs, floatval($raw));
					$b = $this->historyIndexAt($src['cmd'], $endTs, floatval($raw));
					if ($a !== null && $b !== null && $b >= $a) {
						$hier = $b - $a;
					}
				}
			}
			if ($hier === null) {
				return;
			}
			$total += $src['sign'] * $hier;
		}
		$value = round(max(0, $total) * $_coef, 2);
		$this->checkAndUpdateCmd('hier', $value);
		log::add(__CLASS__, 'debug', $this->getHumanName() . ' : ' . __('hier reconstitué', __FILE__) . ' = ' . $value);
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

	/* Migration de l'état des versions <= 1.3 (une seule source) vers l'état par source */
	private function migrateState() {
		$raw = $this->getRawSources();
		if (count($raw) == 0 || !isset($raw[0]['cmd'])) {
			return;
		}
		$id = str_replace('#', '', trim($raw[0]['cmd']));
		if (!is_numeric($id)) {
			return;
		}
		$id = intval($id);
		// Mode index : last_raw / offset
		$lastRaw = $this->getConfiguration('last_raw', '');
		if (!self::isEmpty($lastRaw) && !is_array($this->getConfiguration('src_state', ''))) {
			$this->setSrcState($id, array('last_raw' => floatval($lastRaw), 'offset' => floatval($this->getConfiguration('offset', 0))));
		}
		$this->setConfiguration('last_raw', '');
		$this->setConfiguration('offset', '');
		// Mode puissance : pw_index unique -> par source
		$pw = $this->getConfiguration('pw_index', '');
		if (!self::isEmpty($pw) && !is_array($pw)) {
			$this->setConfiguration('pw_index', array($id => floatval($pw)));
		}
		if ($this->getId() != '') {
			$cache = $this->getCache('pw_state', '');
			if (is_array($cache) && array_key_exists('index', $cache)) {
				$this->setCache('pw_state', array($id => $cache));
			}
		}
	}

	public function preSave() {
		if ($this->getConfiguration('autorefresh', '') == '') {
			$this->setConfiguration('autorefresh', self::DEFAULT_CRON);
		}
		if ($this->getConfiguration('unite', '') == '') {
			$this->setConfiguration('unite', 'kWh');
		}
		// Migration versions <= 1.3 : source_cmd -> sources
		$sources = $this->getConfiguration('sources', '');
		if ((!is_array($sources) || count($sources) == 0) && trim($this->getConfiguration('source_cmd', '')) != '') {
			$this->setConfiguration('sources', array(array('cmd' => $this->getConfiguration('source_cmd'), 'sign' => '+')));
		}
		$this->setConfiguration('source_cmd', '');
		$this->migrateState();

		// Sources ou type changés : on repart de l'historique
		if ($this->getId() != '') {
			$old = self::byId($this->getId());
			if (is_object($old) && (
				$old->sourcesSignature() != $this->sourcesSignature() ||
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
		if ($this->getIsEnable() && count($this->getSources()) > 0) {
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
