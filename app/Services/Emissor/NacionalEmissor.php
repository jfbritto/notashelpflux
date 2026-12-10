<?php

namespace App\Services\Emissor;

use App\Models\Empresa;
use App\Models\Nota;
use App\Services\Emissor\Nacional\AssinaturaXml;
use App\Services\Emissor\Nacional\Certificado;
use App\Services\Emissor\Nacional\CertificadoIndisponivel;
use App\Services\Emissor\Nacional\Danfse\Danfse;
use App\Services\Emissor\Nacional\DocumentosDaNota;
use App\Services\Emissor\Nacional\DpsNacional;
use App\Services\Emissor\Nacional\NfseRecebida;
use App\Services\Emissor\Nacional\PedidoDeCancelamento;
use App\Services\Emissor\Nacional\SefinNacional;
use App\Support\ChaveDeAcesso;
use App\Support\Sequencia;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Emissão direta pelo Portal Nacional (Sefin Nacional), sem a Notaas.
 *
 * Diferente da Notaas, tudo é síncrono: o POST da DPS devolve a NFS-e ou a
 * recusa, e o do cancelamento devolve o evento. As regras de reenvio são as
 * mesmas (CLAUDE.md), com outros nomes:
 *   - a chave de idempotência é o id da DPS (série nossa + número da
 *     sequência), gravado com o XML assinado em `corpo_enviado` ANTES do
 *     envio;
 *   - o reenvio pergunta primeiro `GET /dps/{id}`, e só manda o mesmo XML de
 *     novo se a DPS não gerou nota; a Sefin recusa a mesma DPS duas vezes
 *     (E0014) e aí também se pergunta;
 *   - `id_no_emissor` é a chave de acesso.
 *
 * O leiaute (`notas.leiaute`) também fica com a nota: o 1.02, ou o 1.01 da
 * reserva quando o 1.02 recusa com E0657 (config/fiscal.php,
 * `reserva_no_e0657`). Consulta, reenvio e cancelamento vão pelo endereço
 * do leiaute da nota.
 */
class NacionalEmissor implements Emissor
{
    /**
     * Erros de certificado da conexão (Anexo I, RN_RECEPCAO_DPS). São de
     * configuração: a nota não tem culpa, e o reenvio segue quando o
     * certificado for trocado.
     */
    private const ERROS_DE_CERTIFICADO = ['E1200', 'E1203', 'E1205', 'E1206', 'E1207', 'E1208', 'E1209'];

    /** A DPS já gerou uma NFS-e. */
    private const DPS_REPETIDA = 'E0014';

    /** A retenção do ISS está em desacordo com a parametrização do município. */
    private const RETENCAO_DO_MUNICIPIO = 'E0657';

    /** @var array<string, SefinNacional> uma por empresa e leiaute */
    private array $sefins = [];

    /** @var array<int, Certificado> o de cada empresa, aberto uma vez */
    private array $certificados = [];

    public function __construct(
        private DpsNacional $dps = new DpsNacional,
        private PedidoDeCancelamento $pedido = new PedidoDeCancelamento,
    ) {}

    public function enviar(Nota $nota): array
    {
        $reenvio = filled($nota->chave_idempotencia);
        $leiaute = $nota->leiaute ?: DpsNacional::VERSAO;

        try {
            $sefin = $this->sefin($nota->empresa, $leiaute);
        } catch (CertificadoIndisponivel $e) {
            Log::error('Portal Nacional: '.$e->getMessage(), ['nota' => $nota->id]);

            return $reenvio
                ? ['status' => 'processando']
                : ['status' => 'erro', 'erro' => 'Emissor de NFS-e não configurado: '.$e->getMessage()];
        }

        // O primeiro envio pode ter gerado a nota e a resposta se perdido:
        // pergunta antes de mandar de novo.
        if ($reenvio) {
            $gerada = $this->notaDaDps($nota, $sefin);

            if ($gerada !== null) {
                return $gerada;
            }
        }

        // O XML do PRIMEIRO envio, assinado e guardado com o id da DPS, e não
        // remontado: o reenvio precisa ser a mesma DPS, ou a Sefin a trataria
        // como outra nota. A data de emissão fica a do primeiro envio.
        if ($nota->corpo_enviado === null) {
            $this->prepararDps($nota, $leiaute, $sefin);
        }

        return $this->mandar($nota, $sefin);
    }

    /**
     * A DPS assinada, com o próximo número da série da empresa, gravada na
     * nota ANTES do envio. O contador é um por empresa, ambiente e série.
     */
    private function prepararDps(Nota $nota, string $leiaute, SefinNacional $sefin): void
    {
        $empresa = $nota->empresa;
        $serie = $empresa->serie_dps;
        $ambiente = (string) config('fiscal.nacional.ambiente');
        $numero = Sequencia::proximo($empresa->id === Empresa::PRINCIPAL
            // O da HelpFlux continua com o nome de antes do multiempresa:
            // renomear deixaria o código antigo, no meio de um deploy,
            // recomeçar do 1, e a DPS nº 1 já existe (E0014 traria a nota
            // antiga para a nova).
            ? "dps:{$ambiente}:{$serie}"
            : "dps:{$empresa->id}:{$ambiente}:{$serie}");
        $xml = $this->dps->montar($nota, $serie, $numero, $sefin->tipoDeAmbiente(), now(), $leiaute);

        $nota->update([
            'leiaute' => $leiaute,
            'chave_idempotencia' => DpsNacional::id($empresa, $serie, $numero),
            'corpo_enviado' => AssinaturaXml::assinar($xml, 'infDPS', $this->certificado($empresa)),
        ]);
    }

    /**
     * O POST da DPS gravada na nota e o que a resposta quer dizer.
     *
     * @return array<string, mixed>
     */
    private function mandar(Nota $nota, SefinNacional $sefin): array
    {
        try {
            $resposta = $sefin->emitir($nota->corpo_enviado);
        } catch (ConnectionException $e) {
            Log::warning('Portal Nacional: emissão sem resposta; a reconciliação pergunta pela DPS e reenvia a mesma', [
                'nota' => $nota->id,
                'dps' => $nota->chave_idempotencia,
                'erro' => $e->getMessage(),
            ]);

            return ['status' => 'processando'];
        }

        if ($resposta->status() === 201) {
            return $this->emitida($nota, (string) $resposta->json('chaveAcesso'), SefinNacional::descompactar($resposta->json('nfseXmlGZipB64')), $sefin);
        }

        $erros = $this->erros($resposta);
        $codigos = array_column($erros, 'codigo');

        if (in_array(self::DPS_REPETIDA, $codigos, true)) {
            return $this->notaDaDps($nota, $sefin) ?? ['status' => 'processando'];
        }

        // Só a recusa da própria DPS fecha como erro. Certificado, 5xx, 429 e
        // afins deixam a nota em processando: marcá-la como erro mandaria
        // `nota.erro` ao SaaS e convidaria a emitir de novo.
        if ($resposta->status() !== 400 || array_intersect($codigos, self::ERROS_DE_CERTIFICADO) !== []) {
            Log::error('Portal Nacional: emissão sem desfecho; a nota segue em processando', [
                'nota' => $nota->id,
                'dps' => $nota->chave_idempotencia,
                'status' => $resposta->status(),
                'erros' => $erros,
            ]);

            return ['status' => 'processando'];
        }

        // E0657 no 1.02 (10/12/2026): a retenção que o município parametrizou
        // não bate com o "não retido" que o contador orienta. A DPS recusada
        // não gerou nota, então a mesma nota vai no 1.01, onde a regra é só
        // um alerta, com outra DPS (outro número, gravado antes do envio).
        if (in_array(self::RETENCAO_DO_MUNICIPIO, $codigos, true) && $this->vaiPelaReserva($nota)) {
            Log::warning('Portal Nacional: E0657 no 1.02; a nota vai de novo no 1.01, com outra DPS', [
                'nota' => $nota->id,
                'dps_recusada' => $nota->chave_idempotencia,
                'erros' => $erros,
            ]);

            $reserva = $this->sefin($nota->empresa, DpsNacional::RESERVA);
            $this->prepararDps($nota, DpsNacional::RESERVA, $reserva);

            return $this->mandar($nota, $reserva);
        }

        // A DPS vai junto no log, sem a assinatura: sem ver o que foi enviado,
        // cada recusa vira um chute. Não há segredo nela.
        Log::error('Portal Nacional: DPS recusada', [
            'nota' => $nota->id,
            'erros' => $erros,
            'dps' => preg_replace('#<Signature.*</Signature>#s', '', (string) $nota->corpo_enviado),
        ]);

        return ['status' => 'erro', 'erro' => $this->mensagem($erros) ?? 'O Portal Nacional recusou a nota (HTTP 400).'];
    }

    /**
     * A situação de uma nota emitida pelo portal, pela chave de acesso: se
     * houver o evento de cancelamento, cancelada; senão, emitida, com o XML e
     * o PDF que ainda faltarem.
     */
    public function consultar(string $idNoEmissor): array
    {
        $nota = Nota::where('id_no_emissor', $idNoEmissor)->first();

        try {
            $sefin = $this->sefin($this->empresa($nota, $idNoEmissor), $nota?->leiaute ?: DpsNacional::VERSAO);
            $cancelamento = $sefin->consultarEvento($idNoEmissor, PedidoDeCancelamento::EVENTO);
        } catch (CertificadoIndisponivel|ConnectionException $e) {
            Log::warning('Portal Nacional: consulta sem resposta', ['chave' => $idNoEmissor, 'erro' => $e->getMessage()]);

            return ['status' => 'processando'];
        }

        if ($cancelamento->successful()) {
            if ($nota !== null) {
                $this->gerarDanfse($nota, Danfse::CANCELADA);
            }

            return ['status' => 'cancelada'];
        }

        if ($cancelamento->status() !== 404) {
            return ['status' => 'processando'];
        }

        $retorno = ['status' => 'emitida', 'chave_acesso' => $idNoEmissor];

        if ($nota !== null) {
            $retorno += $this->documentos($nota, $idNoEmissor, $sefin);

            // O pedido de cancelamento que ficou sem resposta e não virou
            // evento não chegou ao portal: a nota segue emitida, e o botão
            // Cancelar volta para pedir de novo (FecharNota).
            if ($nota->cancelamento_solicitado_em !== null) {
                $retorno += [
                    'cancelamento' => 'recusado',
                    'cancelamento_erro' => 'O pedido de cancelamento não chegou ao Portal Nacional. Peça de novo.',
                ];
            }
        }

        return $retorno;
    }

    public function cancelar(string $idNoEmissor, string $motivo): array
    {
        if (mb_strlen(trim($motivo)) < PedidoDeCancelamento::MOTIVO_MINIMO) {
            return ['status' => 'erro', 'erro' => 'O motivo do cancelamento precisa ter pelo menos 15 caracteres.'];
        }

        // O pedido vai no leiaute da nota e pelo endereço dele.
        $nota = Nota::where('id_no_emissor', $idNoEmissor)->first();
        $leiaute = $nota?->leiaute ?: DpsNacional::VERSAO;

        try {
            $empresa = $this->empresa($nota, $idNoEmissor);
            $sefin = $this->sefin($empresa, $leiaute);
            $pedido = AssinaturaXml::assinar(
                $this->pedido->montar($empresa, $idNoEmissor, $motivo, $sefin->tipoDeAmbiente(), now(), $leiaute),
                'infPedReg',
                $this->certificado($empresa),
            );
        } catch (CertificadoIndisponivel $e) {
            return ['status' => 'erro', 'erro' => 'Emissor de NFS-e não configurado: '.$e->getMessage()];
        }

        try {
            $resposta = $sefin->registrarEvento($idNoEmissor, $pedido);
        } catch (ConnectionException $e) {
            // Não se sabe se o evento entrou. A nota fica com o cancelamento
            // pedido, e a reconciliação pergunta pelo evento.
            Log::warning('Portal Nacional: cancelamento sem resposta', ['chave' => $idNoEmissor, 'erro' => $e->getMessage()]);

            return ['status' => 'processando'];
        }

        if ($resposta->status() === 201) {
            if ($nota !== null) {
                if ($evento = SefinNacional::descompactar($resposta->json('eventoXmlGZipB64'))) {
                    DocumentosDaNota::arquivar($nota, 'cancelamento.xml', $evento);
                }
                $this->gerarDanfse($nota, Danfse::CANCELADA);
            }

            return ['status' => 'cancelada'];
        }

        $erros = $this->erros($resposta);

        if ($resposta->serverError() || $resposta->status() === 429) {
            Log::warning('Portal Nacional: cancelamento sem desfecho', ['chave' => $idNoEmissor, 'status' => $resposta->status(), 'erros' => $erros]);

            return ['status' => 'processando'];
        }

        Log::error('Portal Nacional: cancelamento recusado', ['chave' => $idNoEmissor, 'status' => $resposta->status(), 'erros' => $erros]);

        return ['status' => 'erro', 'erro' => $this->mensagem($erros) ?? 'HTTP '.$resposta->status()];
    }

    /**
     * A nota que a DPS desta nota gerou, se gerou.
     *
     * @return array<string, mixed>|null null quando a DPS não gerou nota (404)
     */
    private function notaDaDps(Nota $nota, SefinNacional $sefin): ?array
    {
        try {
            $dps = $sefin->consultarDps((string) $nota->chave_idempotencia);
        } catch (ConnectionException) {
            return ['status' => 'processando'];
        }

        if ($dps->status() === 404) {
            return null;
        }

        $chave = (string) $dps->json('chaveAcesso');

        if (! $dps->successful() || $chave === '') {
            return ['status' => 'processando'];
        }

        try {
            $nfse = $sefin->consultarNfse($chave);
        } catch (ConnectionException) {
            $nfse = null;
        }

        return $this->emitida($nota, $chave, $nfse?->successful() ? SefinNacional::descompactar($nfse->json('nfseXmlGZipB64')) : null, $sefin);
    }

    /** @return array<string, mixed> */
    private function emitida(Nota $nota, string $chave, ?string $xml, SefinNacional $sefin): array
    {
        $nfse = $xml !== null ? NfseRecebida::doXml($xml) : null;
        $chave = $nfse?->chave ?? $chave;

        // Sem a chave não há elo com a nota do portal. Fica em processando, e
        // a reconciliação pergunta pela DPS. A chave do 1.02 tem letras
        // (ChaveDeAcesso): com o padrão só de dígitos, a nota emitida ficaria
        // em processando para sempre.
        if (! preg_match('/^[0-9A-Z]{50}$/', $chave)) {
            Log::error('Portal Nacional: resposta de emissão sem chave de acesso', ['nota' => $nota->id, 'dps' => $nota->chave_idempotencia]);

            return ['status' => 'processando'];
        }

        $nota->update(['id_no_emissor' => $chave]);

        $retorno = ['status' => 'emitida', 'chave_acesso' => $chave, 'numero' => $nfse?->numero ?? ChaveDeAcesso::numero($chave)];

        if ($nfse !== null) {
            $retorno['xml_url'] = DocumentosDaNota::guardar($nota, 'xml', $nfse->xml);
        }

        return $retorno + $this->documentos($nota, $chave, $sefin);
    }

    /**
     * Os links do XML e do DANFSe, buscando o XML que ainda não está guardado
     * e gerando dele o DANFSe (DocumentosDaNota::gerarDanfse). Sem o XML não
     * há DANFSe: os dois ficam para a reconciliação, como o PDF atrasado da
     * Notaas.
     *
     * @return array<string, string>
     */
    private function documentos(Nota $nota, string $chave, SefinNacional $sefin): array
    {
        $links = [];

        try {
            if (! DocumentosDaNota::existe($nota, 'xml')) {
                $nfse = $sefin->consultarNfse($chave);
                if ($nfse->successful() && ($xml = SefinNacional::descompactar($nfse->json('nfseXmlGZipB64')))) {
                    DocumentosDaNota::guardar($nota, 'xml', $xml);
                }
            }
        } catch (ConnectionException $e) {
            Log::warning('Portal Nacional: XML da nota sem resposta', ['nota' => $nota->id, 'erro' => $e->getMessage()]);
        }

        if (! DocumentosDaNota::existe($nota, 'pdf')) {
            $this->gerarDanfse($nota);
        }

        foreach (['xml', 'pdf'] as $tipo) {
            if (DocumentosDaNota::existe($nota, $tipo)) {
                $links[$tipo.'_url'] = DocumentosDaNota::link($nota, $tipo);
            }
        }

        return $links;
    }

    /**
     * O DANFSe que não sair (XML que ainda não veio, XML que o desenho não
     * entende) não segura a nota: fica para a reconciliação ou para o
     * "Buscar PDF", e o erro vai para o log.
     */
    private function gerarDanfse(Nota $nota, ?string $situacao = null): void
    {
        if (! DocumentosDaNota::existe($nota, 'xml')) {
            return;
        }

        try {
            DocumentosDaNota::gerarDanfse($nota, $situacao);
        } catch (Throwable $e) {
            Log::error('Portal Nacional: DANFSe não gerado', ['nota' => $nota->id, 'erro' => $e->getMessage()]);
        }
    }

    /**
     * Os erros da resposta: `erros` (lista) na emissão, `erro` (um só) nas
     * consultas e eventos.
     *
     * @return list<array{codigo: ?string, descricao: ?string, complemento: ?string}>
     */
    private function erros(Response $resposta): array
    {
        $erros = $resposta->json('erros') ?? array_filter([$resposta->json('erro')]);

        return array_values(array_map(fn ($erro) => [
            'codigo' => $erro['codigo'] ?? $erro['Codigo'] ?? null,
            'descricao' => $erro['descricao'] ?? $erro['Descricao'] ?? $erro['mensagem'] ?? null,
            'complemento' => $erro['complemento'] ?? $erro['Complemento'] ?? null,
        ], is_array($erros) ? array_filter($erros, 'is_array') : []));
    }

    /** @param  list<array{codigo: ?string, descricao: ?string, complemento: ?string}>  $erros */
    private function mensagem(array $erros): ?string
    {
        $partes = array_map(
            fn ($erro) => trim(($erro['codigo'] ? $erro['codigo'].': ' : '').$erro['descricao'].($erro['complemento'] ? ' ('.$erro['complemento'].')' : '')),
            $erros,
        );

        return $partes === [] ? null : implode(' | ', $partes);
    }

    /**
     * Ligada, com endereço do 1.01 no ambiente (só a produção tem), e só uma
     * vez: a nota que já está no 1.01 e ainda assim leva E0657 fica recusada.
     */
    private function vaiPelaReserva(Nota $nota): bool
    {
        return ($nota->leiaute ?: DpsNacional::VERSAO) !== DpsNacional::RESERVA
            && config('fiscal.nacional.reserva_no_e0657')
            && SefinNacional::temEndereco((string) config('fiscal.nacional.ambiente'), DpsNacional::RESERVA);
    }

    /** A conexão com a Sefin de uma empresa, com o certificado dela, no leiaute pedido. */
    private function sefin(Empresa $empresa, string $leiaute = DpsNacional::VERSAO): SefinNacional
    {
        return $this->sefins["{$empresa->id}:{$leiaute}"] ??= new SefinNacional(
            $this->certificado($empresa),
            (string) config('fiscal.nacional.ambiente'),
            $leiaute,
        );
    }

    /** O certificado da empresa, conferido: no prazo e do CNPJ dela. */
    private function certificado(Empresa $empresa): Certificado
    {
        if (isset($this->certificados[$empresa->id])) {
            return $this->certificados[$empresa->id];
        }

        $certificado = Certificado::ativo($empresa);

        if ($certificado->vencido()) {
            throw new CertificadoIndisponivel('O certificado A1 venceu em '.$certificado->validoAte()->format('d/m/Y').'.');
        }

        if ($certificado->cnpj() !== $empresa->cnpj) {
            throw new CertificadoIndisponivel('O certificado A1 é de outro CNPJ, e não do prestador.');
        }

        return $this->certificados[$empresa->id] = $certificado;
    }

    /**
     * A empresa emitente: a da nota ou, quando só se tem a chave de acesso,
     * a do CNPJ que está nela.
     */
    private function empresa(?Nota $nota, string $chave): Empresa
    {
        return $nota?->empresa
            ?? Empresa::where('cnpj', ChaveDeAcesso::cnpj($chave))->first()
            ?? throw new CertificadoIndisponivel('A chave de acesso não é de nenhuma empresa daqui.');
    }
}
