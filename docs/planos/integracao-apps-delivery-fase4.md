# Integração com Apps de Delivery: Plano da Fase 4 (Homologação)

> **Desenho:** `docs/specs/2026-12-11-integracao-apps-delivery-design.md` (§7 "Modo teste", §9 "Entregáveis para os parceiros", §10).
> **Base:** Fases 1 a 3 concluídas (`docs/planos/integracao-apps-delivery-fase1.md` a `-fase3.md`). A API recebe pedidos, o painel opera e o ERP avisa o app por webhook.
> **Branch:** `feature/integracao-apps-delivery`.
> **Status:** aprovado pelo Guilherme em 12/12/2026, com as perguntas 1, 2 e 3 respondidas "sim" (avanço automático, documentação pública e manual da gerência). **Concluída em 12/12/2026** (seção 7). Sem push e sem merge.
> **Escopo (desenho §10, item 4):**
> - modo teste de verdade, com pedidos isolados da operação;
> - documentação OpenAPI;
> - roteiro de homologação para os parceiros;
> - acompanhamento da homologação na tela do canal.
>
> **Fora desta fase:**
> - a homologação em si com cada app, que é trabalho de operação (seção 6 deste plano);
> - conector Open Delivery e conciliação de repasses (Fase 5).

**Para quem executa:** as convenções das Fases 1 a 3 continuam valendo:
- estrutura Laravel 10;
- testes com o PHP do host contra o MySQL do Sail, no banco `testing_apps_delivery`;
- commit por tarefa, com os arquivos listados por nome;
- Pint;
- sem push;
- `Http::fake()` em toda chamada de saída.

---

## 1. Fatos do código que este plano usa

| # | Fato | Onde |
|---|---|---|
| F1 | Hoje o `modo_teste` só põe a etiqueta TESTE no card e libera `http://` no webhook. **O pedido de teste é um pedido real:** baixa estoque no PREPARANDO (`PedidoObserver`), vai para a cozinha (`PedidoProducaoObserver` → `RoteadorProducao`), gera venda no "Retirado" (`FinalizadorVendaPedidoExterno`), cria comissão (`PedidoObserver::created`) e entra em todos os relatórios e dashboards que leem `pedidos`. | `app/Observers/*`, Fase 2 D30 |
| F2 | `pedidos_externos.pedido_id` é obrigatório e único, com FK `cascadeOnDelete`. | migration `2026_12_11_170500` |
| F3 | O `GET /pedidos/{id_externo}` e o cancelamento leem o `PedidoExterno`, e o corpo vem de `SituacaoPedidoExterno::de()`. O status do contrato é calculado a partir do `Pedido` (`StatusExternoPedido::de`). | Fases 2 e 3 |
| F4 | A D11 (Fase 1) não registra os GETs bem-sucedidos (loja, catálogo, versão, pedido), para não lotar a tabela com polling. Por isso hoje não dá para saber se o parceiro já consultou o catálogo. | `RegistraMensagemIntegracao` |
| F5 | `symfony/yaml` e `league/commonmark` já estão no `composer.lock`. Não é preciso pacote novo. | `composer.lock` |
| F6 | Já existe precedente de roteiro de homologação para parceiro: `docs/Roteiro-Testes-Homologacao-Stone.md` e o PDF correspondente. Os manuais em PDF ficam em `docs/` e são listados em Ajuda › Manuais por `App\Support\CatalogoManuais`. | `docs/`, `app/Support/CatalogoManuais.php` |
| F7 | O evento `teste.ping` e a validação de URL `http://` em modo teste já existem (Fase 3). | Fase 3 D42/D43 |

## 2. Decisões desta fase (aprovar antes de executar)

| # | Decisão | Proposta |
|---|---|---|
| **D45** | **Pedido de canal em modo teste não vira pedido no ERP.**<br>• O `POST /pedidos` valida e traduz os itens do mesmo jeito: mesmos 422, mesma idempotência (200 no reenvio) e mesmos alertas.<br>• Grava **só** o `pedidos_externos`, com `teste = true` e `pedido_id` nulo, mais um resumo dos itens traduzidos (`itens_resumo`, JSON) para mostrar na tela.<br>• O `GET`, o cancelamento e os webhooks funcionam sobre esse registro, com o mesmo corpo.<br>• **Nada** vai para o painel de pedidos, a cozinha, o estoque, a comissão, o caixa, a venda, a NFC-e ou os relatórios.<br>• **Alternativa descartada:** criar o pedido real e escondê-lo. Exigiria guardas em dezenas de relatórios e observers (F1), e qualquer guarda esquecida suja o estoque ou o caixa. | ✅ adotar |
| **D46** | **Simulador na página do canal:**<br>• Aba "Pedidos de teste" com a lista: id externo, cliente, total, status, alertas e resumo dos itens.<br>• Ações **Aceitar** (tempo estimado), **Iniciar preparo**, **Pronto**, **Retirado**, **Recusar** (motivo) e **Cancelar** (motivo), seguindo o mesmo ciclo do contrato (desenho §5.4) e publicando os mesmos eventos `pedido.*` com o mesmo corpo da Fase 3.<br>• O cancelamento pedido pelo app segue a mesma regra da D26: até `aceito` cancela e responde 200; depois, responde 409 e um alerta aparece no simulador.<br>• Ação **"Apagar pedidos de teste"**. | ✅ adotar |
| **D47** | **Avanço automático (opcional por canal):**<br>• Com "Simulação automática" ligada (em `configuracoes`, ligada por padrão em canal de teste), o comando `integracao:simular-pedidos-teste`, a cada minuto, avança cada pedido de teste em um passo: aguardando → aceito (tempo 30) → em_preparo → pronto → retirado → concluído.<br>• O parceiro homologa o ciclo inteiro sozinho, a qualquer hora, sem alguém do ERP clicando.<br>• Um pedido com `observacao` contendo `#recusar` é recusado no primeiro passo, com motivo "Teste de recusa", para o parceiro testar a recusa do mesmo jeito. | ✅ adotar (aprovada) |
| **D48** | **Loja em modo teste:** sempre aberta para o canal de teste, ignorando o horário de funcionamento, para o parceiro testar de manhã. A exceção é a pausa feita no ERP ("Pausar loja no app", Fase 3): ela fecha a loja do canal de teste, e assim o parceiro testa o 409 `loja_fechada` e os eventos `loja.*` quando combinar com a gente. O "Pausar apps" do Painel de Pedidos **não** pausa canais em modo teste, para a operação não mexer neles sem querer. | ✅ adotar |
| **D49** | **Modo teste é do pedido, não só do canal.**<br>• O `teste` é gravado na criação, e desligar o modo teste do canal não transforma pedidos de teste em reais, nem o contrário.<br>• **Recomendação de operação:** um canal de **homologação** por app (por exemplo "AppX — Homologação", em modo teste) e outro de **produção**. O token de produção só sai depois do roteiro completo.<br>• Para evitar engano, o form avisa ao desligar o modo teste de um canal com pedidos de teste. | ✅ adotar |
| **D50** | **Registro completo em modo teste:** no canal em modo teste, **toda** requisição vira mensagem de entrada, inclusive os GETs bem-sucedidos que a D11 deixa de fora. O volume de homologação é pequeno, e isso alimenta o checklist da D51 e ajuda a depurar com o parceiro. | ✅ adotar |
| **D51** | **Checklist de homologação na página do canal**, calculado das mensagens e dos pedidos de teste, sem marcação manual:<br>1. consultou a loja;<br>2. baixou o catálogo;<br>3. consultou a versão do catálogo;<br>4. enviou um pedido aceito (201);<br>5. reenviou o mesmo pedido e recebeu 200 com o mesmo id;<br>6. recebeu um 422 de validação;<br>7. consultou um pedido pelo GET;<br>8. cancelou um pedido em `aguardando_aceite`;<br>9. recebeu um 409 de cancelamento depois do preparo;<br>10. o evento de teste foi entregue (2xx);<br>11. o ciclo completo foi entregue por webhook (`pedido.retirado` 2xx);<br>12. a recusa foi entregue por webhook (`pedido.recusado` 2xx).<br>Cada item mostra ✓ com a data ou "pendente". | ✅ adotar |
| **D52** | **Documentação OpenAPI 3.1** escrita à mão em `docs/api/parceiros-v1.yaml`:<br>• endpoints, schemas, exemplos e erros (401, 409 `loja_fechada`/`cancelamento_nao_permitido`/`pedido_indisponivel`, 422 com o formato dos erros, 429);<br>• seção `webhooks` com cada evento;<br>• como validar a `X-Assinatura` (exemplos em PHP, Node e Python);<br>• as regras para o app: dedupe por `id_evento`, ordem por pedido, `cancelado` depois de `retirado`, catálogo em cache de 60 s, responder 2xx em até 8 s, 120 requisições por minuto.<br>**Publicação:** `GET /api/parceiros/v1/openapi.yaml` e uma página `/parceiros/api` que renderiza o arquivo com Redoc (script por CDN). As duas são **públicas** (o parceiro lê antes de ter token), com `noindex`. Não expõem nada do ERP além do contrato. | ✅ adotar (aprovada) |
| **D53** | **Teste de contrato** (PHPUnit, com `symfony/yaml`): toda rota `parceiros.v1.*` está documentada (método e caminho); todo `EventoIntegracaoEnum` está em `webhooks`; e as chaves `required` dos schemas de resposta do `GET /loja`, do `GET /catalogo`, do `POST /pedidos` (201) e do `GET /pedidos/{id}` existem na resposta real de um cenário de teste. Assim a documentação não fica velha sem ninguém perceber. | ✅ adotar |
| **D54** | **Roteiro de homologação para o parceiro:** `docs/Roteiro-Homologacao-Apps-Delivery.md` mais o PDF, no padrão do roteiro da Stone (F6).<br>• Conteúdo: credenciais, ambiente, os 12 passos da D51 com o que enviar e o que esperar, como pedir uma pausa da loja para testar o 409, e critério de aprovação.<br>• Fica listado em Ajuda › Manuais. | ✅ adotar |
| **D55** | **Manual interno da gerência** (`docs/Manual-Integracao-Apps-Gerencia.pdf`), com capturas reais:<br>• cadastrar o canal, o token e a forma do canal;<br>• produtos e preços do canal;<br>• o pedido do app no painel (aceitar, recusar, pronto, retirado);<br>• "Pausar apps";<br>• a tela de mensagens e o reenvio;<br>• a homologação de um app novo. | ✅ adotar (aprovada) |

**Pergunta 1 (D47):** o avanço automático dos pedidos de teste entra? Recomendo que sim. Sem ele, cada teste do parceiro depende de alguém do ERP clicar no simulador na mesma hora.

**Pergunta 2 (D52):** a documentação fica numa página pública, sem login? Recomendo que sim. O parceiro precisa ler antes de receber o token, e o conteúdo é só o contrato da API. A alternativa é mandar o arquivo `.yaml` e o PDF por e-mail.

**Pergunta 3 (D55):** faço também o manual interno da gerência? Ele é útil para treinar a equipe antes do primeiro app entrar.

## 3. Dados (migration da Fase 4)

Uma migration em `pedidos_externos`:
- `pedido_id` passa a nullable, mantendo `unique` e FK `cascadeOnDelete` (a migration repete todos os atributos da coluna);
- `teste`: boolean, default false, com índice `(canal_id, teste)`;
- `itens_resumo`: json, nullable (linhas traduzidas para exibir no simulador: produto, sabores, opções e valores).

Em `canais_integracao` não muda nada. A simulação automática fica em `configuracoes['simulacao_automatica']`.

## 4. Tarefas

### Tarefa 1: Dados e pedido de teste na API (D45, D48, D50)
- Criar a migration acima e acertar o model `PedidoExterno` (`casts`, scope `teste()`/`reais()`, `ehTeste()`).
- **Criação:** `CriadorDePedidoExterno` ganha o ramo de teste (canal em `modo_teste`): mesma validação e tradução (`TradutorItensExternos`) e mesma trava por `(canal_id, id_externo)`, mas grava só o `PedidoExterno` com `status_externo = aguardando_aceite` e `itens_resumo`. Não cria `Pedido`, cliente, itens nem histórico.
- **Status:**
  - O status do pedido de teste é o próprio `status_externo`.
  - `StatusExternoPedido::de` e `PedidoExterno::sincronizarStatus()` não recalculam pedido de teste.
  - `SituacaoPedidoExterno::de()` devolve `pedido_id: null` para o pedido de teste. O contrato documenta que `pedido_id` pode ser nulo em homologação.
- **Endpoints:** `PedidosController` (`show`, `cancelar`, `store`) funciona sem `Pedido`. O cancelamento de teste segue a D26 sobre o `status_externo`.
- **Loja (D48):** `SituacaoLojaService` em modo teste: aberta se ativo e não pausado, ignorando o horário. O "Pausar apps" do painel ignora canais em modo teste (`PausaDosApps` e a lista do painel).
- **Registro (D50):** `RegistraMensagemIntegracao` registra os GETs bem-sucedidos quando o canal está em modo teste.
- **Testes:**
  - pedido de teste não cria `Pedido`, não baixa estoque, não aparece no painel e não gera comissão nem produção;
  - 422 e idempotência iguais aos do pedido real;
  - `GET` e cancelamento do pedido de teste;
  - loja aberta fora do horário em modo teste e fechada com pausa do canal;
  - o "Pausar apps" do painel não pausa canal de teste;
  - GETs registrados só em modo teste;
  - todos os testes da Fase 2 continuam passando.
- **Commit:** `Integração apps: pedido de teste isolado da operação`.

### Tarefa 2: Simulador de status (D46, D47)
- Criar `App\Services\Integracao\Pedidos\SimuladorPedidoTeste` com `aceitar(PedidoExterno, int $minutos)`, `iniciarPreparo`, `pronto`, `retirado`, `recusar(motivo)`, `cancelar(motivo)` e `avancarUmPasso()`:
  - valida as transições do ciclo §5.4;
  - grava `status_externo`, `status_atualizado_em`, `tempo_estimado_minutos` e `motivo_externo`;
  - publica o evento `pedido.*` pelo `PublicadorDeEventos` com `SituacaoPedidoExterno::de()`, na mesma transação.
- Criar o comando `integracao:simular-pedidos-teste`, a cada minuto com `withoutOverlapping(5)`. Ele avança um passo em cada pedido de teste não terminal de canais com simulação automática. `#recusar` na observação recusa.
- **Testes:**
  - cada transição publica o evento certo, com o corpo igual ao de um pedido real no mesmo status;
  - transição inválida é recusada;
  - o comando leva aguardando até retirado e concluído em 5 execuções;
  - `#recusar`;
  - simulação desligada não avança.
- **Commit:** `Integração apps: simulador de pedidos de teste`.

### Tarefa 3: Tela do simulador e checklist (D46, D49, D51)
- RelationManager "Pedidos de teste" no `EditCanalIntegracao`: visível com o canal em modo teste ou com pedidos de teste. Tabela, ações da D46 (`->authorize('update')`), ver resumo e payload, "Apagar pedidos de teste" e o toggle "Simulação automática".
- Criar `App\Services\Integracao\ChecklistHomologacao::para(CanalIntegracao): list<array{passo: string, feito_em: ?Carbon}>`, com os 12 itens da D51, por consultas em `integracao_mensagens` e `pedidos_externos` (teste). Mostrar numa seção "Homologação" da página do canal.
- Avisar ao desligar o modo teste de um canal com pedidos de teste (D49).
- **Testes (Livewire):**
  - as ações mudam o status e publicam o evento;
  - "Apagar" remove só os de teste do canal;
  - o checklist marca cada passo a partir das mensagens (factories);
  - sem permissão não vê nem age.
- **Commit:** `Integração apps: tela do simulador e checklist de homologação`.

### Tarefa 4: OpenAPI e publicação (D52, D53)
- Escrever `docs/api/parceiros-v1.yaml` completo (D52), com exemplos tirados de respostas reais dos testes.
- Criar a rota pública `GET /api/parceiros/v1/openapi.yaml`, que serve o arquivo como `application/yaml`, e a página `/parceiros/api` (Blade mínima com Redoc por CDN, `noindex`). As duas ficam fora do middleware de token.
- Criar o teste de contrato (D53).
- **Commit:** `Integração apps: documentação OpenAPI da API de parceiros`.

### Tarefa 5: Roteiro e manuais (D54, D55)
- Escrever `docs/Roteiro-Homologacao-Apps-Delivery.md` e gerar o PDF.
- Se aprovado, gerar o `docs/Manual-Integracao-Apps-Gerencia.pdf` com capturas do QA. O PDF sai de HTML com o Playwright (Chromium headless).
- Registrar os dois em `CatalogoManuais`.
- **Commit:** `Integração apps: roteiro de homologação e manual da gerência`.

### Tarefa 6: QA no navegador, revisão e registro
- QA na cópia `testing_apps_qa`, com o receptor local da Fase 3:
  - criar um canal "Homologação";
  - percorrer o roteiro inteiro como se fosse o parceiro (scripts com `fetch`);
  - ver o checklist completar;
  - simulação automática (rodando o comando à mão) e manual;
  - pedidos de teste fora do painel e sem estoque;
  - a página `/parceiros/api` renderizando.
- Revisão pelo `laravel-reviewer`, correções e registro na §7.

## 5. Deploy (quando for a hora; não nesta fase)
1. `php artisan migrate` (1 migration).
2. `config:cache` e reinício do PHP.
3. Cron do `schedule:run` (já obrigatório). Passa a rodar também o `integracao:simular-pedidos-teste`.
4. Criar o canal "AppX — Homologação" (modo teste), gerar o token e mandar ao parceiro, junto com o link `/parceiros/api` e o roteiro em PDF.

## 6. Homologação com os apps (operação, depois do deploy)
1. Escolher o app que estiver mais disponível.
2. Criar o canal de homologação, habilitar os produtos e definir os preços.
3. Mandar ao parceiro o token, o link da documentação e o roteiro.
4. Acompanhar o checklist da D51 na página do canal. Para o passo do 409 de loja fechada, pausar o canal na hora combinada.
5. Com os 12 passos marcados, criar o canal de **produção** (fora do modo teste), habilitar os produtos, gerar o token de produção e combinar o dia de virada.
6. No primeiro dia, acompanhar o Painel de Pedidos e a tela de mensagens.
7. Repetir com o segundo app.

## 7. Resultado da execução

**Commits** (depois da aprovação `c89d1622e`):

| Commit | Conteúdo |
|---|---|
| `0f6e42a07` | Tarefa 1: pedido de teste isolado da operação (migration, D45, D48, D50) |
| `cf47b06a7` | Relógio congelado num teste de mensagens que oscilava |
| `6e6064f73` | Tarefa 2: simulador e comando `integracao:simular-pedidos-teste` (D46, D47) |
| `e1dc45ba9` | Tarefa 4: OpenAPI `docs/api/parceiros-v1.yaml`, `/api/parceiros/v1/openapi.yaml`, `/parceiros/api` e teste de contrato (D52, D53) |
| `a8205dce7` | Tarefa 3: aba "Pedidos de teste" e checklist de homologação (D49, D51) |
| `030a55c49` | Redoc em versão fixa (2.5.1): a `latest` da CDN deixava a página em branco |
| `e22867ed9` | Revisão: ordem por pedido (D36) também nos avisos de pedido de teste; o simulador espera o aviso anterior sair |
| `4c627f948` | Revisão: 500 no formato `erro_interno` e `proxima_abertura_em` (ISO) na loja |
| `fc843ab16` | Revisão: retenção poupa canais em modo teste; "Apagar pedidos de teste" descarta avisos pendentes; force delete de canal com pedidos reais é bloqueado; simulador limitado a 50 por execução; chave da simulação gravada com lock |
| `db9721ba6` | Tarefa 5: `docs/Roteiro-Homologacao-Apps-Delivery.md`/`.pdf` (8 páginas), `docs/Manual-Integracao-Apps-Gerencia.pdf` (19 páginas) e as duas entradas em Ajuda › Manuais (D54, D55) |
| `85a6b5ecf` | Documentação: espera do simulador e `motivo` como texto livre |

**QA no navegador** (banco de cópia, servidor do host, receptor de webhooks com HMAC):
- canal "AppX — Homologação" em modo teste: loja, catálogo e versão 200; 4 pedidos com `pedido_id` nulo; repetição 200; 422 de contas; GET do pedido; cancelamento 200 e 409 depois do preparo;
- simulador levou os pedidos até `concluido`; `#recusar` recusou com "Teste de recusa"; avisos chegaram em ordem e com assinatura válida;
- nenhum pedido novo no ERP nem no Painel de Pedidos; checklist com 12 de 12;
- página `/parceiros/api` abre sem erros no console.

**Revisão** (`laravel-reviewer`): 1 achado importante (ordem dos avisos de teste) e 1 menor (500 fora do contrato), mais 6 sugestões adotadas; todos corrigidos com teste.

**Testes:** `tests/Feature/Integracao` com 321 testes; bateria ampla (Integração, Painel de Pedidos, cardápio, atendimento, Stone, promoções, cortesia, finalização, contabilização, fechamento, estoque, produção, cozinha e manuais) com **1.490 testes OK**.

**Pontos para a operação** (ficam no roteiro):
- o simulador só anda com o cron `schedule:run` ativo;
- os rótulos dos passos 4, 8 e 9 do checklist contam qualquer 201, qualquer cancelamento 200 e qualquer 409 de cancelamento, respectivamente.
