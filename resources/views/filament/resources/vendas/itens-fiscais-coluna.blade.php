{{--
    Botão da coluna "Itens fiscais" da tabela de vendas. Abre, logo abaixo da
    linha da venda, uma linha na largura toda com a conferência fiscal (itens e
    pagamentos como vão para a SEFAZ), carregada só ao clicar — montar o
    payload de cada venda da página a cada render da tabela seria caro.
    A URL vai em data-url, fora do x-data (x-data estável, ver o Alpine).
    Um novo render da tabela (filtro, página) remove a linha aberta.
--}}
<div
    data-url="{{ route('venda.conferencia_fiscal', ['id' => $getRecord()->getKey(), 'fragmento' => 1]) }}"
    x-data="{
        aberto: false,
        carregando: false,
        linha: null,
        async alternar() {
            if (this.linha?.isConnected) {
                this.linha.remove();
                this.linha = null;
                this.aberto = false;

                return;
            }

            const linhaDaVenda = this.$root.closest('tr');

            if (! linhaDaVenda) {
                return;
            }

            this.carregando = true;

            let conteudo;

            try {
                const resposta = await fetch(this.$root.dataset.url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                conteudo = resposta.ok ? await resposta.text() : '<p style=\'color:#b91c1c\'>Não foi possível carregar a conferência fiscal (HTTP ' + resposta.status + ').</p>';
            } catch (erro) {
                conteudo = '<p style=\'color:#b91c1c\'>Não foi possível carregar a conferência fiscal.</p>';
            } finally {
                this.carregando = false;
            }

            const novaLinha = document.createElement('tr');
            const celula = document.createElement('td');
            celula.colSpan = linhaDaVenda.children.length;
            celula.style.padding = '8px 12px 14px';
            celula.style.background = '#f9fafb';
            celula.innerHTML = conteudo;
            novaLinha.appendChild(celula);
            linhaDaVenda.after(novaLinha);

            this.linha = novaLinha;
            this.aberto = true;
        },
    }"
    x-on:click.stop
>
    <button
        type="button"
        x-on:click="alternar()"
        x-bind:disabled="carregando"
        style="display: inline-flex; align-items: center; gap: 4px; padding: 2px 8px; border-radius: 6px; border: 1px solid #d1d5db; font-size: 12px; font-weight: 600; white-space: nowrap; cursor: pointer; background: transparent;"
    >
        <span x-text="carregando ? 'Carregando…' : (aberto ? '▾ Fechar' : '▸ Itens fiscais')">▸ Itens fiscais</span>
    </button>
</div>
