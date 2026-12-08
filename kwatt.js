/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/* JavaScript pur (sans jQuery) */

/* Affiche l'option "valeurs négatives" seulement en mode puissance */
function kwattToggleMode() {
  const sel = document.getElementById('sel_sourceType')
  if (!sel) return
  const isPower = (sel.value === 'power_w')
  document.querySelectorAll('.powerOnly').forEach(function(el) {
    el.style.display = isPower ? '' : 'none'
  })
}

document.getElementById('sel_sourceType')?.addEventListener('change', kwattToggleMode)

/* Sélection de la commande source */
document.getElementById('bt_selectSourceCmd')?.addEventListener('click', function() {
  jeedom.cmd.getSelectModal({ cmd: { type: 'info', subType: 'numeric' } }, function(result) {
    const input = document.querySelector('.eqLogicAttr[data-l1key="configuration"][data-l2key="source_cmd"]')
    if (input) input.value = result.human
  })
})

/* Appelé par le core après le chargement de l'équipement */
function printEqLogic(_eqLogic) {
  kwattToggleMode()
}

/* Tableau des commandes */
function addCmdToTable(_cmd) {
  if (!isset(_cmd)) {
    var _cmd = { configuration: {} }
  }
  if (!isset(_cmd.configuration)) {
    _cmd.configuration = {}
  }
  let tr = '<td class="hidden-xs"><span class="cmdAttr" data-l1key="id"></span></td>'
  tr += '<td>'
  tr += '<div class="input-group">'
  tr += '<input class="cmdAttr form-control input-sm roundedLeft" data-l1key="name" placeholder="{{Nom de la commande}}">'
  tr += '<span class="input-group-btn"><a class="cmdAction btn btn-sm btn-default" data-l1key="chooseIcon" title="{{Choisir une icône}}"><i class="fas fa-icons"></i></a></span>'
  tr += '<span class="cmdAttr input-group-addon roundedRight" data-l1key="display" data-l2key="icon" style="font-size:19px;padding:0 5px 0 0!important;"></span>'
  tr += '</div>'
  tr += '</td>'
  tr += '<td>'
  tr += '<input class="cmdAttr" data-l1key="type" style="display:none;">'
  tr += '<input class="cmdAttr" data-l1key="subType" style="display:none;">'
  tr += '<span>' + (init(_cmd.type) === 'action' ? '{{Action}}' : '{{Info}}') + '</span>'
  tr += '</td>'
  tr += '<td>'
  tr += '<label class="checkbox-inline"><input type="checkbox" class="cmdAttr" data-l1key="isVisible" checked/>{{Afficher}}</label> '
  if (init(_cmd.type) === 'info') {
    tr += '<label class="checkbox-inline"><input type="checkbox" class="cmdAttr" data-l1key="isHistorized"/>{{Historiser}}</label> '
    tr += '<input class="cmdAttr form-control input-sm" data-l1key="unite" placeholder="{{Unité}}" title="{{Unité}}" style="width:70px;display:inline-block;margin-left:5px;">'
  }
  tr += '</td>'
  tr += '<td><span class="cmdAttr" data-l1key="htmlstate"></span></td>'
  tr += '<td>'
  if (is_numeric(_cmd.id)) {
    tr += '<a class="btn btn-default btn-xs cmdAction" data-action="configure"><i class="fas fa-cogs"></i></a> '
    if (init(_cmd.type) === 'action') {
      tr += '<a class="btn btn-default btn-xs cmdAction" data-action="test"><i class="fas fa-rss"></i> {{Tester}}</a>'
    }
  }
  tr += '</td>'

  let newRow = document.createElement('tr')
  newRow.innerHTML = tr
  newRow.classList.add('cmd')
  newRow.setAttribute('data-cmd_id', init(_cmd.id))
  document.getElementById('table_cmd').querySelector('tbody').appendChild(newRow)
  newRow.setJeeValues(_cmd, '.cmdAttr')
}
