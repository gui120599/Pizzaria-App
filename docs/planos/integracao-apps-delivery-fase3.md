# Integração com Apps de Delivery: Plano da Fase 3 (Saída: avisos ao app)

> **Desenho:** `docs/specs/2026-12-11-integracao-apps-delivery-design.md` (§5.3, §6.1, §6.2, §7, §11).
> **Base:** Fases 1 e 2 concluídas (`docs/planos/integracao-apps-delivery-fase1.md` e `-fase2.md`). O `pedidos_externos.status_externo` já é mantido em dia pelo `PedidoExternoStatusObserver` (D27). Esta fase só "publica".
> **Branch:** `feature/integracao-apps-delivery`.
> **Status:** aprovado pelo Guilherme em 12/12/2026, com a D39 (Pausar apps) incluída. Concluída em 12/12/2026 (ver §8).
> **Escopo (desenho §10):**
> - outbox em `integracao_mensagens` (direção `saida`) e envio por webhook assinado, com retentativas;
> - eventos `pedido.*`, `catalogo.atualizado`, `loja.aberta` e `loja.fechada`;
> - tela de mensagens com reenvio, e botão "enviar evento de teste" no canal;
> - retenção de 90 dias.
>
> **Fora desta fase:**
> - documentação OpenAPI, roteiro de homologação e modo teste efetivo (Fase 4);
> - conector Open Delivery e conciliação de repasses (Fase 5).

**Para quem executa:** as convenções dos planos das Fases 1 e 2 continuam valendo:
- estrutura Laravel 10;
- testes com o PHP do host contra o MySQL do Sail, em banco isolado (`testing_apps_delivery`), com `-d memory_limit=1G`;
- commit por tarefa, com os arquivos listados por nome;
- Pint;
- sem push.

Chamadas HTTP de saída sempre com `Http::fake()` nos testes.

---

## 1. Fatos do código que este plano usa

| # | Fato | Onde |
|---|---|---|
| F1 | `integracao_mensagens` já tem as colunas de saída: `status` (`pendente`, `enviado`, `falhou`), `tentativas`, `http_status`, `ultimo_erro`, `proxima_tentativa_em`, `enviado_em`, e o índice `(status, proxima_tentativa_em)`. **Não precisa de migration nessa tabela.** | migration `2026_12_11_140536`, `StatusMensagemEnum` |
| F2 | `canais_integracao` já tem `webhook_url` e `webhook_segredo` (cast `encrypted`, `$hidden`). O form tem a seção "Webhook (Fase 3)", recolhida. | migration `2026_12_11_140535`, `CanalIntegracaoForm` |
| F3 | Produção **não roda worker de fila** (HostGator; `QUEUE_CONNECTION` = sync). O padrão do projeto para trabalho "depois" é `Job::dispatchAfterResponse()` + um comando agendado que reprocessa. Exemplos: `EnviarPushGarcomJob` + `push:reenviar-falhas`, e `EmitirNfeAutomaticaJob`. O cron do `schedule:run` já é pré-requisito da Fase 2. | `app/Jobs`, `app/Console/Kernel.php` |
| F4 | A troca de status do pedido de app passa por `PedidoExternoStatusObserver::sincronizar()`. Ele também é chamado à mão nos caminhos com `updateQuietly` (finalização pela venda e desfazer Retirado). `PedidoExterno::sincronizarStatus()` devolve `true` só quando o `status_externo` muda. **É o ponto único para publicar `pedido.*`.** | `app/Observers/PedidoExternoStatusObserver.php`, `app/Models/PedidoExterno.php` |
| F5 | `StatusExternoPedido::appPediuCancelamento()` já distingue o cancelamento pedido pelo app do feito pela equipe. | `app/Services/Integracao/Pedidos/StatusExternoPedido.php` |
| F6 | O corpo do `GET /pedidos/{id_externo}` (com `pedido_id`, `id_externo`, `status`, `status_atualizado_em`, `tempo_estimado_minutos`, `motivo` e `alertas`) é montado em `PedidosController::situacao()` e `motivo()`, que são métodos privados. | `app/Http/Controllers/Api/Parceiros/PedidosController.php` |
| F7 | A situação da loja vem de `SituacaoLojaService::para($canal)`, com `aberta = canal ativo && HorarioFuncionamento::estaAberto()`. O `POST /pedidos` usa o mesmo service para responder 409 `loja_fechada`. **Não existe hoje um jeito de fechar a loja à mão.** | `app/Services/Integracao/SituacaoLojaService.php` |
| F8 | O catálogo depende de muitos lugares: produto, categoria, preço do canal, pausa (pela tela, pela Gestão via MCP e pelo `produtos:retomar-pausas` agendado), sabores, perguntas e adicionais. `CatalogoPublicado` guarda o catálogo em cache por 60 s, com a versão (sha256 do conteúdo), e tem `esquecer()`. | `app/Services/Integracao/Catalogo/CatalogoPublicado.php` |
| F9 | Os avisos aos gestores usam notificação de banco para `ProducaoService::gestores()` (Admin e Gerente), com dedupe por `Cache::add`. É o mesmo padrão de `VendaPedidoAppFalhouNotification`. | `app/Notifications/Integracao` |
| F10 | `CanalIntegracaoPolicy` usa as permissions `*:canal_integracao` (só Admin por padrão). | `app/Policies/CanalIntegracaoPolicy.php` |
| F11 | Incidente de 21/11/2026: o lsphp da HostGator travou. Requisição longa segura processo PHP, então a chamada ao app precisa de timeout curto e lote limitado. | memória do projeto |

## 2. Decisões desta fase (aprovar antes de executar)

| # | Decisão | Proposta |
|---|---|---|
| **D31** | **Como sai o aviso (outbox):**<br>• O fato grava uma linha `saida` e `pendente` em `integracao_mensagens`, **na mesma transação** do fato.<br>• Depois do commit, a tentativa é imediata, por `EnviarMensagemIntegracaoJob::dispatchAfterResponse()`.<br>• O comando `integracao:enviar-mensagens`, agendado a cada minuto com `withoutOverlapping`, envia as pendentes vencidas.<br>• Para o cron e o envio imediato não mandarem a mesma mensagem duas vezes, cada envio primeiro **reserva** a linha com um `UPDATE … WHERE status = 'pendente' AND (proxima_tentativa_em IS NULL OR proxima_tentativa_em <= now())`, que empurra `proxima_tentativa_em` 2 minutos à frente. Só envia quem conseguiu reservar. | ✅ adotar |
| **D32** | **Tentativas e limites:**<br>• Até 5 tentativas: na hora, depois de +1, +5, +15 e +60 minutos (desenho §11).<br>• Depois da quinta, a mensagem fica `falhou`.<br>• Sucesso é qualquer resposta 2xx. Redirecionamento não é seguido e conta como falha.<br>• Timeout de 3 s para conectar e 8 s no total (F11).<br>• O comando envia no máximo 30 mensagens por execução e para depois de 40 s. | ✅ adotar |
| **D33** | **Formato do envio:**<br>• `POST` JSON `{ evento, id_evento, ocorrido_em, dados }`.<br>• `id_evento` é um UUID gerado quando o fato acontece. O corpo inteiro fica guardado em `payload`, e o reenvio manda **o mesmo corpo, com o mesmo `id_evento`**: o app deduplica por ele.<br>• Cabeçalhos:<br>  – `X-Assinatura: sha256=<hex>`, com o HMAC-SHA256 dos bytes exatos do corpo e o segredo do canal;<br>  – `X-Evento`;<br>  – `X-Id-Evento`;<br>  – `X-Tentativa`.<br>• A resposta do app fica em `resposta`, cortada em 64 KB, com o mesmo limite da entrada. | ✅ adotar |
| **D34** | **Eventos de pedido:**<br>• Saem quando o `status_externo` muda (F4).<br>• Mapa: `aceito` → `pedido.aceito`; `em_preparo` → `pedido.em_preparo`; `pronto` → `pedido.pronto`; `retirado` → `pedido.retirado`; `recusado` → `pedido.recusado`; `cancelado` → `pedido.cancelado`.<br>• `aguardando_aceite` não tem evento: é o próprio envio do app.<br>• `concluido` não tem evento: é interno (a venda foi fechada) e não está no contrato.<br>• `dados` é **o mesmo corpo do `GET /pedidos/{id_externo}`** (F6, extraído para uma classe compartilhada), então o app usa um parser só.<br>• O status nunca volta no ERP: desfazer um "Retirado" (`cancelarEntregue`) cancela o pedido e gera `pedido.cancelado`. | ✅ adotar |
| **D35** | **Cancelamento pedido pelo app não gera `pedido.cancelado`:** a resposta 200 do `POST …/cancelamento` já é a confirmação. Mandar o evento faria o app processar o próprio cancelamento como se fosse da loja. O `GET` mostra `cancelado` normalmente. | ✅ adotar |
| **D36** | **Ordem por pedido:**<br>• A mensagem de um pedido só sai depois que todas as anteriores do mesmo pedido estiverem `enviado` ou `falhou`. Assim `pedido.pronto` nunca chega antes de `pedido.aceito`.<br>• Catálogo e loja não têm ordem: só vale o mais novo.<br>• Na hora de criar a linha, uma `catalogo.atualizado` pendente do mesmo canal é trocada pela nova versão (uma pendente por canal). | ✅ adotar |
| **D37** | **Canal sem `webhook_url`:** não grava evento, porque não há para onde mandar, e o app acompanha pelos `GET`.<br>**Canal desativado:** também não grava, e as pendentes que já existiam ficam paradas, sem gastar tentativa, até ele voltar.<br>**No envio:** a URL e o segredo são lidos na hora de enviar, então trocar a URL vale para as pendentes. | ✅ adotar |
| **D38** | **Catálogo e loja por comparação, sem observers:**<br>• O comando `integracao:avisar-mudancas` roda a cada minuto e, para cada canal ativo com webhook:<br>  – remonta o catálogo e atualiza o cache (`CatalogoPublicado::atualizar`);<br>  – compara a versão com `catalogo_versao_avisada`; se mudou, grava `catalogo.atualizado { versao }`;<br>  – faz o mesmo com a loja: compara `SituacaoLojaService::para()['aberta']` com `loja_aberta_avisada`, e se mudou grava `loja.aberta` ou `loja.fechada`, com `dados` igual ao corpo do `GET /loja`.<br>• **Por quê:** o catálogo depende de muitos lugares (F8), e a abertura e o fechamento pelo horário só mudam com o relógio. Um observer em cada model perderia casos. A comparação pega tudo, já funciona como o *debounce* do desenho (no máximo 1 aviso por minuto por canal, em vez de 30 s) e não dispara nada durante uma edição em lote.<br>• **Primeira execução de um canal (avisada nula):** grava a versão atual sem avisar, para o deploy não disparar uma rajada de avisos. | ✅ adotar |
| **D39** | **Fechar a loja nos apps à mão** (desenho §2: "abrir e fechar a loja no ERP reflete nos apps"; adiado pela D9 da Fase 1):<br>• Ação **"Pausar apps"** no cabeçalho do Painel de Pedidos e na página do canal, com as opções 30 min, 1 h, 2 h e "até o fim do dia". Escolhe todos os canais ou um só.<br>• Ação **"Retomar apps"** para desfazer.<br>• Coluna nova `canais_integracao.fechado_ate` (timestamp nullable), e `SituacaoLojaService` passa a exigir `fechado_ate` nulo ou passado. Assim o `POST /pedidos` já devolve 409 `loja_fechada` sem mudar o controller.<br>• A ação roda a comparação da D38 na hora, sem esperar o minuto, e o `loja.fechada` sai imediatamente.<br>• Uso típico: cozinha sobrecarregada no sábado. | ✅ adotar (aprovada) |
| **D40** | **Tela "Mensagens de integração"** (Configurações):<br>• Lista com canal, direção, tipo, status, HTTP, tentativas, próxima tentativa e data.<br>• Filtros por canal, direção, status, tipo e período.<br>• Ação "Ver", com o `payload`, a `resposta` e o último erro.<br>• **Reenviar:** vale para mensagem de saída `falhou` ou `enviado`. Volta para `pendente`, zera as tentativas e envia agora, com o mesmo `id_evento`. Há também a ação em lote "Reenviar falhas".<br>• Badge de navegação com o número de falhas.<br>• Sem tela de criar ou editar.<br>• Permissões: **reaproveitar as do canal** (`view_any:canal_integracao` para ver, `update:canal_integracao` para reenviar), sem permission nova nem seed. | ✅ adotar |
| **D41** | **Aviso de falha:** quando uma mensagem vira `falhou`, os gestores recebem uma notificação de banco (F9), no máximo uma por canal por hora. É assim que uma falha não fica silenciosa. O "contador no painel do dia" do desenho §7 vira o badge da D40. | ✅ adotar |
| **D42** | **Evento de teste:** ação "Enviar evento de teste" na página do canal.<br>• Manda `teste.ping` **na hora**, sem fila e sem retentativa.<br>• Grava a mensagem normalmente.<br>• Mostra numa notificação o HTTP e o tempo de resposta, ou o erro. | ✅ adotar |
| **D43** | **URL do webhook:** obrigatório `https://`, exceto com o canal em modo teste, porque a homologação pode usar `http`. Validação no form. | ✅ adotar |
| **D44** | **Retenção:** `integracao:limpar-mensagens`, diário às 04:30, apaga com mais de 90 dias as mensagens de saída `enviado` e as de entrada `recebido` e `rejeitado`. `pendente` e `falhou` ficam. O pedido guarda o próprio `payload_original` em `pedidos_externos`. | ✅ adotar |

**Pergunta 1 (D39):** fechar a loja nos apps à mão entra nesta fase? Recomendo que sim. É pouca coisa, e sem ela a única forma de parar de receber pedido com a cozinha cheia é desativar o canal. Isso derruba o token e o app passa a receber 401.

## 3. Contrato da Fase 3 (o que o app vê)

**Requisição do ERP para o app:**
```
POST <webhook_url>
Content-Type: application/json
X-Evento: pedido.aceito
X-Id-Evento: 9b0f…-uuid
X-Tentativa: 1
X-Assinatura: sha256=<hex de hash_hmac('sha256', corpo_bruto, segredo)>

{
  "evento": "pedido.aceito",
  "id_evento": "9b0f…",
  "ocorrido_em": "2026-12-12T20:31:05-03:00",
  "dados": {
    "pedido_id": 62828, "id_externo": "A-1001", "status": "aceito",
    "status_atualizado_em": "…", "tempo_estimado_minutos": 30,
    "motivo": null, "alertas": []
  }
}
```

| Evento | `dados` |
|---|---|
| `pedido.aceito` / `em_preparo` / `pronto` / `retirado` / `recusado` / `cancelado` | Corpo do `GET /pedidos/{id_externo}`, com `motivo` preenchido na recusa e no cancelamento |
| `catalogo.atualizado` | `{ versao }` (o app baixa com `GET /catalogo`) |
| `loja.aberta` / `loja.fechada` | Corpo do `GET /loja`, mais `fechada_ate` quando a loja foi pausada à mão (D39) |
| `teste.ping` | `{ canal: "<slug>" }` |

**Regras para o app:** responder 2xx em até 8 s; deduplicar por `id_evento`; validar a assinatura antes de confiar no corpo. Essas regras vão para a documentação da Fase 4.

## 4. Dados (migration da Fase 3)

Uma migration em `canais_integracao`:
- `catalogo_versao_avisada`: `char(64)`, nullable;
- `loja_aberta_avisada`: boolean, nullable;
- `fechado_ate`: timestamp, nullable (D39; sai se a pergunta 1 for "não").

Em `integracao_mensagens` não muda nada (F1). O `id_evento` mora no `payload`.

## 5. Tarefas

### Tarefa 1: Dados, enum de eventos e corpo do pedido compartilhado
- Criar a migration acima e acertar `CanalIntegracao` (`$fillable`, `casts()`, `estaPausado(): bool`).
- Criar `App\Enums\EventoIntegracaoEnum`, com os eventos da §3 e `deStatusExterno(string): ?self`.
- Criar `IntegracaoMensagemFactory`, com os estados `saida()`, `pendente()` e `falhou()`.
- Criar `App\Services\Integracao\Pedidos\SituacaoPedidoExterno::de(PedidoExterno): array`, extraído de `PedidosController::situacao()`/`motivo()`. O controller passa a usar essa classe, e a resposta do `GET` não muda (os testes existentes provam).
- **Testes:** mapa `deStatusExterno` e a resposta do `GET` igual à de antes.
- **Commit:** `Integração apps: dados da saída e corpo do pedido compartilhado`.

### Tarefa 2: Publicador (gravação no outbox)
- Criar `App\Services\Integracao\Saida\PublicadorDeEventos::publicar(CanalIntegracao, EventoIntegracaoEnum, array $dados, ?int $pedidoId = null): ?IntegracaoMensagem`:
  - aplica a D37: sem URL ou com o canal inativo, devolve `null`;
  - monta o corpo da D33;
  - substitui a `catalogo.atualizado` pendente do canal (D36);
  - agenda o envio com `DB::afterCommit(fn () => EnviarMensagemIntegracaoJob::dispatchAfterResponse($id))`.
- **Testes:** canal sem URL ou inativo não grava; o corpo tem `id_evento` UUID e `ocorrido_em`; a substituição da pendente de catálogo; com o job "fakeado" (`Bus::fake`), o envio é despachado só depois do commit (rollback não despacha).
- **Commit:** `Integração apps: publicador de eventos (outbox)`.

### Tarefa 3: Enviador, job, comando e aviso de falha
- Criar `App\Services\Integracao\Saida\EnviadorDeWebhook::enviar(IntegracaoMensagem): ResultadoEnvio`:
  - aplica a reserva da D31, a ordem por pedido da D36, o canal inativo da D37 (devolve a mensagem para pendente sem gastar tentativa), a assinatura e os cabeçalhos da D33, e os limites da D32;
  - grava `http_status`, `resposta`, `ultimo_erro`, `tentativas` e `enviado_em`, ou a `proxima_tentativa_em`.
- Ao virar `falhou`, enviar a `MensagemIntegracaoFalhouNotification` (D41).
- Criar `EnviarMensagemIntegracaoJob` (só chama o enviador) e o comando `integracao:enviar-mensagens` (`--limite=30`), agendado a cada minuto com `withoutOverlapping()` e `runInBackground()`, no padrão do Kernel.
- **Testes (`Http::fake`):**
  - 2xx vira `enviado`;
  - 500 e timeout reagendam em +1, +5, +15 e +60 min, e a quinta falha vira `falhou` e notifica uma vez;
  - redirecionamento conta como falha;
  - a assinatura confere com `hash_hmac` do corpo;
  - duas chamadas seguidas na mesma mensagem fazem um único HTTP (reserva);
  - uma mensagem posterior do mesmo pedido espera a anterior;
  - canal inativo não gasta tentativa;
  - o comando respeita o limite.
- **Commit:** `Integração apps: envio dos webhooks com retentativas`.

### Tarefa 4: Eventos de pedido
- Em `PedidoExternoStatusObserver::sincronizar()`, quando `sincronizarStatus()` devolve `true`, publicar o evento da D34 com `SituacaoPedidoExterno::de()`, exceto no cancelamento pedido pelo app (D35, F5).
- Conferir que os caminhos com `updateQuietly` (F4) também publicam.
- **Testes (feature, pelo `PedidoStatusService` e pelas ações do painel):**
  - aceitar gera `pedido.aceito` com o tempo estimado;
  - o ciclo completo gera aceito, em_preparo, pronto e retirado, sem `concluido`;
  - recusar gera `pedido.recusado` com o motivo;
  - cancelar depois do aceite gera `pedido.cancelado`;
  - o cancelamento pedido pelo app não gera evento;
  - desfazer o Retirado (`cancelarEntregue`) gera `pedido.cancelado`;
  - pedido que não é de app não gera nada.
- **Commit:** `Integração apps: eventos de status do pedido`.

### Tarefa 5: Catálogo e loja por comparação (D38)
- Criar `CatalogoPublicado::atualizar(CanalIntegracao): array`, que esquece e remonta.
- Criar `App\Services\Integracao\Saida\VigiaDoCanal::verificar(CanalIntegracao): void`, com a lógica da D38 e a primeira execução silenciosa.
- Criar o comando `integracao:avisar-mudancas`, a cada minuto com `withoutOverlapping()`.
- **Testes:**
  - pausar um produto do canal gera um `catalogo.atualizado` com a nova versão;
  - rodar de novo sem mudança não gera nada;
  - a primeira execução só grava;
  - mudar a hora (com `travel`) para fora do horário gera `loja.fechada`, e voltar gera `loja.aberta`;
  - canal sem webhook não grava.
- **Commit:** `Integração apps: aviso de catálogo e de loja por comparação`.

### Tarefa 6: Pausar e retomar apps (D39, se a pergunta 1 for "sim")
- `SituacaoLojaService` passa a considerar `fechado_ate` e expõe `fechada_ate`.
- Criar a ação compartilhada `PausarAppsAction` e a `RetomarAppsAction`, no cabeçalho do `PainelPedidos` (visível com algum canal ativo) e no `EditCanalIntegracao`. Depois de gravar, elas chamam `VigiaDoCanal::verificar()`.
- No painel, mostrar um aviso "Apps pausados até HH:MM" enquanto houver canal pausado.
- **Testes:**
  - pausar 30 min fecha a loja no `GET /loja` e faz o `POST /pedidos` devolver 409;
  - gera `loja.fechada` na hora;
  - retomar gera `loja.aberta`;
  - a pausa vencida reabre sozinha (o comando gera `loja.aberta`);
  - a ação respeita a permissão.
- **Commit:** `Integração apps: pausar e retomar a loja nos apps`.

### Tarefa 7: Tela de mensagens, evento de teste e URL
- Criar `IntegracaoMensagemResource` (List e View, sem Create/Edit), a `IntegracaoMensagemPolicy` (D40) e as ações "Reenviar" e "Reenviar falhas" (via `EnviadorDeWebhook::reenviar()`), com o badge de navegação.
- Acrescentar a ação "Enviar evento de teste" (D42), tirar o "(Fase 3)" do título da seção e acrescentar a validação de URL (D43) no form do canal.
- **Testes (Livewire):**
  - a lista mostra e filtra;
  - "Reenviar" numa falhou volta para pendente e envia;
  - o usuário sem permissão não vê a tela;
  - o evento de teste mostra o HTTP;
  - `http://` é recusado fora do modo teste.
- **Commit:** `Integração apps: tela de mensagens, reenvio e evento de teste`.

### Tarefa 8: Retenção
- Criar o comando `integracao:limpar-mensagens` (D44), diário às 04:30.
- **Testes:** apaga só o que tem mais de 90 dias e o status certo.
- **Commit:** `Integração apps: retenção das mensagens`.

### Tarefa 9: QA no navegador, revisão e registro
- QA na cópia `testing_apps_qa`: subir um receptor local (`php -S` com um script que grava as requisições e responde 200 ou 500 conforme um arquivo de controle), ligar o canal a ele (`http`, modo teste) e verificar:
  - ciclo do pedido;
  - recusa;
  - pausa de produto;
  - pausar e retomar apps;
  - falha e reenvio pela tela;
  - evento de teste.
- Conferir a assinatura no receptor.
- Revisão pelo `laravel-reviewer`, correções e registro do resultado na §8.

## 6. Deploy (quando for a hora; não nesta fase)
1. `php artisan migrate` (1 migration).
2. `config:cache` e reinício do PHP, para recarregar a OPcache.
3. Conferir que o cron do `schedule:run` roda a cada minuto. Sem ele, o envio imediato ainda funciona, mas as **retentativas e os avisos de catálogo e loja param**.
4. Em cada canal: preencher a URL e o segredo do webhook e clicar em "Enviar evento de teste".
5. Conferir se a hospedagem permite HTTP de saída para o domínio do app (a NFe.io e a Stone já saem, então deve permitir).

## 7. Riscos
- **App lento ou fora do ar:** o envio imediato roda depois da resposta e não trava a tela. O timeout curto e o lote limitado protegem o lsphp (F11).
- **Envio duplicado** (cron e envio imediato ao mesmo tempo, ou timeout depois de o app já ter gravado): a reserva evita o primeiro caso. Para o segundo, o app deduplica por `id_evento` (contrato).
- **Catálogo remontado a cada minuto por canal:** o custo é o mesmo de um `GET /catalogo` sem cache, uma vez por minuto. Com 2 canais é desprezível. Se crescer, dá para trocar por uma marca de "algo mudou".
- **Cancelado depois de retirado** (desfazer o Retirado por estorno): o app precisa aceitar `pedido.cancelado` depois de `pedido.retirado`. Fica documentado na Fase 4.
- **URL apontando para a rede interna:** só o Admin cadastra. Por isso não há bloqueio de IP nesta fase.

## 8. Resultado da execução (12/12/2026)

**Commits:**
- tarefas: `4414aa48` (dados e corpo do pedido compartilhado) · `08a39639` (publicador) · `91f634ec` (envio com retentativas) · `79d1ec90` (eventos de pedido) · `bd087ba3` (catálogo e loja por comparação) · `649d370a` (pausar/retomar apps) · `702eb47a` (tela de mensagens, reenvio, evento de teste) · `e8b8cdb0` (retenção);
- correções da revisão: `91c4b48a`, `3f99d367`, `6ddce496`, `bbe11089`.

**Desvios e decisões tomadas na execução:**
- **D35:** o cancelamento sem evento é só o que o `POST …/cancelamento` responde com 200. É marcado em `CancelamentoPedidoExterno::estaCancelando()` enquanto o `cancelar()` roda. Se o app pede, recebe 409 e a equipe cancela depois, o `pedido.cancelado` sai normalmente.
- **D36:** a `catalogo.atualizado` pendente recebe o corpo novo, com `id_evento` novo. Se a troca acontece durante um envio, o envio não marca `enviado` e a versão nova sai em seguida.
- **D38:**
  - O `VigiaDoCanal` calcula a versão do catálogo dentro do lock do canal.
  - Pausar e retomar verificam o canal antes e depois. Assim, um canal que o cron nunca viu também avisa `loja.fechada`.
- **D39:**
  - Quem pausa no painel é quem pode aceitar pedido de app (`accept:pedido`). Na página do canal, só quem edita o canal.
  - A opção virou "Até o fim do expediente": vai até o fechamento do horário de funcionamento corrente, inclusive o que passa da meia-noite.
  - `GET /loja` ganhou `fechada_ate`, e `proxima_abertura` reflete o fim da pausa.
- **D40:**
  - O badge e o "Reenviar falhas" não contam o `teste.ping`.
  - A ação em lote para depois de 30 s.
- **D41/D32 (configuração):** canal sem segredo, `http://` fora do modo teste ou segredo que não decifra contam como falha registrada e seguem as retentativas. Corrigindo o cadastro dentro da janela, a mensagem sai sem reenvio manual.
- **Robustez:**
  - Qualquer erro depois da reserva conta tentativa, e o comando segue para a próxima mensagem.
  - A URL é mascarada no `ultimo_erro` e na notificação.
  - Depois de uma falha de conexão, o envio imediato de um canal pula por 60 s e o cron assume. Isso protege o lsphp (F11).
- **D42:** o evento de teste funciona também com o canal inativo, para homologar antes de ativar.

**Testes:** bateria ampla com 1.265 testes OK: pasta `tests/Feature/Integracao` (254) mais 109 arquivos de totais, promoções, cupom, cardápio e checkout, Atender Pedido, PDV, Stone, cortesia, finalização de venda, contabilização, painel de pedidos, horário de funcionamento, status do pedido e fechamento de caixa. Há só 1 aviso de depreciação do PHPUnit, que não é falha.

**QA no navegador** (cópia do dev `testing_apps_qa`, com um receptor local que confere o HMAC):
- **Evento de teste:** HTTP 200 em 18 ms. O `http://` fora do modo teste foi recusado.
- **Ciclo do pedido:** chegaram `pedido.aceito` (30 min), `em_preparo`, `pronto` e `retirado`, sem `concluido`.
- **Recusa e cancelamento:** a recusa chegou com o motivo. O cancelamento do app em Novos não gerou evento. O cancelamento negado (409) não gerou evento.
- **Catálogo:** a pausa de produto gerou um único `catalogo.atualizado`, e a segunda verificação, sem mudança, não gerou nada.
- **Pausar apps:**
  - O painel mostrou "Apps pausados até HH:MM", e o `GET /loja` respondeu `aberta=false` com `fechada_ate`.
  - Com o receptor em 500, o `loja.fechada` foi a `falhou` na quinta tentativa e avisou os gestores.
  - O "Reenviar" da tela entregou a mensagem com o mesmo `id_evento`, e "Retomar apps" mandou `loja.aberta`.
- **Assinatura:** válida em todas as mensagens.
- **Console:** sem erros.
