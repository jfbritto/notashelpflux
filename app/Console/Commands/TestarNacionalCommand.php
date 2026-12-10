<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Models\Nota;
use App\Models\Perfil;
use App\Services\Emissor\Nacional\AssinaturaXml;
use App\Services\Emissor\Nacional\Certificado;
use App\Services\Emissor\Nacional\CertificadoIndisponivel;
use App\Services\Emissor\Nacional\Danfse\Danfse;
use App\Services\Emissor\Nacional\DpsNacional;
use App\Services\Emissor\Nacional\EsquemaNacional;
use App\Services\Emissor\Nacional\NfseRecebida;
use App\Services\Emissor\Nacional\PedidoDeCancelamento;
use App\Services\Emissor\Nacional\SefinNacional;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * A volta completa na PRODUÇÃO RESTRITA da Sefin, que é o ambiente de
 * testes do Portal Nacional: emite, busca o XML, gera o DANFSe e cancela. Nota
 * de lá não tem valor fiscal.
 *
 *   php artisan nacional:testar --so-validar       monta, assina e valida, sem enviar
 *   php artisan nacional:testar                    emite e cancela (perfil software)
 *   php artisan nacional:testar --perfil=nutricao --sem-cancelar
 *   php artisan nacional:testar --sem-endereco     tomador sem endereço
 *   php artisan nacional:testar --cancelar=<chave> só cancela uma nota de teste
 *
 * O ambiente é fixo, e não o de NACIONAL_AMBIENTE: este comando não tem
 * caminho para a produção. Não grava nada no banco, nem nota nem
 * numeração; o perfil sai dele. Os arquivos ficam em
 * storage/app/private/nacional-teste para comparar com o DANFSe de uma nota
 * do portal (pdftotext -layout).
 */
class TestarNacionalCommand extends Command
{
    private const AMBIENTE = 'producao_restrita';

    protected $signature = 'nacional:testar
        {--empresa=1 : id da empresa emitente}
        {--perfil=software : chave do perfil de serviço da empresa (tabela perfis; precisa do banco)}
        {--valor=1.00 : valor do serviço}
        {--cnpj=00000000000191 : CNPJ do tomador; precisa existir na Receita (regra 258)}
        {--cpf= : CPF do tomador, no lugar do CNPJ (precisa existir na Receita, regra 264)}
        {--ibge=5300108 : município do endereço do tomador; com CNPJ, o do cadastro dele (E0244)}
        {--cep=70040912 : CEP do endereço do tomador}
        {--sem-endereco : tomador sem endereço, para ver a regra 282 do Anexo I}
        {--so-validar : só monta, assina e valida contra o esquema, sem enviar}
        {--sem-cancelar : deixa a nota de teste emitida}
        {--cancelar= : só cancela a nota de teste desta chave (a que ficou de uma volta interrompida)}';

    protected $description = 'Emite e cancela uma NFS-e na produção restrita do Portal Nacional (sem valor fiscal)';

    public function handle(): int
    {
        $empresa = Empresa::doComando((int) $this->option('empresa'));

        try {
            $certificado = Certificado::ativo($empresa);
        } catch (CertificadoIndisponivel $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($certificado->vencido() || $certificado->cnpj() !== $empresa->cnpj) {
            $this->error('O certificado não serve para emitir: confira com `php artisan nacional:certificado`.');

            return self::FAILURE;
        }

        $sefin = new SefinNacional($certificado, self::AMBIENTE);

        if (filled($this->option('cancelar'))) {
            try {
                return $this->cancelar($sefin, $certificado, $empresa, (string) $this->option('cancelar'), 'nacional-teste/cancelamento-'.now('America/Sao_Paulo')->format('Ymd-His'));
            } catch (ConnectionException $e) {
                $this->error('Sem resposta da produção restrita: '.$e->getMessage());

                return self::FAILURE;
            }
        }

        // O perfil é da empresa e mora no banco (fase 2 do multiempresa,
        // 10/12/2026): sem o MySQL, a emissão de teste não sai mais. O
        // cancelamento, acima, não precisa de perfil.
        $perfil = (string) $this->option('perfil');

        try {
            $registro = Perfil::daEmpresa($empresa->id, $perfil);
            $chaves = Perfil::withoutGlobalScope('empresa')->where('empresa_id', $empresa->id)->naOrdem()->pluck('chave');
        } catch (QueryException) {
            $this->error('O perfil sai do banco, que não respondeu: rode com o MySQL no ar ou no servidor.');

            return self::FAILURE;
        }

        if ($registro === null) {
            $this->error("Perfil desconhecido: {$perfil}. Use um de: ".($chaves->implode(', ') ?: 'nenhum, a empresa ainda não tem perfil').'.');

            return self::FAILURE;
        }

        $serie = $empresa->serie_dps;
        // O número da DPS na produção restrita vem do relógio, e não da
        // Sequencia: o Mac e o servidor testam com o mesmo CNPJ e a mesma
        // série, e um contador em cada banco repetiria números (E0014). A
        // produção tem a numeração dela, e o portal separa os ambientes.
        $numero = $this->option('so-validar') ? 999999999 : (int) now('America/Sao_Paulo')->format('ymdHis');
        $dps = AssinaturaXml::assinar(
            (new DpsNacional)->montar($this->notaDeTeste($perfil, $empresa), $serie, $numero, $sefin->tipoDeAmbiente(), now()),
            'infDPS',
            $certificado,
        );
        $pasta = 'nacional-teste/'.now('America/Sao_Paulo')->format('Ymd-His');
        Storage::disk('local')->put("{$pasta}/dps.xml", $dps);

        $erros = EsquemaNacional::erros($dps, EsquemaNacional::DPS);
        $this->line('DPS '.DpsNacional::id($empresa, $serie, $numero).' montada e assinada: '.Storage::disk('local')->path("{$pasta}/dps.xml"));

        if ($erros !== []) {
            $this->error('A DPS não passa no esquema '.DpsNacional::VERSAO.':');
            array_map(fn ($erro) => $this->line("  {$erro}"), $erros);

            return self::FAILURE;
        }

        $this->info('A DPS passa no esquema '.DpsNacional::VERSAO.'.');

        if ($this->option('so-validar')) {
            return self::SUCCESS;
        }

        try {
            return $this->voltaCompleta($sefin, $certificado, $empresa, $dps, $pasta);
        } catch (ConnectionException $e) {
            $this->error('Sem resposta da produção restrita: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    private function voltaCompleta(SefinNacional $sefin, Certificado $certificado, Empresa $empresa, string $dps, string $pasta): int
    {
        $resposta = $sefin->emitir($dps);

        if ($resposta->status() !== 201) {
            $this->error("Emissão recusada (HTTP {$resposta->status()}):");
            $this->line(json_encode($resposta->json() ?? $resposta->body(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::FAILURE;
        }

        $xml = (string) SefinNacional::descompactar($resposta->json('nfseXmlGZipB64'));
        $nfse = NfseRecebida::doXml($xml);
        $chave = $nfse?->chave ?: (string) $resposta->json('chaveAcesso');
        Storage::disk('local')->put("{$pasta}/nfse.xml", $xml);
        $this->info('NFS-e emitida: nº '.($nfse?->numero ?? '?').", chave {$chave}.");

        $consulta = $sefin->consultarNfse($chave);
        $this->line('Consulta pela chave: HTTP '.$consulta->status());

        // O DANFSe sai do XML, aqui (a API do ADN está suspensa desde a
        // NT 008): o mesmo que as notas de verdade levam.
        try {
            Storage::disk('local')->put("{$pasta}/danfse.pdf", Danfse::gerar($xml));
            $this->info('DANFSe gerado: '.Storage::disk('local')->path("{$pasta}/danfse.pdf"));
        } catch (Throwable $e) {
            $this->warn('DANFSe não gerado: '.$e->getMessage());
        }

        if ($this->option('sem-cancelar')) {
            return self::SUCCESS;
        }

        return $this->cancelar($sefin, $certificado, $empresa, $chave, $pasta);
    }

    private function cancelar(SefinNacional $sefin, Certificado $certificado, Empresa $empresa, string $chave, string $pasta): int
    {
        $pedido = AssinaturaXml::assinar(
            (new PedidoDeCancelamento)->montar($empresa, $chave, 'Teste de integração na produção restrita', $sefin->tipoDeAmbiente(), now()),
            'infPedReg',
            $certificado,
        );
        $cancelamento = $sefin->registrarEvento($chave, $pedido);

        if ($cancelamento->status() !== 201) {
            $this->error("Cancelamento recusado (HTTP {$cancelamento->status()}):");
            $this->line(json_encode($cancelamento->json() ?? $cancelamento->body(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::FAILURE;
        }

        Storage::disk('local')->put("{$pasta}/cancelamento.xml", (string) SefinNacional::descompactar($cancelamento->json('eventoXmlGZipB64')));
        $evento = $sefin->consultarEvento($chave, PedidoDeCancelamento::EVENTO);
        $this->info('Nota cancelada; consulta do evento: HTTP '.$evento->status().'.');

        return self::SUCCESS;
    }

    /** Uma nota que não vai para o banco: só alimenta a DPS. */
    private function notaDeTeste(string $perfil, Empresa $empresa): Nota
    {
        // forceFill e não o construtor: o fill confere as colunas da tabela
        // no banco, e esta nota nunca vai para lá. A empresa vai pronta,
        // sem consulta.
        return (new Nota)->setRelation('empresa', $empresa)->forceFill([
            // O perfil da DPS sai da empresa da nota (Nota::perfilDeServico).
            'empresa_id' => $empresa->id,
            'origem' => 'manual',
            'perfil' => $perfil,
            // Mesmo na produção restrita o documento do tomador precisa
            // existir no cadastro da Receita (regras 258 e 264), e não pode
            // ser o do prestador (260). O padrão é o CNPJ do Banco do Brasil,
            // público e de uso comum em homologação: nem dado pessoal nem de
            // cliente. Recusa E0207 com CPF inventado em 09/12/2026.
            'tomador_tipo' => filled($this->option('cpf')) ? 'pf' : 'pj',
            'tomador_documento' => (string) ($this->option('cpf') ?: $this->option('cnpj')),
            'tomador_nome' => 'Tomador de Teste Velunora',
            // No software o IBS incide no endereço do tomador, e a regra 282
            // o exige (DpsNacional). Com CNPJ, o município precisa ser o do
            // cadastro dele (E0244): o padrão é Brasília, o do Banco do Brasil.
            ...($this->option('sem-endereco') ? [] : [
                'tomador_cep' => (string) $this->option('cep'),
                'tomador_logradouro' => 'Endereço de Teste',
                'tomador_numero' => 'S/N',
                'tomador_bairro' => 'Centro',
                'tomador_ibge' => (string) $this->option('ibge'),
            ]),
            'local_prestacao_ibge' => $empresa->codigo_municipio,
            'descricao' => 'Teste de integração com o Portal Nacional, sem valor fiscal',
            'valor' => (float) $this->option('valor'),
            'competencia' => now('America/Sao_Paulo')->format('Y-m'),
        ]);
    }
}
