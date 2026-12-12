# Integração com Apps de Delivery: Plano da Fase 2 (Pedidos de entrada)

> **Desenho:** `docs/specs/2026-12-11-integracao-apps-delivery-design.md` (§5.2, §5.4, §6, §7, §11, §12).
> **Base:** Fase 1 concluída (`docs/planos/integracao-apps-delivery-fase1.md`). O catálogo publica os grupos `sabores`, `pergunta:{id}` e `adicionais`, e as opções `sabor:ID`, `pergunta_opcao:ID` e `adicional:ID`. Bordas de pizza viram pergunta da categoria.
> **Branch:** `feature/integracao-apps-delivery`.
> **Status:** aprovado pelo Guilherme em 11/12/2026 (D17 = a, cliente avulso; D20 = a, desconto rateado nas linhas). Em execução.
> **Escopo (desenho §10):**
> - `POST /pedidos` com idempotência e validação;
> - `GET /pedidos/{id_externo}`;
> - `POST /pedidos/{id_externo}/cancelamento`;
> - criação do pedido no ERP;
> - painel de pedidos (origem, aceitar com tempo estimado, recusar com motivo, pronto, retirado);
> - venda e caixa sem NFC-e;
> - alerta de aceite atrasado.
>
> **Fora desta fase:**
> - outbox e webhooks, inclusive o envio de `pedido.*` (Fase 3). Esta fase deixa o `status_externo` sempre atualizado para a Fase 3 só "publicar";
> - modo teste efetivo e OpenAPI (Fase 4).
>
> **Não entregar token de produção a parceiro antes da Fase 4.**

**Para quem executa:** antes de qualquer tarefa, leia as seções 1 a 4 deste plano e as seções 1 a 5 do plano da Fase 1. As convenções do plano da Fase 1 continuam valendo:
- estrutura Laravel 10;
- testes com o PHP do host contra o MySQL do Sail, em banco isolado (`testing_apps_delivery`), com `-d memory_limit=1G` para rodar pastas inteiras;
- commit por tarefa, com os arquivos listados por nome;
- Pint;
- sem push.

---

## 1. Fatos do código que este plano usa

Levantamento de 11/12/2026, feito por agente Explore com arquivo e linha.

| Tema | Fato | Onde |
|---|---|---|
| Gravar item | `LancamentoItemPedidoService::gravar(pedidoId, LinhaPrecificada)` faz, em transação: trava, `ItensPedido::create`, `gravarAdicionais`, consumo de relâmpago (só se o item tiver `item_pedido_promocao_id`) e **`TotaisPedidoService::recalcular`**. `LinhaPrecificada` tem construtor público. Dá para montar a linha com os valores do app sem passar pelo `PrecificadorService`. | `LancamentoItemPedidoService.php:287-304`, `LinhaPrecificada.php:21` |
| Precificador | `precificar()` recusa produto pausado (`ItemIndisponivelException`) e pergunta fora do mín/máx. Descarta em silêncio adicional fora da interseção dos sabores. Usa preço do balcão, e com promocional vigente mesmo com `comPromocoes=false`. `vendeNoCanal()` é `match` exaustivo em `CanalLancamentoEnum`. **Não serve para pedido externo.** | `LancamentoItemPedidoService.php:60-145, 567-681`, `PrecificadorService.php:242` |
| Sabores (JSON) | `[{produto_id, nome, percentual, rotulo, valor_unitario, valor_fatia, desconto_fatia, promocao_adicional_regra_id}]`. Percentuais e rótulos vêm de `Categoria::opcaoQuantidadeSabores(n)`; sem opção cadastrada, de `QuantidadeSabor::percentuaisIguais/rotulosPadrao`. `percentual` move estoque; `rotulo` vai para comanda e NF. | `PrecificadorService.php:367-396, 471-482`, `QuantidadeSabor.php:54-108` |
| Respostas (JSON) | `[{pergunta_id, pergunta, opcoes:[{id, nome, valor}]}]`. A cozinha acha a borda pela pergunta com "borda" no texto. | `LancamentoItemPedidoService.php:567-605`, `RoteadorProducao.php:530` |
| Totais | `recalcular()` aplica **combo antes** do retorno de INICIADO (vale até em rascunho) e depois cupom. Grava `pedido_valor_*` a partir das linhas. **Não existe desconto em nível de pedido.** Frete vem só da opção de entrega. | `TotaisPedidoService.php:35-81`, `TotaisPedido.php:29-61` |
| Reprecificação | `ItensPedido::recalcularValores()` reprecifica pelo balcão quando o item não tem promoção nem sabores. Quem chama: cortesia e o controller legado. | `ItensPedido.php:248-308`, `CortesiaService.php:139` |
| Edição | `AtenderPedido` só fica em leitura em ENTREGUE, FINALIZADO e CANCELADO. Nos outros status, o `PedidoProdutoSelector` grava no banco com preço do balcão e promoções. | `AtenderPedido.php:171,247`, `PedidoProdutoSelector.php:1203-1580` |
| Origem | `pedido_origem` é string. `PedidoOrigemEnum` tem o único `match` exaustivo, em `label()`. A fila "Novos" testa `= cardapio` em `PainelPedidos:394,434`, `ConfirmacoesPedidos:143` e `navigation.blade.php:68`. | `PedidoOrigemEnum.php` |
| Status | `pedido_status` é **ENUM do MySQL**: status novo exige migration e o `StatusPedidoParidadeTest`. Transições: confirmar (INICIADO→ABERTO), aceitar (ABERTO→PREPARANDO, imprime comanda, baixa estoque no observer), avançar, marcarEntregue, rejeitar (motivo `MotivoCancelamentoEnum` + observação), cancelar. `garantirQuePodeCancelar` recusa se houver `pedido_venda_id`. Com ator nulo não checa permissão. | `PedidoStatusService.php`, `PedidoObserver.php:27-68` |
| Sem opção de entrega | `pedido_opcaoentrega_id` nulo resulta em `exigeEntrega() = false`, `tipoAtendimento() = RETIRADA`, frete 0 e fluxo PRONTO → ENTREGUE. Uma opção nova vazaria para o cardápio público, para o `EntregaPagamentoPicker` e para a retirada do garçom. | `Pedido.php:157,494-527`, `CardapioService.php:240` |
| Cliente | `ClienteResolverService::resolverOuCriar` não exige celular, mas sem celular cria cliente a cada chamada. Com celular existente, **sobrescreve o nome do cadastro**. `cliente_avulso=true` é o precedente de "nome livre, fora das buscas". | `ClienteResolverService.php:39-188`, `AtendimentoMesaService:378` |
| Idempotência | Precedente: `PedidoMesaClienteService::enviar` consulta a chave antes, grava, e em `UniqueConstraintViolationException` lê de novo. | `PedidoMesaClienteService.php:53-133` |
| Venda | O pedido só chega a FINALIZADO por venda. Precedente automático: `StoneVendaAutomaticaService` (`resolverOuCriarVenda` usa a sessão se houver exatamente 1 aberta, senão cria venda órfã; `lancarPedido`, pagamento, `FinalizacaoVendaService::finalizar`, que põe FINALIZADO no pedido ENTREGUE). Venda órfã aparece pré-marcada ao abrir a próxima sessão. | `StoneVendaAutomaticaService.php:64-222`, `FinalizacaoVendaService.php:50-319` |
| PDV | A aba "Pedidos avulsos" lista pedidos não INICIADO, CANCELADO ou FINALIZADO. **O caixa poderia lançar o pedido do app com outra forma e emitir NFC-e.** O PDV lista `OpcoesPagamento::all()`. | `OperarVenda.php:1167-1204, 1497` |
| Caixa | `calcularEsperado` exclui só o haver (`opcaopag_haver_cliente`). Toda forma fora de cash, cartão e pix cai em `outros`, que entra no esperado e **aparece como falta** no total geral (não existe apurado de "outros"). | `FechamentoCaixaService.php:47-61,188`, `FechamentoCaixa.php:142-166`, `SaldoVenda.php:40` |
| Contabilização | Forma sem maquininha exige `plano_receita_id` + `conta_financeira_id` e gera título **já pago** na conta da forma. | `ContabilizacaoFechamentoService.php:79-81, 286-308` |
| NFC-e | Venda paga só com forma `opcaopag_envio_automatico_nfe=false` não é emitida por nenhum caminho automático e não entra em `pendente` (só no filtro manual "Sem NFC-e"). Os caminhos conferidos são PDV, job da Stone, `stone:conciliar-pedidos`, `nfce:reemitir-rejeitadas` e MCP. | `Venda.php:193-277`, `EmissaoNfeAutomaticaService` |
| Painel | Polling de 10 s. O beep toca quando `contarEntrada()` cresce. A comanda é impressa em ABERTO→PREPARANDO. O card mostra "Já pago" por `pedido_datahora_finalizado`. Os itens do `baseQuery` não carregam `item_pedido_respostas`. | `PainelPedidos.php:200-312,387-453,710-793`, `card.blade.php` |
| Comandos | `pedidos:zerar-iniciados` cancela **todo** INICIADO (manual). `ConfirmacoesPedidos::cancelar` cancela sem motivo e sem `PedidoStatusService`. | `ZerarPedidosIniciados.php`, `ConfirmacoesPedidos.php:60-80` |
| Alerta | Precedente: `cozinha:alertar-atrasos` (a cada 5 min, `Notification::send(ProducaoService::gestores())`, dedupe por `Cache::add`). `scopeParados` ignora INICIADO. | `CozinhaAlertarAtrasos.php`, `Kernel.php:170` |
| Factories | `PedidoFactory`, `OpcoesPagamentoFactory`, `SessaoCaixaFactory`, `VendaFactory` e `ItensPedidoFactory` estão **vazias**. Os testes criam à mão. Os helpers estão em `tests/Support/CenarioStone.php`, `CenarioCozinha.php` e `FechamentoCaixaServiceTest::setUp`. | `database/factories/` |

## 2. Decisões desta fase (aprovar antes de executar)

| # | Decisão | Recomendação |
|---|---|---|
| **D14** | **Origem e canal.** Novo `PedidoOrigemEnum::APP_PARCEIRO = 'app_parceiro'` (label "App de delivery"). O nome do app vem de `pedidos_externos.canal`. Criar `PedidoOrigemEnum::aguardamConfirmacao()` = [CARDAPIO, APP_PARCEIRO] e usá-lo nos 3 filtros da fila "Novos". | ✅ adotar |
| **D15** | **Status: nenhum status novo.** O mapa vai para o contrato (`StatusExternoPedido`, abaixo), sem migration de ENUM. | ✅ adotar |
| **D16** | **Sem opção de entrega** (`pedido_opcaoentrega_id = null`). O pedido segue o fluxo de retirada (PRONTO → "Retirado" → ENTREGUE), frete 0 e sem estágio EM TRANSPORTE. Não aparece no Painel do Entregador. A taxa de entrega do app fica só em `pedidos_externos.taxa_entrega_app` (desenho §6.3). | ✅ adotar (uma opção "Entrega pelo app" vazaria para 4 telas) |
| **D17** | **Cliente:** **(a)** criar um **cliente avulso** por pedido com o nome e o telefone do app (fora das buscas, sem renomear cadastro); **(b)** buscar pelo telefone e reaproveitar o cadastro, sem renomear; ou **(c)** pedido sem cliente. Telefones de app costumam ser mascarados ou temporários. | **(a)** |
| **D18** | **Preço do item = o que o app mandou.** A linha é montada à mão (`LinhaPrecificada`), sem `PrecificadorService` e sem promoções:<br>• `valor_unitario = preco_unitario`;<br>• adicionais e opções de pergunta com o `preco` enviado;<br>• sabores com `percentual` e `rotulo` da categoria e `valor_fatia` proporcional ao percentual.<br>Divergência com o preço atual do canal (regra do catálogo, tolerância R$ 0,01) vira alerta `divergencia_preco`, sem rejeitar. | ✅ adotar (desenho §5.2) |
| **D19** | **Validação, com 422 (o app corrige na integração):**<br>• produto inexistente ou sem vínculo **ativo** no canal;<br>• sabor que não é da mesma categoria, não está habilitado no canal ou dá quantidade fora de `quantidades_permitidas`;<br>• opção de pergunta que não é da pergunta, ou pergunta com escolhas fora do mín/máx;<br>• adicional fora da interseção dos sabores;<br>• opção com `quantidade > 1`;<br>• `Σ itens ≠ subtotal`, `subtotal − desconto + taxa_entrega ≠ total` ou `pagamento.valor ≠ total`.<br>**Não** causam 422 (entram com alerta): produto pausado (`produto_pausado`) e estoque (não valida; a baixa segue no preparo). | ✅ adotar |
| **D20** | **Desconto do app:** **(a)** ratear `valores.desconto` nas linhas (`item_pedido_desconto`), proporcional ao valor de cada uma, para que **total do pedido = subtotal − desconto** (o que o cliente pagou, sem a taxa); **(b)** gravar os itens cheios e guardar o desconto só em `pedidos_externos`. A venda e o caixa mostram o total do pedido. Quem banca o desconto (app ou loja) é assunto da conciliação, fora da v1. | **(a)** |
| **D21** | **Sem promoções do ERP em nenhum caminho posterior:**<br>• `TotaisPedidoService::recalcular` pula combo e cupom para `APP_PARCEIRO`;<br>• `ItensPedido::recalcularValores` congela o preço de item de pedido externo;<br>• `CortesiaService` recusa pedido externo;<br>• `AtenderPedido` abre **somente leitura** para pedido externo (itens e preço vêm do app; ajustes viram recusa ou cancelamento). | ✅ adotar |
| **D22** | **Ciclo no painel**, com rótulos para origem app:<br>• **Aceitar**: INICIADO→ABERTO via `confirmar`; modal com tempo estimado, padrão `tempo_preparo_minutos` do canal, gravado em `pedidos_externos`;<br>• **Iniciar preparo**: ABERTO→PREPARANDO, como hoje (comanda e baixa de estoque);<br>• **Pronto**: como hoje;<br>• **Retirado**: PRONTO→ENTREGUE, que dispara a venda (D23);<br>• **Recusar**: `rejeitar`, com motivo obrigatório.<br>Card: etiqueta com o nome do canal, selo "Pago no app" e alertas (divergência, pausado, cancelamento solicitado). | ✅ adotar |
| **D23** | **Venda criada no "Retirado"**, no molde da Stone: venda na sessão aberta (ou órfã se houver 0 ou 2+), itens via `lancarPedido`, pagamento com a forma do canal pelo total, `FinalizacaoVendaService::finalizar` (o pedido vira FINALIZADO) e **sem** chamar a emissão de NFC-e. Antes disso não há venda, então recusar e cancelar seguem o fluxo normal (sem `jaPago`). Se a criação da venda falhar, o pedido fica ENTREGUE sem venda e aparece em Pendências. Um comando `integracao:finalizar-pedidos` tenta de novo. | ✅ adotar |
| **D24** | **Forma de pagamento do canal "fora do caixa".** Coluna nova `opcoes_pagamentos.opcaopag_fora_do_caixa`. Uma forma marcada fica:<br>• fora do esperado do fechamento (mesmo tratamento do haver em `calcularEsperado`, `calcularReceitaVendas` e no relatório) e aparece numa linha informativa "Recebido nos apps";<br>• fora das listas do PDV, do cardápio e do `EntregaPagamentoPicker`.<br>A tela do canal ganha o botão **Criar forma do canal**, que cria "Online – <canal>" com `desc_nfe others`, sem NFC-e automática, sem aparecer no cardápio e não confirmável no pedido. | ✅ adotar |
| **D25** | **Contabilização sem código novo:** cadastrar uma conta financeira "A receber – <app>" e o plano de receita na forma do canal. O fechamento lança a receita como paga **nessa conta**, que funciona como saldo a receber do app. Quando o app repassa, faz-se uma transferência dela para o banco. | ✅ adotar (conciliação continua não-meta) |
| **D26** | **Cancelamento pelo app** (`POST …/cancelamento`, motivo opcional):<br>• INICIADO: `rejeitar` com `CLIENTE_DESISTIU`;<br>• ABERTO: `cancelar` com `CLIENTE_DESISTIU` e observação "Solicitado pelo app: …";<br>• a partir de PREPARANDO: `409 cancelamento_nao_permitido`, mais alerta `cancelamento_solicitado` no card para a equipe decidir;<br>• já cancelado: `200` idempotente.<br>Cancelamento feito no ERP segue as regras atuais. | ✅ adotar (desenho §11) |
| **D27** | **Mapa de status do contrato**, em `StatusExternoPedido::de(Pedido)`:<br>• INICIADO → `aguardando_aceite`; ABERTO → `aceito`; PREPARANDO → `em_preparo`; PRONTO → `pronto`; ENTREGUE → `retirado`; FINALIZADO → `concluido`;<br>• CANCELADO → `recusado`, se nunca passou de INICIADO, senão `cancelado` (ajustado na revisão: cancelamento pedido pelo app → `cancelado`, mesmo em `aguardando_aceite`; `recusado` fica só para a recusa feita pela equipe).<br>O valor fica em `pedidos_externos.status_externo`, atualizado por um observer de Pedido. A Fase 3 publica os webhooks no mesmo ponto. | ✅ adotar |
| **D28** | **Proteções da fila:** `pedidos:zerar-iniciados` ignora `APP_PARCEIRO`; a tela legada `/confirmacoes` **não** lista pedidos de app (só o painel novo, que exige motivo); a aba "Pedidos avulsos" do PDV exclui `APP_PARCEIRO`. | ✅ adotar |
| **D29** | **Alerta de aceite atrasado:** comando `integracao:alertar-aceite` a cada minuto, no molde de `cozinha:alertar-atrasos`. Para pedido de app em INICIADO há mais de `minutos_alerta_aceite`, manda notificação de banco aos gestores (uma por pedido). Enquanto houver pedido de app atrasado, o painel toca o beep a cada poll. Não recusa sozinho. | ✅ adotar (o beep cobre o caso de cron ausente em produção) |
| **D30** | **Loja fechada → `409 loja_fechada`** (`SituacaoLojaService` da Fase 1). Canal em `modo_teste`: nesta fase o pedido entra normal, com a etiqueta "TESTE" no card. O isolamento (sem cozinha, sem caixa) é da Fase 4. | ✅ adotar |

## 3. Contrato da Fase 2

**`POST /pedidos`**
```json
{
  "id_externo": "APPX-98765",
  "criado_em": "2026-12-11T19:40:00-03:00",
  "cliente": {"nome": "Maria", "telefone": "64999990000"},
  "itens": [{
    "produto_id": 345, "quantidade": 1, "preco_unitario": 72.40, "observacao": "sem cebola",
    "opcoes": [
      {"opcao_id": "sabor:346", "quantidade": 1, "preco": 0},
      {"opcao_id": "pergunta_opcao:21", "quantidade": 1, "preco": 11.00},
      {"opcao_id": "adicional:3", "quantidade": 1, "preco": 5.50}
    ]
  }],
  "valores": {"subtotal": 88.90, "desconto": 10.00, "taxa_entrega": 6.00, "total": 84.90},
  "pagamento": {"pago_online": true, "metodo": "pix", "valor": 84.90},
  "observacao": "interfone 12"
}
```
- `preco_unitario` = preço do produto. Em pizza de sabores, é **o preço já composto** (média ou maior, regra do grupo `sabores`). O `preco` das opções `sabor:*` é ignorado.
- `subtotal = Σ quantidade × (preco_unitario + Σ preco das opções não-sabor)`.
- `total = subtotal − desconto + taxa_entrega`, e `pagamento.valor = total`. Tolerância de R$ 0,01.
- Validação com Form Request (`ArmazenarPedidoParceiroRequest`) e mensagens em pt-BR.

**Respostas**
- `201 {"pedido_id": 123, "id_externo": "APPX-98765", "status": "aguardando_aceite", "alertas": []}`.
- `200`: mesmo `id_externo` no canal, devolve o existente (não compara o corpo).
- `409 loja_fechada`.
- `422 {"erro": "pedido_invalido", "mensagem": "…", "erros": {"itens.0.opcoes.1.opcao_id": ["…"]}}`.

**`GET /pedidos/{id_externo}`** →
```json
{"pedido_id", "id_externo", "status", "status_atualizado_em", "tempo_estimado_minutos", "motivo", "alertas"}
```
`motivo` vem preenchido em `recusado` e `cancelado`. `404 nao_encontrado` para id de outro canal.

**`POST /pedidos/{id_externo}/cancelamento`** com `{"motivo": "cliente desistiu"}` (opcional) → `200` com o mesmo corpo do GET, ou `409 cancelamento_nao_permitido` (D26).

## 4. Dados (migrations da Fase 2)

**`pedidos_externos`** (sem SoftDeletes; acompanha o pedido):
- `id`, `pedido_id` FK unique → `pedidos` (`cascadeOnDelete`), `canal_id` FK → `canais_integracao`, `id_externo` string(100);
- `status_externo` string(30), `status_atualizado_em` timestamp;
- `cliente_nome` string(150), `cliente_telefone` string(30) nullable;
- `valor_subtotal`, `valor_desconto`, `taxa_entrega_app`, `valor_pago_online` decimal(10,2);
- `metodo_pagamento` string(30) nullable, `tempo_estimado_minutos` unsignedSmallInteger nullable;
- `motivo_externo` string(255) nullable, `cancelamento_solicitado_em` timestamp nullable;
- `alertas` json nullable (`[{tipo, mensagem, item?}]`), `payload_original` json, `criado_no_app_em` timestamp nullable;
- timestamps.

Índices: `unique(['canal_id','id_externo'], 'pedidos_externos_canal_id_externo_unique')` e índice em `status_externo`. Model `PedidoExterno` + `Pedido::pedidoExterno(): HasOne`.

**`opcoes_pagamentos`**: `opcaopag_fora_do_caixa` boolean default false (D24).

## 5. Tarefas

### Tarefa 1: Dados, enum e mapa de status
- Migrations do §4.
- Model `PedidoExterno` (casts json e decimal; relações `pedido`, `canal`) e factory.
- `PedidoOrigemEnum::APP_PARCEIRO` + `aguardamConfirmacao()`.
- `App\Services\Integracao\Pedidos\StatusExternoPedido`.

**Testes:**
- unique `(canal_id, id_externo)`;
- mapa de todos os status, incluindo recusado × cancelado (este pelo `HistoricoStatusPedido`);
- label da origem.

### Tarefa 2: Montagem dos itens externos
`App\Services\Integracao\Pedidos\TradutorItensExternos`: recebe o item do app e devolve `LinhaPrecificada` + alertas, ou lança `PedidoExternoInvalidoException` com erros por caminho. Faz:
- separa as opções por prefixo;
- monta `saboresIds = [produto_id, ...sabores]` na ordem;
- valida (D19);
- monta o JSON de sabores (D18) e o de respostas no formato do snapshot;
- monta os adicionais `{id, nome, valor}`;
- `item_pedido_valor_adicionais` = Σ opções × quantidade;
- `item_pedido_status = INSERIDO`;
- calcula o preço esperado do canal com as mesmas regras do `CatalogoDoCanal` para detectar divergência;
- marca `produto_pausado` quando `!visivelNoCardapio()`.

**Testes:** um por regra do D19, mais:
- pizza meio a meio com MEDIA e MAIOR (percentuais e `valor_fatia` somando o unitário);
- borda como resposta reconhecida por `RoteadorProducao::borda()`;
- divergência de preço vira alerta;
- produto pausado vira alerta, sem erro.

### Tarefa 3: Criação do pedido (`CriadorDePedidoExterno`)
- `criar(CanalIntegracao, array $dados): ResultadoPedidoExterno{pedido, criado: bool}`.
- Procura `(canal, id_externo)` e, se achar, devolve o existente.
- Senão, numa `DB::transaction`:
  - cliente avulso (D17);
  - `Pedido::create` com `pedido_origem = app_parceiro`, opção de entrega nula, `pedido_descricao_pagamento = "Pago online – <canal> (<metodo>)"`, observação e status INICIADO;
  - `pedidos_externos`;
  - cada linha via `LancamentoItemPedidoService::gravar`;
  - rateio do desconto (D20) com centavos na última linha;
  - `recalcular`;
  - confere `pedido_valor_total == subtotal − desconto`.
- Em `UniqueConstraintViolationException`, lê de novo e devolve `criado = false`.

**Testes:**
- pedido criado com totais certos e frete 0;
- nenhum combo, cupom, relâmpago ou promoção adicional aplicados, mesmo com promoções vigentes para os produtos;
- segunda chamada devolve o mesmo pedido;
- corrida simulada (unique) devolve o existente;
- nenhuma NFC-e é emitida;
- `ProducaoItem` só nasce no aceite.

### Tarefa 4: Endpoints de pedido
- `PedidosController@store/show/cancelar` + `ArmazenarPedidoParceiroRequest`;
- rotas no grupo da Fase 1, com `{id_externo}` restrito ao canal;
- loja fechada → 409;
- as mensagens registradas pela Fase 1 recebem `pedido_id` (atributo do request lido pelo `RegistraMensagemIntegracao`);
- cancelamento (D26) via `PedidoStatusService` com ator nulo.

**Testes de HTTP:** 201, 200 idempotente, 422 com caminho do erro, 409 loja fechada, 404 de outro canal, GET com status mapeado, cancelamento em INICIADO, ABERTO, PREPARANDO (409 + alerta) e já cancelado.

### Tarefa 5: Guardas contra promoção e edição (D21, D28)
- `TotaisPedidoService::recalcular`;
- `ItensPedido::recalcularValores`;
- `CortesiaService`;
- `AtenderPedido` somente leitura;
- `ZerarPedidosIniciados`;
- `ConfirmacoesPedidos` (lista e badge do menu legado);
- `OperarVenda` (pedidos avulsos).

**Testes:**
- recalcular não aplica combo nem cupom em pedido externo, mas continua aplicando nos demais (regressão);
- cortesia recusada;
- AtenderPedido em leitura;
- zerar-iniciados preserva o pedido de app;
- PDV não lista o pedido de app.

### Tarefa 6: Status externo e venda no "Retirado"
- Observer `PedidoExternoStatusObserver` (`updated`, só `APP_PARCEIRO`) atualiza `status_externo`.
- Em ENTREGUE, depois do commit, chama `FinalizadorVendaPedidoExterno`, que reaproveita a lógica do `StoneVendaAutomaticaService` extraída para métodos reutilizáveis, sem duplicar.
- Comando `integracao:finalizar-pedidos`, que tenta de novo os ENTREGUE sem venda.

**Testes:**
- com 1 sessão aberta: venda finalizada na sessão, pedido FINALIZADO, pagamento com a forma do canal, nenhuma emissão de NFC-e e `scopeSituacaoNfe('pendente')` vazio;
- com 0 sessões: venda órfã;
- canal sem forma configurada: pedido fica ENTREGUE e o comando conclui depois de configurar;
- estoque baixado uma vez só (preparo), sem baixa dupla na venda.

### Tarefa 7: Caixa e forma do canal (D24)
- Migration da coluna.
- `FechamentoCaixaService::calcularEsperado/calcularReceitaVendas`, `SaldoVenda`, `RelatorioFechamentoCaixaService` e linha informativa "Recebido nos apps".
- Filtros do PDV, cardápio e picker.
- Ação **Criar forma do canal** na tela do canal.

**Testes:**
- fechamento com venda de app: esperado sem falta e linha informativa com o valor;
- formas normais inalteradas (regressão no `FechamentoCaixaServiceTest`);
- forma do canal fora do PDV e do cardápio;
- a ação cria a forma com as flags certas e vincula ao canal.

### Tarefa 8: Painel de pedidos (D22, D29)
- `PainelPedidos` (`aguardamConfirmacao`, eager `pedidoExterno.canal`, rótulos por origem, modal Aceitar com tempo, ação Retirado).
- `card.blade.php` (etiqueta, "Pago no app", alertas, TESTE).
- Beep repetido para app atrasado.
- `PedidoStatusActions`.

**Testes** (no molde de `PainelPedidosAcoesTest`):
- pedido de app aparece em Novos;
- aceitar grava o tempo e vai para ABERTO;
- recusar exige motivo;
- Retirado finaliza;
- `PainelPedidosQueryCountTest` sem N+1 a mais.

**QA no navegador** com a cópia do dev, como na Fase 1.

### Tarefa 9: Alerta de aceite atrasado
- Comando `integracao:alertar-aceite` + agendamento a cada minuto no `Kernel`.
- Notificação de banco aos gestores, uma vez por pedido (`Cache::add`).

**Testes:** alerta só depois de `minutos_alerta_aceite`, uma vez só, e não recusa.

### Tarefa 10: Revisão e registro
- `laravel-reviewer` no diff da fase.
- Bateria: Integracao + Painel* + Totais/Promoção + Fechamento + NFC-e + StoneVenda.
- §8 "Resultado" neste plano e memória.

## 6. Deploy (quando for a hora; não nesta fase)

1. `php artisan migrate` (2 migrations).
2. `php artisan config:cache` e reiniciar o PHP (OPcache).
3. Para cada canal:
   - **Criar forma do canal**;
   - cadastrar a conta financeira "A receber – <app>" e o plano de receita na forma (D25).
4. Confirmar o cron `schedule:run` (D29). Sem ele, fica só o beep do painel.
5. `integracao:finalizar-pedidos` roda agendado a cada 5 min (ajustado na revisão) e também à mão; a falha da venda no "Retirado" avisa os gestores uma vez por notificação.

## 7. Riscos

- **Pedido pago recusado:** o estorno é do app. A Fase 3 avisa por webhook; na Fase 2 o app só sabe pelo `GET`.
- **Desconto rateado (D20 a):** a receita do ERP fica igual ao que o cliente pagou. Se o desconto for bancado pelo app, a receita real é maior, o que é assunto da conciliação (não-meta).
- **Venda no "Retirado":** pedido aceito e cancelado depois do preparo não gera venda, o que está certo porque o app estorna, mas o estoque baixado é estornado pelo observer atual. Retirado por engano: desfazer com `cancelarEntregue` (Admin/Gerente) antes da venda, ou cancelar a venda (`CancelamentoVendaService`).
- **Telefone mascarado:** o cliente avulso evita juntar pessoas diferentes; em troca, não há histórico por cliente para pedidos de app.
- **`TotaisPedidoService` é central:** o guard por origem precisa de teste de regressão para os pedidos normais (Tarefa 5).

## 8. Resultado da execução (12/12/2026)

**Commits:** `3d7b205a` (dados, origem, mapa de status) · `e713c29d` (tradutor dos itens) · `7154288c` (criação do pedido + guard de combo/cupom) · `77a65244` (endpoints) · `5573ba01` (guardas D21/D28) · `598e4725` (status externo + venda no Retirado) · `2a831ab5` (forma fora do caixa) · `ef76fdeb` (painel) · `cc08e764` (alerta de aceite) · correções da revisão `1f416b57`, `78d97d68`, `7dab9787`, `6921b314`, `b27afc89`.

**Desvios em relação ao plano:**
- A observação do app vai para `pedido_observacao_pagamento` (não existe `pedido_observacao`); a comanda a imprime como "OBSERVAÇÃO:".
- `valor_fatia` dos sabores é rateado pelo percentual (D18 à risca). O balcão rateia pelo preço de cada sabor; nenhum código lê esse campo hoje.
- `calcularReceitaVendas` e `RelatorioFechamentoCaixaService::pagamentos()` **mantêm** a forma fora do caixa: a contabilização (D25) precisa da receita. Sai só do esperado da gaveta.
- `TotaisPedidoService` (guard de combo e cupom) entrou na Tarefa 3, porque `gravar()` já recalcula.
- O botão "Recusar" fica no menu ⋮ do card (como o "Rejeitar" de hoje), não num botão solto.

**Revisão (`laravel-reviewer`), 3 achados importantes corrigidos:**
1. NFC-e só dependia da flag da forma. Agora `Venda::temPedidoDeAppParceiro()` barra o reenvio manual, o lote, o reemitir rejeitadas, a emissão automática e o próprio `NfeIoService::emitir`. O canal só aceita forma fora do caixa e sem NFC-e automática, e a correção de pagamento separa as formas.
2. Falha da venda no "Retirado" avisa os gestores (uma vez por hora por pedido) e `integracao:finalizar-pedidos` roda a cada 5 min.
3. PDV legado (`/ItemVenda/AddPedido` e afins) recusa pedido de app.

Nits corrigidos: `validated()` no payload, 409 `pedido_indisponivel` para pedido excluído, texto do alerta por status, cancelamento pedido pelo app → `cancelado` (D27 ajustado), "Entrega pelo app" no card, comanda e cozinha, link de acompanhamento escondido. Não adotado: bloquear `cancelarEntregue` em pedido de app (é o jeito previsto de desfazer um "Retirado" por engano).

**Bateria final:** 850 testes OK (Integracao inteiro + Totais, Combo, Cupom, CardapioCheckout, AtenderPedido, OperarVenda, Stone, Relâmpago, Promoção adicional, Cortesia, Finalização de venda, Contabilização), mais as baterias de painel, NFC-e, fechamento e cozinha rodadas nas correções.

**QA no navegador** (cópia do dev `testing_apps_qa`): criar forma do canal; 4 pedidos pela API (meio a meio com borda e desconto, preço divergente, pausado, soma errada → 422, reenvio → 200); aceitar com tempo → em preparo → pronto → retirado gerou a venda na forma do canal, sem NFC-e e sem pendência de nota; recusar com motivo; cancelamento pelo app em Novos (automático) e em preparo (409 + alerta vermelho no card). Sem erros no console.
