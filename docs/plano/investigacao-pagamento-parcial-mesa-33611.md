# Investigação — pagamentos parciais de mesa cobrados em dobro na maquininha (venda 33611)

**Data:** 2026-12-02 · **Ambiente:** cópia local do banco de produção (Sail, banco `laravel`). Nenhum dado de produção foi alterado.

**Legenda:** **[FATO]** comprovado por dados, código ou documentação · **[HIPÓTESE]** plausível, não comprovado · **[DECISÃO]** escolha do usuário.

---

## 1. O caso

Mesa 8 (sessão de mesa 11960), três famílias, conta de **R$ 643,72** (venda 33611, sessão de caixa 744).

| # | Pagamento | Forma | Valor | Webhook | Criado em |
|---|---|---|---|---|---|
| 1 | 39311 | Cartão Crédito (op 3) | R$ 150,00 | 797 | 02/12 01:52:04 |
| 2 | 39312 | Pix QRCode (op 4) | R$ 100,00 | 798 | 02/12 01:54:23 |
| 3 | 39313 | Cartão Débito (op 2) | **R$ 643,72** | 799 | 02/12 01:57:02 |

- **Recebido:** R$ 893,72. O devido era R$ 643,72, então entraram **R$ 250,00 a mais**. A terceira família pagou o total em vez dos R$ 393,72 que faltavam. **[FATO]**
- **Venda 33611:** segue `INICIADA` e sem cliente. A finalização recusa porque o pago passa do total sem troco. **[FATO]**
- **Cobrança Stone:** os três pagamentos foram feitos na **mesma ordem** `stone_pedidos` 585 (modo **Listado**, origem `venda`, POS PB09247U70823), com valor solicitado de 643,72 e pago de 893,72. **[FATO]**
- **Payloads dos webhooks 797, 798 e 799:** nos três aparecem `order.amount = 64372`, `status = pending` e `closed = false`. A ordem na Stone nunca refletiu os pagamentos parciais. **[FATO]**
- **Itens da mesa:** todos os itens da mesa 11960 estão na venda 33611. Por isso o Painel do Garçom mostrava a conta da mesa zerada, e o valor cheio só aparecia no POS. **[FATO]**

## 2. Causa raiz

**Documentação Connect Stone (criar pedido) [FATO]**

- No modo Listado, o valor padrão no POS "é sempre o valor total do pedido".
- O POS "não restringe o operador em relação a quantidade de transações e em relação ao valor".
- Não existe endpoint para alterar o valor de uma ordem aberta. O caminho é fechar a ordem (`PATCH /orders/{id}/closed`) e criar outra.

**Código [FATO]**

1. `StoneRecebimentoService::processarChargePaid()` gravava o pagamento parcial e deixava a ordem aberta no POS com o valor original. Nada fechava a ordem nem a reenviava pelo saldo. Cada nova família via R$ 643,72 sugerido no POS.
2. O webhook não comparava o valor recebido com o saldo. O dinheiro já está capturado, então recusar não é opção, mas o excedente também não era sinalizado.

## 3. Falhas correlatas encontradas

| Falha | Onde | Evidência |
|---|---|---|
| Pagamento manual só comparava com o **total** da venda, sem considerar o já pago nem as cobranças pendentes | `OperarVenda::registrarPagamento()`, `PagamentosVendaController::store` (legado, sem validação nenhuma) | Venda 33222 |
| Finalização aceitava **qualquer** troco maior que zero, mesmo com `pago − troco ≠ total` | `FinalizacaoVendaService::validarPagamento()` | Venda 33222: total 418,70; recebido 537,47; troco 50. O excedente de R$ 68,77 passou e a venda foi finalizada |
| Deduplicação de `charge.paid` fora da transação e sem chave única | `processarChargePaid()` | Entrega dupla do mesmo charge podia gerar dois pagamentos |
| Conciliação ignorava cobranças `PagoParcial` | `stone:conciliar-pedidos` (`recuperarPerdidos`) | Um segundo webhook perdido deixava o saldo exibido maior que o real |
| Texto de "Lançar total" com valor diferente do que era enviado | `operar-venda.blade.php` usava `valorRestante`, que ignora o que já está na maquininha | — |
| Painel do Entregador mostrava `pedido_valor_total` | `PainelEntregador` | Ignorava o que já estava pago |

**Diagnóstico de outras vendas com sobrepagamento** (`stone:diagnosticar-sobrepagamentos`, local)

- **Com cobrança Stone envolvida:**
  - 33611: R$ 250,00 (INICIADA);
  - 33222: R$ 118,77 (FINALIZADA; R$ 68,77 além dos R$ 50 de troco);
  - 32320: R$ 27,00 (INICIADA);
  - 30407 e 30410: centavos (INICIADAS; os valores de R$ 0,10 sugerem testes de homologação **[HIPÓTESE]**).
- **Sem Stone:** finalizadas com diferenças de centavos a poucos reais (ex.: 28472, R$ 100,00). São lançamentos manuais acima do total na época em que o PDV não conferia o saldo.

Nenhuma dessas vendas foi corrigida automaticamente.

## 4. Correção implementada (Parte A)

| Item | O que mudou |
|---|---|
| **A1. Renovar o Listado pelo saldo** | Novo `StoneRecebimentoService::ajustarCobrancasListadoAoSaldo(Venda)`:<br>• fecha na Stone (`closed paid`) a ordem paga em parte;<br>• cancela ordens Aguardando que passam do devido;<br>• reenvia uma ordem Listado pelo saldo (`total − pago − o que ainda aguarda`).<br>A coluna `stone_pedidos.stp_substitui_id` guarda a cadeia de ordens. O ajuste é disparado pelo `AjustarCobrancaListadoJob` (`dispatchAfterResponse`) depois do `charge.paid`, depois do commit de um pagamento manual e pela conciliação. Pode ser desligado com `STONE_LISTADO_RENOVAR_SALDO=false`. Não mexe em ordens Direto, Indeterminadas ou sem `order_id`. |
| **A2. Pagamento manual protegido no servidor** | `LancamentoPagamentosVendaService::gravar()` roda em `DB::transaction` com `Venda::lockForUpdate()` e chama `garantirQueCabeNoSaldo()`: recusa valor acima de `total − pago − saldo de cobranças Direto pendentes` (`PagamentoAcimaDoSaldoException`). Valem o PDV Filament (com a edição na mesma transação), o "Dividir conta" e o PDV legado (que responde 422). |
| **A3. Excedente sinalizado** | O webhook registra no log `stone` "Sobrepagamento na maquininha". O PDV mostra a faixa "Recebido R$ X a mais", com a ação **Gerar haver** e a orientação de estornar no POS. O `charge.refunded` já trata esse estorno. |
| **A4. Finalização** | Bloqueia quando `SaldoVenda::excedente() > 0`, isto é, `pago − total − haver gerado`. Exceção para o legado: até 2026-05 o `venda_valor_pago` incluía o troco, então quando o excesso bate exatamente com o troco ele é ignorado. |
| **A5. Idempotência e conciliação** | Nova coluna `pagamentos_vendas.pg_venda_stone_charge_id` com índice **único**, preenchida a partir de `stone_webhooks`. A checagem de duplicidade fica dentro da transação, depois do lock do `StonePedido`. A conciliação passa a incluir `PagoParcial` e ganha o passo "Listados ajustados". |
| **A6. Telas** | O PDV mostra "Aguardando na maquininha" e "Restante a receber", atualizando a cada 5 s enquanto houver cobrança aberta. "Lançar total" usa o valor que de fato vai para o POS. O Painel do Entregador mostra o que falta cobrar. |
| **Proteção extra** | Se a Stone disser `canceled`/`failed` sobre uma ordem que já recebeu dinheiro, o status local não é rebaixado. |

## 5. Testes

**`tests/Feature/StonePagamentoParcialListadoTest.php`**

- Sem pagamento, nada conta como recebido.
- Parcial de 150: fecha `or_1` e reenvia 493,72.
- Mais 100: a ordem vai para 393,72.
- Venda quitada recusa nova cobrança e pagamento manual.
- Reprodução da 33611: excedente de 250 e finalização bloqueada.
- O mesmo charge entregue duas vezes gera um único pagamento.
- O índice único bloqueia o duplicado.
- Caso 33222: pagamento manual reduz o Listado pendente.
- Pagamento manual acima do restante é recusado.
- Cobrança Direto pendente reserva o saldo.
- Dinheiro com troco.
- A conciliação ajusta o parcial que ficou aberto.
- A tela recalcula o restante depois do webhook.

**`tests/Feature/FinalizacaoVendaServiceTest.php`**

- Caso 33222: excedente que o troco não explica é bloqueado.

## 6. Riscos e cuidados de implantação

- **Homologar a renovação antes de ligar em produção:**
  - confirmar que `PATCH closed paid` numa ordem parcial é aceito (o "Encerrar restante" já faz isso);
  - medir quanto tempo o POS leva para atualizar a lista;
  - ver o que acontece com uma cobrança em andamento no momento do fechamento. Se ela entrar mesmo assim, o A3 detecta o excedente.
- O POS continua aceitando qualquer valor digitado. O backend reduz o risco, mas não o elimina. O excedente passa a ser detectado e precisa de destino antes de finalizar.
- A regra A4 vai bloquear finalizações que hoje passam erradas. Avisar a equipe do caixa.
- **Deploy:**
  - `migrate` (3 migrations);
  - `STONE_LISTADO_RENOVAR_SALDO` no `.env`, seguido de `config:cache` e reinício do PHP/OPcache;
  - o worker de fila não é necessário, porque o job roda depois da resposta.
