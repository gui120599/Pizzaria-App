# Módulo de Integração com Apps de Delivery — Desenho

**Projeto:** PizzariaAPP (ERP do Empório da Pizza) · **Data:** 11/12/2026 · **Status:** ✅ aprovado pelo Guilherme em 11/12/2026

---

## 1. Intenção e motivo

O Empório da Pizza vende por dois apps de delivery locais, no estilo iFood: um é gerenciado por um representante, o outro é desenvolvido e gerenciado por uma empresa de Indiara. Hoje a equipe precisa operar três sistemas, os dois painéis dos apps e o ERP.

**O objetivo:** quando o cliente faz um pedido em um desses apps, o pedido entra automaticamente no ERP e é manipulado só lá, do aceite até a retirada pelo entregador. O app de terceiros fica sabendo de tudo sozinho. O cardápio também passa a ter uma única fonte: o ERP publica categorias, produtos, preços e pausas, e os apps só consomem.

**Motivo estratégico:** a Razel Tec pretende vender as soluções da pizzaria para outros estabelecimentos. Uma API de parceiros bem definida, e preparada para o padrão Open Delivery da Abrasel, vira um diferencial comercial do produto.

## 2. Metas, não-metas e anti-metas

**Metas (v1)**
- Pedidos dos dois apps entram no ERP com origem identificada e aparecem no painel de pedidos aguardando aceite.
- Aceitar, recusar, preparar e marcar como pronto acontece só no ERP. O app é avisado de cada mudança de status.
- O app consome o cardápio do ERP: categorias, produtos, opções (tamanhos, sabores, bordas, adicionais), **preço próprio por app** e disponibilidade.
- Pausar um produto, ou abrir e fechar a loja, no ERP reflete nos apps.
- Cada app tem credencial própria e pode ser desligado a qualquer momento.
- Toda mensagem trocada com os apps, recebida ou enviada, fica registrada e pode ser reenviada.

**Não-metas (ficam para depois)**
- Conector Open Delivery. A arquitetura já fica pronta para ele, mas a implementação não entra na v1.
- Conciliação financeira dos repasses dos apps (comissão, taxa, data de repasse).
- Logística própria para esses pedidos. Quem entrega é o entregador do app.
- Pedido criado no ERP e enviado ao app. O fluxo é só app → ERP.

**Anti-metas (seria um fracasso mesmo funcionando)**
- **Pedido duplicado:** o mesmo pedido do app entrar duas vezes no ERP.
- **Pedido perdido em silêncio:** um pedido que o cliente já pagou não aparecer no ERP sem que ninguém fique sabendo.
- Obrigar a equipe a abrir o painel do app em situações normais.
- Quebrar ou atrasar o fluxo atual de pedidos (balcão, garçom, delivery próprio).

## 3. Decisões de operação (definidas pelo Guilherme)

| Tema | Decisão |
|---|---|
| Arquitetura | **Opção C (híbrida):** API própria do ERP agora, com organização interna por conector de canal e formatos inspirados no Open Delivery |
| Aceite | O pedido **aguarda aceite** no painel de pedidos, com alerta. Recusar exige motivo, e o app é avisado |
| Pagamento | **Online pelo app.** O pedido já chega pago |
| Entrega | **Entregador do app.** A pizzaria prepara e avisa que está pronto para retirada |
| Preço | **Preço próprio por app** para o mesmo produto |

## 4. Abordagens consideradas

| | Abordagem | Vantagem | Custo | Decisão |
|---|---|---|---|---|
| A | API própria simples | Esforço mínimo para os parceiros locais | Cada app grande futuro exige um contrato novo | — |
| B | Open Delivery completo | Abre 99Food, Keeta e outros apps do padrão | Os apps locais teriam que implementar o padrão, o que pode travar a integração de hoje | — |
| **C** | **Híbrido** | Resolve os apps locais agora. Open Delivery vira só mais um conector depois | Um pouco mais de estrutura interna na v1 | **Escolhida** |

No Open Delivery, o app é o dono do pedido (o ERP consulta os eventos ou recebe webhook) e o ERP publica o cardápio. Na nossa API própria, o ERP expõe tudo e o app empurra o pedido. A camada interna (seção 6) é a mesma nos dois casos. Só muda o conector.

## 5. Contrato da API de Parceiros (v1)

Prefixo: `https://<dominio-do-PizzariaAPP>/api/parceiros/v1` · JSON · HTTPS obrigatório.

### 5.1 Autenticação
- Cada app tem um **canal de integração** no ERP, com um token próprio. O token aparece **uma única vez** ao ser gerado e é guardado no banco com hash.
- O app envia o cabeçalho `Authorization: Bearer <token>`. Um token inválido ou de canal desativado recebe `401`.
- Limite de requisições por canal (proposta: 120 por minuto).

### 5.2 Endpoints que o ERP expõe (app → ERP)

| Método | Rota | Para quê |
|---|---|---|
| GET | `/loja` | Situação da loja: aberta ou fechada, tempo estimado de preparo, horário de funcionamento |
| GET | `/catalogo` | Cardápio completo do canal: categorias, produtos, grupos de opções, preços do canal, disponibilidade, imagens. Devolve `versao` (hash) |
| GET | `/catalogo/versao` | Só a versão atual, para o app saber se precisa baixar de novo sem trazer tudo |
| POST | `/pedidos` | Envia um pedido novo |
| GET | `/pedidos/{id_externo}` | Situação atual do pedido no ERP |
| POST | `/pedidos/{id_externo}/cancelamento` | O app pede o cancelamento, por exemplo porque o cliente desistiu |

**Formato do catálogo**, inspirado no `merchant` do Open Delivery (os campos exatos ficam no OpenAPI):
```
catalogo
 ├─ versao, gerado_em
 ├─ categorias[]: id, nome, ordem, disponivel
 └─ produtos[]: id, categoria_id, nome, descricao, imagem_url, preco, disponivel
      └─ grupos_opcoes[]: id, nome (ex.: "Escolha 2 sabores"), minimo, maximo, tipo_preco
           └─ opcoes[]: id, nome, preco_adicional, disponivel
```
- **Os IDs são do ERP.** O app importa o catálogo e usa esses IDs nos pedidos, então não existe de-para do nosso lado para os apps locais. O campo `codigo_externo` do vínculo (seção 6) fica reservado para o futuro conector Open Delivery.
- `preco` é o **preço do canal**, não o preço do cardápio do balcão.
- Só aparecem os produtos **habilitados** para aquele canal.
- **Pizza meio a meio, bordas e adicionais** são representados como `grupos_opcoes`. Como isso se traduz para o modelo atual do ERP precisa ser levantado no código (seção 8).

**Corpo do `POST /pedidos`:**
```
id_externo            (obrigatório; único por canal)
criado_em
cliente: nome, telefone (opcional)
itens[]: produto_id, quantidade, preco_unitario, observacao,
         opcoes[]: opcao_id, quantidade, preco
valores: subtotal, desconto, taxa_entrega, total
pagamento: pago_online = true, metodo (pix, cartao…), valor
observacao
```

**Respostas do `POST /pedidos`:**
- `201`: criado, com `{ pedido_id, status: "aguardando_aceite" }`.
- `200`: o mesmo `id_externo` já existe. Devolve o pedido existente e **não cria outro** (idempotência).
- `422`: rejeitado, com a lista de erros (produto inexistente ou não habilitado no canal, opção inválida, soma inconsistente).
- `409`: loja fechada.

**Preço divergente:** se o preço enviado for diferente do preço atual do canal, o pedido **é aceito com o valor enviado** (o cliente já pagou) e fica marcado com o alerta "divergência de preço" no ERP. Rejeitar um pedido já pago gera estorno e atrito. *(decisão do Claude)*

**Produto pausado entre o pedido e o envio:** o pedido entra mesmo assim, com alerta, e a equipe decide no aceite (aceitar e combinar uma substituição, ou recusar). *(decisão do Claude)*

**Cancelamento pedido pelo app:** é aceito automaticamente enquanto o status for `aguardando_aceite` ou `aceito`. A partir de `em_preparo`, a resposta é `409`, e o ERP mostra um alerta para a equipe decidir. *(decisão do Claude)*

### 5.3 Avisos que o ERP envia (ERP → app, por webhook)

Cada canal cadastra uma `webhook_url` e um segredo. O ERP faz `POST` para essa URL com:
```
{ evento, ocorrido_em, id_evento, dados: {…} }
Cabeçalho X-Assinatura: HMAC-SHA256(corpo, segredo)
```

| Evento | Quando |
|---|---|
| `pedido.aceito` | A equipe aceitou. Inclui o tempo estimado |
| `pedido.recusado` | A equipe recusou. Inclui o motivo |
| `pedido.em_preparo` | Entrou em produção |
| `pedido.pronto` | Pronto para o entregador do app retirar |
| `pedido.retirado` | O entregador retirou |
| `pedido.cancelado` | Cancelado pelo ERP após o aceite. Inclui o motivo |
| `catalogo.atualizado` | Mudou preço, produto, categoria ou disponibilidade do canal. Inclui a nova `versao` |
| `loja.aberta` / `loja.fechada` | Mudança de situação da loja |

- O envio é assíncrono, pela fila. Em caso de falha, o ERP tenta de novo com intervalo crescente (proposta: 1, 5, 15 e 60 minutos). Depois disso a mensagem fica como **falhou**, visível no painel e com botão de reenviar.
- Se o app não tiver webhook, ele consegue acompanhar tudo por `GET /pedidos/{id_externo}` e `GET /catalogo/versao`. O webhook é recomendado, não obrigatório.

### 5.4 Ciclo de vida do pedido
```
aguardando_aceite ──aceitar──► aceito ──► em_preparo ──► pronto ──► retirado ──► concluído
        │                        │            │
        └──recusar──► recusado   └────────────┴──cancelar (ERP)──► cancelado
```
Esses status precisam ser mapeados para os status que o pedido já tem hoje no ERP (seção 8). O ciclo acima é o contrato visto pelo app, não necessariamente o enum interno.

## 6. Arquitetura interna (Laravel)

### 6.1 Camadas
```
Rotas api/parceiros/v1 ──► Middleware (token do canal, limite, log)
                               │
                 ┌─────────────┴──────────────┐
         Conector "ApiPropria"      (futuro) Conector "OpenDelivery"
                 │  traduz o formato do canal para DTOs internos
                 ▼
   CatalogoDoCanal  ·  EntradaDePedido (DTO)  ·  CriadorDePedidoExterno
                 │
                 ▼
   Pedido (modelo atual) ── Observer de status ──► Outbox de mensagens ──► Job de envio ──► Webhook do app
```
- **Conector por canal:** cada tipo de integração implementa uma interface comum, com operações como montar o catálogo, traduzir o pedido recebido e formatar o evento de saída. Os dois apps locais usam o mesmo conector `ApiPropria`, cada um com seu próprio canal (token, URL, preços).
- **`CriadorDePedidoExterno`** reaproveita a lógica que já cria pedidos no ERP. Ele não duplica regras de cálculo, estoque ou cozinha, e **não dispara a emissão de NFC-e** (seção 12). Roda dentro de uma transação, com trava por `(canal_id, id_externo)` para não duplicar pedidos que cheguem ao mesmo tempo.
- **Saída por outbox:** a mudança de status do pedido grava uma linha em `integracao_mensagens` na mesma transação, e um job da fila envia. Assim nenhum aviso se perde se o app estiver fora do ar. O Observer segue o padrão de auditoria por Model Observer que o código já usa.
- **Mudanças de catálogo** (produto, preço do canal, pausa, categoria) geram `catalogo.atualizado` com *debounce* (proposta: 1 envio a cada 30 segundos por canal), para não disparar dezenas de avisos durante uma edição em lote.

### 6.2 Dados (nomes em português, com SoftDeletes onde fizer sentido, conforme o padrão do código)

**`canais_integracao`**: o app parceiro.
`id, nome, slug, conector (api_propria | open_delivery), ativo, modo_teste, token_hash, token_gerado_em, webhook_url, webhook_segredo (criptografado), forma_pagamento_id (forma "Online – <app>"), minutos_alerta_aceite, configuracoes (json), timestamps, deleted_at`

**`canal_produtos`**: vínculo e preço por canal.
`id, canal_id, produto_id, preco, ativo, codigo_externo (nullable, reservado), timestamps` · único `(canal_id, produto_id)`.
Se os adicionais e opções também tiverem preço próprio por canal, o mesmo padrão se estende a eles (seção 8).

**`pedidos_externos`**: dados do pedido que vieram do app, sem poluir a tabela `pedidos`.
`id, pedido_id, canal_id, id_externo, status_externo, payload_original (json), valor_pago_online, taxa_entrega_app, alertas (json: divergencia_preco, produto_pausado…), timestamps` · único `(canal_id, id_externo)`.

**`integracao_mensagens`**: registro de tudo e fila de saída.
`id, canal_id, pedido_id (nullable), direcao (entrada | saida), tipo (ex.: pedido.recebido, pedido.aceito, catalogo.atualizado), payload (json), status (pendente | enviado | falhou | recebido | rejeitado), tentativas, http_status, ultimo_erro, proxima_tentativa_em, enviado_em, timestamps`
Política de retenção sugerida: apagar mensagens enviadas com sucesso depois de 90 dias. *(decisão do Claude)*

### 6.3 Dinheiro do pedido
- O pedido entra **já pago**, com a forma de pagamento do canal (ex.: "Online – App X"). Assim ele aparece nas vendas e no fechamento da sessão de caixa como recebimento online, **sem** afetar o dinheiro da gaveta.
- A **taxa de entrega** fica só como informação em `pedidos_externos.taxa_entrega_app`. Ela não conta como receita da pizzaria, porque quem entrega é o app.
- O valor a receber do app (repasse) e a comissão ficam para a fase de conciliação (não-meta).

## 7. Telas (Filament)

- **Canais de Integração** (admin/gerente): cadastro do canal, ativar/desativar, modo teste, gerar novo token (mostrado uma vez), URL e segredo do webhook, botão "enviar evento de teste".
- **Produtos do canal** (relation manager no canal): habilitar produtos, definir preço do canal, com ações em lote como "habilitar categoria inteira" e "copiar preços do cardápio + X%".
- **Mensagens de integração:** lista filtrável (canal, direção, status) com o JSON de cada mensagem e o botão **Reenviar** para as que falharam. Um contador de falhas aparece no painel do dia.
- **Painel de pedidos (existente):** etiqueta com a origem (ex.: logo ou nome do app), alerta sonoro para pedidos `aguardando_aceite`, ações **Aceitar** (com tempo estimado) e **Recusar** (com motivo obrigatório), botão **Pronto para retirada** e **Retirado**, e os alertas de divergência visíveis no card.
- **Alerta de aceite atrasado:** um comando agendado destaca os pedidos aguardando aceite há mais de `minutos_alerta_aceite`. Ele **não recusa sozinho**, porque o pedido já está pago. *(decisão do Claude)*
- **Modo teste:** os pedidos de um canal em modo teste entram marcados como TESTE, não vão para a cozinha nem para o caixa e não emitem nota. Serve para os parceiros homologarem. *(decisão do Claude)*

## 8. O que o desenvolvedor precisa levantar no código antes do plano

Estes oito pontos dependem do repositório e devem ser verificados pelo Claude Code antes de escrever o plano de implementação:

1. **Modelo de produtos com opções:** como o ERP representa hoje pizza meio a meio, tamanhos, bordas, adicionais e a pizza quadrada por sabor. A partir disso, definir como cada um vira `grupos_opcoes` no catálogo e como as opções de um pedido recebido viram itens e complementos internos.
2. **Criação de pedido:** qual service ou action cria pedidos hoje (delivery próprio, garçom, PDV), para o `CriadorDePedidoExterno` reaproveitar essa lógica. Garantir que o caminho dos pedidos externos não aplique as promoções do ERP nem consuma os limites da promoção relâmpago ou da promoção adicional (seção 11).
3. **Status do pedido:** os status internos existentes e o mapeamento para o ciclo da seção 5.4. Também verificar como o painel de pedidos e o futuro painel da cozinha (KDS) mudam esses status.
4. **Formas de pagamento e sessão de caixa:** como registrar o recebimento online sem afetar a gaveta, compatível com o módulo de Fechamento de Caixa.
5. **Pausa de produtos e abertura/fechamento da loja:** onde isso é controlado hoje, para disparar `catalogo.atualizado` e `loja.*`.
6. **Fila e agendador:** se o projeto já roda um worker de fila e o scheduler em produção. Se não roda, isso entra no plano.
7. **Autenticação de API:** se o Sanctum já está instalado. Senão, criar um middleware próprio de token por canal.
8. **Emissão fiscal:** onde a NFC-e é disparada hoje (automática ou manual) e como os relatórios de situação das notas classificam os pedidos, para que os pedidos dos apps fiquem fora da emissão e não apareçam como pendência (seção 12).

## 9. Entregáveis para os parceiros

- **Documentação da API** em formato OpenAPI (arquivo `.yaml` ou página gerada), com exemplos de catálogo, pedido, respostas de erro, eventos de webhook e como validar a `X-Assinatura`.
- **Credenciais de teste** (canal em modo teste) para cada app homologar antes de ir para produção.
- **Roteiro de homologação:** importar o catálogo, enviar um pedido, receber os eventos aceito → pronto → retirado, testar a recusa, o cancelamento e o reenvio duplicado.

## 10. Fases sugeridas

1. **Base:** canais, token, middleware, registro de mensagens, `GET /loja`, `GET /catalogo` com preço por canal e tela de produtos do canal.
2. **Pedidos de entrada:** `POST /pedidos` com idempotência e validação, `GET /pedidos/{id}`, criação no ERP e ajustes no painel de pedidos (origem, aceite, recusa).
3. **Saída:** outbox, webhooks de status, `catalogo.atualizado`, `loja.*`, tela de mensagens e reenvio.
4. **Homologação:** documentação OpenAPI, modo teste, primeiro app (o que estiver mais disponível) e depois o segundo.
5. **(Futuro)** Conector Open Delivery e conciliação dos repasses.

## 11. Decisões propostas pelo Claude (aprovadas pelo Guilherme)

- O app usa os IDs do ERP, então não há de-para para os apps locais.
- Preço divergente é aceito com alerta, não rejeitado.
- Produto pausado no momento do pedido: o pedido entra com alerta e a equipe decide no aceite.
- O app só cancela sozinho até o status `aceito`.
- Não há recusa automática por tempo, só alerta.
- O pagamento online entra na sessão de caixa como forma "Online – App", sem afetar a gaveta. A taxa de entrega não é receita.
- Modo teste para homologação.
- Retenção de 90 dias para mensagens enviadas.
- Retentativas em 1, 5, 15 e 60 minutos. Debounce de 30 segundos para o catálogo.
- Limite de 120 requisições por minuto por canal.
- As promoções do ERP (relâmpago, adicional, cupons) **não** se aplicam aos canais externos na v1. O app recebe só o preço do canal, e promoções nos apps são configuradas no próprio app.

## 12. Nota fiscal (decidido pelo Guilherme)

- O ERP **não emite NFC-e** para pedidos vindos dos apps, porque o pagamento é feito ao app de delivery. O caminho dos pedidos externos não pode disparar a emissão fiscal automática nem deixar o pedido como pendente de nota nos relatórios de situação fiscal.