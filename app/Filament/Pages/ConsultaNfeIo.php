<?php

namespace App\Filament\Pages;

use App\Exceptions\NfeIoException;
use App\Filament\Resources\Vendas\Tables\VendasTable;
use App\Models\Empresa;
use App\Models\NfEmissao;
use App\Services\NfeIoService;
use App\Services\Sefaz\Contracts\SefazClient;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Throwable;
use UnitEnum;

/**
 * Consulta direta das NFC-e na NFe.io (a fonte, não o banco local): lista as
 * notas da empresa por situação ou número e compara com o registro local
 * (nf_emissoes), apontando divergências. Cada chave pode ser conferida na
 * SEFAZ. Só leitura.
 */
class ConsultaNfeIo extends Page
{
    protected static string $routePath = '/consulta-nfe-io';

    protected static ?string $title = 'Consulta de NFC-e na NFe.io';

    protected static ?string $navigationLabel = 'Consulta NFe.io';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCloud;

    protected static UnitEnum|string|null $navigationGroup = 'Comercial';

    protected static ?int $navigationSort = 11;

    protected string $view = 'filament.pages.consulta-nfe-io';

    protected Width|string|null $maxContentWidth = Width::Full;

    /** Situações da NFe.io oferecidas no filtro. */
    public const SITUACOES = [
        'Issued' => 'Autorizada',
        'Error' => 'Erro',
        'Cancelled' => 'Cancelada',
        'Processing' => 'Em processamento',
        'IssueDenied' => 'Negada',
    ];

    public string $situacao = '';

    public string $numero = '';

    /** Cursor da página atual (id da última nota da página anterior). */
    public ?string $depoisDe = null;

    /** @var list<?string> cursores das páginas anteriores, para voltar */
    public array $paginasAnteriores = [];

    /** @var array<string, array{cstat: string, motivo: string, protocolo: ?string}|array{erro: string}> */
    public array $situacoesSefaz = [];

    public static function canAccess(): bool
    {
        return (auth()->user()?->can('emitir:nfe') ?? false) && (Empresa::first()?->nfeIoConfigurado() ?? false);
    }

    public function updatedSituacao(): void
    {
        $this->voltarAoInicio();
    }

    public function updatedNumero(): void
    {
        $this->voltarAoInicio();
    }

    public function proximaPagina(): void
    {
        $ultima = collect($this->resultado['notas'])->last();

        if ($ultima !== null && $this->resultado['ha_mais']) {
            $this->paginasAnteriores[] = $this->depoisDe;
            $this->depoisDe = $ultima['id'];
            unset($this->resultado);
        }
    }

    public function paginaAnterior(): void
    {
        if ($this->paginasAnteriores !== []) {
            $this->depoisDe = array_pop($this->paginasAnteriores);
            unset($this->resultado);
        }
    }

    public function atualizar(): void
    {
        unset($this->resultado);
    }

    public function consultarSefaz(string $chave): void
    {
        if (! preg_match('/^\d{44}$/', $chave)) {
            return;
        }

        try {
            $this->situacoesSefaz[$chave] = app(SefazClient::class)->consultarSituacao($chave);
        } catch (Throwable $e) {
            $this->situacoesSefaz[$chave] = ['erro' => $e->getMessage()];
        }
    }

    /**
     * @return array{notas: list<array<string, mixed>>, ha_mais: bool, erro: ?string}
     */
    #[Computed]
    public function resultado(): array
    {
        try {
            $pagina = app(NfeIoService::class)->listarNotas($this->busca(), $this->depoisDe);
        } catch (NfeIoException $e) {
            return ['notas' => [], 'ha_mais' => false, 'erro' => $e->getMessage()];
        }

        $notas = collect($pagina['notas']);

        // number:N já filtra pelo número; a situação, nesse caso, é filtrada aqui.
        if (filled($this->numero) && filled($this->situacao)) {
            $notas = $notas->where('status', $this->situacao);
        }

        $locais = NfEmissao::query()
            ->whereIn('nfeio_id', $notas->pluck('id')->filter())
            ->orWhereIn('numero', $notas->pluck('number')->filter())
            ->get();

        return [
            'notas' => $notas->map(fn (array $nota): array => $this->comRegistroLocal($nota, $locais))->values()->all(),
            'ha_mais' => $pagina['ha_mais'],
            'erro' => null,
        ];
    }

    public function numeroDaPagina(): int
    {
        return count($this->paginasAnteriores) + 1;
    }

    private function voltarAoInicio(): void
    {
        $this->depoisDe = null;
        $this->paginasAnteriores = [];
        unset($this->resultado);
    }

    private function busca(): ?string
    {
        $numero = preg_replace('/\D/', '', $this->numero);

        return match (true) {
            filled($numero) => "number:{$numero}",
            filled($this->situacao) && array_key_exists($this->situacao, self::SITUACOES) => "status:\"{$this->situacao}\"",
            default => null,
        };
    }

    /**
     * Nota da NFe.io com o que existe dela aqui: a tentativa com o mesmo id ou,
     * se não houver, a emissão com o mesmo número.
     *
     * @param  array<string, mixed>  $nota
     * @param  Collection<int, NfEmissao>  $locais
     * @return array<string, mixed>
     */
    private function comRegistroLocal(array $nota, $locais): array
    {
        $porId = $locais->firstWhere('nfeio_id', $nota['id'] ?? null);
        $local = $porId ?? $locais->firstWhere('numero', (int) ($nota['number'] ?? 0));
        $status = $nota['status'] ?? null;

        $divergencia = match (true) {
            $local === null => 'Sem registro aqui',
            $porId === null => 'Tentativa antiga: a venda aponta para outra tentativa deste número',
            $local->status !== $status => 'Aqui: '.(VendasTable::ROTULOS_NFE[$local->status] ?? $local->status),
            default => null,
        };

        return [
            'id' => $nota['id'] ?? null,
            'numero' => $nota['number'] ?? null,
            'serie' => $nota['serie'] ?? null,
            'status' => $status,
            'criada_em' => isset($nota['createdOn']) ? Carbon::parse($nota['createdOn'])->timezone(config('app.timezone')) : null,
            'valor' => isset($nota['totals']['icms']['invoiceAmount']) ? (float) $nota['totals']['icms']['invoiceAmount'] : null,
            'chave' => NfEmissao::chaveDoRetorno($nota),
            'venda_id' => $local?->venda_id,
            'divergencia' => $divergencia,
        ];
    }
}
