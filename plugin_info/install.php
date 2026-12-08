<?php
require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';

function kwatt_install() {
}

function kwatt_update() {
	// Recrée les commandes manquantes après une mise à jour
	foreach (eqLogic::byType('kwatt') as $eqLogic) {
		$eqLogic->save();
	}
}

function kwatt_remove() {
}
