# Integração com Apps de Delivery — Plano da Fase 1 (Base)

> **Desenho:** `docs/specs/2026-12-11-integracao-apps-delivery-design.md` (aprovado em 11/12/2026).
> **Branch:** `feature/integracao-apps-delivery` (worktree `.claude/worktrees/integracao-apps-delivery`).
> **Status:** aprovado pelo Guilherme em 11/12/2026, com D5 = (b) percentual de acréscimo por canal. Em execução.
> **Escopo da fase (desenho §10):** canais, token, middleware, registro de mensagens, `GET /loja`, `GET /catalogo` (+ `/catalogo/versao`) com preço por canal e a tela de produtos do canal.
> **Fora desta fase:** `POST /pedidos` e tudo de pedido (Fase 2); outbox, webhooks e `loja.*` (Fase 3); OpenAPI e modo teste efetivo (Fase 4).

**Para quem executa (subagente):** cada tarefa da seção 5 é independente, tem arquivos, testes e commit próprios. Leia as seções 1 a 4 antes de qualquer tarefa. Siga a skill `laravel-dev` e o `CLAUDE.md`, **com duas exceções**: o projeto usa a **estrutura do Laravel 10** (`app/Http/Kernel.php`, `app/Console/Kernel.php`, `RouteServiceProvider`), não o `bootstrap/app.php`; e o `CLAUDE.md` está desatualizado nos nomes (o real é `pedido_*`, `produtos`, status em português).

---

## 1. Fatos do código que este plano usa

Levantados em 11/12/2026 (agente Explore + leitura direta).

| Tema | Fato | Onde |
|---|---|---|
| Tamanho | **Tamanho é a categoria.** Cada sabor × tamanho é um produto ("Calabresa Grande" e "Calabresa Média" são dois produtos). Não há FK entre eles. | `FichaTecnicaForm.php:61`, `DuplicarFichaTecnicaAction.php:18` |
| Meio a meio | Sabores são **outros produtos da mesma categoria** com `categoria_permite_sabores`. Quantidades válidas em `quantidades_sabores` (`quantidade_sabor_quantidade` 1..6; discretas). Regra de preço `RegraPrecoSaboresEnum` MEDIA ou MAIOR (`Categoria::regraPrecoSaboresResolvida()`). Gravação: uma linha em `itens_pedidos`, 1º sabor em `item_pedido_produto_id`, todos em `item_pedido_sabores` (JSON). | `Categoria.php:192-259`, `PrecificadorService.php:367-543`, `Concerns/TemSabores.php` |
| Quadrada | Só `categoria_formato_pizza = QUADRADA` (desenho no cardápio). É mais uma categoria-tamanho. | `CardapioService.php:271` |
| Perguntas | Grupo com mín/máx já existe: `perguntas` (`pergunta_produto_id` **ou** `pergunta_categoria_id`, `pergunta_texto`, `pergunta_minimo`, `pergunta_maximo`, `pergunta_ativa`) e `pergunta_opcoes` (`pergunta_opcao_nome`, `pergunta_opcao_valor`, `pergunta_opcao_ativa`). Item comum: `Produto::perguntasAplicaveis()` (mãe → categoria → produto). Pizza de sabores: **só** `Categoria::perguntasAplicaveis()`. | `Pergunta.php`, `Produto.php:522`, `Categoria.php:177`, `LancamentoItemPedidoService.php:76-81` |
| Bordas | **Ambíguo:** podem ser Pergunta da categoria ("Escolha a borda", usada pelo `RoteadorProducao::borda()`) ou Adicional ("Borda de catupiry"). O catálogo publica os dois, então funciona nos dois casos. | `CategoriaResource.php:171`, `RoteadorProducao.php:530`, `AdicionalResource.php:67` |
| Adicionais | `adicionais` (`adicional_nome`, `adicional_valor`, sem mín/máx, sem pausa) + pivô `adicionais_produtos` (`ap_*`, SoftDeletes) via `Produto::adicionais()`. Sem quantidade por adicional (não existe "2x bacon"). Na pizza de sabores valem só os vinculados a **todos** os sabores. | `Adicional.php`, `Produto.php:539`, `LancamentoItemPedidoService.php:510-525,659-681` |
| Preço por canal | **Não existe.** Só `produto_preco_venda` (+ promocional com janela). | — |
| Disponibilidade | `Produto::visivelNoCardapio()` / `scopeVisivelCardapio()` = `produto_cardapio` + regra de estoque. Pausa (`PausaProdutoService`, `produto_pausas`) desliga `produto_cardapio`. | `Produto.php:252-272`, `Services/Gestao/PausaProdutoService.php` |
| Loja | Só `horarios_funcionamento` com `HorarioFuncionamento::estaAberto()` / `proximoHorario()`. Não há "fechar agora" nem tempo estimado. | `app/Models/HorarioFuncionamento.php` |
| API | `routes/api.php` (prefixo `/api`, grupo `api`). Sanctum instalado mas **sem uso**; `User` usa Passport. Padrão de token próprio com hash: `dispositivos_cozinha.token_hash`. Rate limiters em `RouteServiceProvider::boot()`. Aliases de middleware em `app/Http/Kernel.php` (`$middlewareAliases`). | `app/Http/Kernel.php:55`, `RouteServiceProvider.php:28-64` |
| Autorização | Shield com `Gate::before` para o papel **Admin** (passa em tudo). Policies no padrão `view_any:<recurso>` (ver `HorarioFuncionamentoPolicy`). Permissions novas são criadas por migration (ver `2026_12_08_163520_seed_ponto_balcao_permission.php`). | `config/filament-shield.php:80`, `app/Policies/` |
| Testes | PHPUnit 11, `RefreshDatabase`, `User::factory()->admin()`, factories de `Produto`, `Categoria`, `Pergunta`, `PerguntaOpcao`, `Adicional`, `AdicionaisProduto`, `QuantidadeSabor`. Modelo de teste Filament: `tests/Feature/AdicionalFilamentTest.php`. | `tests/Feature/` |
| Fila/cron | Sem worker permanente; cron `schedule:run` em produção não confirmado. **A Fase 1 não depende de fila nem de cron.** | `app/Console/Kernel.php` |

## 2. Decisões desta fase (aprovar antes de executar)

| # | Decisão | Recomendação |
|---|---|---|
| **D1** | **Tamanho e meio a meio.** Cada produto do ERP (sabor × tamanho) vira um produto do catálogo, com o **ID do ERP**. Em categoria com sabores, o produto ganha o grupo `sabores`, cujas opções são os **outros** produtos da mesma categoria habilitados no canal. O app nunca escolhe "tamanho": escolhe "Pizza Grande Calabresa" e, se quiser, "+ Portuguesa". Isso espelha a gravação interna (1º sabor = produto do item). | ✅ adotar |
| **D2** | **Preço do meio a meio.** O grupo `sabores` traz `tipo_preco` = `media` ou `maior` (da categoria) e cada opção traz `preco` = **preço do canal daquele sabor**. Preço do item = média (ou maior) entre o produto e os sabores escolhidos. O grupo traz `quantidades_permitidas` (quantos sabores **extras** são válidos, ex.: `[1, 2]` para meia e terço), porque `minimo/maximo` não expressa buracos. | ✅ adotar |
| **D3** | **Perguntas (inclui borda) viram grupos 1:1**, `tipo_preco: soma`. Produto em categoria com sabores publica **só as perguntas da categoria** (mesma regra do ERP para pizza de sabores); os demais usam `perguntasAplicaveis()` do produto. | ✅ adotar |
| **D4** | **Adicionais viram um grupo sintético "Adicionais"** (`minimo 0`, `maximo` = quantidade de adicionais, cada opção no máximo 1x, `tipo_preco: soma`) com os adicionais do produto. A interseção entre sabores fica para a validação do pedido (Fase 2). | ✅ adotar |
| **D5** | **Preço de adicionais e opções de perguntas no canal.** (a) usar o preço do cadastro, igual ao balcão; ou (b) um **percentual de acréscimo por canal** aplicado a adicionais e opções (coluna `percentual_acrescimo_opcoes` no canal). Preço individual por adicional por canal fica fora da v1. | ✅ **(b) percentual por canal** (decidido em 11/12/2026) |
| **D6** | **IDs das opções são strings com tipo:** `sabor:346`, `pergunta_opcao:21`, `adicional:3`; grupos `sabores`, `pergunta:7`, `adicionais`. Evita colisão entre tabelas e deixa o `POST /pedidos` (Fase 2) sem ambiguidade. | ✅ adotar |
| **D7** | **Disponibilidade:** só aparecem produtos com vínculo `canal_produtos.ativo = true`. `disponivel` = `visivelNoCardapio()` (pausa do cardápio online e estoque valem também para os apps). Opções de pergunta inativas são omitidas. Adicional não tem pausa: sempre disponível. | ✅ adotar |
| **D8** | **Promoções ignoradas no catálogo** (relâmpago, adicional, combo, `produto_preco_promocional`). Só o preço do canal. Consequência do desenho §11. | ✅ adotar |
| **D9** | **`GET /loja`:** `aberta` = canal ativo **e** `HorarioFuncionamento::estaAberto()`. `tempo_estimado_minutos` vem de uma coluna nova no canal (`tempo_preparo_minutos`, padrão 40). Fechar a loja manualmente fica para a Fase 3, junto com `loja.*`. | ✅ adotar |
| **D10** | **Token próprio por canal**, não Sanctum (o `User` usa Passport e parceiro não é `User`). Token `Str::random(64)`, guardado como `hash('sha256')` com índice único, mostrado uma vez. | ✅ adotar |
| **D11** | **Registro de mensagens na Fase 1:** grava em `integracao_mensagens` (direção `entrada`) toda requisição **não-GET** e toda resposta **≥ 400**, incluindo a 401 sem canal (`canal_id` nulo). GETs bem-sucedidos (consultas de catálogo e loja, que os apps fazem em polling) **não** viram mensagem: só atualizam `ultimo_acesso_em` no canal, no máximo 1 gravação a cada 30 s. | ✅ adotar |
| **D12** | **Versão do catálogo** = `sha256` do JSON canônico (sem `versao` e `gerado_em`). Catálogo em cache por canal por 60 s, porque `GET /catalogo/versao` é polling. A invalidação ativa entra na Fase 3. | ✅ adotar |
| **D13** | **Acesso à tela de canais:** só Admin por padrão (Policy + permissions criadas, sem conceder a nenhum papel). O Gerente pode ganhar acesso pela tela de papéis. Motivo: a tela gera tokens. | ✅ adotar (o desenho dizia admin/gerente) |

## 3. Contrato da Fase 1

Prefixo `/api/parceiros/v1`, JSON, cabeçalho `Authorization: Bearer <token>`. Erros sempre em JSON: `{"erro": "<codigo>", "mensagem": "<texto pt-BR>"}`.

**`GET /loja`**
```json
{
  "aberta": true,
  "tempo_estimado_minutos": 40,
  "proxima_abertura": null,
  "horarios": [{"dia_semana": 5, "abre": "18:00", "fecha": "23:30"}]
}
```
`dia_semana` 0 = domingo (igual ao `horario_dia_semana`). `proxima_abertura` é o texto de `HorarioFuncionamento::proximoHorario()` quando fechada.

**`GET /catalogo`**
```json
{
  "versao": "9f2c…",
  "gerado_em": "2026-12-11T19:00:00-03:00",
  "categorias": [{"id": 12, "nome": "Pizza Grande", "ordem": 1, "disponivel": true}],
  "produtos": [{
    "id": 345, "categoria_id": 12, "nome": "Pizza Grande Calabresa",
    "descricao": "Calabresa, cebola, azeitona", "imagem_url": "https://…/fotos_produtos/x.jpg",
    "preco": 64.90, "disponivel": true,
    "grupos_opcoes": [
      {"id": "sabores", "nome": "Sabores", "minimo": 0, "maximo": 2, "tipo_preco": "media",
       "quantidades_permitidas": [1, 2],
       "opcoes": [{"id": "sabor:346", "nome": "Portuguesa", "preco": 69.90, "disponivel": true}]},
      {"id": "pergunta:7", "nome": "Escolha a borda", "minimo": 1, "maximo": 1, "tipo_preco": "soma",
       "opcoes": [{"id": "pergunta_opcao:21", "nome": "Catupiry", "preco": 12.00, "disponivel": true}]},
      {"id": "adicionais", "nome": "Adicionais", "minimo": 0, "maximo": 4, "tipo_preco": "soma",
       "opcoes": [{"id": "adicional:3", "nome": "Bacon", "preco": 8.00, "disponivel": true}]}
    ]
  }]
}
```
- `categorias`: só as que têm ao menos um produto publicado; `nome` = `categoria_nome`; `ordem` = `categoria_ordem`; `disponivel` = `categoria_cardapio`.
- `nome` do produto = `Produto::nomeExibicao()`; nome do sabor = `produto_descricao`; `descricao` = `produto_codimentacao`; `imagem_url` = `getImagemUrl()` só se `temFoto()`, senão `null`.
- Grupo `sabores` só existe se a categoria permite sabores **e** tem quantidade ≥ 2 cadastrada **e** há ao menos outro sabor habilitado no canal. `maximo` = `maxSabores() - 1`. `quantidades_permitidas` = quantidades cadastradas ≥ 2, menos 1.
- Grupos vazios (sem opções) são omitidos. Dinheiro sempre `float` com 2 casas.

**`GET /catalogo/versao`** → `{"versao": "9f2c…", "gerado_em": "…"}` (mesmo cache).

**Erros:** `401 token_invalido` (sem token, token errado ou canal inativo/excluído) · `429 limite_excedido` (120/min por canal) · `404 nao_encontrado`.

## 4. Dados (migrations da Fase 1)

Nomes em português **sem prefixo de coluna**, como nos módulos novos (`produto_pausas`, cozinha). **Nomeie índices compostos explicitamente** (limite de 64 caracteres do MySQL: nome gerado longo falha e deixa tabela órfã).

**`canais_integracao`** (SoftDeletes): `id`, `nome` string(100), `slug` string(60) unique, `conector` string(30) default `api_propria` (enum PHP `ConectorCanalEnum`: `api_propria`, `open_delivery`), `ativo` bool default false, `modo_teste` bool default true, `token_hash` char(64) nullable unique, `token_gerado_em` timestamp nullable, `ultimo_acesso_em` timestamp nullable, `ultimo_ip` string(45) nullable, `webhook_url` string nullable, `webhook_segredo` text nullable (cast `encrypted`), `forma_pagamento_id` FK nullable → `opcoes_pagamentos` (`nullOnDelete`), `tempo_preparo_minutos` unsignedSmallInteger default 40, `minutos_alerta_aceite` unsignedSmallInteger default 5, `percentual_acrescimo_opcoes` decimal(5,2) default 0, `configuracoes` json nullable, timestamps, `deleted_at`.
Colunas das Fases 2/3 (webhook, forma de pagamento, alerta de aceite) já entram agora para não precisar de outra migration na mesma tabela.

**`canal_produtos`**: `id`, `canal_id` FK → `canais_integracao` (`cascadeOnDelete`), `produto_id` FK → `produtos` (`cascadeOnDelete`), `preco` decimal(10,2), `ativo` bool default true, `codigo_externo` string(100) nullable, timestamps. `unique(['canal_id','produto_id'], 'canal_produtos_canal_produto_unique')`.

**`integracao_mensagens`**: `id`, `canal_id` FK nullable (`nullOnDelete`), `pedido_id` FK nullable → `pedidos` (`nullOnDelete`), `direcao` string(10) (enum `DirecaoMensagemEnum`: `entrada`, `saida`), `tipo` string(60), `metodo` string(10) nullable, `rota` string(255) nullable, `payload` json nullable, `resposta` json nullable, `status` string(20) (enum `StatusMensagemEnum`: `pendente`, `enviado`, `falhou`, `recebido`, `rejeitado`), `tentativas` unsignedSmallInteger default 0, `http_status` unsignedSmallInteger nullable, `ultimo_erro` text nullable, `ip` string(45) nullable, `proxima_tentativa_em`, `enviado_em` (timestamps nullable), timestamps. Índices: `(canal_id, created_at)` nomeado `integracao_msg_canal_criado_idx`, `(status, proxima_tentativa_em)` nomeado `integracao_msg_status_prox_idx`.
`metodo`, `rota`, `resposta` e `ip` não estão no desenho: entram para que a entrada seja auditável.

## 5. Tarefas

Convenções para todas:
- Rodar comandos **dentro do worktree**. Testes com o PHP do host contra o MySQL do Sail do checkout principal (ver Tarefa 0). Nunca usar o banco `testing` compartilhado.
- `artisan make:*` com `--no-interaction` quando gerar arquivo. Depois de cada tarefa: `php vendor/bin/pint --dirty --format agent`.
- Commit por tarefa, **listando os arquivos por nome** (nunca `git add -A`/`.`), mensagem em pt-BR no padrão do log (`Integração apps: …`), com a linha `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Sem push.
- Strings de UI e mensagens de erro em pt-BR. PHPDoc em vez de comentário inline. Tipos de retorno explícitos.

### Tarefa 0: Ambiente e desenho no branch
1. Copiar `/home/gui120599/Pizzaria-App/.env` para o worktree (não versionado).
2. Subir só o MySQL do checkout principal: `cd /home/gui120599/Pizzaria-App && vendor/bin/sail up -d mysql` (porta do host 3307).
3. Criar o banco `testing_apps_delivery`: `vendor/bin/sail exec mysql bash -c 'mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" -e "CREATE DATABASE IF NOT EXISTS testing_apps_delivery"'`.
4. Comando de teste padrão (no worktree): `DB_HOST=127.0.0.1 DB_PORT=3307 DB_DATABASE=testing_apps_delivery php artisan test --compact <arquivo ou --filter>`. Validar rodando `tests/Feature/AdicionalFilamentTest.php`: deve passar.
5. Commit: `docs/specs/2026-12-11-integracao-apps-delivery-design.md` + este plano.

### Tarefa 1: Tabelas, enums e models
**Arquivos:** 3 migrations (`make:migration`), `app/Enums/ConectorCanalEnum.php`, `DirecaoMensagemEnum.php`, `StatusMensagemEnum.php` (backed string, com `label()` pt-BR no padrão dos enums existentes), `app/Models/CanalIntegracao.php`, `CanalProduto.php`, `IntegracaoMensagem.php` + factories de `CanalIntegracao` e `CanalProduto`.
- `CanalIntegracao`: `$table = 'canais_integracao'`, SoftDeletes, `$fillable` (sem `token_hash`), `$hidden = ['token_hash', 'webhook_segredo']`, `casts()` (bool, enum, `encrypted`, `array`, datetimes). Relações `produtos(): HasMany` (CanalProduto), `mensagens(): HasMany`, `formaPagamento(): BelongsTo`. `scopeAtivos()`. Slug gerado do nome no `creating` se vazio.
- `CanalProduto`: `$table = 'canal_produtos'`, relações `canal()`, `produto()`, cast `preco` `decimal:2`.
- `IntegracaoMensagem`: `$table = 'integracao_mensagens'`, casts json/enum/datetime, relações `canal()`, `pedido()`.
- `Produto::canaisIntegracao(): HasMany` (CanalProduto) — só a relação, nada mais no model.
**Testes** (`tests/Feature/Integracao/CanalIntegracaoModelTest.php`): slug gerado; `token_hash` e segredo fora do `toArray()`; segredo gravado criptografado (valor bruto no banco ≠ texto); unique `(canal_id, produto_id)` lança exceção.
**Commit:** `Integração apps: tabelas de canais, produtos do canal e mensagens`.

### Tarefa 2: Token do canal
**Arquivos:** `app/Services/Integracao/TokenCanalService.php`.
- `gerar(CanalIntegracao $canal): string` — `Str::random(64)`, grava `token_hash = hash('sha256', $token)` e `token_gerado_em`, devolve o texto puro (única vez). Gerar de novo invalida o anterior.
- `canalDoToken(?string $token): ?CanalIntegracao` — `null` se vazio; busca por `token_hash` em `CanalIntegracao::ativos()` (SoftDeletes já exclui excluídos). Comparação por hash, sem `==` em texto puro.
**Testes** (`tests/Feature/Integracao/TokenCanalServiceTest.php`): gera e encontra; token regenerado invalida o antigo; canal inativo e canal excluído → `null`; banco guarda só o hash.
**Commit:** `Integração apps: geração e validação do token do canal`.

### Tarefa 3: Middleware, rotas, limite e registro de mensagens
**Arquivos:**
- `app/Http/Middleware/AutenticaCanalIntegracao.php`: força `Accept: application/json`; lê `bearerToken()`; sem canal → registra mensagem (D11) e responde `401 {"erro":"token_invalido",…}`; com canal → `$request->attributes->set('canal_integracao', $canal)` e `app()->instance(CanalIntegracao::class, $canal)`; atualiza `ultimo_acesso_em`/`ultimo_ip` por query builder, no máximo a cada 30 s (padrão `IdentificaDispositivoCozinha::registrarSinal`).
- `app/Http/Middleware/RegistraMensagemIntegracao.php` (terminável ou pós-`$next`): aplica D11 gravando via `App\Services\Integracao\RegistroMensagensService::entrada(Request, Response, ?CanalIntegracao)`. `tipo` = nome da rota (ex.: `catalogo.consultar`) ou `autenticacao.falhou`. Corta `payload`/`resposta` acima de 64 KB. Falha ao gravar o log **não** pode derrubar a resposta (try/catch + `report()`).
- Aliases em `app/Http/Kernel.php` (`$middlewareAliases`): `parceiro.canal`, `parceiro.registro`.
- `RouteServiceProvider::boot()`: `RateLimiter::for('parceiros', …)` = 120/min por `canal:{id}` (ou IP se não houver canal) com resposta JSON `429 {"erro":"limite_excedido",…}`.
- `routes/api.php`: grupo `prefix('parceiros/v1')->name('parceiros.v1.')->middleware(['parceiro.registro', 'parceiro.canal', 'throttle:parceiros'])` com as rotas das Tarefas 4 e 6 (pode criar as rotas já apontando para os controllers vazios ou adicionar em cada tarefa).
- Respostas 404/405 dentro de `api/parceiros/*` em JSON no formato do contrato: ajustar `app/Exceptions/Handler.php` só para esse prefixo.
**Testes** (`tests/Feature/Integracao/AutenticacaoParceiroTest.php`, usando `GET /api/parceiros/v1/loja`): sem token 401 + mensagem gravada com `canal_id` nulo; token errado 401; canal inativo 401; canal excluído 401; token válido 200 e `ultimo_acesso_em` preenchido; GET 200 **não** grava mensagem; 121ª requisição no minuto → 429 com JSON; rota inexistente no prefixo → 404 JSON.
**Commit:** `Integração apps: autenticação por token, limite e registro de mensagens`.

### Tarefa 4: `GET /loja`
**Arquivos:** `app/Http/Controllers/Api/Parceiros/LojaController.php` (invocável), `app/Http/Resources/Parceiros/LojaResource.php` ou array montado num service `App\Services\Integracao\SituacaoLojaService` (preferir o service: o conector da Fase 3 reaproveita para `loja.*`).
- Resposta conforme §3; usar `HorarioFuncionamento::estaAberto()`, `proximoHorario()` e os horários ativos ordenados por dia e abertura. `aberta` também exige canal ativo (sempre verdade aqui, mas o service é reaproveitado fora do middleware).
**Testes** (`tests/Feature/Integracao/LojaParceiroTest.php`): com `Carbon::setTestNow` dentro do horário → `aberta: true`, `proxima_abertura: null`; fora → `false` com texto; `tempo_estimado_minutos` do canal; formato de `horarios`.
**Commit:** `Integração apps: endpoint da situação da loja`.

### Tarefa 5: Montagem do catálogo do canal
**Arquivos:**
- `app/Services/Integracao/Catalogo/CatalogoDoCanal.php`: `montar(CanalIntegracao $canal): array` no formato neutro (as chaves do §3, sem `versao`/`gerado_em`). Uma consulta para os `canal_produtos` ativos do canal com `produto` (não excluído) e eager loading de `produto.categoria.pai`, `produto.categoria.quantidadesSabores`, `produto.adicionais`, `produto.perguntas.opcoesAtivas`. Perguntas da categoria memoizadas por categoria (evitar N+1). Nada de `PrecificadorService` (D8).
- `app/Services/Integracao/Catalogo/GruposOpcoesBuilder.php` (ou métodos privados, se ficar curto): monta `sabores` (D1/D2), `pergunta:{id}` (D3), `adicionais` (D4, com D5 aplicado: arredondar a 2 casas).
- `app/Services/Integracao/Conectores/ConectorCanal.php` (interface) com `catalogo(array $catalogoNeutro): array`, e `ConectorApiPropria.php` que devolve o formato do §3. Resolver o conector pelo `conector` do canal (`ConectorCanalEnum::conector(): ConectorCanal`; `open_delivery` lança `LogicException('Conector ainda não implementado')`).
**Testes** (`tests/Feature/Integracao/CatalogoDoCanalTest.php`), um por regra:
1. só produtos com vínculo ativo; produto sem vínculo e vínculo inativo não aparecem; produto excluído (soft delete) não aparece;
2. `preco` = preço do canal, não `produto_preco_venda`; promoção relâmpago e `produto_preco_promocional` vigentes **não** mudam o preço;
3. produto pausado (`produto_cardapio = false`) aparece com `disponivel: false`;
4. pizza de sabores: grupo `sabores` com `tipo_preco` da categoria (testar MEDIA e MAIOR), `maximo`, `quantidades_permitidas` (cadastro 1, 2 e 3 → `[1, 2]`; cadastro 1 e 3 → `[2]`), opções = outros produtos **habilitados** da mesma categoria com preço do canal, sem o próprio produto; categoria sem quantidade ≥ 2 → sem grupo;
5. perguntas: item comum recebe as da mãe, da categoria e do produto, nessa ordem; produto em categoria com sabores recebe só as da categoria; pergunta inativa e opção inativa omitidas; `minimo`/`maximo` repassados;
6. adicionais: grupo com os adicionais do produto, na ordem de `Produto::adicionais()`; vínculo excluído no pivô não aparece; acréscimo aplicado a adicionais e opções de pergunta, não aos sabores;
7. categorias: só as que têm produto publicado, com `ordem` e `disponivel`;
8. IDs com tipo (D6);
9. sem N+1: com 20 produtos o número de consultas não cresce com a quantidade de produtos (contar com `DB::listen` e comparar 5 × 20 produtos; tolerância fixa).
**Commit:** `Integração apps: montagem do catálogo do canal`.

### Tarefa 6: `GET /catalogo` e `GET /catalogo/versao`
**Arquivos:** `app/Http/Controllers/Api/Parceiros/CatalogoController.php` (`index`, `versao`), `app/Services/Integracao/Catalogo/CatalogoPublicado.php`: `para(CanalIntegracao): array{versao: string, gerado_em: string, catalogo: array}` com `Cache::remember("integracao:catalogo:{$canal->id}", 60, …)`; `versao` = `hash('sha256', json_encode($catalogo, JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION))`. Método `esquecer(CanalIntegracao)` para a Fase 3 e para a tela (Tarefa 8) limpar o cache ao salvar.
**Testes** (`tests/Feature/Integracao/CatalogoParceiroTest.php`): 200 com estrutura do §3 (`assertJsonStructure`); `/catalogo/versao` igual ao `versao` do `/catalogo`; mudar o preço do canal e chamar `esquecer()` muda a versão; sem mudança a versão é estável entre chamadas; canal A não vê produtos do canal B.
**Commit:** `Integração apps: endpoints do catálogo e versão`.

### Tarefa 7: Tela "Canais de Integração" (Filament)
**Arquivos:** `make:filament-resource CanalIntegracao --soft-deletes --no-interaction` e ajustar para `app/Filament/Resources/CanaisIntegracao/` (`CanalIntegracaoResource`, `Schemas/CanalIntegracaoForm`, `Tables/CanaisIntegracaoTable`, `Pages/{List,Create,Edit}`), `app/Policies/CanalIntegracaoPolicy.php` (cópia do padrão de `HorarioFuncionamentoPolicy` com `:canal_integracao`), migration que cria as permissions da policy **sem conceder a papel nenhum** (D13; padrão `2026_12_08_163520_seed_ponto_balcao_permission.php`). **Não rodar `shield:generate`.**
- Navegação: mesmo grupo de `OpcoesPagamento`/`HorarioFuncionamento` (conferir o grupo usado por eles). Rótulos: "Canal de integração" / "Canais de integração".
- Form: Seção "Canal" (nome, conector — só `api_propria` habilitado —, ativo, modo teste, tempo de preparo, minutos para alerta de aceite, forma de pagamento `Select` de `OpcoesPagamento`, percentual de acréscimo nas opções); Seção "Webhook (Fase 3)" com URL e segredo (`password()->revealable()`), recolhida.
- Tabela: nome, conector, ativo (`IconColumn`), modo teste, produtos habilitados (`counts`), último acesso (`since()`), token gerado em.
- Ação **Gerar novo token** (tabela e página de edição): `requiresConfirmation` com aviso de que o token anterior para de funcionar; chama `TokenCanalService::gerar`; mostra o token **uma vez** numa notificação persistente com instrução de copiar. `->authorize('update')`.
- Ao salvar o canal: `CatalogoPublicado::esquecer()`.
**Testes** (`tests/Feature/Integracao/CanalIntegracaoFilamentTest.php`, no molde de `AdicionalFilamentTest`): Admin cria e edita canal; `slug` único validado; Gerente sem permission recebe 403 na listagem; ação de token grava hash, notifica e o token notificado autentica em `/api/parceiros/v1/loja`.
**Commit:** `Integração apps: cadastro de canais no painel`.

### Tarefa 8: Produtos do canal (relation manager)
**Arquivos:** `app/Filament/Resources/CanaisIntegracao/RelationManagers/ProdutosRelationManager.php` (relação `produtos` = `CanalProduto`), registrado no resource.
- Tabela: produto (`produto.produto_descricao`, pesquisável), categoria, preço do cardápio, **preço do canal**, diferença % , ativo (`ToggleColumn`). Filtros por categoria e ativo. Eager loading `produto.categoria`.
- Editar preço: `EditAction` com campo `Money` do `leandrocfe/filament-ptbr-form-fields` (padrão do projeto; cuidado com o teste de `fillForm`, ver `AdicionalFilamentTest`).
- Ações de cabeçalho (com `->authorize('update', $this->getOwnerRecord())`, porque ações custom não passam pela policy sozinhas):
  - **Adicionar produtos**: `Select` múltiplo de produtos ainda não vinculados + "preço = cardápio + X%" (padrão 0).
  - **Habilitar categoria inteira**: categoria (inclui subcategorias, `Categoria::idsComSubcategorias`) + X%; cria vínculo só para produto sem vínculo; reativa os inativos dessa categoria.
- Ações em massa: **Copiar preço do cardápio + X%**, Ativar, Desativar, Remover do canal.
- Arredondamento: 2 casas, `round(preco_venda * (1 + X/100), 2)`.
- Toda ação que muda vínculo ou preço chama `CatalogoPublicado::esquecer($canal)`.
**Testes** (`tests/Feature/Integracao/CanalProdutosFilamentTest.php`): adicionar produtos com +10% grava preço certo; habilitar categoria cria vínculos só para os não vinculados (inclusive da subcategoria) e reativa inativos; copiar preço em massa; desativar em massa tira o produto do `/catalogo`; editar preço reflete no `/catalogo` (cache esquecido).
**Commit:** `Integração apps: produtos e preços por canal no painel`.

### Tarefa 9: Fechamento da fase
1. `php vendor/bin/pint --dirty --format agent`.
2. Rodar `tests/Feature/Integracao` inteiro + os testes vizinhos que podem ser afetados: `AdicionalFilamentTest`, `CardapioCheckoutPrecoServidorTest`, `CardapioEstoqueVisibilidadeTest`, `StatusPedidoParidadeTest`, e qualquer teste de autorização/Shield (`--filter=Authorization`).
3. Revisão do diff da fase pelo agente `laravel-reviewer`; corrigir o que for real.
4. Conferir `php artisan route:list --path=api/parceiros` (5 rotas: loja, catalogo, catalogo/versao + as que existirem).
5. Atualizar a seção 6 deste plano com o resultado e os commits.

## 6. Deploy (quando a fase for para produção)

Nada é visível ao cliente final; nenhum app está conectado até alguém gerar um token.
1. `php artisan migrate` (3 tabelas + permissions).
2. `php artisan optimize:clear` e `php artisan config:cache` (servidor usa config cacheada) + reset do OPcache pela rota temporária.
3. Não há assets novos (só Filament); não há cron nem fila nova.
4. Cadastrar os canais com `ativo = false` até o parceiro homologar.

## 7. Riscos e pontos para as próximas fases

- **Interseção de adicionais no meio a meio** (D4): o app pode mandar um adicional que não está vinculado ao segundo sabor. Fase 2 decide: aceitar com alerta (coerente com "pedido pago não é rejeitado") ou rejeitar.
- **Bordas como Adicional**: se em produção a borda estiver cadastrada como Adicional, ela aparece no grupo "Adicionais" sem limite de 1. Vale migrar para Pergunta da categoria antes de publicar o catálogo.
- **Pausa compartilhada**: pausar no cardápio online pausa nos apps (D7). Pausa só no app exige outro flag; fica fora da v1.
- **Polling**: sem cron confirmado em produção, a Fase 3 precisa de um caminho de envio que funcione só com `dispatchAfterResponse` + reenvio manual, ou confirmar o cron antes.
- **Status "aguardando aceite"** (Fase 2): reaproveitar `INICIADO` + origem exige generalizar os filtros que hoje testam `pedido_origem = cardapio` literalmente (`PainelPedidos`, `ConfirmacoesPedidos`) e proteger esses pedidos do `pedidos:zerar-iniciados`.
- **Promoções** (Fase 2): `LancamentoItemPedidoService::gravar()` e `TotaisPedidoService::recalcular()` aplicam e consomem relâmpago e combo; o caminho externo não pode usá-los como estão.
- **Caixa e NFC-e** (Fase 2): forma "Online – App" com `opcaopag_envio_automatico_nfe = false` tira da emissão e das pendências; mas venda com sessão de caixa cai em `total_esperado_outros` e gera "falta" no fechamento. Decidir na Fase 2.

## 8. Resultado da execução (11/12/2026)

Fase 1 concluída no branch `feature/integracao-apps-delivery`, sem push.

| Tarefa | Commit |
|---|---|
| 0 Desenho e plano | `8bdab4bf` |
| 1 Tabelas, enums e models | `6750a7da` |
| 2 Token do canal | `c18d2fa2` |
| 3 Autenticação, limite e registro | `d4f1b78d` |
| 4 `GET /loja` | `8fda835e` |
| 5 Montagem do catálogo | `1338a69f` |
| 6 `GET /catalogo` e `/catalogo/versao` | `b78409e8` |
| 7 Tela de canais | `f3335a9c` |
| 8 Produtos do canal | `22c1e408` |
| 9 Correções da revisão | (este commit) |

**Testes:** 62 em `tests/Feature/Integracao`; mais os vizinhos (Authorization, AdicionalFilament, CardapioCheckoutPrecoServidor, CardapioEstoqueVisibilidade, NfeWebhookController, StatusPedidoParidade, StoneWebhookController) — 158 verdes antes das correções. O diretório inteiro precisa de `php -d memory_limit=512M vendor/bin/phpunit` no PHP do host (128 MB não bastam).

**Correções da revisão (`laravel-reviewer`):** 401 e 429 gravam no máximo uma linha por minuto por IP/canal e sem o corpo enviado (antes, qualquer um enchia `integracao_mensagens` sem limite); colunas de sistema fora do `$fillable` do canal; vínculo de produto com `firstOrCreate` em transação (dois usuários ao mesmo tempo); canal excluído não aceita edição de produtos; preço no canal mínimo R$ 0,01.

**Desvios conscientes do plano:**
- 404/405 de rota inexistente não são registrados (o Laravel responde antes dos middlewares da rota). Saem no JSON do contrato pelo `Handler`.
- D3: em categoria com sabores só as perguntas da categoria aparecem. O ERP aplica as perguntas próprias do produto à pizza de **um** sabor; se algum produto de pizza tiver pergunta própria, ela não vai para o app.
- Grupo `sabores`: `maximo` = `maxSabores() - 1` mesmo se houver menos sabores habilitados no canal.
- O catálogo fica em cache por 60 s: pausa e estoque zerado chegam ao app com até 1 min de atraso (documentar para o parceiro na Fase 4).
- `percentual_acrescimo_opcoes` aceita de -99,99% a 999,99%.

**Para lembrar na Fase 2:** `GET /loja` com canal inativo devolve `proxima_abertura` do horário (hoje inalcançável, o middleware barra antes); revisar quando o conector reaproveitar o `SituacaoLojaService`.

### Bordas (decisão de 11/12/2026)

O Guilherme decidiu que a borda é **pergunta da categoria** ("Escolha a borda", 0 a 1 escolha), não adicional. No banco de dev as bordas eram adicionais (sem insumo nem porção) e não havia nenhuma pergunta. Comando novo `cardapio:converter-bordas` (simula por padrão; `--aplicar` grava; `--categoria=ID` escolhe; padrão = categorias que permitem sabores): cria a pergunta por categoria com uma opção por borda vinculada (mesmo nome e valor) e desfaz os vínculos de adicional nos produtos da categoria. Idempotente (pula categoria que já tem pergunta de borda).

QA no clone do dev: Pizza Grande e Pizza Média convertidas (129 e 126 vínculos). **Pizza Brotinho** também converte (decidido em 11/12/2026; não permite sabores, então vai por `--categoria`; no clone do dev é o id 19, 101 vínculos; a muçarela, hoje em 2 de 33, passa a valer para todos). **Pastel** (3 "bordas") e **Sanduíche** (1 produto) **ficam como adicional** (decidido em 11/12/2026): não rodar o comando para essas categorias. A muçarela, hoje em 30 de 33 pizzas, passa a valer para todas da categoria. O catálogo do app e o cardápio online passam a mostrar a borda como escolha única.

**Deploy:** `php artisan cardapio:converter-bordas` (conferir) e `php artisan cardapio:converter-bordas --aplicar` (Grande e Média); depois `php artisan cardapio:converter-bordas --categoria=<id do Brotinho>` (conferir o id em Cardápio › Categorias; 19 no clone do dev) e o mesmo com `--aplicar`.
