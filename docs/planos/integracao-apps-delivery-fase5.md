# Integração com Apps de Delivery: Plano da Fase 5 (Conciliação dos repasses e conector Open Delivery)

> **Desenho:** `docs/specs/2026-12-11-integracao-apps-delivery-design.md` (§2 não-metas, §3 Opção C, §6 camada de conectores, §10 item 5).
> **Base:** Fases 1 a 4 concluídas (`docs/planos/integracao-apps-delivery-fase1.md` a `-fase4.md`). A API própria recebe pedidos, o painel opera, o ERP avisa o app por webhook e a homologação é feita em modo teste.
> **Branch:** `feature/integracao-apps-delivery`.
> **Status:** aprovado pelo Guilherme em 12/12/2026 ("Aprovo assim"): **5A concluída em 13/12/2026** (seção 7), sem push e sem merge; 5B planejada, aguardando um app do padrão e acesso à sandbox. Pergunta 1 sem resposta: seguem os dois modos da D58.
>
> **A Fase 5 tem duas partes independentes, com valor e risco diferentes:**
> - **5A, Conciliação dos repasses:** conferir o que cada app repassa (comissão, taxas, líquido, data) contra o que foi vendido, e lançar comissão e transferência no financeiro. Vale para os apps locais assim que entrarem em produção.
> - **5B, Conector Open Delivery:** o ERP no papel de *Software Service* do padrão da Abrasel, para apps como 99Food e Keeta, sem que eles implementem a nossa API.
>
> **Recomendação:** executar a 5A agora e deixar a 5B planejada, para executar quando houver um app do padrão interessado na região e acesso à sandbox (pergunta 2).

**Para quem executa:** as convenções das Fases 1 a 4 continuam valendo:
- estrutura Laravel 10;
- testes com o PHP do host contra o MySQL do Sail, no banco `testing_apps_delivery`;
- commit por tarefa, com os arquivos listados por nome;
- Pint;
- sem push;
- `Http::fake()` em toda chamada de saída.

## 1. Fatos do código e do padrão que este plano usa

| # | Fato | Onde |
|---|---|---|
| F1 | **Contabilização atual (D25 da Fase 2):** a venda do pedido do app sai no "Retirado" pela forma do canal (fora da gaveta). No fechamento da sessão, a receita é lançada **já paga** na conta financeira da forma, a "A receber – <app>". O saldo dessa conta é o que o app deve à loja. Hoje o repasse é uma transferência manual dela para o banco, e a comissão não é lançada. | `ContabilizacaoFechamentoService`, Fase 2 §D25 |
| F2 | O valor da venda é o total do pedido sem a taxa de entrega, que é do app (`venda_valor_total`). Em `pedidos_externos` ficam `valor_subtotal`, `valor_desconto`, `taxa_entrega_app` e `valor_pago_online`. | `FinalizadorVendaPedidoExterno:113`, migration `2026_12_11_170500` |
| F3 | **Precedente de recebível:** a `LiquidacaoRecebiveisService` liquida o recebível da maquininha com a entrada do bruto e a taxa (MDR) como despesa separada, na mesma conta e data, fora da sessão. `MovimentacaoService::transferir/reverter` fazem a transferência entre contas e o estorno. | `app/Services/Financeiro/` |
| F4 | O nome `repasses` já existe: é o repasse da folha de ponto (`repasses`, `lancamentos.repasse_id`). As tabelas novas precisam de outro nome. | migration `2026_10_13_200018` |
| F5 | A API própria só aceita pedido pago online (`pago_online` = true). Não existe pagamento na entrega. | `ArmazenarPedidoParceiroRequest:56` |
| F6 | O canal já tem `conector` (`api_propria`) e a interface `ConectorCanal` (hoje só `catalogo()`), pensada no desenho para receber o Open Delivery. | `canais_integracao`, `app/Services/Integracao/Conectores/` |
| F7 | A saída (outbox, ordem por pedido, retentativas, reenvio) é genérica sobre `integracao_mensagens`. O envio HTTP está no `EnviadorDeWebhook`. | Fase 3 |
| F8 | **Open Delivery 1.7.1** (03/08/2026), OpenAPI 3.0.3 em `github.com/Abrasel-Nacional/opendelivery`:<br>• O **ERP (Software Service)** hospeda `GET /v1/merchant` (cardápio), `GET /v1/merchant/{id}/status` e o webhook de eventos.<br>• O **app (Ordering Application)** hospeda `POST /oauth/token` (client_credentials, credenciais **emitidas pelo app por loja**), `GET /v1/events:polling` + `POST /v1/events/acknowledgment`, `GET /v1/orders/{id}` e as ações `confirm`, `preparing`, `readyForPickup`, `dispatch`, `requestCancellation`, `acceptCancellation` e `denyCancellation`.<br>• Webhook assinado com `X-App-Signature` (HMAC-SHA256 do corpo, chave = client secret).<br>• O item referencia o cardápio por `externalCode`.<br>• **Não há API de conciliação na 1.7.1.** A "Conciliação financeira" aparece só no site e na versão beta.<br>• A especificação tem **caminhos inconsistentes**, a validar na sandbox (`developer.opendelivery.com.br`): webhook de pedido `/newEvent` × `/orderUpdate`, atualização do cardápio `/merchantUpdate` × `/v1/menuUpdated`, e `CANCELLED_DENIED` × `CANCELLATION_REQUEST_DENIED`. | abrasel-nacional.github.io/opendelivery |
| F9 | Apps que concluíram a integração Open Delivery: 99Food e Keeta (notícia de 10/11/2025). A Keeta está em fase inicial em Santos e São Vicente (SP). | opendelivery.com.br |

---

# Parte 5A: Conciliação dos repasses

## 2A. Decisões (aprovar antes de executar)

| # | Decisão | Proposta |
|---|---|---|
| **D56** | **Condições comerciais no canal** (nova seção "Repasse" no form do canal):<br>• comissão em % sobre o valor da venda;<br>• taxa fixa por pedido (R$, opcional);<br>• prazo do repasse em dias depois do pedido, ou dia da semana fixo;<br>• plano de despesa da comissão (por exemplo "Comissão de apps de delivery");<br>• conta bancária onde o repasse costuma cair.<br>Com isso, o ERP calcula para cada pedido concluído a **previsão**: comissão, líquido e data esperada. | ✅ adotar |
| **D57** | **Repasse como lote conferido:** tabela `integracao_repasses` (o nome `repasses` já é da folha de ponto, F4), com:<br>• canal, período, data do crédito e conta de destino;<br>• valor bruto, comissão, outras taxas, ajustes e líquido, informados conforme o extrato do app;<br>• anexo do extrato (PDF ou planilha);<br>• status `rascunho`, `confirmado` ou `estornado`.<br>Cada pedido conferido vira uma linha em `integracao_repasse_itens` (pedido externo, id externo, bruto, comissão e líquido informados, situação). O `pedidos_externos` ganha `repasse_id`. | ✅ adotar |
| **D58** | **Montagem do repasse:**<br>• "Novo repasse" com canal e período.<br>• O ERP pré-carrega os pedidos **reais** concluídos no período ainda sem repasse, com a previsão da D56.<br>• Há dois modos, e o usuário escolhe:<br>  1. **Por totais:** digita bruto, comissão, taxas e líquido do extrato. É o modo mínimo e funciona com qualquer app.<br>  2. **Por planilha:** importa CSV/XLSX do app, com mapeamento de colunas salvo no canal (id do pedido, bruto, comissão, líquido). Cada linha é casada pelo `id_externo`. | ✅ adotar (formato depende da pergunta 1) |
| **D59** | **Divergências, mostradas antes de confirmar:**<br>• pedido do extrato que não existe no ERP;<br>• pedido cancelado ou recusado no ERP e cobrado ou pago pelo app;<br>• bruto do app diferente da venda (> R$ 0,01). Exemplo: desconto patrocinado pelo app, que o app paga à loja;<br>• comissão diferente da prevista;<br>• pedido concluído no período que ficou fora do extrato. Esse fica pendente para o próximo repasse, sem bloquear.<br>As quatro primeiras exigem tratamento antes de confirmar:<br>• **aceitar como ajuste**, lançado como receita "Ajuste de repasse de app" ou como despesa, no plano configurado;<br>• **ou tirar do repasse**. | ✅ adotar |
| **D60** | **Confirmação**, numa transação e com lock no repasse e nos pedidos:<br>• **Comissão e taxas:** um título a pagar **já pago**, no plano da D56, debitado da conta "A receber – <app>" na data do crédito.<br>• **Ajustes:** lançados como na D59, na mesma conta.<br>• **Líquido:** transferido da "A receber – <app>" para a conta de destino na data do crédito (`MovimentacaoService::transferir`).<br>• **Pedidos:** os incluídos ficam marcados com `repasse_id`.<br>• **Resultado:** o saldo da "A receber – <app>" passa a ser exatamente o bruto dos pedidos ainda não repassados. Isso é conferido e mostrado.<br>**Estornar** desfaz tudo: reverte a transferência, estorna os títulos e solta os pedidos. Repasse confirmado não se edita; para corrigir, estorna e refaz, como no lançamento pago (memória do financeiro). | ✅ adotar |
| **D61** | **Acompanhamento:**<br>• **Tela "Repasses dos apps"** (grupo Financeiro), com a lista dos repasses.<br>• **Quadro "A receber dos apps"** por canal: pedidos sem repasse (quantidade, bruto, líquido previsto), quanto já passou da data prevista, o último repasse e o saldo da conta "A receber – <app>" × o bruto pendente (diferença = alerta).<br>• **Aviso de atraso:** o comando diário `integracao:avisar-repasses-atrasados` notifica os gestores quando há pedidos com mais de 3 dias além da data prevista. Uma notificação por canal por dia. | ✅ adotar |
| **D62** | **Permissões:** `ViewAny/View/Create/Update/Delete:IntegracaoRepasse` mais `Confirmar` e `Estornar`, por seed (sem `shield:generate`). Por padrão ficam com Admin e o papel do financeiro. | ✅ adotar |

**Fora da 5A:**
- casar o crédito do repasse com o extrato bancário importado (`ExtratoBancarioItem`);
- endpoint para o app enviar o extrato de repasse pela API;
- repasse do Open Delivery, porque o padrão ainda não tem API de conciliação (F8).

Os dois primeiros ficam para quando o volume justificar.

**Pergunta 1 (D56/D58):** você já sabe como os dois apps locais pagam? Por exemplo: semanal ou por pedido, qual a comissão e o que enviam (PDF, planilha ou só o painel deles). Se ainda não souber, sigo com os dois modos da D58. O modo por totais funciona com qualquer app, e a planilha tem colunas configuráveis.

## 3A. Dados (migrations da 5A)

1. `canais_integracao`:
   - `comissao_percentual` decimal(5,2) nullable;
   - `taxa_fixa_pedido` decimal(10,2) nullable;
   - `repasse_prazo_dias` smallint nullable;
   - `repasse_dia_semana` tinyint nullable;
   - `plano_despesa_comissao_id` FK nullable com `nullOnDelete`;
   - `conta_destino_repasse_id` FK nullable com `nullOnDelete`;
   - o mapeamento de colunas da planilha fica em `configuracoes['repasse_colunas']`.
2. `integracao_repasses`:
   - `canal_id` FK;
   - `periodo_inicio` e `periodo_fim` date;
   - `data_credito` date;
   - `conta_destino_id` FK;
   - `valor_bruto`, `valor_comissao`, `valor_taxas`, `valor_ajustes` e `valor_liquido` decimal(10,2);
   - `modo` (`totais` ou `planilha`);
   - `status`;
   - `arquivo` nullable;
   - `observacoes`;
   - `confirmado_por`, `confirmado_em`, `estornado_por`, `estornado_em` e `motivo_estorno`;
   - timestamps;
   - índice `(canal_id, status)`.
3. `integracao_repasse_itens`:
   - `repasse_id` FK com `cascadeOnDelete`;
   - `pedido_externo_id` FK nullable;
   - `id_externo`;
   - `valor_bruto`, `valor_comissao` e `valor_liquido` informados;
   - `valor_venda` (snapshot do ERP);
   - `situacao` (`conferido`, `divergente`, `nao_encontrado`, `cancelado_cobrado` ou `ajustado`);
   - `tratamento` nullable;
   - índice `(repasse_id, situacao)`.

   Os nomes de índice são curtos e explícitos (memória do limite de 64 caracteres).
4. `pedidos_externos`: `repasse_id` FK nullable com `nullOnDelete` e índice.
5. Seed das permissões da D62.

## 4A. Tarefas

### Tarefa 1: Dados, models e previsão (D56, D57)
- Migrations acima.
- Models `IntegracaoRepasse` e `IntegracaoRepasseItem`, com casts, relações e factories.
- Relações em `CanalIntegracao` e `PedidoExterno`, mais o scope `semRepasse()`.
- `App\Services\Integracao\Repasses\PrevisaoRepasse`: para um pedido externo real concluído, calcula comissão, taxa fixa, líquido e data prevista a partir do canal.
- **Testes:** cálculo com %, com taxa fixa e com os dois; prazo em dias × dia da semana; pedido de teste e pedido cancelado ficam fora.
- **Commit:** `Integração apps: dados e previsão dos repasses`.

### Tarefa 2: Montagem, conferência e confirmação (D58 a D60)
- `MontadorRepasse`: pré-carrega os pedidos do período; no modo por totais, compara os totais informados com os pedidos; no modo por planilha, lê CSV ou XLSX pelo mapeamento do canal (com `openspout/openspout`, que já está no `composer.lock`; sem pacote novo) e casa as linhas por `id_externo`. Gera os itens com situação e divergências.
- `ConfirmacaoRepasse::confirmar()` e `estornar()`, nos moldes da F3, com lock e transação:
  - título da comissão e das taxas, pago na conta "A receber – <app>";
  - ajustes;
  - transferência do líquido para a conta de destino;
  - `repasse_id` nos pedidos.
- Bloqueia a confirmação com divergência não tratada, conta "A receber" não configurada ou soma que não fecha (bruto − comissão − taxas ± ajustes ≠ líquido).
- **Testes:**
  - repasse sem divergência: lançamentos, transferência, saldo final da conta e pedidos marcados;
  - cada tipo de divergência da D59;
  - ajuste a favor e contra;
  - estorno, que deixa saldos e pedidos como antes;
  - dois repasses não pegam o mesmo pedido, nem em corrida;
  - planilha com coluna faltando dá erro claro.
- **Commit:** `Integração apps: conferência e confirmação de repasses`.

### Tarefa 3: Telas e acompanhamento (D56, D61, D62)
- Seção "Repasse" no form do canal (D56).
- Resource `IntegracaoRepasseResource` (`app/Filament/Resources/RepassesApps/`), no grupo Financeiro:
  - **criação em etapas:** canal e período → modo (totais ou planilha com anexo) → conferência com as divergências e o tratamento de cada uma → confirmar;
  - **visualização:** itens e lançamentos gerados;
  - **ações:** Confirmar e Estornar (com motivo), com `->authorize()` explícito.
- Página ou widget "A receber dos apps" (D61), no padrão dos dashboards Filament (memória dos dashboards).
- Comando `integracao:avisar-repasses-atrasados`, diário, com a notificação e o dedupe.
- Policy, seed de permissões e testes de autorização.
- **Testes Filament:** criar repasse por totais e por planilha, ver as divergências, confirmar, estornar, o quadro e o aviso.
- **Commit:** `Integração apps: telas de repasses e a receber dos apps`.

### Tarefa 4: QA, revisão, manual e registro
- QA no navegador, no banco de cópia: canal com comissão de 12%, pedidos concluídos, repasse por totais e por planilha com um pedido divergente, confirmação e conferência do saldo da conta "A receber", e estorno.
- Revisão pelo `laravel-reviewer` e correções.
- Seção "Repasses dos apps" no manual da gerência (regerar o PDF).
- Registro na §7.
- **Commit:** `Integração apps: resultado da Fase 5A`.

---

# Parte 5B: Conector Open Delivery

## 2B. Decisões (aprovar antes de executar; validar na sandbox)

| # | Decisão | Proposta |
|---|---|---|
| **D63** | **Papel e versão:** o ERP é *Software Service* do Open Delivery **1.7.1**. O canal ganha `conector = open_delivery`, e todo o resto continua igual: pedido externo, painel, venda no Retirado, outbox, modo teste e homologação. | ✅ adotar |
| **D64** | **Credenciais por canal**, criptografadas: URL base do app, `client_id`, `client_secret`, `merchantId` do app e `appId`. O token OAuth2 (`client_credentials`) fica em cache até expirar e é renovado no 401. As credenciais são emitidas **pelo app** para a loja (F8). | ✅ adotar |
| **D65** | **Entrada de pedidos: webhook mais polling de segurança.**<br>• **Webhook:** rota pública `POST /api/open-delivery/v1/{canal}/...`, nos dois caminhos possíveis (F8). Valida `X-App-Signature` e responde 200 na hora. O processamento vai para `dispatchAfterResponse`.<br>• **Polling:** `integracao:open-delivery-eventos` a cada minuto, com `GET /v1/events:polling` e `acknowledgment`. Cobre webhook perdido. Sem worker de fila em produção, o limite é o cron de 1 minuto.<br>• **Dedupe:** por `eventId` em `integracao_mensagens` (entrada). | ✅ adotar |
| **D66** | **Tradução do pedido:**<br>• `GET /v1/orders/{id}` → `ConectorOpenDelivery::traduzirPedido()` → o mesmo formato neutro que o `POST /pedidos` gera → `CriadorDePedidoExterno`, com as mesmas regras e alertas.<br>• Os itens e opções casam por `externalCode`, que o ERP publica no cardápio com os próprios IDs.<br>• Aceita **só** `DELIVERY` com `deliveredBy = MARKETPLACE`, ou `TAKEOUT`, e pagamento **todo pré-pago** (`payments.pending = 0`), igual à API própria (F5). | ✅ adotar |
| **D67** | **Pedido que o ERP não consegue aceitar:**<br>• casos: produto desconhecido, pagamento pendente, entrega pela loja, pedido agendado ou de salão;<br>• no Open Delivery não existe 422 síncrono: o app já mostrou o pedido ao cliente;<br>• o ERP pede o cancelamento na hora (`requestCancellation`, código de problema do sistema), registra a mensagem e notifica os gestores, para o cliente não ficar esperando;<br>• é a única exceção à regra "não há recusa automática" do desenho, e só vale para pedido que nem entra no ERP. | ✅ adotar |
| **D68** | **Saída mapeada para as ações do app** (pelo outbox, com a mesma ordem e as mesmas retentativas, num enviador do conector):<br>• `aceito` → `confirm` (com `orderExternalCode` = número do pedido no ERP);<br>• `em_preparo` → `preparing`;<br>• `pronto` → `readyForPickup`;<br>• `recusado` → `requestCancellation`;<br>• `retirado` não tem ação (quem retira é o entregador do app, que avisa por evento `PICKED_UP`/`DISPATCHED`).<br>Os eventos do app atualizam o pedido externo:<br>• `CANCELLATION_REQUESTED` passa pela regra da D26, e o ERP responde com `acceptCancellation` ou `denyCancellation`;<br>• `CANCELLED` cancela no ERP;<br>• `CONCLUDED` e `DELIVERED` só registram. | ✅ adotar |
| **D69** | **Cardápio e loja hospedados pelo ERP:**<br>• `GET /api/open-delivery/v1/{canal}/merchant` com `ConectorOpenDelivery::catalogo()` (menus, categorias, `itemOffers`, `optionGroups`, disponibilidade), autenticado por `X-API-KEY`, que é o token do canal;<br>• `GET .../merchant/{id}/status` com o `SituacaoLojaService`;<br>• mudanças de cardápio e loja (o `VigiaDoCanal` da Fase 3) avisam o app pela notificação de atualização do merchant;<br>• **risco:** o padrão não tem preço "média" ou "maior" de pizza de vários sabores. Proposta: sabores como `optionGroup` com preço por diferença, e o ERP recalcula pelo `tipo_preco` com o alerta `divergencia_preco` (D2 do desenho). Validar na sandbox. | ⚠️ adotar e validar |
| **D70** | **Homologação:**<br>• sandbox `developer.opendelivery.com.br`, com um canal Open Delivery em modo teste (D45 a D51 valem igual);<br>• o desenvolvimento usa `Http::fake()` com exemplos tirados do OpenAPI 1.7.1;<br>• os caminhos inconsistentes (F8) são resolvidos na sandbox antes do primeiro pedido real. | ✅ adotar |

**Fora da 5B:**
- *Logistic Service* (entrega pela loja);
- pedidos `INDOOR` e agendados;
- pagamento na entrega;
- Open Delivery 2.0 (ainda em RC);
- conciliação pelo padrão.

**Pergunta 2:** faço a 5B agora, contra a especificação e com testes simulados, ou só quando houver um app do padrão interessado na região e acesso à sandbox? Recomendo esperar. Hoje só 99Food e Keeta concluíram a integração, a Keeta em fase inicial no litoral de SP. Sem sandbox, os caminhos inconsistentes da especificação (F8) viram retrabalho.

## 4B. Tarefas (resumo; detalho ao iniciar a 5B)
5. **Cliente Open Delivery:** credenciais no canal (D64), token com cache, cliente HTTP com `Http::fake` nos testes e rotas públicas com verificação de assinatura e `X-API-KEY`.
6. **Cardápio e loja (D69):** `ConectorOpenDelivery::catalogo()`, status e aviso de atualização, com teste de contrato contra os schemas do OpenAPI 1.7.1 baixado para `docs/api/open-delivery-1.7.1.yaml`.
7. **Entrada (D65 a D67):** webhook, polling com `acknowledgment`, dedupe, tradução e cancelamento automático do pedido que não entra.
8. **Saída (D68):** enviador do conector no outbox e eventos de cancelamento.
9. **Sandbox, QA, revisão, manual e registro.**

## 5. Deploy (quando for a hora)
- **5A:**
  1. `migrate` (4 migrations mais o seed das permissões);
  2. `config:cache` e reinício do PHP;
  3. o cron já roda o comando novo;
  4. em cada canal: preencher a seção "Repasse" e conferir se a forma do canal aponta para a conta "A receber – <app>".
- **5B:**
  1. `migrate`;
  2. credenciais do app no canal;
  3. cadastrar o webhook no portal do app (`merchantOnboarding`).

## 6. Riscos
- **Formato dos extratos:** sem saber como os apps locais pagam, o modo por planilha pode precisar de ajuste no primeiro repasse real. O modo por totais não depende disso.
- **Repasse antes da contabilização:** se a sessão de caixa ainda não foi contabilizada, a receita não está na conta "A receber" e a transferência deixaria o saldo negativo. A confirmação exige que os pedidos do repasse estejam em sessões já contabilizadas, e senão avisa quais sessões faltam.
- **Open Delivery:** a especificação tem inconsistências (F8) e não tem preço de pizza de vários sabores (D69). Mitigação: sandbox antes de qualquer produção.

## 7. Resultado da execução

### 5A: Conciliação dos repasses (concluída em 13/12/2026)

**Commits** (depois da aprovação `257098429`):

| Commit | Conteúdo |
|---|---|
| `d7b0fcf51` | Tarefa 1: 4 migrations, models, enums e `PrevisaoRepasse` (comissão em centavos; data prevista por prazo, por dia da semana ou pelos dois) |
| `b132b269d` | Tarefa 2: `MontadorRepasse` (totais e planilha CSV/XLSX), `LeitorPlanilhaRepasse`, `ConfirmacaoRepasse` (comissão e taxas, ajustes, transferência e estorno); `lancamentos.integracao_repasse_id` |
| `64bb08ba4` | Tarefa 3: Resource "Repasses dos apps" (wizard, conferência, Tratar, Confirmar, Estornar), quadro "A receber dos apps", `integracao:avisar-repasses-atrasados` (08:30), policy e permissões para Admin e Gerente (não existe papel Financeiro); salvar o canal não apaga mais as outras chaves de `configuracoes` |
| `8b66743d9` | QA: receita em dobro. Situação `ja_repassado` (exige justificativa para virar ajuste) e repasse sem pedido do ERP bloqueado |
| `2a9ee44a0` | Revisão: saldo exato em centavos (arredondamento de até R$ 0,01 vira ajuste automático, soma sem tolerância, venda recalculada no lock), parser recusa "1.234" ambíguo, crédito futuro bloqueado |
| `df1f9fb9e` | Revisão: planilha órfã, exclusão de confirmado travada no model, plano apagado vira pendência, limite de 5.000 linhas, estorno da contabilização bloqueado com repasse confirmado, aviso só marca depois de enviar |
| `832bb796b` | QA: linha "Total" ignorada, rascunho do mesmo período não é sobrescrito, textos, menu "Tratar" e pendentes listados |
| `f5d87ad28` | Manual da gerência: seção 10 "Repasses dos apps" (29 páginas, 12 capturas novas) |
| `d4a61e6e8` | Linhas do repasse sem carregamento tardio (500 ao usar ação antes de rolar) e quadro sem rolagem lateral |

**QA no navegador** (banco de cópia, canal AppX com 12% + R$ 0,99 e prazo de 7 dias, fechamento de caixa real contabilizado):
- antes da contabilização, a confirmação lista a sessão pendente e não lança nada;
- repasse por totais confirmado e estornado: títulos, transferência, `repasse_id` e saldos batem centavo por centavo, e voltam exatamente no estorno;
- repasse por planilha (CSV `;`, formato brasileiro, BOM, Windows-1252 e XLSX) com divergente, não encontrado e cancelado cobrado, tratados e confirmados;
- aviso de atraso no sino, sem repetir; console sem erros;
- depois das correções, o rascunho com linhas já repassadas e o repasse sem pedidos são bloqueados.

**Revisão** (`laravel-reviewer`): nenhum lançamento duplicado, estorno parcial, sinal trocado ou falha de lock. Achados: 2 importantes (deriva de centavos e parser ambíguo) e 6 menores, todos corrigidos com teste.

**Testes:** `tests/Feature/Integracao` com 453 testes; bateria ampla (integração, painel, atendimento, vendas, Stone, cortesia, fechamento, contabilização, movimentação, lançamentos, liquidação, contratos, prazos, débitos e extrato) com **1.297 testes OK**.

**Deploy da 5A:** `migrate` (8 migrations, incluindo o seed das permissões), `config:cache` e reinício do PHP; o cron já roda o aviso. Em cada canal: seção "Repasse" e a forma do canal com a conta "A receber – <app>" e o plano de receita.

### 5B: Conector Open Delivery
Não iniciada (aguarda app do padrão e acesso à sandbox).
