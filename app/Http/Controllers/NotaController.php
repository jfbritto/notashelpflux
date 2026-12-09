<?php

namespace App\Http\Controllers;

use App\Http\Requests\EmitirNotaRequest;
use App\Models\Nota;
use App\Services\CancelarNota;
use App\Services\Emissor\Emissores;
use App\Services\Emissor\Nacional\Certificado;
use App\Services\Emissor\Nacional\CertificadoIndisponivel;
use App\Services\EmitirNota;
use App\Services\VerificarNota;
use App\Support\Documento;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class NotaController extends Controller
{
    /**
     * O filtro de situação da lista: valor na URL => [rótulo, situações].
     * O padrão (sem valor) traz as que deram certo e as que estão a caminho:
     * esconder a nota em emissão logo depois do envio convidaria a emitir de
     * novo, e isso duplicaria a nota (09/12/2026).
     */
    public const SITUACOES = [
        '' => ['Emitidas e em emissão', ['emitida', 'processando']],
        'erro' => ['Não emitidas', ['erro']],
        'cancelada' => ['Canceladas', ['cancelada']],
        'todas' => ['Todas as situações', null],
    ];

    /**
     * O admin vê todas as origens; a emissora vê as notas manuais, que são as
     * dela. É a diferença entre acompanhar a operação e emitir.
     */
    public function index(Request $request): View
    {
        $perfis = config('fiscal.perfis');

        $notas = Nota::query()
            ->with('autora')
            ->when(! $request->user()->ehAdmin(), fn ($q) => $q->where('origem', 'manual'))
            // Filtros de valor fechado: chave de perfil que não existe no
            // config e origem fora da lista são simplesmente ignoradas.
            ->when(
                $request->filled('perfil') && isset($perfis[$request->query('perfil')]),
                fn ($q) => $q->where('perfil', $request->query('perfil')),
            )
            ->when(
                in_array($request->query('origem'), array_keys(config('fiscal.origens')), true),
                fn ($q) => $q->where('origem', $request->query('origem')),
            )
            ->when(
                self::SITUACOES[$this->situacao($request)][1],
                fn ($q, $situacoes) => $q->whereIn('status', $situacoes),
            )
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        return view('notas.index', [
            'notas' => $notas,
            'perfis' => $perfis,
            'situacao' => $this->situacao($request),
            'notasDoMes' => $request->user()->ehAdmin() ? $this->notasDoMes() : null,
            'limiteDoMes' => config('fiscal.notaas.limite_mensal') ?: null,
            'avisoDoCertificado' => $request->user()->ehAdmin() ? $this->avisoDoCertificado() : null,
        ]);
    }

    /** A situação pedida na URL; fora da lista, a padrão, como nos outros filtros. */
    private function situacao(Request $request): string
    {
        $situacao = (string) $request->query('situacao');

        return array_key_exists($situacao, self::SITUACOES) ? $situacao : '';
    }

    /**
     * O certificado A1 vale um ano, e sem ele o Portal Nacional para de
     * emitir: a nota nova sai com erro e o SaaS recebe `nota.erro`. O aviso
     * começa `dias_de_aviso_do_certificado` antes, com o nacional em uso:
     * como emissor das notas novas ou como escolha do admin na emissão
     * manual, que existe com o certificado configurado (09/12/2026). Lido de
     * hora em hora, e não a cada página.
     */
    private function avisoDoCertificado(): ?string
    {
        if (config('fiscal.emissor') !== 'nacional' && ! isset(Emissores::disponiveis()['nacional'])) {
            return null;
        }

        return Cache::remember('aviso-do-certificado', now()->addHour(), function () {
            try {
                $certificado = Certificado::doConfig();
            } catch (CertificadoIndisponivel $e) {
                return 'O Portal Nacional não está emitindo: '.$e->getMessage();
            }

            $vence = $certificado->validoAte()->setTimezone('America/Sao_Paulo')->format('d/m/Y');

            if ($certificado->vencido()) {
                return "O certificado A1 venceu em {$vence}. O Portal Nacional não emite até o .pfx ser trocado.";
            }

            $dias = (int) floor(now()->diffInDays($certificado->validoAte(), false));

            return $dias <= (int) config('fiscal.nacional.dias_de_aviso_do_certificado')
                ? "O certificado A1 vence em {$vence} (faltam {$dias} dias). Renove e troque o .pfx antes disso."
                : '';
        }) ?: null;
    }

    /**
     * Quantas notas a Notaas recebeu neste mês, de todas as origens: é o que
     * gasta o plano dela. Conta a que tem id do emissor, inclusive a que ele
     * recusou depois, porque não sabemos se a recusa devolve o crédito; errar
     * para mais avisa antes. O mês é o de Brasília, e não o do relógio do
     * servidor (UTC), que vira o mês às 21h do último dia. A nota emitida
     * pelo Portal Nacional não passa pela Notaas e não entra na conta.
     */
    private function notasDoMes(): int
    {
        return Nota::where('emissor', 'notaas')
            ->whereNotNull('id_no_emissor')
            ->where('created_at', '>=', now('America/Sao_Paulo')->startOfMonth()->utc())
            ->count();
    }

    /**
     * Cancela uma nota autorizada. A justificativa é exigência do padrão
     * nacional, e o mínimo evita "teste" virar motivo em documento fiscal.
     */
    public function cancelar(Request $request, Nota $nota, CancelarNota $cancelarNota)
    {
        // O mesmo recorte da lista: quem não é admin só alcança nota manual.
        abort_unless($request->user()->ehAdmin() || $nota->origem === 'manual', 403);

        $dados = $request->validate(
            // max:255 é o teto do emissor (campo `motivo` do POST /cancelar);
            // passar disso a Notaas recusaria o pedido.
            ['motivo' => ['required', 'string', 'min:15', 'max:255']],
            ['motivo.min' => 'Explique o motivo do cancelamento (mínimo 15 caracteres): ele sai no evento fiscal.'],
        );

        $resultado = $cancelarNota->cancelar($nota, $dados['motivo']);

        return redirect()->route('notas.index')
            ->with($resultado['ok'] ? 'sucesso' : 'erro', $resultado['mensagem']);
    }

    /**
     * Consulta a nota na hora, para quem não quer esperar a reconciliação
     * (roda a cada 5 min). Mesmo recorte de quem pode mexer na nota.
     */
    public function verificar(Request $request, Nota $nota, VerificarNota $verificarNota)
    {
        abort_unless($request->user()->ehAdmin() || $nota->origem === 'manual', 403);

        $resultado = $verificarNota->verificar($nota);

        return redirect()->route('notas.index')
            ->with($resultado['ok'] ? 'sucesso' : 'erro', $resultado['mensagem']);
    }

    /**
     * O formulário. Aceita `repetir` para reabrir preenchido com os dados de
     * uma nota anterior, que é o que resolve o paciente recorrente sem
     * construir cadastro de pacientes.
     */
    public function create(Request $request): View
    {
        $modelo = null;

        if ($id = $request->query('repetir')) {
            $modelo = Nota::where('origem', 'manual')->find($id);
        }

        // Só os perfis que se emitem à mão. O licenciamento de SaaS sai
        // sozinho a cada cobrança; deixá-lo aqui convidaria a emitir de novo,
        // na mão, uma nota que já saiu.
        $perfis = collect(config('fiscal.perfis'))->filter(fn ($p) => $p['manual'] ?? true);

        // Por onde emitir: só o admin escolhe, e só quando há mais de um
        // gateway disponível (o Portal Nacional precisa do certificado). A
        // nota repetida sugere o gateway da original.
        $emissores = $request->user()->ehAdmin() ? Emissores::disponiveis() : [];
        $emissorPadrao = match (true) {
            isset($emissores[$modelo?->emissor]) => $modelo->emissor,
            isset($emissores[config('fiscal.emissor')]) => config('fiscal.emissor'),
            default => 'notaas',
        };

        return view('notas.create', [
            'modelo' => $modelo,
            'perfis' => $perfis,
            'prestador' => config('fiscal.prestador'),
            'emissores' => count($emissores) > 1 ? $emissores : [],
            'emissorPadrao' => $emissorPadrao,
            'notasDoMes' => count($emissores) > 1 ? $this->notasDoMes() : null,
            'limiteDoMes' => config('fiscal.notaas.limite_mensal') ?: null,
        ]);
    }

    public function store(EmitirNotaRequest $request, EmitirNota $emitirNota)
    {
        $dados = Arr::except($request->validated(), ['envio', 'emissor']);
        $envio = $request->validated('envio');

        // array_merge e não `+`: com `+` a chave da ESQUERDA vence, e as
        // limpezas abaixo seriam descartadas em favor do que veio do
        // formulário (o documento chegaria mascarado numa coluna de 14).
        $nota = $emitirNota->emitir(array_merge($dados, [
            'origem' => 'manual',
            // A referência da nota manual é o formulário que a enviou. Com
            // ela, o segundo clique em "Emitir nota" cai na mesma idempotência
            // da API (o índice único de origem e referência) e não emite outra
            // nota. Antes de 08/12/2026 era nula, e o clique duplo emitia duas.
            'referencia_externa' => $envio ? 'tela-'.$envio : null,
            // O perfil vem do formulário, mas só pode ser um dos definidos em
            // config/fiscal.php (a validação recusa o resto). Os códigos de
            // tributação continuam saindo do servidor, nunca do navegador.
            'competencia' => now()->format('Y-m'),
            'tomador_documento' => Documento::limpar($dados['tomador_documento']),
            'tomador_cep' => preg_replace('/\D/', '', (string) ($dados['tomador_cep'] ?? '')) ?: null,
            'criada_por' => $request->user()->id,
        ]), $request->validated('emissor'));

        // A recusa abre a lista nas não emitidas: no filtro padrão a nota
        // sumiria, e é dela que sai o "Repetir" para corrigir.
        $lista = $nota->wasRecentlyCreated && $nota->status === 'erro' ? ['situacao' => 'erro'] : [];

        return redirect()->route('notas.index', $lista)->with('sucesso', match (true) {
            // O mesmo formulário de novo (clique duplo, ou o F5 depois de
            // enviar): a nota é a que o primeiro envio criou, e nada saiu.
            ! $nota->wasRecentlyCreated => 'Esta nota já tinha sido enviada, e não foi emitida de novo. '
                .'Confira o estado dela na lista.',
            $nota->status === 'erro' => 'O emissor recusou a nota: '.$nota->erro,
            // Sem resposta no envio. Emitir de novo é o que duplicaria a nota:
            // o reenvio com a mesma chave é da plataforma, não de quem emite.
            blank($nota->id_no_emissor) => 'O emissor não respondeu agora. A nota fica em emissão e a plataforma '
                .'tenta de novo sozinha, sem duplicar. Não emita de novo.',
            // O Portal Nacional autoriza na hora.
            $nota->status === 'emitida' => 'Nota emitida ('.$nota->rotuloDoEmissor().').',
            default => 'Nota enviada para emissão. Ela aparece como emitida assim que a prefeitura autorizar.',
        });
    }
}
