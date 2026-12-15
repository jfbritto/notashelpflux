<?php

namespace App\Services;

use App\Models\Nota;
use App\Models\Perfil;
use App\Models\User;
use App\Support\Documento;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Os clientes já atendidos, tirados das notas manuais emitidas (15/12/2026).
 *
 * Não há tabela de clientes de propósito: o cadastro é a última nota
 * emitida de cada documento. Quem já foi atendido aparece desde o primeiro
 * dia, o endereço corrigido numa nota vale para a seguinte, e o CPF de
 * ninguém fica guardado em mais um lugar. O recorte é o da lista
 * (Nota::visivelPara): o emissor só acha os clientes das próprias notas.
 *
 * Os clientes dos SaaS ficam de fora: a nota deles sai da cobrança.
 */
class ClientesDasNotas
{
    /** Quantos aparecem por busca; sem nada digitado, são os mais recentes. */
    public const LIMITE = 8;

    public function algum(User $usuario): bool
    {
        return $this->emitidas($usuario)->exists();
    }

    /** @return Collection<int, array<string, mixed>> */
    public function buscar(User $usuario, string $busca = ''): Collection
    {
        $busca = trim($busca);
        $documento = Documento::limpar($busca);
        // Só letras, números e a pontuação da máscara, com algum número: em
        // "100% Natural" o que sobra ("100") acharia CNPJ de quem não é.
        $pareceDocumento = preg_match('/^[0-9A-Za-z.\/\-\s]*\d[0-9A-Za-z.\/\-\s]*$/', $busca) === 1;

        $notas = Nota::query()
            // A última de cada cliente, e só depois a busca: o nome que vale
            // é o da nota mais nova.
            ->whereIn('id', $this->emitidas($usuario)->selectRaw('max(id)')->groupBy('tomador_documento'))
            ->when($busca !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->whereLike('tomador_nome', '%'.addcslashes($busca, '%_\\').'%')
                ->when($pareceDocumento, fn (Builder $q) => $q->orWhereLike('tomador_documento', '%'.$documento.'%'))))
            ->latest('id')
            ->limit(self::LIMITE)
            ->get();

        $rotulos = Perfil::naOrdem()->pluck('rotulo', 'chave');
        $doMes = $this->notasDoMes($usuario, $notas->pluck('tomador_documento')->all());

        return $notas->map(fn (Nota $nota) => [
            'documento' => $nota->tomador_documento,
            'documentoFormatado' => $nota->documentoDoTomador(),
            'tipo' => $nota->tomador_tipo,
            'nome' => $nota->tomador_nome,
            'email' => $nota->tomador_email,
            'cep' => $nota->tomador_cep,
            'logradouro' => $nota->tomador_logradouro,
            'numero' => $nota->tomador_numero,
            'complemento' => $nota->tomador_complemento,
            'bairro' => $nota->tomador_bairro,
            'cidade' => $nota->tomador_cidade,
            'uf' => $nota->tomador_uf,
            'ibge' => $nota->tomador_ibge,
            'nota' => $nota->identificacao(),
            'servico' => $rotulos[$nota->perfil] ?? $nota->perfil,
            'copiar' => route('notas.create', ['repetir' => $nota->id]),
            'notasDoMes' => $doMes[$nota->tomador_documento] ?? (object) [],
        ])->values();
    }

    /**
     * As notas deste mês de cada cliente, por serviço, para avisar antes de
     * emitir a segunda. Conta a que ainda está em emissão, e de qualquer
     * origem que o usuário alcance.
     *
     * @param  array<int, string>  $documentos
     * @return array<string, array<string, string>> documento => [perfil => a nota]
     */
    public function notasDoMes(User $usuario, array $documentos): array
    {
        if ($documentos === []) {
            return [];
        }

        return Nota::query()
            ->visivelPara($usuario)
            ->whereIn('tomador_documento', $documentos)
            ->whereIn('status', ['emitida', 'processando'])
            ->where('competencia', Nota::mesCorrente())
            ->orderBy('id')
            ->get()
            ->groupBy('tomador_documento')
            ->map(fn ($notas) => $notas->mapWithKeys(fn (Nota $nota) => [$nota->perfil => $nota->identificacao()])->all())
            ->all();
    }

    /** @return Builder<Nota> */
    private function emitidas(User $usuario): Builder
    {
        return Nota::query()
            ->visivelPara($usuario)
            ->where('origem', 'manual')
            ->where('status', 'emitida');
    }
}
