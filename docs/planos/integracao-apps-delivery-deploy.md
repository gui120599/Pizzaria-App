# Integração com Apps de Delivery: Lista de deploy (Fases 1 a 4 e 5A)

> **Branch:** `feature/integracao-apps-delivery`.
> **Merge:** *fast-forward* na `prod-new`. A `prod-new` não mudou desde que a branch saiu (`a53f4398`), então não há conflitos. A `producao` é promovida depois, por `scripts/promote-producao.sh`.
> **Assets:** o `vite build` gera os mesmos arquivos já commitados em `public/build`. Não há build novo nem mudança em `composer`/`package`, então o `vendor/` fica igual.
> **Planos:** `docs/planos/integracao-apps-delivery-fase1.md` a `-fase5.md`.

Nada fica visível ao cliente final enquanto não existir canal ativo com token. Pode subir em qualquer horário, mas é melhor fora do pico, porque o Painel de Pedidos e o fechamento de caixa receberam código novo.

## 1. No servidor (ordem)

1. Atualizar o código (pull da `producao`).
2. Rodar `php artisan migrate --force`. São **16 migrations**:
   - Fase 1: `canais_integracao`, `canal_produtos`, `integracao_mensagens` e as permissões dos canais;
   - Fase 2: `pedidos_externos` e `opcoes_pagamentos.opcaopag_fora_do_caixa`;
   - Fase 3: campos de saída (webhook) do canal;
   - Fase 4: `pedidos_externos.teste` e `itens_resumo`;
   - 5A: condições de repasse do canal, `integracao_repasses` e `integracao_repasse_itens`, `pedidos_externos.repasse_id`, `lancamentos.integracao_repasse_id` e as permissões dos repasses (Admin e Gerente).
3. Limpar e refazer os caches: `php artisan optimize:clear`, `php artisan config:cache`, `php artisan route:cache` (se o servidor já usa) e `php artisan view:cache`.
4. **Resetar o OPcache** pela rota temporária, como nos deploys anteriores. A produção não recarrega o OPcache sozinha.
5. **Conferir o cron do `schedule:run` a cada minuto.** Passa a ser obrigatório: sem ele, os avisos aos apps, o alerta de aceite, a finalização, o simulador e o aviso de repasse não andam. Comandos novos na agenda:
   - a cada minuto: `integracao:alertar-aceite`, `integracao:enviar-mensagens`, `integracao:avisar-mudancas` e `integracao:simular-pedidos-teste`;
   - a cada 5 minutos: `integracao:finalizar-pedidos`;
   - diários: `integracao:limpar-mensagens` (04:30) e `integracao:avisar-repasses-atrasados` (08:30).
6. **Bordas viram pergunta da categoria** (Fase 1). Conferir primeiro e aplicar depois:
   - `php artisan cardapio:converter-bordas`, depois `php artisan cardapio:converter-bordas --aplicar` (Grande e Média);
   - `php artisan cardapio:converter-bordas --categoria=<id do Brotinho>`, depois o mesmo com `--aplicar`. O id está em Cardápio › Categorias.

## 2. Conferência rápida depois do deploy

- `/admin` abre, e o Painel de Pedidos funciona normalmente: um pedido de balcão e um do cardápio passam por todo o ciclo.
- O fechamento de caixa de uma sessão normal continua igual (nada de app aparece nele).
- `/parceiros/api` abre a documentação da API.
- `GET /api/parceiros/v1/loja` sem token responde `401` no formato `{"erro": ...}`.
- Configurações › Canais de Integração e Financeiro › Repasses dos apps / A receber dos apps aparecem para Admin e Gerente.

## 3. Cadastros antes do primeiro app (operação)

1. **Por app:** a conta financeira "A receber – <app>" (tipo Outro), o plano de receita "Apps de delivery" e o plano de despesa "Comissão de apps de delivery".
2. **Canal de homologação** (modo teste) do primeiro app:
   - produtos e preços;
   - token;
   - URL e segredo do webhook;
   - enviar ao parceiro o token, o link `/parceiros/api` e o `docs/Roteiro-Homologacao-Apps-Delivery.pdf`.
3. Acompanhar o checklist de 12 passos na página do canal.
4. **Canal de produção** (fora do modo teste):
   - produtos e preços;
   - token novo;
   - botão "Criar forma do canal", apontando a forma para a conta "A receber – <app>" e o plano de receita;
   - seção "Repasse" (comissão, prazo, plano da comissão, conta de destino);
   - webhook `https://`.
5. Treinar a equipe com o `docs/Manual-Integracao-Apps-Gerencia.pdf` (Ajuda › Manuais).

## 4. Riscos e como voltar atrás

- As migrations só **acrescentam** tabelas e colunas; nenhuma altera coluna existente. Nas tabelas de uso geral entram só `opcoes_pagamentos.opcaopag_fora_do_caixa` (padrão `false`, então as formas atuais não mudam) e `lancamentos.integracao_repasse_id` (nula).
- **Código que roda para todos os pedidos:** guardas no Painel de Pedidos, no fechamento e na NFC-e para pedidos `app_parceiro`, e a trava de estorno da contabilização quando a sessão tem pedido de app em repasse confirmado. Sem canal ativo, nenhum pedido `app_parceiro` existe, e esses caminhos não mudam nada.
- **Voltar atrás:** desativar os canais na tela já corta a API (401). Reverter o código exige voltar a `producao` para o commit anterior. As tabelas novas podem ficar, porque o código antigo as ignora.
