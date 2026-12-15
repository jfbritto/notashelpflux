<?php

namespace App\Http\Controllers;

use App\Http\Requests\EmitirNotaRequest;
use App\Models\Nota;
use App\Models\Perfil;
use App\Services\CancelarNota;
use App\Services\ClientesDasNotas;
use App\Services\Emissor\Emissores;
use App\Services\EmitirDeNovo;
use App\Services\EmitirNota;
use App\Services\VerificarNota;
use App\Support\Documento;
use App\Support\MesDaDescricao;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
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
        $perfis = Perfil::naOrdem()->get()->keyBy('chave');

        $notas = Nota::query()
            ->with('autora')
            ->visivelPara($request->user())
            // Filtros de valor fechado: chave de perfil que a empresa não tem
            // e origem fora da lista são simplesmente ignoradas.
            ->when(
                $request->filled('perfil') && $perfis->has($request->query('perfil')),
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
        ]);
    }

    /** A situação pedida na URL; fora da lista, a padrão, como nos outros filtros. */
    private function situacao(Request $request): string
    {
        $situacao = (string) $request->query('situacao');

        return array_key_exists($situacao, self::SITUACOES) ? $situacao : '';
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
        // O mesmo recorte da lista: o emissor só alcança as notas dele.
        Gate::authorize('gerir-nota', $nota);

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
        Gate::authorize('gerir-nota', $nota);

        $resultado = $verificarNota->verificar($nota);

        return redirect()->route('notas.index')
            ->with($resultado['ok'] ? 'sucesso' : 'erro', $resultado['mensagem']);
    }

    /**
     * Emite de novo a nota de um sistema que a prefeitura recusou
     * (EmitirDeNovo). Só o master: a rota fica atrás de `can:admin`, e o
     * emissor nem alcança nota da API.
     */
    public function emitirDeNovo(Nota $nota, EmitirDeNovo $emitirDeNovo)
    {
        $resultado = $emitirDeNovo->emitir($nota);

        return redirect()->route('notas.index', ($resultado['nota']->status ?? null) === 'erro' ? ['situacao' => 'erro'] : [])
            ->with($resultado['ok'] ? 'sucesso' : 'erro', $resultado['mensagem']);
    }

    /**
     * O formulário. Aceita `repetir` (o botão "Copiar" da lista, que até
     * 15/12/2026 se chamava "Repetir") para abrir preenchido com os dados de
     * uma nota anterior. Nada sai daqui: a nota nova só existe depois do
     * "Emitir nota", e é do mês em que for emitida.
     */
    public function create(Request $request, ClientesDasNotas $clientes): View
    {
        $modelo = null;

        if ($id = $request->query('repetir')) {
            $modelo = Nota::visivelPara($request->user())->where('origem', 'manual')->find($id);
        }

        $copia = $modelo
            ? MesDaDescricao::avancar((string) $modelo->descricao, $modelo->competencia, Nota::mesCorrente())
            : ['descricao' => null, 'trocas' => []];

        // O cliente que está no formulário: o da cópia ou, depois de um erro
        // de validação, o que foi enviado.
        $documento = Documento::limpar((string) $request->old('tomador_documento', $modelo?->tomador_documento));

        // Só os perfis que se emitem à mão. O licenciamento de SaaS sai
        // sozinho a cada cobrança; deixá-lo aqui convidaria a emitir de novo,
        // na mão, uma nota que já saiu.
        $perfis = Perfil::naOrdem()->manuais()->get()->keyBy('chave');

        // Por onde emitir: só o admin escolhe, e só quando há mais de um
        // gateway disponível (o Portal Nacional precisa do certificado). A
        // cópia sugere o padrão de hoje, e não o gateway da original: a nota
        // mensal que saiu pela Notaas voltaria para ela todo mês, depois da
        // virada para o portal (15/12/2026).
        $emissores = $request->user()->ehAdmin() ? Emissores::disponiveis($request->user()->empresa) : [];
        $emissorPadrao = match (true) {
            isset($emissores[config('fiscal.emissor')]) => config('fiscal.emissor'),
            default => 'notaas',
        };

        return view('notas.create', [
            'modelo' => $modelo,
            'descricaoDaCopia' => $copia['descricao'],
            // Só ao abrir: depois de um erro de validação, o texto que está
            // na tela já é o que a pessoa enviou.
            'trocasDeMes' => $request->session()->hasOldInput() ? [] : $copia['trocas'],
            'temClientes' => $clientes->algum($request->user()),
            'documentoDoFormulario' => $documento,
            'notasDoCliente' => $clientes->notasDoMes($request->user(), array_filter([$documento]))[$documento] ?? [],
            'perfis' => $perfis,
            // O município do emitente, para o local da prestação da nutrição.
            'prestador' => $request->user()->empresa->only(['codigo_municipio', 'nome_municipio']),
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
            // O perfil vem do formulário, mas só pode ser um dos perfis da
            // empresa (a validação recusa o resto). Os códigos de
            // tributação continuam saindo do servidor, nunca do navegador.
            'competencia' => Nota::mesCorrente(),
            'tomador_documento' => Documento::limpar($dados['tomador_documento']),
            'tomador_cep' => preg_replace('/\D/', '', (string) ($dados['tomador_cep'] ?? '')) ?: null,
            'criada_por' => $request->user()->id,
        ]), $request->validated('emissor'));

        // A recusa abre a lista nas não emitidas: no filtro padrão a nota
        // sumiria, e é dela que sai o "Copiar" para corrigir.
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
