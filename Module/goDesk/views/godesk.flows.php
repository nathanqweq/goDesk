<?php
/**
 * View: godesk.flows.edit — editor visual dos fluxos de decisão das rules.
 * O editor em si é o assets/js/godesk-flows.js (só roda se #gd-flow existir).
 */
// O conteúdo é capturado e entra dentro do <main> da página: no Zabbix 8.0
// o CHtmlPage embrulha header/main/footer numa div.layout-wrapper e qualquer
// echo depois do show() ficava fora dela (caía na coluna do menu lateral).
ob_start();

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

echo '<div class="godesk-module">';
echo '<div class="gd-wrap gd-wrap-wide">';

require __DIR__.'/inc.nav.php';

echo '<div class="gd-header">';
echo '<div class="gd-title">'.h($data['title']).'</div>';
echo '<div class="gd-subtitle"><b>Arquivo:</b> '.h($data['path'] ?? '').'</div>';
echo '</div>';

foreach (['status' => 'gd-ok', 'sync_status' => 'gd-ok'] as $k => $cls) {
	if (!empty($data[$k])) {
		echo '<div class="gd-banner '.$cls.'">'.h($data[$k]).'</div>';
	}
}
if (!empty($data['backup'])) {
	echo '<div class="gd-subtitle"><b>Backup:</b> '.h($data['backup']).'</div>';
}
if (!empty($data['error'])) {
	echo '<div class="gd-banner gd-err" style="white-space:pre-wrap"><b>Erro:</b> '.h($data['error']).'</div>';
}
if (!empty($data['sync_error'])) {
	echo '<div class="gd-banner gd-err"><b>Sincronização:</b> '.h($data['sync_error']).'</div>';
}

echo '<details class="gd-card gd-help" data-gd-help="flows">';
echo '<summary>🔀 Como funciona <span class="gd-help-hint">clique para abrir</span></summary>';
echo '<div class="gd-muted">';
echo 'Em vez de uma rule para cada variação, a rule aponta para um <b>fluxo</b> (campo <i>Fluxo</i> em <a href="zabbix.php?action=godesk.config.edit">Rules</a>) e o fluxo decide na hora do alerta.<br>';
echo '<b>Condição</b> (sim/não) e <b>Switch</b> (um caminho por valor) olham os dados do evento: severidade, grupos e tags do host, tags do evento, horário (calendários), se o chamado já existe...<br>';
echo '<b>Definir campos</b> sobrescreve o que a rule definiria (urgência, grupo operador, Teams...) e a <b>instrução</b> pro atendimento — vai no chamado (invisível pro solicitante) e no Teams. Textos aceitam variáveis: <code>{host}</code>, <code>{host.name}</code>, <code>{trigger}</code>, <code>{severity}</code>, <code>{host.tag.Site}</code>...<br>';
echo '<b>Tabela</b>: a primeira linha que bater com o campo (ex: grupo do host) define várias colunas de uma vez (grupo operador, contrato, canal do Teams...).<br>';
echo '<b>Atualizar chamado</b> (escalonamento): quando o alerta é <b>reenviado</b> pelo escalonamento da action e o chamado já existe — muda urgência/grupo, registra nota e avisa no Teams, <b>uma vez por evento</b>. Use com <code>event.age</code> (minutos), <code>event.resends</code> e <code>event.acked_by_user</code>.<br>';
echo '<b>HTTP</b>: chama outro sistema depois de tratar o chamado (<code>{ticket.number}</code> disponível; use <code>{campo|json}</code> dentro de JSON e <code>{campo|url}</code> na URL).<br>';
echo '<b>Fim</b>: abrir chamado (padrão — saída sem ligação também abre) ou <b>não abrir</b> (só comenta no evento).<br>';
echo 'Use <b>🧪 Testar</b> com um evento real antes de ativar. Na rule, o modo <b>shadow</b> roda o fluxo só no log (<code>[flow-shadow]</code>) sem mudar nada.';
echo '</div>';
echo '</details>';
echo '<div class="gd-tools">';
echo '<button class="gd-btn" type="button" data-gd-flow-export>⬇ Exportar</button>';
echo '<button class="gd-btn" type="button" data-gd-flow-import>⬆ Importar</button>';
echo '<input type="file" id="gd-flow-import-file" accept=".yaml,.yml,.json,text/yaml,application/json" style="display:none">';
echo '</div>';

echo '<textarea id="gd-flow-export-text" style="display:none">'.h($data['raw'] ?? '').'</textarea>';
echo '<form id="gd-flow-import-form" method="post" action="zabbix.php?action=godesk.flows.edit" style="display:none">';
echo '<input type="hidden" name="import" value="1"><textarea name="import_yaml"></textarea>';
echo '</form>';

// ===== calendários =====
echo '<div class="gd-card" id="gd-flow-cals">';
echo '<h2>📅 Calendários <span class="gd-muted">(usados em condições como <code>calendar.&lt;nome&gt;</code>)</span></h2>';
echo '<div id="gd-flow-cal-list"></div>';
echo '<div class="gd-actions"><button class="gd-btn" type="button" data-gd-flow="cal-add">+ Calendário</button></div>';
echo '</div>';

// ===== editor =====
echo '<div class="gd-card" id="gd-flow">';

echo '<div class="gd-row">';
echo '<div class="gd-field gd-field-tight"><label>Fluxo</label><select id="gd-flow-select"></select></div>';
echo '<div class="gd-field gd-field-tight" style="min-width:auto;"><button class="gd-btn" type="button" data-gd-flow="flow-add">+ Novo fluxo</button></div>';
echo '<div class="gd-field gd-field-tight" style="min-width:auto;"><button class="gd-btn" type="button" data-gd-flow="flow-dup">⧉ Duplicar</button></div>';
echo '<div class="gd-field gd-field-tight" style="min-width:auto;"><button class="gd-btn gd-btn-danger" type="button" data-gd-flow="flow-remove">Remover fluxo</button></div>';
echo '<div class="gd-field"><label>Usado pelas rules</label><div class="gd-flow-rules" id="gd-flow-rules"></div></div>';
echo '</div>';

echo '<div class="gd-divider"></div>';

echo '<div class="gd-flow-toolbar">';
echo '<button class="gd-btn gd-btn-primary gd-flow-add-btn" type="button" data-gd-flow="picker" title="ou dê duplo clique no fundo do desenho">＋ Adicionar bloco</button>';
echo '<button class="gd-btn" type="button" data-gd-flow="flow-props">⚙ Propriedades</button>';
echo '<span id="gd-flow-issues" class="gd-flow-issues-wrap"></span>';
echo '<span class="gd-flow-sep"></span>';
echo '<span class="gd-muted gd-flow-tip">duplo clique no fundo adiciona · arraste a saída até o vazio para criar já ligado</span>';
echo '<button class="gd-btn" type="button" data-gd-flow="layout">🪄 Organizar</button>';
echo '<button class="gd-btn" type="button" data-gd-flow="test-toggle">🧪 Testar</button>';
echo '</div>';

echo '<div class="gd-flow-main">';
echo '<div class="gd-flow-canvas-wrap"><svg id="gd-flow-svg" class="gd-flow-svg" xmlns="http://www.w3.org/2000/svg"></svg></div>';
echo '<div class="gd-flow-side" id="gd-flow-side"></div>';
echo '</div>';

// ===== teste =====
require __DIR__.'/inc.flows.test.php';

echo '</div>';

echo '<datalist id="gd-flow-fields"></datalist>';

echo '<script type="application/json" id="gd-flow-data">'.json_encode([
	'data' => $data['data'] ?? ['calendars' => [], 'flows' => []],
	'rules_by_flow' => $data['rules_by_flow'] ?? new \stdClass()
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE).'</script>';

echo '<form method="post" id="gd-flow-form" action="zabbix.php?action=godesk.flows.edit">';
echo '<input type="hidden" name="save" value="1">';
echo '<textarea name="flows_json" id="gd-flow-json" style="display:none"></textarea>';
echo '<div class="gd-actions gd-savebar">';
echo '<button class="gd-btn gd-btn-primary" type="submit">💾 Salvar</button>';
echo '<a class="gd-btn" href="zabbix.php?action=godesk.flows.edit">↩ Recarregar</a>';
echo '</div>';
echo '</form>';

echo '</div></div>';

(new CHtmlPage())
	->setTitle($data['title'])
	->addItem(new CObject(ob_get_clean()))
	->show();
