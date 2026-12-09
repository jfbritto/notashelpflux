<?php

namespace App\Console\Commands;

use App\Models\Nota;
use App\Services\Emissor\Nacional\AssinaturaXml;
use App\Services\Emissor\Nacional\Certificado;
use App\Services\Emissor\Nacional\CertificadoIndisponivel;
use App\Services\Emissor\Nacional\DpsNacional;
use App\Services\Emissor\Nacional\EsquemaNacional;
use App\Services\Emissor\Nacional\NfseRecebida;
use App\Services\Emissor\Nacional\PedidoDeCancelamento;
use App\Services\Emissor\Nacional\SefinNacional;
use App\Support\Sequencia;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Storage;

/**
 * A volta completa na PRODUÇÃO RESTRITA da Sefin, que é o ambiente de
 * testes do Portal Nacional: emite, busca o XML e o DANFSe e cancela. Nota
 * de lá não tem valor fiscal.
 *
 *   php artisan nacional:testar --so-validar       monta, assina e valida, sem enviar
 *   php artisan nacional:testar                    emite e cancela (perfil software)
 *   php artisan nacional:testar --perfil=nutricao --sem-cancelar
 *
 * O ambiente é fixo, e não o de NACIONAL_AMBIENTE: este comando não tem
 * caminho para a produção. Não grava nota nenhuma; a numeração da série é a
 * da produção restrita, separada da de produção (Sequencia), e os arquivos
 * ficam em storage/app/private/nacional-teste para comparar com o DANFSe de
 * uma nota do portal (pdftotext -layout).
 */
class TestarNacionalCommand extends Command
{
    private const AMBIENTE = 'producao_restrita';

    protected $signature = 'nacional:testar
        {--perfil=software : perfil fiscal de config/fiscal.php}
        {--valor=1.00 : valor do serviço}
        {--cpf=52998224725 : CPF do tomador (pessoa física, sem endereço)}
        {--so-validar : só monta, assina e valida contra o esquema, sem enviar}
        {--sem-cancelar : deixa a nota de teste emitida}';

    protected $description = 'Emite e cancela uma NFS-e na produção restrita do Portal Nacional (sem valor fiscal)';

    public function handle(): int
    {
        $perfil = (string) $this->option('perfil');

        if (! array_key_exists($perfil, (array) config('fiscal.perfis'))) {
            $this->error("Perfil desconhecido: {$perfil}. Use um de: ".implode(', ', array_keys((array) config('fiscal.perfis'))).'.');

            return self::FAILURE;
        }

        try {
            $certificado = Certificado::doConfig();
        } catch (CertificadoIndisponivel $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($certificado->vencido() || $certificado->cnpj() !== config('fiscal.prestador.cnpj')) {
            $this->error('O certificado não serve para emitir: confira com `php artisan nacional:certificado`.');

            return self::FAILURE;
        }

        $sefin = new SefinNacional($certificado, self::AMBIENTE);
        $serie = (string) config('fiscal.nacional.serie');
        $numero = $this->option('so-validar') ? 999999999 : Sequencia::proximo('dps:'.self::AMBIENTE.':'.$serie);
        $dps = AssinaturaXml::assinar(
            (new DpsNacional)->montar($this->notaDeTeste($perfil), $serie, $numero, $sefin->tipoDeAmbiente(), now()),
            'infDPS',
            $certificado,
        );
        $pasta = 'nacional-teste/'.now('America/Sao_Paulo')->format('Ymd-His');
        Storage::disk('local')->put("{$pasta}/dps.xml", $dps);

        $erros = EsquemaNacional::erros($dps, EsquemaNacional::DPS);
        $this->line('DPS '.DpsNacional::id($serie, $numero).' montada e assinada: '.Storage::disk('local')->path("{$pasta}/dps.xml"));

        if ($erros !== []) {
            $this->error('A DPS não passa no esquema 1.01:');
            array_map(fn ($erro) => $this->line("  {$erro}"), $erros);

            return self::FAILURE;
        }

        $this->info('A DPS passa no esquema 1.01.');

        if ($this->option('so-validar')) {
            return self::SUCCESS;
        }

        try {
            return $this->voltaCompleta($sefin, $certificado, $dps, $pasta);
        } catch (ConnectionException $e) {
            $this->error('Sem resposta da produção restrita: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    private function voltaCompleta(SefinNacional $sefin, Certificado $certificado, string $dps, string $pasta): int
    {
        $resposta = $sefin->emitir($dps);

        if ($resposta->status() !== 201) {
            $this->error("Emissão recusada (HTTP {$resposta->status()}):");
            $this->line(json_encode($resposta->json() ?? $resposta->body(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::FAILURE;
        }

        $xml = (string) SefinNacional::descompactar($resposta->json('nfseXmlGZipB64'));
        $nfse = NfseRecebida::doXml($xml);
        Storage::disk('local')->put("{$pasta}/nfse.xml", $xml);
        $this->info("NFS-e emitida: nº {$nfse->numero}, chave {$nfse->chave}.");

        $consulta = $sefin->consultarNfse($nfse->chave);
        $this->line('Consulta pela chave: HTTP '.$consulta->status());

        $pdf = $sefin->danfse($nfse->chave);
        if ($pdf->successful() && str_starts_with($pdf->body(), '%PDF')) {
            Storage::disk('local')->put("{$pasta}/danfse.pdf", $pdf->body());
            $this->info('DANFSe: '.Storage::disk('local')->path("{$pasta}/danfse.pdf"));
        } else {
            $this->warn("DANFSe indisponível agora (HTTP {$pdf->status()}); em produção a reconciliação tenta de novo.");
        }

        if ($this->option('sem-cancelar')) {
            return self::SUCCESS;
        }

        $pedido = AssinaturaXml::assinar(
            (new PedidoDeCancelamento)->montar($nfse->chave, 'Teste de integração na produção restrita', $sefin->tipoDeAmbiente(), now()),
            'infPedReg',
            $certificado,
        );
        $cancelamento = $sefin->registrarEvento($nfse->chave, $pedido);

        if ($cancelamento->status() !== 201) {
            $this->error("Cancelamento recusado (HTTP {$cancelamento->status()}):");
            $this->line(json_encode($cancelamento->json() ?? $cancelamento->body(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::FAILURE;
        }

        Storage::disk('local')->put("{$pasta}/cancelamento.xml", (string) SefinNacional::descompactar($cancelamento->json('eventoXmlGZipB64')));
        $evento = $sefin->consultarEvento($nfse->chave, PedidoDeCancelamento::EVENTO);
        $this->info('Nota cancelada; consulta do evento: HTTP '.$evento->status().'.');

        return self::SUCCESS;
    }

    /** Uma nota que não vai para o banco: só alimenta a DPS. */
    private function notaDeTeste(string $perfil): Nota
    {
        return new Nota([
            'origem' => 'manual',
            'perfil' => $perfil,
            'tomador_tipo' => 'pf',
            'tomador_documento' => (string) $this->option('cpf'),
            'tomador_nome' => 'Tomador de Teste Velunora',
            'local_prestacao_ibge' => config('fiscal.prestador.codigo_municipio'),
            'descricao' => 'Teste de integração com o Portal Nacional, sem valor fiscal',
            'valor' => (float) $this->option('valor'),
            'competencia' => now('America/Sao_Paulo')->format('Y-m'),
        ]);
    }
}
