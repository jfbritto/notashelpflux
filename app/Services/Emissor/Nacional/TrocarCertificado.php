<?php

namespace App\Services\Emissor\Nacional;

use App\Models\CertificadoA1;
use App\Models\Empresa;
use App\Models\User;
use App\Support\Documento;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A troca do certificado A1 pela tela (09/12/2026), o da empresa de quem
 * envia.
 *
 * O novo só entra no lugar do atual depois de passar em tudo: abrir com a
 * senha (também o .pfx antigo, PfxLegado), trazer a chave do certificado,
 * ser do CNPJ da empresa, estar valendo, não vencer antes do atual e ser
 * aceito pela Sefin. Qualquer recusa deixa o atual em uso, sem mudança.
 */
final class TrocarCertificado
{
    /**
     * @throws CertificadoRecusado com a frase para a tela
     */
    public function trocar(string $pfx, string $senha, User $quem): CertificadoA1
    {
        try {
            $novo = Certificado::doPfx($pfx, $senha);
        } catch (CertificadoIndisponivel $e) {
            throw new CertificadoRecusado($e->getMessage());
        }

        $empresa = $quem->empresa;
        $prestador = $empresa->cnpj;
        if ($novo->cnpj() !== $prestador) {
            throw new CertificadoRecusado('Esse certificado é de "'.$novo->titular().'", e não do CNPJ da empresa ('.Documento::formatar($prestador).').');
        }

        $data = fn ($momento) => $momento->setTimezone('America/Sao_Paulo')->format('d/m/Y');

        if ($novo->vencido()) {
            throw new CertificadoRecusado('Esse certificado venceu em '.$data($novo->validoAte()).'.');
        }

        if ($novo->validoDesde()->isFuture()) {
            throw new CertificadoRecusado('Esse certificado só começa a valer em '.$data($novo->validoDesde()).'.');
        }

        $atual = $this->atual($empresa);
        if ($atual !== null && $atual->registro() !== null && $atual->impressaoDigital() === $novo->impressaoDigital()) {
            throw new CertificadoRecusado('Esse já é o certificado em uso.');
        }

        // O do ano passado enviado por engano trocaria um certificado bom
        // por um que vence antes.
        if ($atual !== null && $novo->validoAte()->lt($atual->validoAte())) {
            throw new CertificadoRecusado('Esse certificado vence em '.$data($novo->validoAte()).', antes do que está em uso ('.$data($atual->validoAte()).'). Confira se não é o antigo.');
        }

        if ($problema = ConferenciaNaSefin::conferir($novo, $empresa)) {
            throw new CertificadoRecusado('A conferência com a Sefin não passou, e nada foi trocado. '.$problema);
        }

        $registro = DB::transaction(function () use ($novo, $senha, $quem, $empresa) {
            // O anterior vira histórico: perde o .pfx e a senha. Só o da
            // mesma empresa, dito aqui e não só pelo escopo.
            CertificadoA1::withoutGlobalScope('empresa')->where('empresa_id', $empresa->id)
                ->emUso()->lockForUpdate()->get()->each->update([
                    'substituido_em' => now(),
                    'pfx' => null,
                    'senha' => null,
                ]);

            return CertificadoA1::create([
                'empresa_id' => $empresa->id,
                'titular' => $novo->titular(),
                'cnpj' => (string) $novo->cnpj(),
                'emitido_por' => $novo->emitidoPor(),
                'impressao_digital' => $novo->impressaoDigital(),
                'valido_de' => $novo->validoDesde(),
                'valido_ate' => $novo->validoAte(),
                'pfx' => base64_encode($novo->comoPfx($senha)),
                'senha' => $senha,
                'enviado_por' => $quem->id,
            ]);
        });

        SituacaoDoCertificado::esquecer($empresa);

        Log::info('Certificado A1 trocado pela tela', [
            'certificado' => $registro->id,
            'empresa' => $empresa->id,
            'valido_ate' => $registro->valido_ate->toDateString(),
            'usuario' => $quem->id,
        ]);

        return $registro;
    }

    private function atual(Empresa $empresa): ?Certificado
    {
        try {
            return Certificado::ativo($empresa);
        } catch (CertificadoIndisponivel) {
            // O atual não abre (vencido não é isso; é arquivo sumido, senha
            // trocada): qualquer certificado bom serve no lugar.
            return null;
        }
    }
}
