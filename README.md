# goDesk

Integração entre **Zabbix** e **TopDesk**: cria, atualiza e fecha chamados automaticamente a partir de alertas do Zabbix, com regras de roteamento (urgência, impacto, operador, cliente etc.) configuráveis por um módulo dentro do próprio frontend do Zabbix.

- `godesk` — binário Go que processa os alertas e fala com a API do TopDesk. Roda como *alertscript* (one-shot, invocado pelo Zabbix) ou como serviço systemd residente (`godesk serve`, HTTP local).
- `godesk-client` — módulo frontend do Zabbix (rules, fluxos, dependências e arquitetura, com telas de edição e de visualização) + um binário auxiliar que valida o que é salvo e sincroniza com o `godesk serve`.

Ordem de configuração: instalar (1–2) → arquivos `.env` e token do Zabbix (3) → módulo (4) → rules e tag `RuleName` (5) → Media Type e Action (6) → opcionais: Teams (7), dependências (8–9) e fluxos (10).

## Instalação (via apt)

Repositório APT próprio, hospedado no GitHub Pages deste projeto.

### 1. Adicionar o repositório (uma vez, em cada host)

```bash
curl -fsSL https://nathanqweq.github.io/goDesk/KEY.gpg | sudo gpg --dearmor -o /usr/share/keyrings/godesk-archive-keyring.gpg
echo "deb [signed-by=/usr/share/keyrings/godesk-archive-keyring.gpg] https://nathanqweq.github.io/goDesk stable main" | sudo tee /etc/apt/sources.list.d/godesk.list
sudo apt update
```

### 2. Instalar os pacotes certos em cada host

goDesk tem dois pacotes porque o **servidor** (que fala com o TopDesk) e o **frontend do Zabbix** (onde se edita as regras) podem estar em hosts diferentes. Se for tudo no mesmo host, instale os dois ali.

**No host que roda o Zabbix server / alertscripts:**
```bash
sudo apt install godesk
```
Instala o binário (`/usr/lib/zabbix/alertscripts/godesk`, com symlink em `/usr/bin/godesk`) e o serviço systemd `godesk.service` (já habilitado e iniciado).

**No host que roda o frontend web do Zabbix:**
```bash
sudo apt install godesk-client
```
Instala o módulo do Zabbix (`/usr/share/zabbix/ui/modules/goDesk`) e o binário `godesk-client`, que envia o YAML de regras para o `godesk serve` sempre que alguém salva a config pela UI.

### 3. Configurar

Arquivos em `/etc/zabbix/godesk/` (criados com valores de exemplo na instalação — edite antes de usar):

| Arquivo | Onde | Obrigatório | Para quê |
|---|---|---|---|
| `godesk-service.env` | host do servidor | **sim** | TopDesk (`GODESK_TOPDESK_DOMAIN/USER/PASS`), Zabbix (`GODESK_ZABBIX_URL/KEY`), endereço e token do `godesk serve` (`GODESK_LISTEN_ADDR`/`GODESK_SERVICE_TOKEN`) e intervalo do healthcheck |
| `godesk-smtp-config.env` | host do servidor | só com e-mail | SMTP (`TOPDESK_SMTP_HOST/PORT/USER/PASS/FROM`), se alguma rule ou fluxo envia e-mail |
| `godesk-client.env` | host do frontend | **sim** | `GODESK_SERVER_URL` e `GODESK_SERVICE_TOKEN` (o mesmo token do `godesk-service.env`). Mesmo com frontend e servidor na mesma máquina: sem ele o save funciona, mas a UI mostra erro de sincronização |
| `godesk-config.yaml`, `godesk-flows.yaml`, `godesk-dependencies*.yaml` | os dois | — | rules, fluxos e dependências — editados pela UI do Zabbix, não à mão |

Depois de editar `godesk-service.env`, reinicie o serviço:
```bash
sudo systemctl restart godesk
```

**Token da API do Zabbix (`GODESK_ZABBIX_KEY`)**: crie um usuário de API (ex: `godesk`) com acesso de **leitura** aos grupos de hosts monitorados e uma role com permissão para **reconhecer problemas**, **adicionar comentários** e — se usar o bloco *Ação no Zabbix* — **mudar severidade** e **suprimir problemas**. Métodos usados: `host.get`, `hostgroup.get`, `event.get`, `problem.get`, `trigger.get`, `item.get` e `event.acknowledge`. Host fora das permissões desse usuário = dependência e campos de fluxo sem dados (o chamado abre normalmente).

**Variáveis opcionais** (`godesk-service.env`, valores padrão entre parênteses): `TOPDESK_TIMEOUT_SEC` (15), `TOPDESK_LOG_FILE` (`/var/log/godesk/godesk-service.log`), `GODESK_METRICS_FILE` (`/var/lib/godesk/godesk-metrics.json`), `GODESK_FLOWS_FILE`, `GODESK_FLOWS_HISTORY_FILE`, `GODESK_FLOWS_STATE_FILE`, `GODESK_DEPENDENCIES_FILE`, `GODESK_DEPENDENCIES_V2_FILE`, `TOPDESK_CONFIG` (`godesk-config.yaml`).

### 4. Habilitar o módulo no Zabbix

Requisitos no host do frontend: Zabbix 6.4+ e a extensão `php-yaml` (`sudo apt install php-yaml` e reinicie o PHP-FPM/Apache). O `godesk-client` também precisa estar instalado ali: o módulo usa ele para validar e sincronizar o que é salvo.

No frontend do Zabbix: **Administration → General → Modules → Scan directory**, depois habilite o **goDesk**. O menu **goDesk** aparece como seção própria na barra lateral (depois de Reports), com um item por assunto: **Rules**, **Fluxos**, **Histórico de fluxos**, **Arquitetura** e **Dependências v1**. O Super admin abre as telas de edição; os demais usuários, as de visualização (e só veem Rules, Fluxos e Arquitetura). As mesmas abas aparecem no topo de cada página, e o admin tem o atalho **👁 Visualizar** / **✎ Editar**.

Para o atendimento ver as telas de visualização, libere o módulo na role dele: **Users → User roles → Access to modules → goDesk**.

### 5. Rules: como o alerta encontra a configuração

Cada alerta traz o nome da rule em `rule_name`, que vem da tag **`RuleName`** do evento (`{EVENT.TAGS.RuleName}`). Coloque essa tag nos triggers ou templates (ex: `RuleName = RULE_HML`) e cadastre a rule com **o mesmo nome** em **goDesk → Rules**. Uma rule referencia um **cliente** (contrato, solicitantes, grupo operador, e-mail...) e define urgência, impacto, autoclose, Teams, dependência e fluxo. Alerta sem rule cadastrada usa o **Default**.

As tags `Contrato`, `OperGrp`, `Operator`, `MainCaller`, `SecCaller`, `SLA`, `Category`, `SubCategory`, `CallType`, `Urgency`, `Impact` e `Priority` no evento, se enviadas no RAWDATA, **sobrescrevem** a rule. Hoje o mais simples é fazer isso pelo fluxo (bloco **Definir campos**).

### 6. Media Type e Action no Zabbix

**Media Type — Webhook (recomendado)**: o alerta vai para o `godesk serve`, que já está carregado. É mais rápido e é o único modo em que o **"um e-mail por dia"** funciona (esse controle fica na memória do serviço). Crie em **Alerts → Media types** um Media Type do tipo **Webhook**:

- Parâmetros: `url` = `http://127.0.0.1:8787/alert` (o `GODESK_LISTEN_ADDR` do servidor; se o Zabbix server estiver em outro host, use um IP alcançável e libere só para ele no firewall), `token` = o `GODESK_SERVICE_TOKEN`, `ticket_name` = `{ALERT.SUBJECT}`, `rawdata` = `{ALERT.MESSAGE}`.
- Timeout: `60s` (uma abertura com o TopDesk lento pode passar de 30 s). Attempts: 3 a 5, intervalo 30 s.
- Script:

```javascript
var p = JSON.parse(value);
var req = new HttpRequest();
req.addHeader('Content-Type: application/json');
if (p.token) {
    req.addHeader('Authorization: Bearer ' + p.token);
}
var resp = req.post(p.url, JSON.stringify({ ticket_name: p.ticket_name, rawdata: p.rawdata }));
if (req.getStatus() !== 200) {
    throw 'goDesk HTTP ' + req.getStatus() + ': ' + resp;
}
return 'OK';
```

Com o Webhook, se o `godesk serve` estiver parado os alertas falham (e o Zabbix tenta de novo conforme os attempts). Acompanhe com `systemctl status godesk` e `curl -s http://127.0.0.1:8787/healthz`.

**Media Type — Script (alternativa)**: tipo Script, *Script name* `godesk`, com **apenas 2 parâmetros, nesta ordem**: `{ALERT.SUBJECT}` e `{ALERT.MESSAGE}`. Cada alerta inicia um processo novo; funciona sem o serviço, mas o "um e-mail por dia" não deduplica.

> **Atenção, mudança de versão:** até a `v1.2.x` o Media Type Script precisava de 7 parâmetros (`DOMAIN USER PASS TICKET_NAME RAWDATA ZABBIX_URL ZABBIX_KEY`). Hoje `DOMAIN`/`USER`/`PASS`/`ZABBIX_URL`/`ZABBIX_KEY` vêm só do `godesk-service.env`. Com os 7 parâmetros antigos, o `godesk` lê `DOMAIN` como se fosse `TICKET_NAME` — deixe só os 2.

**Message template (RAWDATA)**: o assunto vira o título do chamado e a mensagem é um JSON — modelo completo em [dist/message.json](dist/message.json). Obrigatórios: `rule_name` (`{EVENT.TAGS.RuleName}`), `event_id` (`{EVENT.ID}`), `trigger` (`{EVENT.NAME}`) e `event_value` (`{EVENT.VALUE}`). Inclua também `host` (`{HOST.NAME}`), **`host_id` (`{HOST.ID}`)** — usado pelos fluxos, pela dependência e pelo "um por dia" —, `severity`, `value_item`, `date`, `hour`, `trigger_id`, `cliente` e `equipe`. Os campos de sobrescrita por tag (item 5) são opcionais.

**Action**: em **Alerts → Actions → Trigger actions**, envie para o Media Type do goDesk em **Operations** e também em **Recovery operations** (é a normalização que atualiza/fecha o chamado — *autoclose* da rule). Se usar dependência ou fluxos, adicione **passos de reenvio**:
- **Dependência**: reenviar após X min, com a condição *Problem is not acknowledged* — o alerta segurado abre chamado no reenvio se a causa já tiver normalizado.
- **Escalonamento** (bloco *Atualizar chamado*): reenviar a cada X min enquanto o problema durar.
- **Abrir só depois de X min**: no fluxo, `Condição event.age < X` → *Fim (não abrir)*; na action, um segundo passo depois de X min (ou mais). O primeiro envio só comenta no evento (sem ack) e o reenvio abre o chamado se o problema continuar.

**Monitoramento**: logs em `/var/log/godesk/godesk-service.log` (`tail -f`), contadores em `godesk --monitoring`, serviço em `systemctl status godesk` e `curl -s http://127.0.0.1:8787/healthz` (`{"status":"ok"}`).

**Healthcheck do TopDesk (opcional)**: com `GODESK_HEALTHCHECK_INTERVAL` (ex: `5m`), o `godesk serve` testa `GET /tas/api/incidents?pageSize=1` nesse intervalo, em background, e registra sucesso/erro e latência nos logs e em `godesk --monitoring`.

### 7. (Opcional) Notificação no MS Teams

Marque **Enviar Teams** na rule (pela UI do módulo) e preencha os campos abaixo. O Teams é sempre configurado **por rule**, com ou sem cliente escolhido: cada rule liga, desliga e escolhe o próprio canal. O que estiver no **default** vale para alertas cuja rule não está cadastrada, e o webhook/URL do default servem de padrão para rules que deixarem esses campos vazios.

- **Webhook do Teams (Workflow)**: URL de um Workflow do Teams criado a partir do template *"Post a message in a channel when a webhook request is received"*.
- **URL do Zabbix (frontend)**: usada no botão *Event info* do card. Se ficar vazia, usa `GODESK_ZABBIX_URL`.

Com isso, o goDesk posta um card no canal (mesmo formato do media type *MS Teams Workflow* do Zabbix, já com o número do chamado do TopDesk) quando cria o chamado e quando recebe a normalização de um chamado existente. Uma falha no envio só gera log (`[teams]`) e a métrica `teams_send_errors_total`. O chamado não é afetado.

### 8. (Opcional) Dependência entre hosts

Evita abrir um chamado por servidor quando o problema real é o switch ou firewall de que eles dependem. Não usa a dependência nativa de triggers do Zabbix e não exige trigger nova nem mudança no Media Type.

1. Em **goDesk → Dependências v1**, cadastre cada host dependente e os hosts pai dele:
   - **Modo**: *qualquer* não abre chamado se pelo menos um pai estiver em alerta. *Todos* só segura o chamado se todos os pais estiverem em alerta (para links e switches redundantes).
   - **Evento a observar** (por pai): nome do problema no pai. Aceita `*` como curinga, por exemplo `*Interface*down*`. Se ficar vazio, qualquer problema ativo do pai conta. Ao focar o campo, ele sugere as triggers do host pai.
   - **Exportar/Importar**: baixa ou carrega o `godesk-dependencies.yaml`. Importar **substitui** tudo, e um backup do arquivo anterior fica salvo. Na importação, o hostid é recalculado pelo nome do host, então o arquivo funciona entre ambientes diferentes.
2. Marque **Dependência** nas rules que devem respeitar isso.

As dependências ficam em `/etc/zabbix/godesk/godesk-dependencies.yaml` (caminho alterável com `GODESK_DEPENDENCIES_FILE`), um arquivo separado do `godesk-config.yaml`. Ao salvar pela UI, ele é sincronizado com o servidor pelo mesmo caminho da config (`godesk-client dependencies` → `POST /dependencies`).

Quando um alerta de uma rule com dependência chega para um host cadastrado e não existe chamado aberto, o goDesk consulta os problemas ativos dos pais na API do Zabbix (`problem.get`). Se o pai estiver em alerta, o chamado **não é aberto**. Em vez disso, o goDesk comenta no evento do Zabbix (*"host X depende de host(s) com alerta ativo: ..."*) e incrementa a métrica `alerts_held_by_dependency_total`.

- O comentário **não reconhece** o evento. Configure um **passo de escalonamento** na Action do Zabbix (por exemplo, reenviar após 15 min, com a condição *Problem is not acknowledged*). Assim, se o pai normalizar e o host continuar com problema, o reenvio abre o chamado normalmente.
- Se der erro na consulta (Zabbix fora do ar, sem permissão, host pai inexistente), o chamado é aberto normalmente.
- O token em `GODESK_ZABBIX_KEY` precisa de permissão de leitura nos hosts pai.

### 9. (Opcional) Dependência v2: arquitetura por localidade

Roda **em paralelo** à dependência do item 8 (v1), sem alterá-la. Em vez de cadastrar pai por host, você desenha a arquitetura de cada localidade, e o goDesk decide quem é causa raiz.

1. Em **goDesk → Arquitetura**, crie uma localidade e preencha:
   - **Host de status** e **Evento de status** (ex: `UHCC - Core Status` / `Powerplant Down`). Com esse evento ativo, **nenhum host da localidade abre chamado**, só o próprio host de status.
   - **Root** (padrão `ZABBIX`): o ponto de entrada do monitoramento. Ligue-o aos equipamentos de entrada (os SDs).
   - **Evento de DOWN** (padrão `*Unavailable by ICMP ping*`): o problema que marca um host como caído.
   - **Hosts e links**: use **Importar hosts de um grupo** (o grupo raiz da usina) e desenhe os cabos no modo **🔗 Ligar**. Marque o rack de cada host.
2. Use **🧪 Simular** para marcar hosts como DOWN (ou carregar o estado atual do Zabbix) e ver quem abriria chamado antes de ligar a v2.
3. Em **goDesk → Rules**, escolha a **Versão da dependência** da rule (precisa estar com **Dependência** marcada):
   - **v1**: comportamento de sempre.
   - **shadow**: a v1 continua decidindo, e a v2 só registra no log o que teria feito (`[dependency-shadow] IGUAL|DIVERGE ...`) e conta divergências em `dependency_shadow_diverged_total`. Use para validar em produção sem risco.
   - **v2**: a v2 decide. Host fora de qualquer localidade da v2 cai na v1.

Como a v2 decide, na hora do alerta:
- Primeiro checa o **status da localidade**: se o evento de status estiver ativo, segura (exceto o host de status).
- Depois a **topologia**: o host só abre chamado se ainda existir caminho do root até um vizinho dele passando apenas por hosts UP. Por isso a redundância é respeitada (um FW com perna nos dois membros do core só é segurado se os dois caírem), e o comentário no evento informa quem cortou o caminho e o rack.
- Host sem links, host não encontrado no Zabbix ou erro de consulta: abre chamado (mesma regra de segurança da v1).

**Visualização para o atendimento:** **goDesk → Arquitetura** (para quem não é admin abre `godesk.topology.view`) mostra as arquiteturas em modo somente leitura: carrega o estado atual do Zabbix ao abrir e permite simular quedas clicando nos hosts, sem poder editar ou salvar. Funciona para qualquer usuário logado cujo role tenha o módulo goDesk liberado (**Users → User roles → Access to modules**). As telas de edição continuam restritas ao Super admin e nem aparecem no menu dos demais. O estado atual respeita as permissões do usuário: um host que ele não enxerga no Zabbix aparece como UP.

As localidades ficam em `/etc/zabbix/godesk/godesk-dependencies-v2.yaml` (caminho alterável com `GODESK_DEPENDENCIES_V2_FILE`), sincronizado pelo `godesk-client dependencies-v2` → `POST /dependencies-v2`. Exportar/Importar funcionam como na v1. O estado da localidade é lido com 3 chamadas à API do Zabbix por alerta (`host.get`, `problem.get`, `trigger.get`), independente do número de hosts.

### 10. (Opcional) Fluxos: decisão por condições, com poucas rules

Em vez de criar uma rule nova para cada variação ("host crítico liga", "fora do horário liga sempre", "informativo não abre"), a rule aponta para um **fluxo**, e o fluxo decide na hora do alerta.

1. Em **goDesk → Fluxos**, crie um fluxo e monte os blocos:
   - **Condição** (sim/não), com regras E/OU sobre o evento. Regras podem ser agrupadas: `(tag = Critico OU grupo começa com Core/) E fora do horário` (até 3 níveis).
   - **Condição múltipla** (se / senão se / senão): vários ramos, cada um com suas regras, testados em ordem. O primeiro que valer escolhe a saída; se nenhum valer, sai pelo "senão".
   - **Transformar texto**: cria variáveis `{var.nome}` a partir de um campo, com estas operações: extrair por regex (por exemplo, a interface do nome do trigger), maiúsculas, minúsculas, substituir, aparar espaços ou valor padrão quando vier vazio. As variáveis valem nas condições e nos textos dos blocos seguintes.
   - **Switch**, com um caminho por valor. Exemplo: `host.tag.Criticidade` = `Critico`, `Alta,Media` ou outro.
   - **Tabela**: a primeira linha que bater com um campo (ex: `host.group` = `POWERPLANT/*`) define várias colunas de uma vez (grupo operador, contrato, webhook do Teams...). Saídas *achou* / *não achou*.
   - **Definir campos**: urgência, impacto, grupo operador, operador, contrato, Teams (`teams_webhook` aceita vários, separados por vírgula; `teams_title` e `teams_message` personalizam o card), e-mail etc. e a **instrução** pro atendimento (ex: *"LIGAR para o cliente ({host})"*).
   - **Atualizar chamado** (escalonamento): veja abaixo.
   - **Texto no chamado**: escreve um texto (com variáveis) na **descrição** do chamado, visível ao solicitante, ou como **ação** interna ou visível. Exemplo: um procedimento padrão para aquele tipo de alerta.
   - **Ação no Zabbix**: comenta no evento, reconhece (ack), muda a severidade e/ou suprime o problema por X horas (Zabbix 6.2+). Roda no fim do alerta, só no modo ativo.
   - **Limitar repetição**: no máximo N eventos distintos com a mesma chave (padrão `{host}|{trigger}`) numa janela de X horas. Os primeiros saem por *dentro* e o excesso por *passou* (ligue, por exemplo, num Fim "não abrir"). O reenvio do mesmo evento mantém a decisão; em shadow o bloco só consulta, sem contar.
   - **Subfluxo**: executa outro fluxo como um bloco, para reaproveitar trechos (ex: "escalonamento padrão"). O que ele define vale para o fluxo que chamou. "Não abrir" dentro do subfluxo encerra tudo; qualquer outro fim volta e continua pela saída do bloco. Ciclos entre fluxos são recusados.
   - **E-mail**: para, cópia, assunto e corpo com variáveis, enviado no fim do alerta pelo SMTP do goDesk. Roda uma vez por evento (ou a cada reenvio, se marcado) e é independente do e-mail da rule.
   - **Nota**: caixa de texto no desenho para documentar o fluxo. Não se liga a nada e não muda a decisão.
   - **HTTP**: chama outro sistema depois de tratar o chamado (método, URL, cabeçalhos e corpo com variáveis; `{ticket.number}` é o número do chamado). Só no modo ativo, e o resultado aparece no Histórico.
   - **Fim**: abrir chamado, ou **não abrir** (só comenta no evento). Uma saída sem ligação também abre o chamado com o que já foi definido.
2. Em **Calendários**, cadastre por exemplo `comercial` (seg a sex, 08:00–18:00, feriados). Nas condições, use `calendar.comercial` "é falso" para pegar o que está fora do horário.
3. Use **🧪 Testar** com um problema real (ou valores digitados): a tela mostra o caminho, os campos definidos e se abre ou não. É a mesma decisão do goDesk.
4. Em **goDesk → Rules**, preencha o **Fluxo** da rule e o **Modo do fluxo**:
   - **ativo**: o fluxo decide.
   - **shadow**: a rule fixa decide, e o fluxo só registra no log o que faria (`[flow-shadow] ... caminho: ... | definiria: ...`).

Campos disponíveis nas condições e nos textos (`{campo}`):

| Campo | O que é |
|---|---|
| `host`, `host.name`, `host.id` | host do alerta (nome técnico, visível, id) |
| `host.group` | grupos do host (vários valores) |
| `host.tag.<nome>`, `event.tag.<nome>` | tags do host e do evento |
| `trigger`, `severity`, `severity.level` (0–5), `value`, `status`, `event.kind` (`problem`/`recovery`) | dados do evento |
| `event.age` (minutos desde o início), `event.resends` (quantas vezes o alerta já chegou antes; 0 = primeira), `event.acked_by_user` (reconhecido por alguém do atendimento), `event.acknowledged` (por qualquer um, inclusive o goDesk) | escalonamento |
| `rule`, `cliente`, `equipe`, `ticket.exists`, `ticket.status`, `ticket.number` | contexto do goDesk |
| `calendar.<nome>`, `now.weekday`, `now.hour`, `now.time`, `now.date` | horário |
| `set.<campo>` | valor já definido antes no próprio fluxo |
| `var.<nome>` | variável criada pelo bloco Transformar texto |
| `host.inventory.<campo>` | inventário do host (`location`, `contact`, `os`, `site_city`...) |
| `host.macro.<NOME>` | macro definida no próprio host (`host.macro.SITE` = `{$SITE}`) |
| `item:<chave>` | último valor de outro item do mesmo host (ex: `item:ups.status`, `item:icmpping`) |
| `host.problems`, `host.problems.<nível>` | quantos problemas ativos o host tem agora (todos, ou com severidade ≥ nível; o do próprio alerta conta) |
| `group.problems.<grupo>` | quantos problemas ativos há nos hosts de um grupo (aceita `*`, ex: `group.problems.POWERPLANT/*`) |

Operadores das regras: igual, diferente, contém, corresponde (`*`), está na lista, preenchido/vazio, maior/menor, verdadeiro/falso, **começa com**, **termina com**, **regex** (sem diferenciar maiúsculas; sintaxe RE2, sem lookahead) e **entre** (`30..60` para números; `22:00..06:00` para horário, atravessando a meia-noite quando o início é maior que o fim).

Nos textos, `{campo|json}` escapa o valor para dentro de uma string JSON (corpo do bloco HTTP) e `{campo|url}` codifica para URL. As tags do host (`host.tag.*`) incluem as herdadas dos templates.

**Escalonamento** (bloco **Atualizar chamado**): configure na action do Zabbix passos que **reenviam** o alerta a cada X minutos. A cada reenvio com o chamado já aberto, o fluxo roda de novo e o bloco pode mudar urgência, impacto, prioridade, grupo operador ou operador, registrar uma nota (invisível para o solicitante) e avisar no Teams. Por padrão, cada bloco roda **uma vez por evento**; marque *repetir* para rodar a cada reenvio. Exemplo: Condição `event.age ≥ 30` E `event.acked_by_user` é falso → Atualizar chamado (urgência Crítica, grupo N2, Teams). Com `repeat_update` = não (bloco Definir campos), o goDesk para de registrar *"Recebemos novamente o alerta..."* no chamado a cada reenvio. O `event.acked_by_user` ignora o ack que o próprio goDesk faz ao abrir o chamado (identificado pelas mensagens "Chamado ...").

**Histórico**: **goDesk → Histórico de fluxos** mostra cada alerta que passou por um fluxo (ativo, shadow ou com erro): caminho, campos definidos, escalonamento, HTTP e o que o goDesk fez. Os dados ficam no servidor goDesk (`/var/lib/godesk/godesk-flows-history.jsonl`, últimas ~5000 execuções, alterável com `GODESK_FLOWS_HISTORY_FILE`) e chegam no módulo por `godesk-client flows-history` → `GET /flows/history`. Só Super admin. O estado por evento (reenvios e escalonamentos já feitos) fica em `/var/lib/godesk/godesk-flows-state.json` (`GODESK_FLOWS_STATE_FILE`) e é limpo depois de 7 dias.

**Para o atendimento**: **goDesk → Fluxos** (para quem não é admin) mostra os fluxos em modo somente leitura, com o 🧪 Testar. Funciona para qualquer usuário cujo role tenha o módulo goDesk liberado, e o teste usa as permissões de host desse usuário.

Regras do fluxo:
- O que o fluxo define **sobrescreve** a rule, inclusive o que vier por tag do Zabbix. Um texto que resolve vazio não apaga o valor da rule.
- A **instrução** é gravada no chamado como ação **invisível pro solicitante** e aparece em destaque no card do Teams. **Não** vai no e-mail do cliente.
- **Não abrir** só vale na abertura. A atualização e a normalização de um chamado já aberto seguem normais.
- **Atualizar chamado** só vale quando o alerta volta e o chamado já existe. Na abertura, o bloco é ignorado.
- **Texto no chamado** (ações) e **Ação no Zabbix** rodam na abertura e, quando o alerta volta, **uma vez por evento**, a não ser que o bloco esteja marcado para repetir. O texto na **descrição** só entra na abertura.
- O ack feito pelo fluxo usa o usuário do goDesk e não conta como "reconhecido pelo atendimento" (`event.acked_by_user`).
- Os dados do Zabbix só são consultados se o fluxo chegar num bloco que use esses campos, e cada campo no máximo uma vez por alerta: 1 `host.get` (tags, grupos, inventário, macros), 1 `event.get`, 1 `item.get` por chave de item e 1 `problem.get` por contagem.
- Se der erro (fluxo inexistente, arquivo inválido), a rule segue fixa, como se não tivesse fluxo. Isso conta em `flows_errors_total`. Outras métricas: `flows_evaluated_total`, `flows_skipped_total` e `flows_shadow_evaluated_total`.

Os fluxos ficam em `/etc/zabbix/godesk/godesk-flows.yaml` (alterável com `GODESK_FLOWS_FILE`), gravado em JSON indentado (JSON é YAML válido). O arquivo é validado pelo próprio goDesk antes de salvar (`godesk-client flows-check`) e sincronizado por `godesk-client flows` → `POST /flows`.

## Instalação manual (sem apt)

Use [install.sh](install.sh) — compila/copia os arquivos na mão, com as mesmas opções (módulo, binário, configs, serviço systemd). Útil se o host não tem acesso ao repositório APT.

## Remover o goDesk

[uninstall.sh](uninstall.sh) remove tudo do goDesk da máquina: serviço (inclusive o `/etc/systemd/system/godesk.service` de instalações manuais antigas), pacotes apt, binários em `/usr/lib/zabbix/alertscripts` (qualquer nome começando com `godesk`), módulo do frontend, `/etc/zabbix/godesk`, `/var/log/godesk`, `/var/lib/godesk`, repositório apt e processos que sobraram.

```bash
sudo ./uninstall.sh          # simulação: só lista o que encontrou
sudo ./uninstall.sh --yes    # remove (backup antes em /root/godesk-backup-*.tar.gz)
sudo ./uninstall.sh --yes --keep-config --keep-repo   # limpar uma instalação antiga e reinstalar pelo apt mantendo rules/fluxos/tokens
```

Antes, desabilite o módulo em **Administration → General → Modules**; o media type e as actions ficam no banco do Zabbix e são removidos pela UI.

## Empacotamento e releases

Detalhes de como os `.deb` são gerados e publicados (chave GPG, GitHub Actions, GitHub Pages) em [packaging/README.md](packaging/README.md).
