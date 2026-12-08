<?php
if (!isConnect('admin')) {
	throw new Exception('{{401 - Accès non autorisé}}');
}
$plugin = plugin::byId('kwatt');
sendVarToJS('eqType', $plugin->getId());
$eqLogics = eqLogic::byType($plugin->getId());
?>

<div class="row row-overflow">
	<!-- Page d'accueil du plugin -->
	<div class="col-xs-12 eqLogicThumbnailDisplay">
		<legend><i class="fas fa-cog"></i> {{Gestion}}</legend>
		<div class="eqLogicThumbnailContainer">
			<div class="cursor eqLogicAction logoPrimary" data-action="add">
				<i class="fas fa-plus-circle"></i>
				<br>
				<span>{{Ajouter}}</span>
			</div>
		</div>
		<legend><i class="fas fa-bolt"></i> {{Mes compteurs}}</legend>
		<?php
		if (count($eqLogics) == 0) {
			echo '<br><div class="text-center" style="font-size:1.2em;font-weight:bold;">{{Aucun compteur, cliquez sur "Ajouter" pour commencer}}</div>';
		} else {
			echo '<div class="input-group" style="margin:5px;">';
			echo '<input class="form-control roundedLeft" placeholder="{{Rechercher}}" id="in_searchEqlogic">';
			echo '<div class="input-group-btn">';
			echo '<a id="bt_resetSearch" class="btn" style="width:30px"><i class="fas fa-times"></i></a>';
			echo '<a class="btn roundedRight hidden" id="bt_pluginDisplayAsTable" data-coreSupport="1" data-state="0"><i class="fas fa-grip-lines"></i></a>';
			echo '</div>';
			echo '</div>';
			echo '<div class="eqLogicThumbnailContainer">';
			foreach ($eqLogics as $eqLogic) {
				$opacity = ($eqLogic->getIsEnable()) ? '' : 'disableCard';
				echo '<div class="eqLogicDisplayCard cursor ' . $opacity . '" data-eqLogic_id="' . $eqLogic->getId() . '">';
				echo '<img src="' . $eqLogic->getImage() . '"/>';
				echo '<br>';
				echo '<span class="name">' . $eqLogic->getHumanName(true, true) . '</span>';
				echo '<span class="hiddenAsCard displayTableRight hidden">';
				echo ($eqLogic->getIsVisible() == 1) ? '<i class="fas fa-eye" title="{{Equipement visible}}"></i>' : '<i class="fas fa-eye-slash" title="{{Equipement non visible}}"></i>';
				echo '</span>';
				echo '</div>';
			}
			echo '</div>';
		}
		?>
	</div>

	<!-- Page de l'équipement -->
	<div class="col-xs-12 eqLogic" style="display: none;">
		<div class="input-group pull-right" style="display:inline-flex;">
			<span class="input-group-btn">
				<a class="btn btn-sm btn-default eqLogicAction roundedLeft" data-action="configure"><i class="fas fa-cogs"></i><span class="hidden-xs"> {{Configuration avancée}}</span>
				</a><a class="btn btn-sm btn-default eqLogicAction" data-action="copy"><i class="fas fa-copy"></i><span class="hidden-xs"> {{Dupliquer}}</span>
				</a><a class="btn btn-sm btn-success eqLogicAction" data-action="save"><i class="fas fa-check-circle"></i> {{Sauvegarder}}
				</a><a class="btn btn-sm btn-danger eqLogicAction roundedRight" data-action="remove"><i class="fas fa-minus-circle"></i> {{Supprimer}}
				</a>
			</span>
		</div>
		<ul class="nav nav-tabs" role="tablist">
			<li role="presentation"><a href="#" class="eqLogicAction" aria-controls="home" role="tab" data-toggle="tab" data-action="returnToThumbnailDisplay"><i class="fas fa-arrow-circle-left"></i></a></li>
			<li role="presentation" class="active"><a href="#eqlogictab" aria-controls="home" role="tab" data-toggle="tab"><i class="fas fa-tachometer-alt"></i> {{Equipement}}</a></li>
			<li role="presentation"><a href="#commandtab" aria-controls="home" role="tab" data-toggle="tab"><i class="fas fa-list"></i> {{Commandes}}</a></li>
		</ul>
		<div class="tab-content">
			<div role="tabpanel" class="tab-pane active" id="eqlogictab">
				<form class="form-horizontal">
					<fieldset>
						<div class="col-lg-6">
							<legend><i class="fas fa-wrench"></i> {{Paramètres généraux}}</legend>
							<div class="form-group">
								<label class="col-sm-4 control-label">{{Nom de l'équipement}}</label>
								<div class="col-sm-6">
									<input type="text" class="eqLogicAttr form-control" data-l1key="id" style="display:none;">
									<input type="text" class="eqLogicAttr form-control" data-l1key="name" placeholder="{{Nom de l'équipement}}">
								</div>
							</div>
							<div class="form-group">
								<label class="col-sm-4 control-label">{{Objet parent}}</label>
								<div class="col-sm-6">
									<select id="sel_object" class="eqLogicAttr form-control" data-l1key="object_id">
										<option value="">{{Aucun}}</option>
										<?php
										$options = '';
										foreach ((jeeObject::buildTree(null, false)) as $object) {
											$options .= '<option value="' . $object->getId() . '">' . str_repeat('&nbsp;&nbsp;', $object->getConfiguration('parentNumber')) . $object->getName() . '</option>';
										}
										echo $options;
										?>
									</select>
								</div>
							</div>
							<div class="form-group">
								<label class="col-sm-4 control-label">{{Catégorie}}</label>
								<div class="col-sm-6">
									<?php
									foreach (jeedom::getConfiguration('eqLogic:category') as $key => $value) {
										echo '<label class="checkbox-inline">';
										echo '<input type="checkbox" class="eqLogicAttr" data-l1key="category" data-l2key="' . $key . '" >' . $value['name'];
										echo '</label>';
									}
									?>
								</div>
							</div>
							<div class="form-group">
								<label class="col-sm-4 control-label">{{Options}}</label>
								<div class="col-sm-6">
									<label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="isEnable" checked>{{Activer}}</label>
									<label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="isVisible" checked>{{Visible}}</label>
								</div>
							</div>

							<legend><i class="fas fa-bolt"></i> {{Source}}</legend>
							<div class="form-group">
								<label class="col-sm-4 control-label">{{Type de source}}</label>
								<div class="col-sm-6">
									<select class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="source_type" id="sel_sourceType">
										<option value="index_kwh">{{Index en kWh}}</option>
										<option value="index_wh">{{Index en Wh}}</option>
										<option value="power_w">{{Puissance instantanée en W}}</option>
									</select>
								</div>
							</div>
							<div class="form-group">
								<label class="col-sm-4 control-label">{{Commande source}}
									<sup><i class="fas fa-question-circle tooltips" title="{{Commande info numérique : index du compteur ou puissance instantanée. Elle doit être historisée pour initialiser les valeurs et, en mode puissance, pour un calcul précis}}"></i></sup>
								</label>
								<div class="col-sm-6">
									<div class="input-group">
										<input type="text" class="eqLogicAttr form-control roundedLeft" data-l1key="configuration" data-l2key="source_cmd" placeholder="{{Choisir une commande}}">
										<span class="input-group-btn">
											<a class="btn btn-default roundedRight" id="bt_selectSourceCmd" title="{{Rechercher une commande}}"><i class="fas fa-list-alt"></i></a>
										</span>
									</div>
								</div>
							</div>
							<div class="form-group powerOnly" style="display:none;">
								<label class="col-sm-4 control-label">{{Méthode de calcul}}
									<sup><i class="fas fa-question-circle tooltips" title="{{Comme l'intégration Riemann de Home Assistant. Trapèzes : le plus précis quand la puissance varie souvent. Gauche : pour une charge tout ou rien qui garde sa valeur longtemps (radiateur, chauffe-eau). Droite : surestime, rarement utile}}"></i></sup>
								</label>
								<div class="col-sm-6">
									<select class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="method">
										<option value="trapezoidal">{{Trapèzes (recommandé)}}</option>
										<option value="left">{{Gauche (charge tout ou rien)}}</option>
										<option value="right">{{Droite}}</option>
									</select>
								</div>
							</div>
							<div class="form-group powerOnly" style="display:none;">
								<label class="col-sm-4 control-label">{{Valeurs négatives}}
									<sup><i class="fas fa-question-circle tooltips" title="{{Injection ou pince montée à l'envers}}"></i></sup>
								</label>
								<div class="col-sm-6">
									<select class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="negative">
										<option value="ignore">{{Ignorer (compter 0)}}</option>
										<option value="invert">{{Inverser le signe (pince à l'envers)}}</option>
										<option value="keep">{{Garder telles quelles}}</option>
									</select>
								</div>
							</div>

							<legend><i class="fas fa-sliders-h"></i> {{Calcul}}</legend>
							<div class="form-group">
								<label class="col-sm-4 control-label">{{Auto-actualisation (cron)}}
									<sup><i class="fas fa-question-circle tooltips" title="{{Fréquence de mise à jour des commandes (5 min par défaut). En mode puissance, sert aussi d'intervalle maximum quand la puissance ne change pas (max_sub_interval de Home Assistant). Garder une fréquence qui passe par 00:00}}"></i></sup>
								</label>
								<div class="col-sm-6">
									<div class="input-group">
										<input type="text" class="eqLogicAttr form-control roundedLeft" data-l1key="configuration" data-l2key="autorefresh" placeholder="*/5 * * * *">
										<span class="input-group-btn">
											<a class="btn btn-default cursor jeeHelper roundedRight" data-helper="cron" title="{{Assistant cron}}"><i class="fas fa-question-circle"></i></a>
										</span>
									</div>
								</div>
							</div>
							<div class="form-group">
								<label class="col-sm-4 control-label">{{Unité affichée}}</label>
								<div class="col-sm-6">
									<input type="text" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="unite" placeholder="kWh">
								</div>
							</div>
						</div>

						<div class="col-lg-6">
							<legend><i class="fas fa-info"></i> {{Fonctionnement}}</legend>
							<div class="alert alert-info">
								<p><b>{{Index}}</b> : {{le plugin mémorise l'index au début de chaque période. Conso = index actuel - index de début de période. Une remise à zéro du compteur est gérée automatiquement.}}</p>
								<p><b>{{Puissance}}</b> : {{calcul comme l'intégration Riemann de Home Assistant : à chaque nouvelle valeur, l'énergie entre la valeur précédente et la nouvelle est ajoutée (méthode des trapèzes par défaut). Si la puissance ne bouge pas, la dernière valeur est maintenue jusqu'au passage du cron. Une valeur non numérique (équipement indisponible) n'est pas comptée.}}</p>
								<p>{{À la création ou au changement de source, les valeurs du jour, de la semaine, du mois, de l'année et d'hier sont reconstituées depuis l'historique de la commande source.}}</p>
								<p>{{La commande « Recalculer depuis l'historique » repart de l'historique à tout moment.}}</p>
							</div>
						</div>
					</fieldset>
				</form>
			</div>

			<div role="tabpanel" class="tab-pane" id="commandtab">
				<div class="table-responsive">
					<table id="table_cmd" class="table table-bordered table-condensed">
						<thead>
							<tr>
								<th class="hidden-xs" style="min-width:50px;width:70px;">ID</th>
								<th style="min-width:200px;width:350px;">{{Nom}}</th>
								<th>{{Type}}</th>
								<th style="min-width:260px;">{{Options}}</th>
								<th>{{Etat}}</th>
								<th style="min-width:80px;width:200px;">{{Actions}}</th>
							</tr>
						</thead>
						<tbody>
						</tbody>
					</table>
				</div>
			</div>
		</div>
	</div>
</div>

<?php include_file('desktop', 'kwatt', 'js', 'kwatt'); ?>
<?php include_file('core', 'plugin.template', 'js'); ?>
