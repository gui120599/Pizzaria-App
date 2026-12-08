<?php

namespace App\Filament\Pages;

use App\Enums\Ponto\OrigemMarcacao;
use App\Exceptions\PontoException;
use App\Models\Colaborador;
use App\Services\Ponto\PontoService;
use App\Services\Ponto\QuiosquePonto;
use App\Services\Ponto\ReconhecimentoFacial;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Registrar ponto no computador/tablet da loja, dentro do admin: o rosto
 * identifica o colaborador (assinatura calculada no navegador, comparada
 * aqui) e o código (PIN do quiosque) fica de alternativa. Depois de
 * identificado: confirmar com selfie → comprovante. Também é onde o gestor
 * cadastra o rosto do colaborador (com consentimento).
 */
class RegistrarPonto extends Page
{
    public const MODO_ROSTO = 'rosto';

    public const MODO_CODIGO = 'codigo';

    public const MODO_CADASTRO = 'cadastro';

    private const TAMANHO_MAXIMO_PIN = 6;

    /** Leituras de rosto por minuto, por usuário do balcão (cada uma compara com todos os cadastros). */
    private const LEITURAS_POR_MINUTO = 30;

    protected string $view = 'filament.pages.registrar-ponto';

    protected static ?string $title = 'Registrar ponto';

    protected static ?string $navigationLabel = 'Registrar ponto';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFaceSmile;

    protected static UnitEnum|string|null $navigationGroup = 'Ponto e Repasses';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'ponto/registrar';

    public string $modo = self::MODO_ROSTO;

    public string $pin = '';

    public ?string $erro = null;

    #[Locked]
    public ?int $colaboradorId = null;

    #[Locked]
    public ?int $identificadoEm = null;

    /** Como foi identificado: rosto ou código (define a origem da marcação). */
    #[Locked]
    public ?string $identificadoPor = null;

    /** @var array{nome: string, tipo: string, nsr: int, data_hora: string, hash: string}|null */
    #[Locked]
    public ?array $comprovante = null;

    /** Colaborador do cadastro de rosto (vem da tela do colaborador por ?cadastrar=ID). */
    #[Url(as: 'cadastrar')]
    public ?int $cadastroColaboradorId = null;

    public static function canAccess(): bool
    {
        return Auth::user()?->can('registrar_balcao:ponto') ?? false;
    }

    public function mount(): void
    {
        if ($this->cadastroColaboradorId !== null && $this->podeCadastrarRosto()) {
            $this->modo = self::MODO_CADASTRO;
        } else {
            $this->cadastroColaboradorId = null;
        }
    }

    public function mudarModo(string $modo): void
    {
        if (! in_array($modo, [self::MODO_ROSTO, self::MODO_CODIGO, self::MODO_CADASTRO], true)) {
            return;
        }

        if ($modo === self::MODO_CADASTRO && ! $this->podeCadastrarRosto()) {
            return;
        }

        $this->reiniciar();
        $this->modo = $modo;
    }

    /**
     * Assinatura do rosto calculada pelo navegador. Reconhecido → tela de
     * confirmação; senão o erro aparece e a câmera tenta de novo.
     *
     * @param  mixed  $descritor  128 números
     */
    public function reconhecer(ReconhecimentoFacial $reconhecimento, mixed $descritor): bool
    {
        if ($this->modo !== self::MODO_ROSTO || $this->colaborador() !== null || $this->comprovante !== null) {
            return false;
        }

        $chave = 'ponto-balcao-rosto:'.Auth::id();

        if (RateLimiter::tooManyAttempts($chave, self::LEITURAS_POR_MINUTO)) {
            $this->erro = 'Muitas leituras seguidas. Aguarde um instante ou use o código.';

            return false;
        }

        RateLimiter::hit($chave, 60);

        try {
            $this->identificado($reconhecimento->identificar($descritor), self::MODO_ROSTO);
        } catch (PontoException $e) {
            $this->erro = $e->getMessage();

            return false;
        }

        return true;
    }

    public function digitar(string $digito): void
    {
        if (! ctype_digit($digito) || strlen($digito) !== 1 || strlen($this->pin) >= self::TAMANHO_MAXIMO_PIN) {
            return;
        }

        $this->erro = null;
        $this->pin .= $digito;
    }

    public function apagar(): void
    {
        $this->pin = substr($this->pin, 0, -1);
    }

    public function identificarPin(QuiosquePonto $quiosque): void
    {
        if ($this->modo !== self::MODO_CODIGO) {
            return;
        }

        try {
            $this->identificado($quiosque->identificar($this->pin, 'balcao-user-'.Auth::id()), self::MODO_CODIGO);
        } catch (PontoException $e) {
            $this->erro = $e->getMessage();
        }

        $this->pin = '';
    }

    /** @param  string|null  $selfie  data URL (JPEG) da câmera */
    public function confirmar(QuiosquePonto $quiosque, PontoService $ponto, ?string $selfie = null): void
    {
        $colaborador = $this->colaborador();

        if ($colaborador === null) {
            $this->reiniciar('Tempo esgotado. Identifique-se de novo.');

            return;
        }

        $arquivo = null;

        try {
            $arquivo = filled($selfie) ? $quiosque->selfieDeDataUrl($selfie) : null;
            $marcacao = $ponto->registrarMarcacao(
                $colaborador,
                $this->identificadoPor === self::MODO_ROSTO ? OrigemMarcacao::Facial : OrigemMarcacao::Quiosque,
                [
                    'ip' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                    'foto' => $arquivo,
                    'exigir_selfie' => (bool) config('ponto.facial.exigir_selfie'),
                ],
                Auth::user(),
            );
        } catch (PontoException $e) {
            $this->reiniciar($e->getMessage());

            return;
        } finally {
            if ($arquivo !== null) {
                @unlink($arquivo->getPathname());
            }
        }

        $this->comprovante = [
            'nome' => $colaborador->nome,
            'tipo' => $marcacao->tipo_sugerido->getLabel(),
            'nsr' => $marcacao->nsr,
            'data_hora' => $marcacao->registrada_em->format('d/m/Y H:i:s'),
            'hash' => substr($marcacao->hash, 0, 8),
        ];
        $this->colaboradorId = null;
        $this->identificadoEm = null;
        $this->identificadoPor = null;
    }

    /**
     * Grava as amostras do rosto capturadas no cadastro.
     *
     * @param  list<mixed>  $amostras
     */
    public function salvarRosto(ReconhecimentoFacial $reconhecimento, array $amostras, bool $consentimento = false): bool
    {
        $colaborador = $this->colaboradorDoCadastro();

        if ($colaborador === null || ! $this->podeCadastrarRosto()) {
            return false;
        }

        try {
            $reconhecimento->cadastrar($colaborador, $amostras, $consentimento, Auth::user());
        } catch (PontoException $e) {
            Notification::make()->title('Rosto não cadastrado')->body($e->getMessage())->danger()->send();

            return false;
        }

        Notification::make()->title("Rosto de {$colaborador->nome} cadastrado")->success()->send();
        $this->cadastroColaboradorId = null;

        return true;
    }

    public function reiniciar(?string $erro = null): void
    {
        $this->pin = '';
        $this->colaboradorId = null;
        $this->identificadoEm = null;
        $this->identificadoPor = null;
        $this->comprovante = null;
        $this->erro = $erro;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $colaborador = $this->colaborador();
        $podeCadastrar = $this->podeCadastrarRosto();

        return [
            'colaborador' => $colaborador,
            'proximoTipo' => $colaborador === null ? null : app(PontoService::class)->proximoTipoEsperado($colaborador),
            'agoraMs' => now()->getTimestampMs(),
            'tamanhoPin' => self::TAMANHO_MAXIMO_PIN,
            'expiraEmS' => (int) config('ponto.quiosque.expira_identificacao_s', 30),
            'exigeSelfie' => (bool) config('ponto.facial.exigir_selfie'),
            'exigePiscada' => (bool) config('ponto.facial.exigir_piscada'),
            'amostras' => max(1, (int) config('ponto.facial.amostras', 3)),
            'podeCadastrar' => $podeCadastrar,
            'colaboradoresDoCadastro' => $podeCadastrar
                ? Colaborador::query()->ativos()->withCount('rostos')->orderBy('nome')->get(['id', 'nome'])
                : collect(),
            'colaboradorDoCadastro' => $this->colaboradorDoCadastro(),
        ];
    }

    private function identificado(Colaborador $colaborador, string $como): void
    {
        $this->colaboradorId = $colaborador->id;
        $this->identificadoEm = now()->getTimestamp();
        $this->identificadoPor = $como;
        $this->erro = null;
    }

    /** Identificação vale por alguns segundos: depois disso, identifica de novo. */
    private function colaborador(): ?Colaborador
    {
        if ($this->colaboradorId === null || $this->identificadoEm === null) {
            return null;
        }

        if (now()->getTimestamp() - $this->identificadoEm > (int) config('ponto.quiosque.expira_identificacao_s', 30)) {
            return null;
        }

        return Colaborador::query()->ativos()->find($this->colaboradorId);
    }

    private function colaboradorDoCadastro(): ?Colaborador
    {
        if ($this->modo !== self::MODO_CADASTRO || $this->cadastroColaboradorId === null) {
            return null;
        }

        return Colaborador::query()->ativos()->withCount('rostos')->find($this->cadastroColaboradorId);
    }

    private function podeCadastrarRosto(): bool
    {
        return Auth::user()?->can('update:colaborador') ?? false;
    }
}
