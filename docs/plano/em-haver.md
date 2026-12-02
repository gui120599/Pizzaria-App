# EM HAVER — crédito pré-pago do cliente

**Data:** 2026-12-02 · **Status:** implementado na `prod-new` (sem commit) e testado no Sail.

**Legenda:** **[FATO]** · **[HIPÓTESE]** · **[DECISÃO]**

---

## 1. O que é (e o que não é)

**EM HAVER** é um crédito que o **cliente** tem com a casa. Ele nasce quando o cliente:

- pagou a mais (ex.: R$ 250,00 da venda 33611); ou
- deixou dinheiro adiantado.

Ele é usado como **forma de pagamento** ("Em haver", tPag 05 `storeCredict`) em compras futuras, parcial ou integralmente.

| | EM HAVER | Fiado / venda a prazo |
|---|---|---|
| Sentido | a casa **deve** ao cliente | o cliente **deve** à casa |
| Onde mora | `cliente_haver_movimentos` (extrato) | `lancamentos` Receber + `cliente_limite_credito` |
| Saldo | soma do extrato, nunca negativo | `Cliente::saldoDevedor()` |
| Serviço | `HaverClienteService` | `RecebimentoFiadoService`, `DebitosClienteService` |

**[DECISÃO]** Os dois não se misturam: tabela, serviço e permissões são separados. O único ponto em comum é o **adiantamento**, que usa o trilho do recebimento de fiado para o dinheiro entrar no caixa (ver 4.2).

**Modelo reaproveitado:** a carteira do influenciador (`CarteiraMovimento`, `ConsumoCarteiraService`). Extrato append-only, valor com sinal, saldo = SUM.

## 2. Dados

**Tabela `cliente_haver_movimentos`** (append-only: o model recusa update/delete)

| Coluna | Uso |
|---|---|
| `chm_cliente_id` | FK `clientes` (restrict) |
| `chm_tipo` | `TipoMovimentoHaverEnum` |
| `chm_valor` | decimal(10,2) **com sinal**: crédito +, consumo/estorno − |
| `chm_venda_id` | venda que gerou o crédito ou que consumiu |
| `chm_pagamento_venda_id` | pagamento de origem (consumo) ou o último pagamento da venda (excedente) |
| `chm_sessao_caixa_id`, `chm_opcaopagamento_id`, `chm_lancamento_id` | rastreio (caixa, forma, título do adiantamento) |
| `chm_estorno_de_id` | **único**: cada movimento só é estornado uma vez |
| `chm_chave_idempotencia` | **única**: ex. `excedente:venda:33611` |
| `chm_user_id`, `chm_observacao`, `created_at` | auditoria |

**Tipos de movimento:**

- `CREDITO_EXCEDENTE` (+)
- `CREDITO_ADIANTAMENTO` (+)
- `CONSUMO` (−)
- `ESTORNO_CONSUMO` (+)
- `ESTORNO_CREDITO` (−)
- `AJUSTE` (±)

**Outras mudanças de dados:**

- **`opcoes_pagamentos.opcaopag_haver_cliente`** (bool): a forma "Em haver" é criada pela migration. Fica fora do cardápio, sem Stone e não é confirmável no pedido. O `scopeSemCarteira` a esconde do cardápio, do pedido e do PDV legado.
- **Permissões:**
  - `lancar:haver_cliente`: Gerente e Caixa;
  - `ajustar:haver_cliente`, `estornar:haver_cliente` e `view_any:cliente_haver_movimento`: Gerente.

## 3. Regras de integridade

- **Transações e locks:** toda escrita roda em `DB::transaction`, com `Cliente::lockForUpdate()`. Na geração por excedente, a venda também é travada com `Venda::lockForUpdate()`.
- **Saldo nunca negativo:** consumo, ajuste negativo e estorno de crédito são recusados se o saldo não cobrir.
- **Idempotência:**
  - por `chm_chave_idempotencia` (regularização, crédito de excedente);
  - por `chm_estorno_de_id` único (estornos);
  - pela checagem do excedente com a venda travada (dois cliques não geram dois créditos).
- **Auditoria:** registra o usuário, a observação ou motivo (mínimo de 5 caracteres para ajuste e estorno manual) e as referências de venda, pagamento, sessão e título.

## 4. Fluxos

### A. Geração por excedente

- **No PDV:** a faixa "Recebido R$ X a mais" tem o botão **Gerar haver**. O crédito vai para o **cliente vinculado à venda**: se for outra pessoa, troca-se o cliente da venda antes. O valor padrão é o excedente inteiro, e não dá para passar dele.
- **Por comando (regularização):** `haver:regularizar-excedente {venda} --cliente= [--valor=] [--aplicar]`. O padrão é dry-run. A chave é `excedente:venda:{id}`.
- Depois do crédito, `SaldoVenda::excedente()` zera e a venda **pode ser finalizada** normalmente. A finalização não é automática.

### B. Saldo e extrato

- **Cadastro do cliente:** aba **"Em haver"**, com saldo no título, extrato e as ações Ajustar e Estornar crédito.
- **PDV:** o card do cliente mostra "Em haver R$ X" e o botão "+ Adiantamento em haver".
- **Relatório:** Comercial › **Haver de clientes**, com:
  - todos os movimentos;
  - filtros de período, cliente, tipo e usuário;
  - cards com o total mantido em haver, os clientes com saldo e o consumido no mês.

### C. Uso como forma de pagamento

- **No PDV:** escolher "Em haver". A tela mostra saldo e máximo, e o valor sugerido é `min(saldo, restante − aguardando na maquininha)`.
- **No servidor:** `registrarPagamentoHaver()` exige cliente na venda e confere o limite. Na **mesma transação**, grava o `PagamentosVenda` (passando por `garantirQueCabeNoSaldo`) e o `CONSUMO` (`debitarConsumo`, que recusa saldo insuficiente).
- **Uso parcial:** o resto da venda segue em outra forma.
- **Fora do PDV:** "Em haver" não entra por pedido, cardápio, Stone ou PDV legado.

### D. Estornos

| Situação | O que acontece |
|---|---|
| Pagamento em haver removido ou editado | Hook `PagamentosVenda::deleting` → `ESTORNO_CONSUMO` (uma vez) |
| Venda cancelada (PDV, legado ou cancelamento de finalizada) | `FinalizacaoVendaService::cancelar()` devolve o consumo e estorna o crédito gerado pelo excedente. Se o cliente **já gastou** esse crédito, o cancelamento é **recusado** com mensagem (e bloqueado no cancelamento em lote) |
| Estorno na maquininha (`charge.refunded`) | `reconciliarCreditoComPagamentos()`: se o estorno tirou o excedente que virou haver, estorna o crédito até o saldo disponível. O que faltar vai para o log. Esse caminho nunca falha |
| Crédito lançado por engano | Ação "Estornar" no cliente (permissão `estornar:haver_cliente`), só com saldo para cobrir |
| Correção manual | "Ajustar" (± com motivo; permissão `ajustar:haver_cliente`) |

### E. Relatórios e contabilização

**[DECISÃO] Regime de caixa.**

- **Excedente:** o dinheiro entrou no dia em que foi pago a mais. Continua na receita e no fechamento daquele dia, sem nada novo a lançar.
- **Adiantamento:** cria um título a receber e dá **baixa na hora** via `RecebimentoFiadoService::receber`, com conta por forma e taxa de maquininha. Assim entra no fechamento de caixa e na contabilização sem código novo. O título nasce pago, então não aparece em débitos.
- **Consumo:** não é dinheiro novo. Fica **fora** de:
  - `FechamentoCaixaService::calcularEsperado` / `calcularReceitaVendas`;
  - `RelatorioFechamentoCaixaService` (fluxo, conferência e contabilização);
  - movimentação da sessão de caixa (`mov_valor = pago − pagoComHaver`).
- **NFC-e:**
  - o consumo sai como `storeCredict` (tPag 05);
  - na venda que gerou haver, `payback` = troco + haver gerado, para fechar `Σ pagamentos − troco = total`.

**[HIPÓTESE]** Declarar o excedente como troco na NFC-e é o tratamento correto. **Confirmar com o contador e em homologação NFe.io antes de emitir em produção.**

## 5. Arquivos

| Tipo | Arquivos |
|---|---|
| Migrations | `2026_12_02_120940_create_cliente_haver_movimentos_table`, `2026_12_02_122808_seed_haver_cliente_permissions_e_forma` |
| Domínio | `TipoMovimentoHaverEnum`, `ClienteHaverMovimento`, `HaverClienteService`, `HaverClienteException`, `SaldoVenda`, `Cliente::haverMovimentos()`, `OpcoesPagamento::ehHaverCliente()` / `formaHaver()` |
| Integrações | `PagamentosVenda` (hook), `FinalizacaoVendaService` (cancelar, finalizar), `CancelamentoVendaService`, `SessaoCaixaService`, `FechamentoCaixaService`, `RelatorioFechamentoCaixaService`, `NfeIoService`, `LancamentoPagamentosVendaService`, `StoneRecebimentoService` (refund) |
| Telas | `OperarVenda` + `operar-venda.blade.php`, `HaverMovimentosRelationManager`, `HaverClienteResource` + `HaverClientesStats`, `ClienteHaverMovimentoPolicy` |
| Comandos | `stone:diagnosticar-sobrepagamentos` (só leitura), `haver:regularizar-excedente` |
| Testes | `tests/Feature/HaverClienteTest.php` (19 casos) |

## 6. Regularização da venda 33611

1. Identificar o cadastro da **terceira família**, a que pagou R$ 643,72 no débito (pagamento 39313). Se não houver cadastro, criar.
2. Simular: `php artisan haver:regularizar-excedente 33611 --cliente={id}`. O comando mostra o estado da venda e o único movimento que será gravado.
3. Aplicar: o mesmo comando com `--aplicar`. Grava `CREDITO_EXCEDENTE` de R$ 250,00 e vincula o cliente à venda (que hoje está sem cliente). Rodar de novo não duplica.
4. Finalizar a 33611 pelo PDV. A regra nova aceita, porque o excedente já tem destino.
5. Conferir:
   - o caixa da sessão 744 (os R$ 893,72 recebidos continuam lá, que é o dinheiro que de fato entrou);
   - o extrato do cliente;
   - o payload da NFC-e (`payback` de 250).

Alternativa: estornar os R$ 250 no POS para a terceira família. O `charge.refunded` remove o pagamento e a venda volta a ficar exata, sem haver.

## 7. Riscos e deploy

- **Deploy:**
  - `migrate` (cria a tabela, a coluna, a forma "Em haver" e as permissões nas roles Gerente e Caixa);
  - `config:cache` e reinício do PHP/OPcache;
  - `npm run build` já incluído.
- **Cancelamento:** uma venda que gerou haver não pode ser cancelada depois que o cliente gastou o crédito. É intencional. Tratar com ajuste ou devolução combinada.
- **Devolução do haver em dinheiro:** não implementada. Hoje se faz com "Ajustar" negativo + sangria/saída do caixa, à mão.
- **NFC-e:** ver a hipótese em 4.E.
