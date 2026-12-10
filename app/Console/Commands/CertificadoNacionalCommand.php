<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Services\Emissor\Nacional\Certificado;
use App\Services\Emissor\Nacional\CertificadoIndisponivel;
use Illuminate\Console\Command;

/**
 * Confere o certificado A1 configurado, sem mostrar segredo nenhum: titular,
 * CNPJ, validade e se ele é do prestador.
 *
 *   php artisan nacional:certificado
 *
 * É o primeiro passo depois de colocar o .pfx no servidor (docs/deploy.md)
 * e o comando a rodar quando a lista avisar que o certificado vai vencer.
 */
class CertificadoNacionalCommand extends Command
{
    protected $signature = 'nacional:certificado';

    protected $description = 'Mostra a validade e o titular do certificado A1 do Portal Nacional, sem segredos';

    public function handle(): int
    {
        try {
            $certificado = Certificado::ativo();
        } catch (CertificadoIndisponivel $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $prestador = Empresa::principalMesmoSemBanco()->cnpj;
        $doPrestador = $certificado->cnpj() === $prestador;
        $dias = $certificado->diasParaVencer();
        $registro = $certificado->registro();

        $this->table(['', ''], [
            ['Origem', $registro
                ? 'aba Certificado, enviado em '.$registro->created_at->setTimezone('America/Sao_Paulo')->format('d/m/Y H:i').($registro->enviadoPor ? ' por '.$registro->enviadoPor->name : '')
                : 'arquivo do .env (NACIONAL_CERTIFICADO)'],
            ['Titular', $certificado->titular()],
            ['CNPJ', ($certificado->cnpj() ?? 'não encontrado no nome').($doPrestador ? ' (o do prestador)' : ' (NÃO é o do prestador '.$prestador.')')],
            ['Válido até', $certificado->validoAte()->setTimezone('America/Sao_Paulo')->format('d/m/Y H:i').($dias >= 0 ? " (faltam {$dias} dias)" : ' (VENCIDO)')],
            ['Ambiente', (string) config('fiscal.nacional.ambiente')],
            ['Série da DPS', (string) config('fiscal.nacional.serie')],
            ['Emissor das notas novas', (string) config('fiscal.emissor')],
        ]);

        if (! $doPrestador || $certificado->vencido()) {
            $this->error('Este certificado não emite: '.($certificado->vencido() ? 'está vencido.' : 'é de outro CNPJ.'));

            return self::FAILURE;
        }

        if ($dias <= (int) config('fiscal.nacional.dias_de_aviso_do_certificado')) {
            $this->warn("Faltam {$dias} dias: renove o certificado e envie o novo na aba Certificado antes do vencimento.");
        }

        return self::SUCCESS;
    }
}
