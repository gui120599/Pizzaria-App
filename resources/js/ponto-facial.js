/**
 * Reconhecimento facial no navegador para a página "Registrar ponto" do admin.
 * A face-api (TensorFlow.js) roda aqui: acha o rosto, mede olhos e giro da
 * cabeça (prova de vida) e calcula a assinatura de 128 números que vai para o
 * servidor. Nenhuma imagem sai daqui por este módulo. Os modelos ficam em
 * public/modelos/face-api (produção não tem npm).
 *
 * Carregado sob demanda pela página (import dinâmico) e exposto em
 * window.PontoFacial.
 */
import * as faceapi from '@vladmandic/face-api';

let carregamento = null;

/** Carrega os modelos uma vez só (≈ 7 MB, ficam no cache do navegador). */
function carregar(urlModelos) {
    carregamento ??= (async () => {
        try {
            await faceapi.tf.setBackend('webgl');
        } catch (e) {
            // Sem WebGL a face-api cai no backend padrão (mais lento, mas funciona).
        }
        await faceapi.tf.ready();
        await Promise.all([
            faceapi.nets.tinyFaceDetector.loadFromUri(urlModelos),
            faceapi.nets.faceLandmark68Net.loadFromUri(urlModelos),
            faceapi.nets.faceRecognitionNet.loadFromUri(urlModelos),
        ]);
    })().catch((erro) => {
        carregamento = null;
        throw erro;
    });

    return carregamento;
}

const distancia = (a, b) => Math.hypot(a.x - b.x, a.y - b.y);

/** Abertura dos olhos (eye aspect ratio): cai quando a pessoa pisca. */
function aberturaDosOlhos(landmarks) {
    const olho = (p) => (distancia(p[1], p[5]) + distancia(p[2], p[4])) / (2 * distancia(p[0], p[3]));

    return (olho(landmarks.getLeftEye()) + olho(landmarks.getRightEye())) / 2;
}

/**
 * Giro do rosto para os lados: posição da ponta do nariz entre os cantos
 * externos dos olhos (≈ 0,5 de frente; cai ou sobe quando vira a cabeça).
 */
function giroDoRosto(landmarks) {
    const esquerdo = landmarks.getLeftEye()[0];
    const direito = landmarks.getRightEye()[3];
    const nariz = landmarks.getNose()[3];

    return (nariz.x - esquerdo.x) / (direito.x - esquerdo.x || 1);
}

/**
 * Lê o rosto mais evidente do vídeo. Com assinatura = true calcula também o
 * vetor de 128 números (mais lento; só quando for identificar ou cadastrar).
 *
 * @returns {Promise<null|{pontuacao: number, proporcao: number, olhos: number, giro: number, assinatura: number[]|null}>}
 */
async function ler(video, { assinatura = false } = {}) {
    if (!video || video.readyState < 2 || !video.videoWidth) {
        return null;
    }

    let tarefa = faceapi
        .detectSingleFace(video, new faceapi.TinyFaceDetectorOptions({ inputSize: 320, scoreThreshold: 0.5 }))
        .withFaceLandmarks();

    if (assinatura) {
        tarefa = tarefa.withFaceDescriptor();
    }

    const resultado = await tarefa;

    if (!resultado) {
        return null;
    }

    return {
        pontuacao: resultado.detection.score,
        // Largura do rosto em relação ao quadro: rosto pequeno = longe demais da câmera.
        proporcao: resultado.detection.box.width / video.videoWidth,
        olhos: aberturaDosOlhos(resultado.landmarks),
        giro: giroDoRosto(resultado.landmarks),
        assinatura: resultado.descriptor ? Array.from(resultado.descriptor, (n) => Math.round(n * 1e5) / 1e5) : null,
    };
}

/**
 * Prova de que é uma pessoa na frente da câmera (e não uma foto parada):
 * uma piscada OU um giro do rosto para o lado. A piscada usa referência
 * relativa ao próprio rosto (abertura habitual = percentil alto das últimas
 * leituras); o modelo de pontos marca pouco o olho fechado, então a queda
 * exigida é pequena. O giro compara a posição do nariz entre os olhos.
 */
function detectorDeVida() {
    let historico = [];
    let fechouEm = 0;
    let giroMin = Infinity;
    let giroMax = -Infinity;
    let ultimo = { referencia: 0, olhos: 0, giro: 0, amplitude: 0 };

    return {
        reiniciar() {
            historico = [];
            fechouEm = 0;
            giroMin = Infinity;
            giroMax = -Infinity;
        },
        diagnostico() {
            return ultimo;
        },
        /** @returns {boolean} true quando viu piscada ou giro */
        medir({ olhos, giro }) {
            historico.push(olhos);
            historico = historico.slice(-20);
            const ordenados = [...historico].sort((a, b) => a - b);
            const referencia = ordenados[Math.floor(ordenados.length * 0.8)] ?? olhos;

            giroMin = Math.min(giroMin, giro);
            giroMax = Math.max(giroMax, giro);
            ultimo = { referencia, olhos, giro, amplitude: giroMax - giroMin };

            if (giroMax - giroMin > 0.15) {
                return true;
            }

            if (historico.length < 4) {
                return false;
            }

            if (olhos < referencia * 0.85) {
                fechouEm = performance.now();
            } else if (fechouEm && olhos > referencia * 0.93) {
                const piscou = performance.now() - fechouEm < 1500;
                fechouEm = 0;

                return piscou;
            }

            return false;
        },
    };
}

window.PontoFacial = { carregar, ler, detectorDeVida };
window.dispatchEvent(new Event('ponto-facial:pronto'));
