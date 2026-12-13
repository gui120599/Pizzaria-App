# Roteiro de homologação — Integração de apps de delivery com o PizzariaAPP

- **Para quem:** equipe técnica do app de delivery parceiro.
- **Sistema da loja:** PizzariaAPP (ERP da loja, desenvolvido pela Razel Tec).
- **API:** API de Parceiros, versão 1 (`/api/parceiros/v1`).
- **Documentação completa:** `https://<domínio do PizzariaAPP>/parceiros/api` (pública, sem login). O arquivo OpenAPI está em `https://<domínio do PizzariaAPP>/api/parceiros/v1/openapi.yaml`.
- **Duração típica:** de 1 a 2 dias de trabalho do parceiro, mais um horário combinado com a loja para os passos que dependem dela.

Este roteiro diz **o que testar e como saber que passou**. Os formatos de cada campo, os exemplos completos e os códigos de erro estão na documentação. Em caso de dúvida, vale o que está lá.

---

## 1. O que é a integração

O cliente faz o pedido no app de vocês e paga online. O app envia o pedido ao PizzariaAPP, e a loja o opera só no sistema dela: aceita ou recusa, prepara e avisa quando está pronto para o entregador de vocês retirar. O app fica sabendo de cada mudança.

| Quem faz | O quê | Como |
|---|---|---|
| App → PizzariaAPP | Consulta se a loja está aberta | `GET /loja` |
| App → PizzariaAPP | Baixa o cardápio do canal (categorias, produtos, opções e preços) | `GET /catalogo` e `GET /catalogo/versao` |
| App → PizzariaAPP | Envia o pedido já pago | `POST /pedidos` |
| App → PizzariaAPP | Consulta a situação de um pedido | `GET /pedidos/{id_externo}` |
| App → PizzariaAPP | Pede o cancelamento (o cliente desistiu, por exemplo) | `POST /pedidos/{id_externo}/cancelamento` |
| PizzariaAPP → App | Avisa cada mudança de pedido, de cardápio e de loja | Webhook (`POST` na URL de vocês, assinado) |

Pontos que costumam gerar dúvida:

- **Os IDs são do PizzariaAPP.** O app importa o catálogo e usa os mesmos IDs no pedido (`produto_id` e `opcao_id`). Não existe tabela de-para do nosso lado.
- **O preço é o do canal**, que pode ser diferente do preço do balcão. Promoções da loja não entram no catálogo.
- **A entrega é do app.** A loja prepara e marca "pronto"; o entregador de vocês retira. A taxa de entrega só é registrada.
- **A nota fiscal do pedido não é emitida pela loja**, porque o pagamento é feito ao app.
- **O webhook é recomendado, mas não obrigatório.** Sem ele, tudo pode ser acompanhado pelos `GET`. Para a homologação completa (passos 10 a 12), o webhook é necessário.

## 2. O que vocês recebem e o que nos enviam

**Vocês recebem da loja:**

| Item | Detalhe |
|---|---|
| Token de homologação | Vai no cabeçalho `Authorization: Bearer <token>`. Só vale no canal de homologação. É mostrado uma única vez quando gerado e chega por um canal seguro combinado com vocês. Se vazar, pedimos um novo e o anterior para na hora. |
| URL base | `https://<domínio do PizzariaAPP>/api/parceiros/v1` |
| Documentação | `https://<domínio do PizzariaAPP>/parceiros/api` |
| Segredo do webhook | Combinado entre as equipes e cadastrado no canal. Com ele vocês validam o cabeçalho `X-Assinatura` de cada aviso. Não mandem o segredo por e-mail aberto. |
| Catálogo de homologação | Produtos habilitados no canal de homologação, com preços do canal. Pode ser um recorte do cardápio real. |

**Vocês nos enviam:**

- a URL do webhook de homologação (`http://` ou `https://`);
- o nome e o contato de quem acompanha os testes do lado de vocês;
- um horário para os passos que dependem da loja: o evento de teste (passo 10) e, se quiserem, a pausa da loja (seção 5).

## 3. Como o ambiente de homologação se comporta

A homologação usa um **canal em modo teste**, separado do canal de produção, com token próprio. Nesse canal:

- **Os pedidos não viram pedidos reais.** Passam pelas mesmas validações, respostas e idempotência da produção, mas não vão para a cozinha, o estoque nem o caixa da loja. Por isso o `pedido_id` vem **`null`** nas respostas e nos eventos. Em produção ele vem preenchido.
- **A loja fica sempre aberta**, mesmo fora do horário de funcionamento. A exceção é uma pausa feita pela loja, combinada com vocês, para testar o `409 loja_fechada` e os eventos `loja.fechada` e `loja.aberta`.
- **Um simulador automático avança cada pedido de teste em um status por minuto:**

  | Tempo depois do envio | Status | Evento enviado |
  |---|---|---|
  | 0 | `aguardando_aceite` | — (é a resposta do `POST`) |
  | ~1 min | `aceito` (tempo estimado 30 min) | `pedido.aceito` |
  | ~2 min | `em_preparo` | `pedido.em_preparo` |
  | ~3 min | `pronto` | `pedido.pronto` |
  | ~4 min | `retirado` | `pedido.retirado` |
  | ~5 min | `concluido` | — (status interno, sem evento) |

  O passo roda na virada de cada minuto, então o primeiro pode levar de poucos segundos a 1 minuto. A loja também pode avançar, recusar ou cancelar um pedido de teste à mão, quando combinado.
- **Se o webhook de vocês falhar,** o simulador **segura aquele pedido** até o aviso pendente ser entregue numa retentativa ou se esgotar (5 tentativas, cerca de 80 minutos). Corrijam o endpoint e peçam para a loja reenviar o aviso: o pedido volta a andar.
- **Para testar a recusa,** escrevam `#recusar` na `observacao` do pedido (ou na de um item). No primeiro passo o pedido é recusado com o motivo "Teste de recusa".
- **O webhook aceita `http://`** (em produção, só `https://`).
- **Toda requisição fica registrada,** inclusive os `GET` bem-sucedidos. É o registro que marca sozinho o checklist da loja e ajuda a depurar com vocês. O limite de 120 requisições por minuto vale também aqui.

## 4. Os 12 passos

Cada passo abaixo corresponde a um item do checklist de homologação que a loja acompanha na tela do canal. O checklist é marcado sozinho, a partir das requisições e dos avisos registrados: não é preciso nos mandar print de cada um. A tabela de evidências do Anexo é opcional e ajuda na conversa.

Todas as chamadas levam `Authorization: Bearer <token de homologação>`, e as com corpo levam `Content-Type: application/json`.

### Passo 1 — Consultar a loja

- **Enviar:** `GET /loja`.
- **Esperar:** `200` com `aberta: true`, `tempo_estimado_minutos`, `proxima_abertura`, `proxima_abertura_em`, `fechada_ate` e `horarios`.
- **Critério:** item "Consultou a loja (GET /loja)" marcado.

### Passo 2 — Baixar o catálogo

- **Enviar:** `GET /catalogo`.
- **Esperar:** `200` com `versao`, `gerado_em`, `categorias` e `produtos`. Cada produto pode ter `grupos_opcoes`: `sabores` (pizza de vários sabores), `pergunta:{id}` (por exemplo, a borda) e `adicionais`.
- **Fazer com o retorno:** importar o cardápio no app guardando os IDs, e não vender o que vier com `disponivel: false`. Guardar a `versao`.
- **Critério:** item "Baixou o catálogo (GET /catalogo)" marcado.

### Passo 3 — Consultar a versão do catálogo

- **Enviar:** `GET /catalogo/versao`.
- **Esperar:** `200` com a mesma `versao` do passo 2, se nada mudou no cardápio.
- **Fazer com o retorno:** se a `versao` mudou, baixar o `GET /catalogo` de novo. Recomendamos consultar a versão a cada 1 a 5 minutos, ou ao receber o evento `catalogo.atualizado`. O catálogo fica em cache por 60 segundos do nosso lado.
- **Critério:** item "Consultou a versão do catálogo (GET /catalogo/versao)" marcado.

### Passo 4 — Enviar um pedido

- **Enviar:** `POST /pedidos` com um pedido válido, montado a partir do catálogo do passo 2. Exemplo mínimo (troque os IDs e os preços pelos do catálogo de vocês):

  ```json
  {
    "id_externo": "APPX-H-0001",
    "criado_em": "2026-12-12T19:40:00-03:00",
    "cliente": { "nome": "Maria", "telefone": "64999990000" },
    "itens": [
      {
        "produto_id": 346,
        "quantidade": 1,
        "preco_unitario": 64.90,
        "observacao": "sem cebola",
        "opcoes": [
          { "opcao_id": "pergunta_opcao:22", "quantidade": 1, "preco": 12.00 }
        ]
      }
    ],
    "valores": { "subtotal": 76.90, "desconto": 0, "taxa_entrega": 7.00, "total": 83.90 },
    "pagamento": { "pago_online": true, "metodo": "pix", "valor": 83.90 },
    "observacao": "interfone 12"
  }
  ```

  As contas são conferidas com tolerância de R$ 0,01: subtotal do item = `quantidade × (preco_unitario + opções de pergunta e de adicional)`; `subtotal` = soma dos itens; `total` = `subtotal − desconto + taxa_entrega`; `pagamento.valor` = `total`. Na pizza de vários sabores, o `preco_unitario` já é o preço da pizza (média ou maior, pelo `tipo_preco` do grupo `sabores`). As regras completas estão em "Regras do pedido", na documentação.
- **Esperar:** `201` com `{"pedido_id": null, "id_externo": "APPX-H-0001", "status": "aguardando_aceite", "alertas": []}`.
  - Preço diferente do catálogo **não** recusa o pedido: ele entra com o alerta `divergencia_preco`. Produto pausado entra com o alerta `produto_pausado`.
- **Critério:** item "Enviou um pedido aceito (POST /pedidos → 201)" marcado. "Aceito" aqui quer dizer aceito pela API, não o status `aceito`.

### Passo 5 — Reenviar o mesmo pedido

- **Enviar:** o mesmo `POST /pedidos` do passo 4, com o mesmo `id_externo`. Simula a retentativa do app depois de um timeout.
- **Esperar:** `200` (não `201`) com o mesmo `id_externo` e o status atual. Nenhum pedido novo é criado. O corpo não é comparado: vale o pedido que já existe.
- **Critério:** item "Reenviou o mesmo pedido e recebeu 200 com o mesmo id" marcado.

### Passo 6 — Receber um erro de validação

- **Enviar:** um `POST /pedidos` com um `id_externo` novo e um erro de propósito. Por exemplo, `valores.total` com R$ 1,00 a mais, ou um `produto_id` que não está no catálogo.
- **Esperar:** `422` com `{"erro": "pedido_invalido", "mensagem": "…", "erros": {"valores.total": ["…"]}}`. As mensagens vêm agrupadas pelo caminho do campo. Primeiro só os erros de formato; com o formato certo, todos os erros de cadastro e de contas de uma vez.
- **Fazer com o retorno:** o app não deve repetir o mesmo corpo. Um `422` é erro de integração a corrigir, não falha temporária.
- **Critério:** item "Recebeu um 422 de validação (POST /pedidos)" marcado.

### Passo 7 — Consultar um pedido

- **Enviar:** `GET /pedidos/APPX-H-0001`.
- **Esperar:** `200` com `pedido_id` (`null` em homologação), `id_externo`, `status`, `status_atualizado_em`, `tempo_estimado_minutos`, `motivo` e `alertas`. É o mesmo corpo que vai em `dados` nos eventos `pedido.*`.
- **Critério:** item "Consultou um pedido (GET /pedidos/{id})" marcado.

### Passo 8 — Cancelar um pedido aguardando aceite

- **Enviar:** um pedido novo (`POST /pedidos`) e, logo depois do `201`, `POST /pedidos/{id_externo}/cancelamento` com `{"motivo": "cliente desistiu"}`. O motivo é opcional.
- **Esperar:** `200` com `status: "cancelado"`. O cancelamento é atendido na hora enquanto o pedido está em `aguardando_aceite` ou `aceito`.
  - Esse cancelamento **não gera evento** `pedido.cancelado`: a resposta `200` já é a confirmação.
  - Repetir o pedido de cancelamento de um pedido já cancelado responde `200` de novo, sem mudar nada.
- **Critério:** item "Cancelou um pedido aguardando aceite (200)" marcado.

### Passo 9 — Receber o 409 ao cancelar depois do preparo

- **Enviar:** um pedido novo e esperar ele chegar a `em_preparo` (cerca de 2 minutos; acompanhem pelo evento `pedido.em_preparo` ou pelo `GET`). Então pedir o cancelamento.
- **Esperar:** `409` com `{"erro": "cancelamento_nao_permitido", …}`. A loja recebe um alerta para decidir; em homologação, o pedido segue o ciclo normal. Na produção, se a loja decidir cancelar, o app recebe `pedido.cancelado` depois.
- **Critério:** item "Recebeu 409 ao cancelar depois do preparo" marcado.

### Passo 10 — Receber o evento de teste

- **Antes:** a loja precisa ter a URL do webhook de vocês e o segredo cadastrados no canal.
- **Combinar:** um horário. A loja clica em "Enviar evento de teste" e o PizzariaAPP manda um `POST` para a URL de vocês:

  ```json
  {
    "evento": "teste.ping",
    "id_evento": "7e6d5c4b-3a2f-4e1d-9c0b-a9f8e7d6c5b4",
    "ocorrido_em": "2026-12-12T15:00:00-03:00",
    "dados": { "canal": "appx-homologacao" }
  }
  ```

- **Esperar do lado de vocês:** validar a `X-Assinatura` (seção 6) e responder `2xx` em até 8 segundos. A loja vê na hora o HTTP e o tempo de resposta. O `teste.ping` tem uma tentativa só, sem retentativa.
- **Critério:** item "Evento de teste entregue (teste.ping, 2xx)" marcado.

### Passo 11 — Ciclo completo por webhook

- **Enviar:** um pedido válido, sem `#recusar`, com o webhook já funcionando. O pedido do passo 4 serve, se o webhook já estava cadastrado naquela hora.
- **Esperar:** em cerca de 4 minutos, os eventos `pedido.aceito` (com `tempo_estimado_minutos: 30`), `pedido.em_preparo`, `pedido.pronto` e `pedido.retirado`, nessa ordem, todos respondidos com `2xx`. Não há evento para `concluido`.
- **Fazer com os eventos:** atualizar o pedido no app, deduplicando por `id_evento`.
- **Critério:** item "Ciclo completo entregue por webhook (pedido.retirado, 2xx)" marcado.

### Passo 12 — Recusa por webhook

- **Enviar:** um pedido válido com `"observacao": "#recusar"`.
- **Esperar:** em até 1 minuto, o evento `pedido.recusado`, com `dados.status: "recusado"` e `dados.motivo: "Teste de recusa"`, respondido com `2xx`. Na produção, o motivo é o que a equipe da loja escolher.
- **Fazer com o evento:** tratar o pedido como recusado pela loja. O estorno ao cliente é feito pelo app.
- **Critério:** item "Recusa entregue por webhook (pedido.recusado, 2xx)" marcado.

## 5. Testes recomendados fora do checklist

Não marcam itens do checklist, mas evitam surpresa na produção:

- **Loja fechada:** combinem um horário. A loja pausa o canal de homologação por 30 minutos. Nesse intervalo, vocês recebem o evento `loja.fechada` (com `fechada_ate`), o `GET /loja` responde `aberta: false` e um pedido novo recebe `409 loja_fechada`. Ao retomar, chega `loja.aberta`. O reenvio de um `id_externo` que já existe continua respondendo `200`, mesmo com a loja fechada.
- **Mudança de cardápio:** peçam para a loja mudar o preço de um produto no canal. Em até cerca de 2 minutos chega `catalogo.atualizado` com a nova `versao`, e o `GET /catalogo/versao` passa a devolvê-la.
- **Aviso repetido:** peçam para a loja reenviar um aviso já entregue. Ele chega com o **mesmo** `id_evento`, e o app deve responder `2xx` e ignorar.
- **Limite:** passando de 120 requisições por minuto, a resposta é `429 limite_excedido` com o cabeçalho `Retry-After`. Respeitem esse tempo.
- **Erro do servidor:** em `5xx` ou falha de rede, reenviem a mesma requisição. O `POST /pedidos` é idempotente pelo `id_externo`.

## 6. Como validar a assinatura

Os detalhes e exemplos em PHP, Node.js e Python estão na documentação, em **"Webhooks (avisos do ERP para o app) › Validar a assinatura"**. O essencial:

- Cada aviso traz o cabeçalho `X-Assinatura: sha256=<hex>`, que é o HMAC-SHA256 dos **bytes exatos do corpo**, com o segredo do canal.
- Calculem o HMAC sobre o corpo bruto, **antes** de qualquer parse de JSON. Reformatar o JSON muda a assinatura.
- Comparem em tempo constante (`hash_equals`, `crypto.timingSafeEqual`, `hmac.compare_digest`).
- Assinatura inválida: respondam `401` e descartem o aviso.

```php
$corpo = file_get_contents('php://input');
$esperada = 'sha256=' . hash_hmac('sha256', $corpo, $segredo);

if (! hash_equals($esperada, $_SERVER['HTTP_X_ASSINATURA'] ?? '')) {
    http_response_code(401);
    exit;
}

$evento = json_decode($corpo, true);
// grave o evento (dedupe por $evento['id_evento']) e responda logo
http_response_code(204);
```

Os outros cabeçalhos são `X-Evento` (o mesmo valor de `evento`), `X-Id-Evento` (o mesmo valor de `id_evento`) e `X-Tentativa` (número da tentativa, a partir de 1).

## 7. Regras para receber webhooks

1. **Respondam `2xx` em até 8 segundos.** O PizzariaAPP espera até 3 s para conectar e 8 s no total. Gravem o evento e processem depois.
2. **Redirecionamento (`3xx`) não é seguido** e conta como falha. Cadastrem a URL final.
3. **Retentativas:** sem `2xx`, o aviso é reenviado depois de 1, 5, 15 e 60 minutos (5 tentativas no total). Depois disso fica como falha na loja, que pode reenviar à mão.
4. **Dedupliquem por `id_evento`.** Retentativas e reenvios mandam o mesmo corpo, com o mesmo `id_evento`.
5. **Ordem:** os eventos de um mesmo pedido saem em ordem. Mesmo assim, um reenvio manual pode entregar um evento antigo depois de um novo: comparem `dados.status_atualizado_em` com o que já têm. Na dúvida, consultem `GET /pedidos/{id_externo}`.
6. **`pedido.cancelado` pode chegar depois de `pedido.retirado`,** quando a loja cancela um pedido já retirado (devolvido pelo entregador, por exemplo).
7. **O cancelamento pedido pelo próprio app não gera evento.** A resposta `200` já confirma.
8. **`catalogo.atualizado`, `loja.aberta` e `loja.fechada` não têm ordem:** vale o mais novo. Várias mudanças seguidas podem virar um aviso só.

## 8. Critério de aprovação

A homologação está aprovada quando:

1. o checklist do canal de homologação mostra **12 de 12 passos concluídos**; e
2. **3 pedidos completos sem erro:** três pedidos válidos enviados pelo app, cada um seguindo até `retirado`/`concluido`, com os quatro eventos `pedido.*` respondidos com `2xx` **na primeira tentativa**, sem `5xx` nem timeout do lado de vocês e sem `422` inesperado.

A loja confere os dois pontos na tela do canal e na tela de mensagens, e avisa vocês por escrito.

## 9. Virada para produção

1. **Canal de produção:** a loja cria um canal novo, fora do modo teste, com os produtos e os preços de produção. O canal de homologação continua existindo para testes futuros.
2. **Token novo:** a loja gera o token de produção e entrega pelo canal seguro combinado. O token de homologação não funciona no canal de produção, e vice-versa.
3. **Webhook:** a URL de produção precisa ser `https://`. Combinem um segredo novo, diferente do de homologação. A loja envia um evento de teste para conferir.
4. **Catálogo:** baixem o catálogo do canal de produção antes de abrir. Os IDs continuam sendo os do PizzariaAPP, mas os produtos habilitados e os preços podem ser diferentes dos da homologação.
5. **Dia e hora combinados:** a virada acontece num horário combinado, de preferência num período de movimento menor. A loja acompanha os primeiros pedidos no painel e na tela de mensagens.
6. **O que muda em produção:**
   - o `pedido_id` vem preenchido;
   - a loja segue o horário de funcionamento: fora dele, `GET /loja` responde `aberta: false` e um pedido novo recebe `409 loja_fechada`;
   - quem aceita, recusa e marca pronto é a equipe da loja, sem simulador. O tempo estimado é o que ela informar no aceite.

## 10. Contato

| Assunto | Contato |
|---|---|
| Dúvidas técnicas da API e da homologação | [contato da Razel Tec] |
| Combinar horários (evento de teste, pausa da loja, virada) | [contato da loja] |
| Token, segredo e URLs | [contato da Razel Tec], por canal seguro combinado |

## Anexo — Registro de evidências (opcional)

| Passo | Data e hora | Referência (`id_externo` ou `id_evento`) | Resultado |
|---|---|---|---|
| 1. Consultar a loja | | | |
| 2. Baixar o catálogo | | | |
| 3. Consultar a versão | | | |
| 4. Enviar um pedido (201) | | | |
| 5. Reenviar o mesmo pedido (200) | | | |
| 6. Erro de validação (422) | | | |
| 7. Consultar um pedido | | | |
| 8. Cancelar aguardando aceite (200) | | | |
| 9. Cancelar depois do preparo (409) | | | |
| 10. Evento de teste (2xx) | | | |
| 11. Ciclo completo por webhook | | | |
| 12. Recusa por webhook | | | |
| Pedido completo 1 | | | |
| Pedido completo 2 | | | |
| Pedido completo 3 | | | |
