{{--
    Registrar ponto (computador/tablet da loja).

    A câmera, os modelos da face-api e o laço de leitura moram no Alpine da
    raiz; o vídeo fica em wire:ignore para o Livewire não recriá-lo a cada
    resposta. O laço só procura rosto no modo "rosto" e enquanto ninguém está
    identificado: lê o rosto, espera a piscada (se exigida), calcula a
    assinatura e manda para reconhecer(). O servidor decide quem é.

    Relógio: hora do servidor (data-agora-ms, lida só no init) + tempo
    decorrido no aparelho. A marcação em si sempre usa now() do servidor.

    O x-data da raiz NÃO pode ter nada que mude entre respostas do Livewire
    (como a hora): se o atributo muda, o Alpine recria o componente e a área
    da câmera (wire:ignore) fica presa ao componente antigo, com as mensagens
    congeladas e um segundo laço de leitura.
--}}
<x-filament-panels::page>
    <div
        class="grid gap-6 lg:grid-cols-5 [&:fullscreen]:overflow-auto [&:fullscreen]:bg-white [&:fullscreen]:p-6 dark:[&:fullscreen]:bg-gray-950"
        data-agora-ms="{{ $agoraMs }}"
        x-data="{
            offset: 0,
            agora: new Date(),
            urlModulo: @js(\Illuminate\Support\Facades\Vite::asset('resources/js/ponto-facial.js')),
            urlModelos: @js(asset('modelos/face-api')),
            exigePiscada: @js($exigePiscada),
            exigeSelfie: @js($exigeSelfie),
            minimoAmostras: @js($amostras),
            facial: null,
            stream: null,
            cameraPronta: false,
            erroCamera: null,
            modelosProntos: false,
            erroModelos: null,
            situacao: 'procurando',
            piscou: false,
            piscada: null,
            pausaAte: 0,
            ativo: true,
            enviando: false,
            ultimaSelfie: null,
            amostras: [],
            consentimento: false,
            capturando: false,
            avisoCadastro: null,
            telaCheia: false,
            religando: false,
            diagnostico: new URLSearchParams(location.search).has('diagnostico'),
            numeros: null,

            async init() {
                const agoraMs = Number(this.$root.dataset.agoraMs);
                this.offset = agoraMs - Date.now();
                this.agora = new Date(agoraMs);
                setInterval(() => this.agora = new Date(Date.now() + this.offset), 1000);
                document.addEventListener('fullscreenchange', () => this.telaCheia = document.fullscreenElement === this.$root);
                this.ligarCamera();
                this.vigiarCamera();
                this.manterSessao();
                this.carregarModelos();
            },
            destroy() {
                this.ativo = false;
                this.stream?.getTracks().forEach((faixa) => faixa.stop());
            },
            hora() { return this.agora.toLocaleTimeString('pt-BR', { timeZone: 'America/Sao_Paulo' }) },
            data() { return this.agora.toLocaleDateString('pt-BR', { timeZone: 'America/Sao_Paulo', weekday: 'long', day: '2-digit', month: 'long' }) },
            espera(ms) { return new Promise((resolve) => setTimeout(resolve, ms)) },

            /** Liga a câmera; se ela cair (tablet dormiu, cabo solto) ou falhar, tenta de novo sozinha. */
            async ligarCamera() {
                this.stream?.getTracks().forEach((faixa) => faixa.stop());
                this.cameraPronta = false;
                try {
                    this.stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 640 } }, audio: false });
                    this.stream.getVideoTracks().forEach((faixa) => faixa.addEventListener('ended', () => this.religarCamera()));
                    this.$refs.video.srcObject = this.stream;
                    await this.$refs.video.play();
                    this.cameraPronta = true;
                    this.erroCamera = null;
                } catch (e) {
                    this.erroCamera = window.isSecureContext
                        ? 'Câmera indisponível. Tentando de novo… Enquanto isso, registre pelo código.'
                        : 'A câmera só funciona com o sistema aberto por https. Registre pelo código.';
                    if (window.isSecureContext) this.religarCamera(10000);
                }
            },
            religarCamera(ms = 2000) {
                if (! this.ativo || this.religando) return;
                this.religando = true;
                this.cameraPronta = false;
                setTimeout(() => { this.religando = false; this.ligarCamera(); }, ms);
            },
            /** Vídeo parado (aba voltou do segundo plano, tablet acordou): retoma ou religa. */
            vigiarCamera() {
                setInterval(() => {
                    const video = this.$refs.video;
                    if (! this.cameraPronta || document.hidden) return;
                    const faixa = this.stream?.getVideoTracks()[0];
                    if (! faixa || faixa.readyState === 'ended') return this.religarCamera();
                    if (video.paused) video.play().catch(() => this.religarCamera());
                }, 5000);
            },
            /**
             * Página aberta o dia todo: mantém a sessão viva e, se mesmo assim
             * ela expirar (419), recarrega sozinha em vez de mostrar o aviso.
             */
            manterSessao() {
                setInterval(() => { if (this.deveProcurar() || $wire.modo === 'codigo') $wire.$refresh() }, 10 * 60 * 1000);
                Livewire.hook('request', ({ fail }) => fail(({ status, preventDefault }) => {
                    if (status === 419) {
                        preventDefault();
                        location.reload();
                    }
                }));
            },
            async carregarModelos() {
                try {
                    await import(this.urlModulo);
                    this.facial = window.PontoFacial;
                    await this.facial.carregar(this.urlModelos);
                    this.piscada = this.facial.detectorDeVida();
                    this.modelosProntos = true;
                    this.varrer();
                } catch (e) {
                    console.error(e);
                    this.erroModelos = 'Não foi possível carregar o reconhecimento facial. Use o código ou recarregue a página.';
                }
            },

            deveProcurar() {
                return $wire.modo === 'rosto' && ! $wire.colaboradorId && ! $wire.comprovante;
            },
            /** Promessa com prazo: leitura ou resposta pendurada não pode travar o laço. */
            comPrazo(promessa, ms) {
                return Promise.race([promessa, new Promise((_, falha) => setTimeout(() => falha(new Error('prazo esgotado')), ms))]);
            },
            async varrer() {
                while (this.ativo) {
                    try {
                        await this.passo();
                    } catch (e) {
                        console.error('Registrar ponto: leitura do rosto falhou', e);
                        this.situacao = 'procurando';
                        this.piscou = false;
                        this.piscada.reiniciar();
                        await this.espera(1000);
                    }
                }
            },
            async passo() {
                if (! this.cameraPronta || ! this.deveProcurar() || Date.now() < this.pausaAte || document.hidden) {
                    if (! this.deveProcurar()) {
                        this.situacao = 'procurando';
                        this.piscou = false;
                        this.piscada.reiniciar();
                    }
                    await this.espera(300);
                    return;
                }

                const leitura = await this.comPrazo(this.facial.ler(this.$refs.video), 5000);

                if (! leitura || leitura.pontuacao < 0.6) {
                    this.situacao = 'procurando';
                    this.piscou = false;
                    this.piscada.reiniciar();
                    await this.espera(150);
                    return;
                }

                if (leitura.proporcao < 0.2) {
                    this.situacao = 'aproxime';
                    await this.espera(150);
                    return;
                }

                if (this.exigePiscada && ! this.piscou) {
                    this.situacao = 'pisque';
                    this.piscou = this.piscada.medir(leitura);
                    this.numeros = this.piscada.diagnostico();
                    return;
                }

                this.situacao = 'reconhecendo';
                const completa = await this.comPrazo(this.facial.ler(this.$refs.video, { assinatura: true }), 8000);

                if (! completa?.assinatura || ! this.deveProcurar()) {
                    this.situacao = 'procurando';
                    return;
                }

                const reconhecido = await this.comPrazo($wire.reconhecer(completa.assinatura), 15000);
                this.piscou = false;
                this.piscada.reiniciar();
                this.situacao = 'procurando';

                if (! reconhecido) {
                    this.situacao = 'falhou';
                    this.pausaAte = Date.now() + 2500;
                }
            },
            mensagem() {
                if (this.erroCamera) return this.erroCamera;
                if (this.erroModelos) return this.erroModelos;
                if (! this.cameraPronta) return 'Abrindo a câmera…';
                if ($wire.modo !== 'rosto') return null;
                if (! this.modelosProntos) return 'Preparando o reconhecimento facial…';
                if ($wire.colaboradorId || $wire.comprovante) return null;

                return {
                    procurando: 'Olhe para a câmera',
                    aproxime: 'Chegue mais perto da câmera',
                    pisque: 'Pisque ou vire o rosto devagar para o lado',
                    reconhecendo: 'Reconhecendo…',
                    falhou: 'Tente de novo ou use o código',
                }[this.situacao];
            },

            capturar() {
                const video = this.$refs.video;
                const escala = Math.min(1, 640 / Math.max(video.videoWidth, video.videoHeight));
                const canvas = document.createElement('canvas');
                canvas.width = Math.round(video.videoWidth * escala);
                canvas.height = Math.round(video.videoHeight * escala);
                canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);

                return canvas.toDataURL('image/jpeg', 0.7);
            },
            async registrar() {
                if (this.enviando || (this.exigeSelfie && ! this.cameraPronta)) return;
                this.enviando = true;
                try {
                    const foto = this.cameraPronta ? this.capturar() : null;
                    this.ultimaSelfie = foto;
                    await this.comPrazo($wire.confirmar(foto), 20000);
                } catch (e) {
                    console.error('Registrar ponto: confirmação falhou', e);
                } finally {
                    this.enviando = false;
                }
            },

            async capturarAmostra() {
                if (this.capturando || ! this.modelosProntos || ! this.cameraPronta) return;
                this.capturando = true;
                this.avisoCadastro = null;
                const leitura = await this.facial.ler(this.$refs.video, { assinatura: true });
                this.capturando = false;

                if (! leitura?.assinatura || leitura.pontuacao < 0.7) {
                    this.avisoCadastro = 'Rosto não encontrado. Fique de frente para a câmera, com boa luz.';
                    return;
                }

                if (leitura.proporcao < 0.2) {
                    this.avisoCadastro = 'Chegue mais perto da câmera.';
                    return;
                }

                this.amostras.push(leitura.assinatura);
            },
            async salvarRosto() {
                if (this.amostras.length < this.minimoAmostras || ! this.consentimento) return;
                if (await $wire.salvarRosto(this.amostras, this.consentimento)) {
                    this.amostras = [];
                    this.consentimento = false;
                }
            },
            alternarTelaCheia() {
                document.fullscreenElement ? document.exitFullscreen() : this.$root.requestFullscreen?.();
            },
            teclado(evento) {
                if ($wire.modo !== 'codigo' || $wire.colaboradorId || $wire.comprovante) return;
                if (/^[0-9]$/.test(evento.key)) $wire.digitar(evento.key);
                else if (evento.key === 'Backspace') $wire.apagar();
                else if (evento.key === 'Enter') $wire.identificarPin();
            },
        }"
        x-on:keydown.window="teclado($event)">

        {{-- Câmera --}}
        <div class="lg:col-span-3" wire:ignore>
            <div class="relative aspect-[4/3] overflow-hidden rounded-xl bg-gray-950 ring-1 ring-gray-950/10 dark:ring-white/10">
                <video x-ref="video" playsinline muted class="h-full w-full -scale-x-100 object-cover" x-show="cameraPronta"></video>

                {{-- Moldura do rosto --}}
                <div x-show="cameraPronta && $wire.modo !== 'codigo'" class="pointer-events-none absolute inset-0 flex items-center justify-center">
                    <div class="aspect-[3/4] h-3/4 rounded-[50%] border-4 border-dashed transition-colors"
                        x-bind:class="{
                            'border-white/50': ['procurando', 'aproxime', 'falhou'].includes(situacao) || $wire.modo === 'cadastro',
                            'border-amber-400': situacao === 'pisque' && $wire.modo === 'rosto',
                            'border-emerald-400': situacao === 'reconhecendo' && $wire.modo === 'rosto',
                        }"></div>
                </div>

                <div x-show="mensagem()" x-cloak class="absolute inset-x-0 bottom-0 bg-gradient-to-t from-black/80 to-transparent px-4 pb-4 pt-10 text-center">
                    <span class="text-lg font-semibold text-white" x-text="mensagem()"></span>
                </div>

                <div x-show="diagnostico && numeros" x-cloak class="absolute left-3 top-3 rounded bg-black/70 px-2 py-1 font-mono text-xs text-white"
                    x-text="numeros && `olhos ${numeros.olhos.toFixed(3)} / ref ${numeros.referencia.toFixed(3)} · giro ${numeros.giro.toFixed(2)} (amplitude ${numeros.amplitude.toFixed(2)}) · ${situacao}`"></div>

                <button type="button" x-on:click="alternarTelaCheia()" class="absolute right-3 top-3 rounded-lg bg-black/50 px-3 py-1.5 text-xs font-medium text-white hover:bg-black/70">
                    <span x-text="telaCheia ? 'Sair da tela cheia' : 'Tela cheia'"></span>
                </button>
            </div>
        </div>

        {{-- Painel --}}
        <div class="flex flex-col gap-4 lg:col-span-2">
            <div class="text-center">
                <div class="font-mono text-5xl font-bold tabular-nums text-gray-950 dark:text-white" x-text="hora()">{{ now()->format('H:i:s') }}</div>
                <div class="mt-1 text-sm text-gray-500 first-letter:uppercase dark:text-gray-400" x-text="data()"></div>
            </div>

            @if (! $comprovante && ! $colaborador)
                <div class="grid grid-flow-col gap-1 rounded-xl bg-gray-100 p-1 dark:bg-white/5">
                    @foreach (array_filter([
                        \App\Filament\Pages\RegistrarPonto::MODO_ROSTO => 'Rosto',
                        \App\Filament\Pages\RegistrarPonto::MODO_CODIGO => 'Código',
                        \App\Filament\Pages\RegistrarPonto::MODO_CADASTRO => $podeCadastrar ? 'Cadastrar rosto' : null,
                    ]) as $valor => $rotulo)
                        <button type="button" wire:click="mudarModo('{{ $valor }}')" x-on:click="amostras = []; consentimento = false"
                            @class([
                                'rounded-lg px-3 py-2 text-sm font-semibold transition',
                                'bg-white text-gray-950 shadow-sm dark:bg-gray-800 dark:text-white' => $modo === $valor,
                                'text-gray-500 hover:text-gray-950 dark:text-gray-400 dark:hover:text-white' => $modo !== $valor,
                            ])>{{ $rotulo }}</button>
                    @endforeach
                </div>
            @endif

            @if ($comprovante)
                {{-- Comprovante: volta sozinho depois de alguns segundos. --}}
                <div class="flex flex-col items-center rounded-xl bg-white p-6 text-center shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10"
                    wire:key="comprovante-{{ $comprovante['nsr'] }}"
                    x-data="{ timer: null, init() { this.timer = setTimeout(() => $wire.reiniciar(), 7000) }, destroy() { clearTimeout(this.timer) } }">
                    <template x-if="ultimaSelfie">
                        <img x-bind:src="ultimaSelfie" alt="Selfie" class="mb-4 h-24 w-24 -scale-x-100 rounded-full object-cover ring-4 ring-emerald-500">
                    </template>
                    <div x-show="! ultimaSelfie" class="mb-4 flex h-20 w-20 items-center justify-center rounded-full bg-emerald-500 text-4xl text-white">✓</div>
                    <div class="text-2xl font-bold text-gray-950 dark:text-white">{{ $comprovante['tipo'] }} registrada</div>
                    <div class="mt-1 text-lg text-gray-600 dark:text-gray-300">{{ $comprovante['nome'] }}</div>
                    <dl class="mt-5 w-full space-y-1 rounded-lg bg-gray-50 p-3 text-left text-sm dark:bg-white/5">
                        <div class="flex justify-between"><dt class="text-gray-500">Data e hora</dt><dd class="font-mono">{{ $comprovante['data_hora'] }}</dd></div>
                        <div class="flex justify-between"><dt class="text-gray-500">NSR</dt><dd class="font-mono">{{ $comprovante['nsr'] }}</dd></div>
                        <div class="flex justify-between"><dt class="text-gray-500">Código</dt><dd class="font-mono">{{ $comprovante['hash'] }}</dd></div>
                    </dl>
                    <x-filament::button wire:click="reiniciar" color="gray" size="lg" class="mt-5 w-full">Concluir</x-filament::button>
                </div>
            @elseif ($colaborador)
                <div class="flex flex-col items-center rounded-xl bg-white p-6 text-center shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10"
                    wire:key="confirmar-{{ $colaborador->id }}-{{ $identificadoEm }}"
                    x-data="{ timer: null, init() { ultimaSelfie = null; this.timer = setTimeout(() => $wire.reiniciar('Tempo esgotado. Identifique-se de novo.'), {{ $expiraEmS * 1000 }}) }, destroy() { clearTimeout(this.timer) } }">
                    <div class="text-sm uppercase tracking-wide text-gray-500">Olá,</div>
                    <div class="mt-1 text-3xl font-bold text-gray-950 dark:text-white">{{ $colaborador->nome }}</div>
                    <div class="mt-1 text-xs text-gray-400">{{ $identificadoPor === \App\Filament\Pages\RegistrarPonto::MODO_ROSTO ? 'Reconhecido pelo rosto' : 'Identificado pelo código' }}</div>

                    <button type="button" x-on:click="registrar()" x-bind:disabled="enviando || (exigeSelfie && ! cameraPronta)"
                        class="mt-6 w-full rounded-2xl bg-primary-600 py-7 text-3xl font-bold text-white shadow-lg hover:bg-primary-500 active:bg-primary-700 disabled:opacity-40">
                        <span x-show="! enviando">{{ $proximoTipo->getLabel() }}</span>
                        <span x-show="enviando" x-cloak>Registrando…</span>
                    </button>
                    <p x-show="exigeSelfie && ! cameraPronta" x-cloak class="mt-2 text-sm text-danger-600">É preciso a câmera para a selfie.</p>
                    <x-filament::button wire:click="reiniciar" color="gray" size="lg" class="mt-3 w-full">Não sou eu</x-filament::button>
                </div>
            @elseif ($modo === \App\Filament\Pages\RegistrarPonto::MODO_CODIGO)
                <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                    <div class="mb-2 text-center text-gray-600 dark:text-gray-300">Digite seu código</div>
                    <div class="mb-3 flex justify-center gap-3" aria-live="polite">
                        @for ($i = 0; $i < $tamanhoPin; $i++)
                            <span @class(['h-4 w-4 rounded-full', 'bg-gray-900 dark:bg-white' => $i < strlen($pin), 'bg-gray-200 dark:bg-white/20' => $i >= strlen($pin)])></span>
                        @endfor
                    </div>
                    <div class="mb-3 min-h-6 text-center text-sm text-danger-600" role="alert">{{ $erro }}</div>

                    <div class="grid grid-cols-3 gap-2">
                        @foreach (['1', '2', '3', '4', '5', '6', '7', '8', '9'] as $digito)
                            <button type="button" wire:click="digitar('{{ $digito }}')" class="rounded-xl bg-gray-100 py-5 text-2xl font-semibold text-gray-950 active:bg-gray-200 dark:bg-white/10 dark:text-white dark:active:bg-white/20">{{ $digito }}</button>
                        @endforeach
                        <button type="button" wire:click="apagar" class="rounded-xl bg-gray-50 py-5 text-lg text-gray-700 active:bg-gray-200 dark:bg-white/5 dark:text-gray-200" aria-label="Apagar">⌫</button>
                        <button type="button" wire:click="digitar('0')" class="rounded-xl bg-gray-100 py-5 text-2xl font-semibold text-gray-950 active:bg-gray-200 dark:bg-white/10 dark:text-white dark:active:bg-white/20">0</button>
                        <button type="button" wire:click="identificarPin" wire:loading.attr="disabled" @disabled(strlen($pin) < 4)
                            class="rounded-xl bg-primary-600 py-5 text-lg font-bold text-white active:bg-primary-700 disabled:opacity-40">OK</button>
                    </div>
                </div>
            @elseif ($modo === \App\Filament\Pages\RegistrarPonto::MODO_CADASTRO)
                <div class="space-y-4 rounded-xl bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                    <label class="block">
                        <span class="text-sm font-medium text-gray-950 dark:text-white">Colaborador</span>
                        <select wire:model.live="cadastroColaboradorId" x-on:change="amostras = []; consentimento = false"
                            class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white">
                            <option value="">Selecione…</option>
                            @foreach ($colaboradoresDoCadastro as $opcao)
                                <option value="{{ $opcao->id }}">{{ $opcao->nome }}{{ $opcao->rostos_count > 0 ? ' — rosto cadastrado' : '' }}</option>
                            @endforeach
                        </select>
                    </label>

                    @if ($colaboradorDoCadastro)
                        @if ($colaboradorDoCadastro->rostos_count > 0)
                            <p class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800 dark:bg-amber-500/10 dark:text-amber-300">Já tem rosto cadastrado. Salvar agora substitui o cadastro anterior.</p>
                        @endif

                        <ol class="list-decimal space-y-1 pl-5 text-sm text-gray-600 dark:text-gray-300">
                            <li>Colaborador de frente para a câmera, com boa luz e sem boné ou óculos escuros.</li>
                            <li>Capture {{ $amostras }} amostras, mexendo um pouco a cabeça entre elas.</li>
                            <li>Confirme o consentimento e salve.</li>
                        </ol>

                        <div class="flex items-center gap-3">
                            <x-filament::button type="button" x-on:click="capturarAmostra()" x-bind:disabled="capturando || ! modelosProntos || ! cameraPronta" icon="heroicon-o-camera">
                                <span x-text="capturando ? 'Lendo o rosto…' : 'Capturar amostra'"></span>
                            </x-filament::button>
                            <span class="text-sm text-gray-600 dark:text-gray-300"><span x-text="amostras.length"></span> de {{ $amostras }}</span>
                            <button type="button" x-show="amostras.length" x-cloak x-on:click="amostras = []" class="text-sm text-gray-500 underline">recomeçar</button>
                        </div>
                        <p x-show="avisoCadastro" x-cloak x-text="avisoCadastro" class="text-sm text-danger-600"></p>

                        <label class="flex items-start gap-2 text-sm text-gray-700 dark:text-gray-300">
                            <input type="checkbox" x-model="consentimento" class="mt-0.5 rounded border-gray-300 text-primary-600 dark:border-white/20 dark:bg-white/5">
                            <span>{{ $colaboradorDoCadastro->nome }} autorizou o uso do rosto para registrar o ponto. O sistema guarda só uma assinatura numérica criptografada (nenhuma foto) e ela pode ser removida a qualquer momento na tela do colaborador.</span>
                        </label>

                        <x-filament::button type="button" x-on:click="salvarRosto()" x-bind:disabled="amostras.length < minimoAmostras || ! consentimento" color="success" class="w-full">
                            Salvar rosto
                        </x-filament::button>
                    @endif
                </div>
            @else
                <div class="rounded-xl bg-white p-5 text-center shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                    <p class="text-gray-700 dark:text-gray-200">Olhe para a câmera{{ $exigePiscada ? ' e pisque (ou vire o rosto devagar para o lado)' : '' }} para registrar o ponto.</p>
                    <p class="mt-3 min-h-6 text-sm text-danger-600" role="alert" wire:key="erro-rosto-{{ md5((string) $erro) }}"
                        x-data="{ timer: null, init() { if (@js(filled($erro))) this.timer = setTimeout(() => $wire.set('erro', null), 6000) }, destroy() { clearTimeout(this.timer) } }">{{ $erro }}</p>
                    <x-filament::button wire:click="mudarModo('codigo')" color="gray" class="mt-2">Usar o código</x-filament::button>
                </div>
            @endif
        </div>
    </div>
</x-filament-panels::page>
