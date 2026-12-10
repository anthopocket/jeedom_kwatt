/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/* JavaScript pur (sans jQuery) */

/* Affiche les options propres au mode puissance */
function kwattToggleMode() {
  const sel = document.getElementById('sel_sourceType')
  if (!sel) return
  const isPower = (sel.value === 'power_w')
  document.querySelectorAll('.powerOnly').forEach(function(el) {
    el.style.display = isPower ? '' : 'none'
  })
}

document.getElementById('sel_sourceType')?.addEventListener('change', kwattToggleMode)

/* ---------- Liste des sources (+ / −) ---------- */

function kwattAddSource(_source) {
  const container = document.getElementById('div_kwattSources')
  if (!container) return
  const source = _source || { cmd: '', sign: '+' }
  const row = document.createElement('div')
  row.classList.add('input-group', 'kwattSource')
  row.style.marginBottom = '5px'
  row.innerHTML =
    '<span class="input-group-btn">' +
    '<select class="form-control kwattSign roundedLeft" style="width:65px;font-weight:bold;">' +
    '<option value="+">+</option><option value="-">−</option>' +
    '</select>' +
    '</span>' +
    '<input type="text" class="form-control kwattCmd" placeholder="{{Choisir une commande}}">' +
    '<span class="input-group-btn">' +
    '<a class="btn btn-default kwattSelect" title="{{Rechercher une commande}}"><i class="fas fa-list-alt"></i></a>' +
    '<a class="btn btn-danger kwattRemove roundedRight" title="{{Supprimer cette source}}"><i class="fas fa-minus-circle"></i></a>' +
    '</span>'
  row.querySelector('.kwattSign').value = (source.sign === '-') ? '-' : '+'
  row.querySelector('.kwattCmd').value = source.cmd || ''
  container.appendChild(row)
}

document.getElementById('bt_kwattAddSource')?.addEventListener('click', function() {
  kwattAddSource()
})

document.getElementById('div_kwattSources')?.addEventListener('click', function(event) {
  const row = event.target.closest('.kwattSource')
  if (!row) return
  if (event.target.closest('.kwattSelect')) {
    jeedom.cmd.getSelectModal({ cmd: { type: 'info', subType: 'numeric' } }, function(result) {
      row.querySelector('.kwattCmd').value = result.human
    })
  } else if (event.target.closest('.kwattRemove')) {
    row.remove()
  }
})

/* Appelé par le core après le chargement de l'équipement */
function printEqLogic(_eqLogic) {
  kwattToggleMode()
  const container = document.getElementById('div_kwattSources')
  if (!container) return
  container.innerHTML = ''
  const conf = (_eqLogic && _eqLogic.configuration) ? _eqLogic.configuration : {}
  let sources = conf.sources
  if (sources && !Array.isArray(sources)) {
    sources = Object.values(sources)
  }
  if (!sources || sources.length === 0) {
    sources = (conf.source_cmd) ? [{ cmd: conf.source_cmd, sign: '+' }] : [{ cmd: '', sign: '+' }]
  }
  sources.forEach(function(source) {
    kwattAddSource(source)
  })
}

/* Appelé par le core avant la sauvegarde de l'équipement */
function saveEqLogic(_eqLogic) {
  if (!_eqLogic.configuration) _eqLogic.configuration = {}
  const sources = []
  document.querySelectorAll('#div_kwattSources .kwattSource').forEach(function(row) {
    const cmd = row.querySelector('.kwattCmd').value.trim()
    if (cmd !== '') {
      sources.push({ cmd: cmd, sign: row.querySelector('.kwattSign').value })
    }
  })
  _eqLogic.configuration.sources = sources
  return _eqLogic
}

/* ---------- Tableau des commandes ---------- */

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
