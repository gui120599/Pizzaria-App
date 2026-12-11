<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Janela operacional (turno)
    |--------------------------------------------------------------------------
    |
    | Recorte de tempo que o Painel de Pedidos considera "o turno de hoje". A
    | fonte de verdade é o model HorarioFuncionamento (App\Support\JanelaOperacional
    | resolve a abertura mais recente entre os horários ativos, suportando
    | vários turnos por dia). `abertura` aqui é só o FALLBACK usado quando não
    | há nenhum horário de funcionamento cadastrado/ativo — não existe mais um
    | horário de fechamento fixo: o turno dura 24h a partir da abertura
    | resolvida, e o próximo turno substitui a janela naturalmente.
    |
    */

    'janela_operacional' => [
        'abertura' => env('PIZZARIA_TURNO_ABERTURA', '07:00'),
    ],

    'pedidos' => [

        /*
        |----------------------------------------------------------------------
        | Estágio de transporte
        |----------------------------------------------------------------------
        |
        | Quando false, o pedido de entrega avança de PRONTO direto para
        | ENTREGUE e a coluna "Em Transporte" desaparece do Painel de Pedidos.
        | Pedido que não exige endereço (mesa/balcão) nunca passa por esse
        | estágio, independente desta chave.
        |
        */

        'usa_estagio_transporte' => env('PIZZARIA_USA_ESTAGIO_TRANSPORTE', true),

        /*
        |----------------------------------------------------------------------
        | Atribuição de entregador
        |----------------------------------------------------------------------
        |
        | Quando false, despachar um pedido não pede a seleção de entregador.
        |
        */

        'atribui_entregador' => env('PIZZARIA_ATRIBUI_ENTREGADOR', true),

        /*
        |----------------------------------------------------------------------
        | Limites de SLA por status, em minutos
        |----------------------------------------------------------------------
        |
        | Tempo que um pedido pode ficar em cada status antes de o card ganhar
        | o aviso de atenção (primeiro valor) e de atraso (segundo valor). O
        | relógio conta a partir da data/hora em que o pedido entrou no status
        | atual, não da abertura. Status ausente aqui nunca acusa urgência.
        |
        */

        'sla' => [
            'INICIADO' => ['atencao' => 3, 'atrasado' => 8],
            'ABERTO' => ['atencao' => 5, 'atrasado' => 10],
            'PREPARANDO' => ['atencao' => 20, 'atrasado' => 35],
            'PRONTO' => ['atencao' => 10, 'atrasado' => 20],
            'EM TRANSPORTE' => ['atencao' => 30, 'atrasado' => 45],
        ],

        /*
        |----------------------------------------------------------------------
        | Coluna "Entregue" do painel
        |----------------------------------------------------------------------
        */

        'limite_entregue' => 50,
        'limite_entregue_expandido' => 200,

        /*
        |----------------------------------------------------------------------
        | Fila da exportação de pedidos
        |----------------------------------------------------------------------
        |
        | Só a exportação (App\Filament\Exports\PedidoExporter) usa esta conexão
        | e esta fila: o QUEUE_CONNECTION padrão não muda, para não alterar o
        | que já roda em fila (envio automático de NFC-e). Quem consome é o
        | `queue:work` agendado em App\Console\Kernel. Os testes usam "sync".
        |
        */

        'exportacao' => [
            'conexao' => env('PEDIDOS_EXPORTACAO_CONEXAO', 'database'),
            'fila' => 'exportacoes',
        ],
    ],

    'salao' => [

        /*
        |----------------------------------------------------------------------
        | Taxa de serviço
        |----------------------------------------------------------------------
        |
        | Percentual sugerido em toda conta de mesa/comanda. É copiado para a
        | sessão na abertura (sessao_mesa_taxa_servico_percentual); mudar aqui
        | não altera contas já abertas. Remover a taxa de uma conta exige a
        | permissão remover_taxa:sessao_mesa ou o PIN de um gerente.
        |
        */

        'taxa_servico_percentual' => (float) env('PIZZARIA_TAXA_SERVICO_PERCENTUAL', 10),
        'taxa_servico_padrao_ligada' => (bool) env('PIZZARIA_TAXA_SERVICO_PADRAO_LIGADA', true),

        /*
        |----------------------------------------------------------------------
        | Divisão da taxa de serviço com a cozinha
        |----------------------------------------------------------------------
        |
        | No Relatório de Taxa de Serviço, vendas finalizadas a partir da data
        | abaixo têm o líquido da taxa dividido: este percentual vai para a
        | cozinha (equipe inteira) e o restante para o garçom. Vendas
        | anteriores continuam 100% do garçom.
        |
        */

        'taxa_servico_percentual_cozinha' => (float) env('PIZZARIA_TAXA_SERVICO_PERCENTUAL_COZINHA', 50),
        'taxa_servico_divisao_cozinha_desde' => env('PIZZARIA_TAXA_SERVICO_DIVISAO_COZINHA_DESDE', '2026-11-30'),

        /*
        |----------------------------------------------------------------------
        | Alerta de mesa parada
        |----------------------------------------------------------------------
        |
        | Minutos sem nenhuma rodada nova (ou desde a abertura) para o card da
        | mesa no mapa ganhar o alerta de "mesa parada".
        |
        */

        'alerta_mesa_parada_minutos' => (int) env('PIZZARIA_ALERTA_MESA_PARADA_MINUTOS', 40),

        /*
        |----------------------------------------------------------------------
        | Intervalos de atualização do Painel do Garçom, em segundos
        |----------------------------------------------------------------------
        */

        'polling_mapa_segundos' => 10,
        'polling_mesa_segundos' => 5,

        /*
        |----------------------------------------------------------------------
        | PIN
        |----------------------------------------------------------------------
        |
        | Tentativas erradas por usuário antes do bloqueio temporário.
        |
        */

        /*
        |----------------------------------------------------------------------
        | Retirada pelo garçom
        |----------------------------------------------------------------------
        |
        | Opção de entrega gravada no pedido de retirada lançado pelo garçom.
        | Null = a primeira opção que não exige endereço.
        |
        */

        'opcao_entrega_retirada_id' => env('PIZZARIA_OPCAO_ENTREGA_RETIRADA_ID'),

        'pin_tentativas' => 5,
        'pin_bloqueio_segundos' => 300,
    ],

    /*
    |--------------------------------------------------------------------------
    | Pedido pelo cliente no QR da mesa
    |--------------------------------------------------------------------------
    |
    | O cliente lê o QR fixo da mesa (/mesa/{codigo}), se identifica e pede
    | pelo celular. O pedido vai direto para a cozinha, exceto quando cai numa
    | regra de aprovação — aí fica parado até o garçom aprovar.
    |
    */

    'mesa_cliente' => [

        // Liga/desliga o pedido pelo celular em todas as mesas (desligado, o
        // QR mostra só o cardápio). Por mesa: mesas.mesa_pedido_cliente_ativo.
        'ativo' => (bool) env('PIZZARIA_MESA_CLIENTE_ATIVO', true),

        // O celular só entra na conta com o PIN de 4 dígitos que o garçom
        // informa a quem está na mesa (aparece na tela da mesa no /garcom).
        'exigir_pin' => (bool) env('PIZZARIA_MESA_CLIENTE_EXIGIR_PIN', true),

        // Primeiro pedido pelo QR passa pelo garçom: 'mesa' = o primeiro da
        // conta; 'participante' = o primeiro de cada celular (mais seguro
        // contra quem fotografou o QR); 'off' = nunca.
        'aprovacao_primeiro_pedido' => env('PIZZARIA_MESA_CLIENTE_APROVACAO_PRIMEIRO_PEDIDO', 'mesa'),

        // Item com esta quantidade ou mais passa pelo garçom; acima do máximo
        // o pedido é recusado.
        'quantidade_aprovacao' => (int) env('PIZZARIA_MESA_CLIENTE_QUANTIDADE_APROVACAO', 5),
        'quantidade_maxima' => (int) env('PIZZARIA_MESA_CLIENTE_QUANTIDADE_MAXIMA', 20),

        // Rodadas que um mesmo celular pode enviar a cada 10 minutos.
        'rodadas_por_10min' => (int) env('PIZZARIA_MESA_CLIENTE_RODADAS_POR_10MIN', 5),

        // Intervalo da atualização do status no celular, em segundos.
        'polling_segundos' => 15,
    ],

    /*
    |--------------------------------------------------------------------------
    | Notificações push do Painel do Garçom
    |--------------------------------------------------------------------------
    |
    | Web Push (Service Worker + VAPID) adicional ao polling do painel: avisa o
    | garçom com o celular no bolso. Desligado (padrão), nada muda no painel —
    | nem script, nem card de convite. Gere as chaves uma única vez com
    | `php artisan push:gerar-vapid`; trocar as chaves invalida as inscrições.
    | docs/plano/notificacoes-push-painel-garcom.md
    |
    */

    'push' => [

        'ativo' => (bool) env('PIZZARIA_PUSH_ATIVO', false),

        'vapid' => [
            'publica' => env('PIZZARIA_PUSH_VAPID_PUBLICA'),
            'privada' => env('PIZZARIA_PUSH_VAPID_PRIVADA'),
            // mailto: ou URL do site, exigido pelos serviços de push.
            'subject' => env('PIZZARIA_PUSH_VAPID_SUBJECT'),
        ],

        // 'after_response' envia depois da resposta HTTP (sem worker);
        // 'sync' envia na hora (testes e depuração).
        'envio' => env('PIZZARIA_PUSH_ENVIO', 'after_response'),

        // Validade (s) de cada evento no serviço de push; passado o prazo, a
        // mensagem retida é descartada em vez de chegar atrasada.
        'ttl' => [
            'CHAMOU_GARCOM' => 300,
            'PEDIU_CONTA' => 600,
            'APROVAR_PEDIDO' => 600,
            'PEDIDO_PRONTO' => 900,
            'ABRIR_MESA' => 300,
            'TESTE' => 120,
        ],

        'cooldown_segundos' => 60,
        'teste_intervalo_segundos' => 30,
        'max_falhas_consecutivas' => 5,

        // Proteção anti-SSRF: o servidor faz POST na URL informada pelo
        // navegador, então só hosts de serviços de push conhecidos. `*.` casa
        // qualquer subdomínio.
        'hosts_permitidos' => [
            'fcm.googleapis.com',
            '*.push.apple.com',
            'updates.push.services.mozilla.com',
            '*.push.services.mozilla.com',
            '*.notify.windows.com',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Integração com apps de delivery (API /api/parceiros/v1)
    |--------------------------------------------------------------------------
    |
    | Limite de requisições por canal. O contrato com os parceiros é 120/min;
    | a chave existe para os testes reduzirem o limite.
    | docs/planos/integracao-apps-delivery-fase1.md
    |
    */

    'integracao' => [
        'limite_por_minuto' => 120,
    ],

];
