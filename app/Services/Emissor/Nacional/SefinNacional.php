<?php

namespace App\Services\Emissor\Nacional;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * A conversa HTTP com a Sefin Nacional, e nada mais: quem decide o que cada
 * resposta significa para a nota é o NacionalEmissor.
 *
 * Contrato conferido na especificação OpenAPI da Sefin (cópia de abril de
 * 2026) e no manual da API do emissor público:
 *   - TLS mútuo com o certificado A1 em toda chamada;
 *   - JSON, com os XML compactados em GZip e em base64
 *     (`dpsXmlGZipB64`, `pedidoRegistroEventoXmlGZipB64`,
 *     `nfseXmlGZipB64`, `eventoXmlGZipB64`).
 * O DANFSe não vem daqui: a API dele no ADN está suspensa desde a NT 008
 * (03/08/2026), e ele sai do XML da nota (Danfse\Danfse).
 */
class SefinNacional
{
    public const SEGUNDOS = 30;

    /**
     * @param  string  $leiaute  o da DPS: o 1.02 em `sefin`, o 1.01 da reserva
     *                           em `sefin_101` (só na produção)
     */
    public function __construct(
        private Certificado $certificado,
        private string $ambiente,
        private string $leiaute = DpsNacional::VERSAO,
    ) {}

    /** O ambiente tem endereço para o leiaute? (a produção restrita não tem o 1.01) */
    public static function temEndereco(string $ambiente, string $leiaute): bool
    {
        return filled(config("fiscal.nacional.enderecos.{$ambiente}.".self::servico($leiaute)));
    }

    private static function servico(string $leiaute): string
    {
        return $leiaute === DpsNacional::RESERVA ? 'sefin_101' : 'sefin';
    }

    /** POST /nfse: a DPS assinada. 201 traz a NFS-e; 400, os erros. */
    public function emitir(string $dpsAssinada): Response
    {
        return $this->chamar(fn (PendingRequest $http) => $http->post('/nfse', [
            'dpsXmlGZipB64' => self::compactar($dpsAssinada),
        ]));
    }

    /**
     * GET /dps/{id}: a chave da NFS-e que a DPS gerou (404, E2404: não gerou).
     *
     * O caminho leva só os 42 números do id, sem o "DPS" do atributo Id
     * (E2400, "O ID da DPS deve conter 42 números"), nos dois ambientes.
     * Descoberto em 10/12/2026, conferindo a primeira nota real (nº 78): com
     * o prefixo, todo reenvio parava em processando sem nunca achar a nota.
     */
    public function consultarDps(string $idDps): Response
    {
        $numeros = preg_replace('/^DPS/', '', $idDps);

        return $this->chamar(fn (PendingRequest $http) => $http->get('/dps/'.$numeros));
    }

    /** GET /nfse/{chave}: a NFS-e. */
    public function consultarNfse(string $chave): Response
    {
        return $this->chamar(fn (PendingRequest $http) => $http->get('/nfse/'.$chave));
    }

    /** GET /nfse/{chave}/eventos/{tipo}/{sequencia}: 404 é "não há evento". */
    public function consultarEvento(string $chave, string $tipo, int $sequencia = 1): Response
    {
        return $this->chamar(fn (PendingRequest $http) => $http->get("/nfse/{$chave}/eventos/{$tipo}/{$sequencia}"));
    }

    /** POST /nfse/{chave}/eventos: o pedido de evento assinado. */
    public function registrarEvento(string $chave, string $pedidoAssinado): Response
    {
        return $this->chamar(fn (PendingRequest $http) => $http->post("/nfse/{$chave}/eventos", [
            'pedidoRegistroEventoXmlGZipB64' => self::compactar($pedidoAssinado),
        ]));
    }

    public function tipoDeAmbiente(): int
    {
        return $this->ambiente === 'producao' ? 1 : 2;
    }

    public static function compactar(string $xml): string
    {
        return base64_encode(gzencode($xml));
    }

    public static function descompactar(?string $base64): ?string
    {
        if (blank($base64)) {
            return null;
        }

        $compactado = base64_decode($base64, true);
        $xml = $compactado === false ? false : @gzdecode($compactado);

        return $xml === false ? null : $xml;
    }

    /**
     * Toda chamada com o certificado em arquivos temporários, apagados no
     * fim mesmo quando a chamada falha.
     *
     * @param  callable(PendingRequest): Response  $chamada
     */
    private function chamar(callable $chamada): Response
    {
        $arquivos = $this->certificado->comoArquivosPem();

        try {
            $http = Http::baseUrl(rtrim((string) config("fiscal.nacional.enderecos.{$this->ambiente}.".self::servico($this->leiaute)), '/'))
                ->acceptJson()
                ->timeout(self::SEGUNDOS)
                ->withOptions(array_filter([
                    'cert' => $arquivos['certificado'],
                    'ssl_key' => [$arquivos['chave'], $arquivos['senha']],
                    // Só se o certificado do servidor da Sefin não fechar com
                    // as autoridades do sistema (cURL error 60): aí aponta-se
                    // um arquivo com a cadeia dela. Vazio, vale o padrão.
                    'verify' => config('fiscal.nacional.cadeia_do_servidor') ?: null,
                ], fn ($valor) => $valor !== null));

            return $chamada($http);
        } finally {
            Certificado::apagarArquivos($arquivos);
        }
    }
}
